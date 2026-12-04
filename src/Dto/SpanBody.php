<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Dto;

use VirgilDotCodes\Langfuse\Contracts\SerializableInterface;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\Enums\ObservationType;

/**
 * A span's fields. Its ids are the ones OpenTelemetry assigns when the span
 * starts: read them from the handle.
 *
 * @SuppressWarnings("PHPMD.ExcessiveParameterList")
 */
readonly class SpanBody implements SerializableInterface
{
    /**
     * @param array<string, mixed>|null $metadata
     * @param ObservationType|null $type Overrides the default `span` observation type.
     */
    public function __construct(
        public ?string $name = null,
        public ?string $startTime = null,
        public ?string $endTime = null,
        public mixed $input = null,
        public mixed $output = null,
        public ?array $metadata = null,
        public ?ObservationLevel $level = null,
        public ?string $statusMessage = null,
        public ?string $version = null,
        public ?string $environment = null,
        public ?ObservationType $type = null,
    ) {}

    /**
     * Returns a copy stamped with the given environment when this body has none.
     */
    public function withEnvironment(?string $environment): self
    {
        if ($environment === null || $this->environment !== null) {
            return $this;
        }

        return $this->copy(environment: $environment);
    }

    /**
     * Returns a copy stamped with the given start time when this body has none.
     */
    public function startedAt(string $startTime): self
    {
        if ($this->startTime !== null) {
            return $this;
        }

        return $this->copy(startTime: $startTime);
    }

    /**
     * Returns the finished observation: what `end()` hands to the batcher.
     */
    public function completed(
        string $endTime,
        mixed $output = null,
        ?string $statusMessage = null,
        ?ObservationLevel $level = null,
    ): self {
        return $this->copy(
            endTime: $endTime,
            output: $output ?? $this->output,
            statusMessage: $statusMessage ?? $this->statusMessage,
            level: $level ?? $this->level,
        );
    }

    /**
     * Returns this body with the fields an update gives folded in: a field the
     * update leaves out keeps its value, and metadata keys are merged. Start
     * and end times stay as the handle set them.
     */
    public function mergedWith(self $update): self
    {
        return new self(
            name: $update->name ?? $this->name,
            startTime: $this->startTime,
            endTime: $this->endTime,
            input: $update->input ?? $this->input,
            output: $update->output ?? $this->output,
            metadata: $this->metadata === null || $update->metadata === null
                ? $update->metadata ?? $this->metadata
                : array_merge($this->metadata, $update->metadata),
            level: $update->level ?? $this->level,
            statusMessage: $update->statusMessage ?? $this->statusMessage,
            version: $update->version ?? $this->version,
            environment: $update->environment ?? $this->environment,
            type: $update->type ?? $this->type,
        );
    }

    private function copy(
        ?string $environment = null,
        ?string $startTime = null,
        ?string $endTime = null,
        mixed $output = null,
        ?string $statusMessage = null,
        ?ObservationLevel $level = null,
    ): self {
        return new self(
            name: $this->name,
            startTime: $startTime ?? $this->startTime,
            endTime: $endTime ?? $this->endTime,
            input: $this->input,
            output: $output ?? $this->output,
            metadata: $this->metadata,
            level: $level ?? $this->level,
            statusMessage: $statusMessage ?? $this->statusMessage,
            version: $this->version,
            environment: $environment ?? $this->environment,
            type: $this->type,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'name' => $this->name,
            'startTime' => $this->startTime,
            'endTime' => $this->endTime,
            'input' => $this->input,
            'output' => $this->output,
            'metadata' => $this->metadata,
            'level' => $this->level?->value,
            'statusMessage' => $this->statusMessage,
            'version' => $this->version,
            'environment' => $this->environment,
            'type' => $this->type?->value,
        ], fn(mixed $value): bool => $value !== null);
    }
}
