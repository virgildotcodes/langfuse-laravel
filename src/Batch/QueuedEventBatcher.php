<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Batch;

use VirgilDotCodes\Langfuse\Dto\Otlp\OtlpExportRequest;
use VirgilDotCodes\Langfuse\Jobs\SendOtelBatchJob;
use VirgilDotCodes\Langfuse\Jobs\SendScoresBatchJob;

/**
 * Hands the serialised payloads to the queue. Splitting happens before
 * dispatch, so a queued payload stays bounded.
 */
class QueuedEventBatcher extends AbstractEventBatcher
{
    protected function sendObservations(OtlpExportRequest $request): void
    {
        SendOtelBatchJob::dispatch($request->toArray(), $request->spanCount())
            ->onQueue($this->config->queue);
    }

    protected function scoreChunks(array $scores): array
    {
        return ScoreChunker::forQueue($scores, $this->config->queueMaxPayloadBytes);
    }

    protected function sendScores(array $scores): void
    {
        SendScoresBatchJob::dispatch($scores)
            ->onQueue($this->config->queue);
    }
}
