<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Batch;

use VirgilDotCodes\Langfuse\Jobs\SendScoresBatchJob;

/**
 * Hands the encoded scores to the queue. Splitting happens before dispatch,
 * so a queued payload stays bounded.
 */
class QueuedScoreBatcher extends AbstractScoreBatcher
{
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
