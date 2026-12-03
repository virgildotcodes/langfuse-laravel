<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Dto;

use VirgilDotCodes\Langfuse\Contracts\PromptInterface;
use VirgilDotCodes\Langfuse\Contracts\SerializableInterface;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;

/**
 * A generation's fields. Its ids are the ones OpenTelemetry assigns when the
 * span starts: read them from the handle.
 *
 * @SuppressWarnings("PHPMD.ExcessiveParameterList")
 */
readonly class GenerationBody implements SerializableInterface
{
    /**
     * @param array<string, mixed>|null $metadata
     * @param array<string, mixed>|null $modelParameters
     */
    public function __construct(
        public ?string $name = null,
        public ?string $startTime = null,
        public ?string $endTime = null,
        public ?string $completionStartTime = null,
        public mixed $input = null,
        public mixed $output = null,
        public ?array $metadata = null,
        public ?ObservationLevel $level = null,
        public ?string $statusMessage = null,
        public ?string $version = null,
        public ?string $model = null,
        public ?array $modelParameters = null,
        public ?Usage $usage = null,
        public ?string $promptName = null,
        public ?int $promptVersion = null,
        public ?string $environment = null,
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
     * Returns a copy linked to the given managed prompt when this body is not
     * already linked to one. Fallback prompts are never linked.
     */
    public function withPrompt(?PromptInterface $prompt): self
    {
        if ($prompt === null || $prompt->isFallback() || $this->promptName !== null) {
            return $this;
        }

        return $this->copy(
            promptName: $prompt->getName(),
            promptVersion: $prompt->getVersion(),
        );
    }

    /**
     * Returns the finished observation: what `end()` hands to the batcher.
     */
    public function completed(
        string $endTime,
        mixed $output = null,
        ?Usage $usage = null,
        ?string $statusMessage = null,
        ?ObservationLevel $level = null,
    ): self {
        return $this->copy(
            endTime: $endTime,
            output: $output ?? $this->output,
            statusMessage: $statusMessage ?? $this->statusMessage,
            level: $level ?? $this->level,
            usage: $usage ?? $this->usage,
        );
    }

    /**
     * Returns this body with the fields an update gives folded in: a field the
     * update leaves out keeps its value, and metadata keys are merged. Start
     * and end times stay as the handle set them.
     *
     * @SuppressWarnings("PHPMD.ExcessiveMethodLength")
     */
    public function mergedWith(self $update): self
    {
        return new self(
            name: $update->name ?? $this->name,
            startTime: $this->startTime,
            endTime: $this->endTime,
            completionStartTime: $update->completionStartTime ?? $this->completionStartTime,
            input: $update->input ?? $this->input,
            output: $update->output ?? $this->output,
            metadata: $this->metadata === null || $update->metadata === null
                ? $update->metadata ?? $this->metadata
                : array_merge($this->metadata, $update->metadata),
            level: $update->level ?? $this->level,
            statusMessage: $update->statusMessage ?? $this->statusMessage,
            version: $update->version ?? $this->version,
            model: $update->model ?? $this->model,
            modelParameters: $update->modelParameters ?? $this->modelParameters,
            usage: $update->usage ?? $this->usage,
            promptName: $update->promptName ?? $this->promptName,
            promptVersion: $update->promptVersion ?? $this->promptVersion,
            environment: $update->environment ?? $this->environment,
        );
    }

    /**
     * One-to-one field copy; every field has to be named.
     *
     * @SuppressWarnings("PHPMD.ExcessiveMethodLength")
     */
    private function copy(
        ?string $environment = null,
        ?string $startTime = null,
        ?string $endTime = null,
        mixed $output = null,
        ?string $statusMessage = null,
        ?ObservationLevel $level = null,
        ?Usage $usage = null,
        ?string $promptName = null,
        ?int $promptVersion = null,
    ): self {
        return new self(
            name: $this->name,
            startTime: $startTime ?? $this->startTime,
            endTime: $endTime ?? $this->endTime,
            completionStartTime: $this->completionStartTime,
            input: $this->input,
            output: $output ?? $this->output,
            metadata: $this->metadata,
            level: $level ?? $this->level,
            statusMessage: $statusMessage ?? $this->statusMessage,
            version: $this->version,
            model: $this->model,
            modelParameters: $this->modelParameters,
            usage: $usage ?? $this->usage,
            promptName: $promptName ?? $this->promptName,
            promptVersion: $promptVersion ?? $this->promptVersion,
            environment: $environment ?? $this->environment,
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
            'completionStartTime' => $this->completionStartTime,
            'input' => $this->input,
            'output' => $this->output,
            'metadata' => $this->metadata,
            'level' => $this->level?->value,
            'statusMessage' => $this->statusMessage,
            'version' => $this->version,
            'model' => $this->model,
            'modelParameters' => $this->modelParameters,
            'usage' => $this->usage?->toArray(),
            'promptName' => $this->promptName,
            'promptVersion' => $this->promptVersion,
            'environment' => $this->environment,
        ], fn(mixed $value): bool => $value !== null);
    }
}
