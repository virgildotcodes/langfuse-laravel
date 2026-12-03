<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Log;
use VirgilDotCodes\Langfuse\Contracts\ScoreApiClientInterface;
use VirgilDotCodes\Langfuse\Dto\ScoreWriteResult;
use VirgilDotCodes\Langfuse\Exceptions\LangfuseExportRetryException;

/**
 * Sends one chunk of encoded scores, exactly as the synchronous flush would.
 * Ids and timestamps were fixed when each ScoreBody was created, so a retry
 * resends the same scores and overwrites rather than duplicates them.
 */
class SendScoresBatchJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /**
     * @param list<string> $scores Score JSON objects, encoded once at enqueue.
     */
    public function __construct(
        public readonly array $scores,
    ) {}

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [10, 60, 300];
    }

    public function handle(ScoreApiClientInterface $apiClient): void
    {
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
