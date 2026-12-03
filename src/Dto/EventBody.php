<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Dto;

use VirgilDotCodes\Langfuse\Contracts\SerializableInterface;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;

/**
 * An event is complete the moment it is created, so it is exported straight
 * away with `endTime` equal to `startTime`. Its ids are the ones OpenTelemetry
 * assigns: an event has no handle, so they are not exposed.
 *
 * @SuppressWarnings("PHPMD.ExcessiveParameterList")
 */
readonly class EventBody implements SerializableInterface
{
    public string $startTime;

    /**
     * @param array<string, mixed>|null $metadata
     */
    public function __construct(
        public ?string $name = null,
        ?string $startTime = null,
        public mixed $input = null,
        public mixed $output = null,
        public ?array $metadata = null,
        public ?ObservationLevel $level = null,
        public ?string $statusMessage = null,
        public ?string $version = null,
        public ?string $environment = null,
    ) {
        $this->startTime = $startTime ?? IdGenerator::timestamp();
    }

    /**
     * Returns a copy stamped with the given environment when this body has none.
     */
    public function withEnvironment(?string $environment): self
    {
        if ($environment === null || $this->environment !== null) {
            return $this;
        }

        return new self(
            name: $this->name,
            startTime: $this->startTime,
            input: $this->input,
            output: $this->output,
            metadata: $this->metadata,
            level: $this->level,
            statusMessage: $this->statusMessage,
            version: $this->version,
            environment: $environment,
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
            'input' => $this->input,
            'output' => $this->output,
            'metadata' => $this->metadata,
            'level' => $this->level?->value,
            'statusMessage' => $this->statusMessage,
            'version' => $this->version,
            'environment' => $this->environment,
        ], fn(mixed $value): bool => $value !== null);
    }
}
