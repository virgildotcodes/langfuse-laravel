<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Testing;

use VirgilDotCodes\Langfuse\Contracts\ScoreBatcherInterface;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;

/**
 * Records the scores a flush would send. Nothing leaves the process.
 */
class RecordingScoreBatcher implements ScoreBatcherInterface
{
    /** @var list<ScoreBody> */
    private array $scores = [];

    public function enqueueScore(ScoreBody $score): void
    {
        $this->scores[] = $score;
    }

    public function flush(): void {}

    public function count(): int
    {
        return count($this->scores);
    }

    /**
     * @return list<ScoreBody>
     */
    public function scores(): array
    {
        return $this->scores;
    }

    public function reset(): void
    {
        $this->scores = [];
    }
}
