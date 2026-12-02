<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Batch;

use VirgilDotCodes\Langfuse\Contracts\EventBatcherInterface;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Tracing\CompletedObservation;

class NullEventBatcher implements EventBatcherInterface
{
    public function enqueue(CompletedObservation $observation): void {}

    public function enqueueScore(ScoreBody $score, ?string $timestamp = null): void {}

    public function flush(): void {}

    public function count(): int
    {
        return 0;
    }
}
