<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Batch;

use Illuminate\Support\Facades\Log;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Contracts\EventBatcherInterface;
use VirgilDotCodes\Langfuse\Dto\Otlp\OtlpExportRequest;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Otlp\OtlpRequestFactory;
use VirgilDotCodes\Langfuse\Tracing\CompletedObservation;

/**
 * Queue handling shared by the synchronous and the queued batcher. Observations
 * go to the OTLP endpoint, scores to the scores endpoint, and `flushAt` counts
 * both. Each OTLP request and each score chunk is sent in its own try, so one
 * failure does not discard its siblings or the other signal.
 */
abstract class AbstractEventBatcher implements EventBatcherInterface
{
    private const SCORE_JSON_FLAGS = JSON_THROW_ON_ERROR
        | JSON_PRESERVE_ZERO_FRACTION
        | JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES;

    /** @var array<int, CompletedObservation> */
    private array $observations = [];

    /** @var list<EncodedScore> */
    private array $scores = [];

    public function __construct(
        protected readonly LangfuseConfig $config,
        protected readonly OtlpRequestFactory $requestFactory,
    ) {}

    public function enqueue(CompletedObservation $observation): void
    {
        $this->observations[] = $observation;

        $this->flushWhenFull();
    }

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
        return count($this->observations) + count($this->scores);
    }

    public function flush(): void
    {
        if ($this->count() === 0) {
            return;
        }

        $observations = $this->observations;
        $scores = $this->scores;

        $this->observations = [];
        $this->scores = [];

        foreach ($this->attempt(fn(): array => $this->requestFactory->build($observations), []) as $request) {
            $this->attempt(fn() => $this->sendObservations($request));
        }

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

    abstract protected function sendObservations(OtlpExportRequest $request): void;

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
