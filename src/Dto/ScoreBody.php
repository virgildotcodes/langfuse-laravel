<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Dto;

use VirgilDotCodes\Langfuse\Contracts\SerializableInterface;
use VirgilDotCodes\Langfuse\Enums\ScoreDataType;

/**
 * Scores keep their free-form UUID id: they are not OTLP spans. `traceId` is
 * normalised the way a trace's id is, so a score written against a custom
 * trace id still lands on the trace created from it.
 *
 * `observationId` is sent exactly as given. Langfuse links it to the
 * observation with that id, which is the 16 hex span id `getId()` returns; a
 * free-form id may fail to link server-side. `$span->score()` and
 * `$generation->score()` set it for you.
 *
 * An empty id is replaced like a missing one, so every score sent carries one.
 *
 * `timestamp` is fixed when the body is created (an empty one counts as none)
 * and kept by every copy: with the id and name it identifies the score for
 * overwriting, so a retried or re-sent score keeps the same identity, even
 * across midnight.
 *
 * The v4 write schema has no `stringValue`: string scores go into the
 * polymorphic `value`. `stringValue` is kept as a constructor argument for
 * backwards compatibility and is mapped into `value` on the wire.
 *
 * @SuppressWarnings("PHPMD.ExcessiveParameterList")
 */
readonly class ScoreBody implements SerializableInterface
{
    public string $id;

    public ?string $traceId;

    public ?string $observationId;

    public string $timestamp;

    /**
     * @param array<string, mixed>|null $metadata
     */
    public function __construct(
        public string $name,
        ?string $id = null,
        ?string $traceId = null,
        public float|bool|string|null $value = null,
        public ?string $stringValue = null,
        public ?ScoreDataType $dataType = null,
        ?string $observationId = null,
        public ?string $comment = null,
        public ?string $configId = null,
        public ?string $sessionId = null,
        public ?string $environment = null,
        public ?string $datasetRunId = null,
        public ?array $metadata = null,
        public ?string $queueId = null,
        ?string $timestamp = null,
    ) {
        $this->id = (string) $id !== '' ? (string) $id : IdGenerator::uuid();
        $this->timestamp = (string) $timestamp !== '' ? (string) $timestamp : IdGenerator::timestamp();
        $this->traceId = IdGenerator::normalizeTraceId($traceId);
        $this->observationId = $observationId;
    }

    public function withTraceId(string $traceId): self
    {
        return $this->copy($traceId, $this->observationId, $this->environment);
    }

    /**
     * Returns a copy pointed at the given observation of the given trace.
     */
    public function withObservation(string $traceId, string $observationId): self
    {
        return $this->copy($traceId, $observationId, $this->environment);
    }

    /**
     * Returns a copy stamped with the given environment when this body has none.
     */
    public function withEnvironment(?string $environment): self
    {
        if ($environment === null || $this->environment !== null) {
            return $this;
        }

        return $this->copy($this->traceId, $this->observationId, $environment);
    }

    private function copy(?string $traceId, ?string $observationId, ?string $environment): self
    {
        return new self(
            name: $this->name,
            id: $this->id,
            traceId: $traceId,
            value: $this->value,
            stringValue: $this->stringValue,
            dataType: $this->dataType,
            observationId: $observationId,
            comment: $this->comment,
            configId: $this->configId,
            sessionId: $this->sessionId,
            environment: $environment,
            datasetRunId: $this->datasetRunId,
            metadata: $this->metadata,
            queueId: $this->queueId,
            timestamp: $this->timestamp,
        );
    }

    /**
     * BOOLEAN scores are numeric on the wire (1/0); string values land in `value`.
     */
    private function wireValue(): float|int|string|null
    {
        $value = $this->value ?? $this->stringValue;

        if (is_bool($value)) {
            return $value ? 1 : 0;
        }

        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'id' => $this->id,
            'traceId' => $this->traceId,
            'name' => $this->name,
            'timestamp' => $this->timestamp,
            'value' => $this->wireValue(),
            'dataType' => $this->dataType?->value,
            'observationId' => $this->observationId,
            'comment' => $this->comment,
            'configId' => $this->configId,
            'sessionId' => $this->sessionId,
            'environment' => $this->environment,
            'datasetRunId' => $this->datasetRunId,
            'metadata' => $this->metadata,
            'queueId' => $this->queueId,
        ], fn(mixed $value): bool => $value !== null);
    }
}
