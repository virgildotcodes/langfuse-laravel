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
use VirgilDotCodes\Langfuse\Contracts\OtelTraceApiClientInterface;
use VirgilDotCodes\Langfuse\Dto\OtelExportResult;
use VirgilDotCodes\Langfuse\Exceptions\LangfuseExportRetryException;

/**
 * Sends one OTLP/JSON body. The span exporter queues the encoded JSON string,
 * posted byte for byte; an array payload, as the hand-rolled engine and 0.5.0
 * queue it, is encoded when the job runs.
 */
class SendOtelBatchJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /**
     * @param string|array<string, mixed> $payload
     * @param int $spanCount Recorded at dispatch so a failure can be logged without walking the payload.
     */
    public function __construct(
        public readonly string|array $payload,
        public readonly int $spanCount = 0,
    ) {}

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [10, 60, 300];
    }

    public function handle(OtelTraceApiClientInterface $apiClient): void
    {
        $json = is_string($this->payload)
            ? $this->payload
            : json_encode($this->payload, OtelTraceApiClient::JSON_FLAGS);

        $result = $apiClient->send($json, $this->spanCount);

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
