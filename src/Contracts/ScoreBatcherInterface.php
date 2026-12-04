<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Contracts;

use VirgilDotCodes\Langfuse\Dto\ScoreBody;

/**
 * Buffers scores for Langfuse's scores endpoint. Spans take their own path,
 * through the OpenTelemetry span processor.
 */
interface ScoreBatcherInterface
{
    /**
     * Queues one score for the scores endpoint.
     */
    public function enqueueScore(ScoreBody $score): void;

    public function flush(): void;

    /**
     * Queued scores waiting to be sent.
     */
    public function count(): int;
}
