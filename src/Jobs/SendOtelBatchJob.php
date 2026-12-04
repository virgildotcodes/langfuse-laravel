<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Log;
use VirgilDotCodes\Langfuse\Api\OtelTraceApiClient;
use VirgilDotCodes\Langfuse\Config\ProjectsConfig;
use VirgilDotCodes\Langfuse\Contracts\OtelTraceApiClientInterface;
use VirgilDotCodes\Langfuse\Dto\OtelExportResult;
use VirgilDotCodes\Langfuse\Exceptions\LangfuseExportRetryException;
use VirgilDotCodes\Langfuse\Projects\ProjectServices;

/**
 * Sends one OTLP/JSON body. The span exporter queues the encoded JSON string,
 * posted byte for byte; an array payload, as the hand-rolled engine and 0.5.0
 * queue it, is encoded when the job runs. The job carries its project's name
 * and never its keys: the worker sends with that project's credentials from
 * its own config, and a job from before 0.7.0, with no name, is the default
 * project's.
 */
class SendOtelBatchJob implements ShouldQueue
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
     * @param string|array<string, mixed> $payload
     * @param int $spanCount Recorded at dispatch so a failure can be logged without walking the payload.
     */
    public function __construct(
        public readonly string|array $payload,
        public readonly int $spanCount,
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

        $result = $apiClient->send($this->json(), $this->spanCount);

        // A partial success is already logged by the client and the OTLP spec
        // forbids retrying it.
        if ($result->accepted) {
            return;
        }

        if (! $result->retryable) {
            Log::warning('Langfuse OTLP batch dropped', [
                'status' => $result->status,
                'message' => $result->errorMessage,
            ]);

            return;
        }

        $this->retry($result);
    }

    public function failed(\Throwable $exception): void
    {
        Log::warning('Langfuse OTLP batch failed permanently', [
            'message' => $exception->getMessage(),
            'spans' => $this->spanCount,
        ]);
    }

    /**
     * The client of the job's project, or null - with a warning - when the
     * worker's config no longer names it: the batch has nowhere to go, and
     * retrying would not bring the project back.
     */
    private function apiClient(ProjectServices $projects): ?OtelTraceApiClientInterface
    {
        $project = $this->project ?? ProjectsConfig::DEFAULT;

        if ($projects->has($project)) {
            return $projects->otelTraceClient($project);
        }

        Log::warning('Langfuse OTLP batch dropped: its project is not configured', [
            'project' => $project,
            'spans' => $this->spanCount,
        ]);

        return null;
    }

    private function json(): string
    {
        return is_string($this->payload)
            ? $this->payload
            : json_encode($this->payload, OtelTraceApiClient::JSON_FLAGS);
    }

    private function retry(OtelExportResult $result): void
    {
        // A sync job's release() only marks it and a throw fails the dispatch,
        // so the batch cannot come back: say so once instead.
        if ($this->job instanceof SyncJob) {
            Log::warning('Langfuse batch dropped: a sync queue cannot retry', [
                'status' => $result->status,
                'spans' => $this->spanCount,
            ]);

            return;
        }

        if ($result->retryAfterSeconds !== null) {
            $this->release($result->retryAfterSeconds);

            return;
        }

        throw LangfuseExportRetryException::forStatus($result->status, $result->errorMessage);
    }
}
