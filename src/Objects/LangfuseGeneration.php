<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Objects;

use Illuminate\Support\Facades\Log;
use VirgilDotCodes\Langfuse\Contracts\EndsOnShutdownInterface;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\IdGenerator;
use VirgilDotCodes\Langfuse\Dto\Usage;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\Tracing\Attributes\ObservationAttributes;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;
use VirgilDotCodes\Langfuse\Tracing\ObservationSpan;

/**
 * A generation observation: an OpenTelemetry span started under its parent
 * when the handle is created and exported once `end()` runs.
 */
class LangfuseGeneration implements EndsOnShutdownInterface
{
    protected GenerationBody $body;

    protected ?OpenObservationRegistry $registry;

    protected ObservationSpan $span;

    protected ObservationAttributes $attributes;

    protected bool $ended = false;

    public function __construct(
        GenerationBody $body,
        LangfuseTracing $tracing,
        LangfuseTrace $trace,
        ObservationSpan $parent,
        ?OpenObservationRegistry $registry = null,
    ) {
        $this->body = $body->startedAt(IdGenerator::timestamp());
        $this->registry = $registry;
        $this->attributes = new ObservationAttributes();

        $this->span = ObservationSpan::child(
            $tracing->tracer(),
            $parent,
            $this->body->name ?? 'generation',
            $this->attributes->forObservation($this->body, $trace->getBody(), $trace->getRootObservationId()),
            (string) $this->body->startTime,
        );

        $this->registry?->register($this);
    }

    /**
     * The 16 hex span id OpenTelemetry gave this observation.
     */
    public function getId(): string
    {
        return $this->span->spanId();
    }

    public function getTraceId(): string
    {
        return $this->span->traceId();
    }

    public function getBody(): GenerationBody
    {
        return $this->body;
    }

    public function hasEnded(): bool
    {
        return $this->ended;
    }

    /**
     * Folds the fields the body gives into the observation: onto the open
     * span, and into what end() and the children started from now on use.
     */
    public function update(GenerationBody $body): void
    {
        if ($this->ended) {
            Log::warning('Langfuse generation updated after it ended', ['observationId' => $this->getId()]);

            return;
        }

        $this->body = $this->body->mergedWith($body);
        $this->span->rename($body->name);
        $this->span->setAttributes($this->attributes->forUpdate($body));
    }

    public function end(
        ?string $endTime = null,
        mixed $output = null,
        ?Usage $usage = null,
        ?string $statusMessage = null,
        ?ObservationLevel $level = null,
    ): void {
        if ($this->ended) {
            Log::warning('Langfuse generation ended twice', ['observationId' => $this->getId()]);

            return;
        }

        $this->ended = true;
        $this->registry?->unregister($this);

        $this->body = $this->body->completed(
            endTime: $endTime ?? IdGenerator::timestamp(),
            output: $output,
            usage: $usage,
            statusMessage: $statusMessage,
            level: $level,
        );

        $this->span->setAttributes($this->attributes->forEnd($output, $level, $statusMessage, $usage));
        $this->span->end((string) $this->body->endTime, $this->body->level, $this->body->statusMessage);
    }

    public function endOnShutdown(): void
    {
        $this->end(statusMessage: 'ended by shutdown', level: ObservationLevel::WARNING);
    }
}
