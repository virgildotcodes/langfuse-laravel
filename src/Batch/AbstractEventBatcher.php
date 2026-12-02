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
    /** @var array<int, CompletedObservation> */
    private array $observations = [];

    /** @var list<array<string, mixed>> */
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
     * Serialized once, here, into plain JSON data (arrays and scalars, no
     * objects), so every send of this score carries the same body and a queued
     * job can always be serialized. A score that cannot be encoded is dropped
     * on its own, before it can take the rest of its request or job with it.
     */
    public function enqueueScore(ScoreBody $score): void
    {
        $item = $this->jsonReady($score);

        if ($item === null) {
            return;
        }

        $this->scores[] = $item;

        $this->flushWhenFull();
    }

    /**
     * Nested JSON objects come back as stdClass rather than arrays, so `{}` and
     * `{"0": "a"}` keep their object shape on the wire; stdClass survives the
     * queue's serialize().
     *
     * @return array<string, mixed>|null
     */
    private function jsonReady(ScoreBody $score): ?array
    {
        try {
            $json = json_encode($score->toArray(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);

            /** @var array<string, mixed> */
            return (array) json_decode($json, false, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable $throwable) {
            Log::warning('Langfuse score could not be encoded, dropped', [
                'scoreId' => $score->id,
                'error' => $throwable->getMessage(),
            ]);

            return null;
        }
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
     * @param list<array<string, mixed>> $scores
     * @return list<list<array<string, mixed>>>
     */
    abstract protected function scoreChunks(array $scores): array;

    /**
     * @param list<array<string, mixed>> $scores
     */
    abstract protected function sendScores(array $scores): void;
}
