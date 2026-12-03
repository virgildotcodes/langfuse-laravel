<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Batch;

use VirgilDotCodes\Langfuse\Contracts\ScoreBatcherInterface;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;

class NullScoreBatcher implements ScoreBatcherInterface
{
    public function enqueueScore(ScoreBody $score): void {}

    public function flush(): void {}

    public function count(): int
    {
        return 0;
    }
}
