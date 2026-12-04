<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Log;
use VirgilDotCodes\Langfuse\Config\ProjectsConfig;
use VirgilDotCodes\Langfuse\Contracts\ScoreApiClientInterface;
use VirgilDotCodes\Langfuse\Dto\ScoreWriteResult;
use VirgilDotCodes\Langfuse\Exceptions\LangfuseExportRetryException;
use VirgilDotCodes\Langfuse\Projects\ProjectServices;

/**
 * Sends one chunk of encoded scores, exactly as the synchronous flush would.
 * Ids and timestamps were fixed when each ScoreBody was created, so a retry
 * resends the same scores and overwrites rather than duplicates them. The job
 * carries its project's name and never its keys: the worker sends with that
 * project's credentials from its own config, and a job from before 0.7.0, with
 * no name, is the default project's.
 */
class SendScoresBatchJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /**
     * Declared rather than promoted, so a job queued before 0.7.0 reads null
     * when unserialized instead of leaving it uninitialised.
     */
    public ?string $project = null;

    /**
     * @param list<string> $scores Score JSON objects, encoded once at enqueue.
     */
    public function __construct(
        public readonly array $scores,
        string $project,
    ) {
        $this->project = $project;
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [10, 60, 300];
    }

    public function handle(ProjectServices $projects): void
    {
        $apiClient = $this->apiClient($projects);

        if ($apiClient === null) {
            return;
        }

        $result = $apiClient->send($this->scores);

        // A 207 is already logged by the client; resending it would not help.
        if ($result->accepted) {
            return;
        }

        if (! $result->retryable) {
            Log::warning('Langfuse score batch dropped', [
                'status' => $result->status,
                'scores' => count($this->scores),
                'message' => $result->errorMessage,
            ]);

            return;
        }

        $this->retry($result);
    }

    public function failed(\Throwable $exception): void
    {
        Log::warning('Langfuse score batch failed permanently', [
            'message' => $exception->getMessage(),
            'scores' => count($this->scores),
        ]);
    }

    /**
     * The client of the job's project, or null - with a warning - when the
     * worker's config no longer names it: the batch has nowhere to go, and
     * retrying would not bring the project back.
     */
    private function apiClient(ProjectServices $projects): ?ScoreApiClientInterface
    {
        $project = $this->project ?? ProjectsConfig::DEFAULT;

        if ($projects->has($project)) {
            return $projects->scoreApiClient($project);
        }

        Log::warning('Langfuse score batch dropped: its project is not configured', [
            'project' => $project,
            'scores' => count($this->scores),
        ]);

        return null;
    }

    private function retry(ScoreWriteResult $result): void
    {
        // A sync job's release() only marks it and a throw fails the dispatch,
        // so the batch cannot come back: say so once instead.
        if ($this->job instanceof SyncJob) {
            Log::warning('Langfuse batch dropped: a sync queue cannot retry', [
                'status' => $result->status,
                'scores' => count($this->scores),
            ]);

            return;
        }

        if ($result->retryAfterSeconds !== null) {
            $this->release($result->retryAfterSeconds);

            return;
        }

        throw LangfuseExportRetryException::forScores($result->status, $result->errorMessage);
    }
}
