<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Batch;

use Illuminate\Support\Facades\Log;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Contracts\ScoreBatcherInterface;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;

/**
 * Score buffering shared by the synchronous and the queued batcher. `flushAt`
 * scores make a flush; spans are batched separately by the span processor.
 * Each score chunk is sent in its own try, so one failure does not discard
 * its siblings.
 */
abstract class AbstractScoreBatcher implements ScoreBatcherInterface
{
    private const SCORE_JSON_FLAGS = JSON_THROW_ON_ERROR
        | JSON_PRESERVE_ZERO_FRACTION
        | JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES;

    /** @var list<EncodedScore> */
    private array $scores = [];

    public function __construct(
        protected readonly LangfuseConfig $config,
    ) {}

    /**
     * Encoded once, here, into the JSON string every send of this score carries
     * unchanged; it is never decoded again. A score that cannot be encoded is
     * dropped on its own, before it can take the rest of its request or job
     * with it.
     */
    public function enqueueScore(ScoreBody $score): void
    {
        try {
            $json = json_encode($score->toArray(), self::SCORE_JSON_FLAGS);
        } catch (\Throwable $throwable) {
            Log::warning('Langfuse score could not be encoded, dropped', [
                'scoreId' => $score->id,
                'error' => $throwable->getMessage(),
            ]);

            return;
        }

        $this->scores[] = new EncodedScore($score->id, $json);

        $this->flushWhenFull();
    }

    public function count(): int
    {
        return count($this->scores);
    }

    public function flush(): void
    {
        if ($this->count() === 0) {
            return;
        }

        $scores = $this->scores;

        $this->scores = [];

        foreach ($this->attempt(fn(): array => $this->scoreChunks($scores), []) as $chunk) {
            $this->attempt(fn() => $this->sendScores($chunk));
        }
    }

    /**
     * @template T
     * @param \Closure(): T $callback
     * @param T $fallback
     * @return T
     */
    private function attempt(\Closure $callback, mixed $fallback = null): mixed
    {
        try {
            return $callback();
        } catch (\Throwable $throwable) {
            Log::warning('Langfuse flush error', ['message' => $throwable->getMessage()]);

            return $fallback;
        }
    }

    private function flushWhenFull(): void
    {
        if ($this->count() >= $this->config->flushAt) {
            $this->flush();
        }
    }

    /**
     * @param list<EncodedScore> $scores
     * @return list<list<string>>
     */
    abstract protected function scoreChunks(array $scores): array;

    /**
     * @param list<string> $scores Encoded score JSON objects.
     */
    abstract protected function sendScores(array $scores): void;
}
