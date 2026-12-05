<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Objects;

use Illuminate\Container\Container;
use Illuminate\Support\Facades\Log;
use OpenTelemetry\Context\ContextInterface;
use VirgilDotCodes\Langfuse\Contracts\EndsOnShutdownInterface;
use VirgilDotCodes\Langfuse\Contracts\ScoreBatcherInterface;
use VirgilDotCodes\Langfuse\Dto\EventBody;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\IdGenerator;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\Tracing\Attributes\ObservationAttributes;
use VirgilDotCodes\Langfuse\Tracing\Attributes\TraceAttributes;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;
use VirgilDotCodes\Langfuse\Tracing\ObservationSpan;
use VirgilDotCodes\Langfuse\Tracing\PropagatedAttributes;

/**
 * A span observation: an OpenTelemetry span started under its parent when the
 * handle is created, carrying the trace's fields as they are at that moment,
 * and exported once `end()` runs.
 */
class LangfuseSpan implements EndsOnShutdownInterface
{
    protected SpanBody $body;

    protected LangfuseTracing $tracing;

    protected ScoreBatcherInterface $batcher;

    protected LangfuseTrace $trace;

    protected ?OpenObservationRegistry $registry;

    protected ObservationSpan $span;

    protected ObservationAttributes $attributes;

    protected bool $ended = false;

    public function __construct(
        SpanBody $body,
        LangfuseTracing $tracing,
        ScoreBatcherInterface $batcher,
        LangfuseTrace $trace,
        ObservationSpan $parent,
        ?OpenObservationRegistry $registry = null,
    ) {
        $this->body = $body->startedAt(IdGenerator::timestamp());
        $this->tracing = $tracing;
        $this->batcher = $batcher;
        $this->trace = $trace;
        $this->registry = $registry;
        $this->attributes = new ObservationAttributes();

        // Opened through a handle kept past a manual shutdown, it is still work the unit's end must end.
        $tracing->markInUse(Container::getInstance(), $trace->project());

        $this->span = ObservationSpan::child(
            $tracing->tracer($trace->project()),
            $parent,
            $this->body->name ?? $this->body->type->value ?? 'span',
            $this->attributes->forObservation($this->body, $trace->getBody(), $trace->getRootObservationId()),
            (string) $this->body->startTime,
        );

        $this->registry?->register($this);
    }

    /**
     * The 16 hex span id OpenTelemetry gave this observation; with tracing
     * disabled, a random one of its own.
     */
    public function getId(): string
    {
        return $this->span->spanId();
    }

    /**
     * The trace's id: with tracing disabled the span has no valid ids, and the
     * observation, its scores included, still belongs to its own trace.
     */
    public function getTraceId(): string
    {
        return $this->span->hasValidIds() ? $this->span->traceId() : $this->trace->getId();
    }

    public function getBody(): SpanBody
    {
        return $this->body;
    }

    public function hasEnded(): bool
    {
        return $this->ended;
    }

    /**
     * The context with this observation's span as the active one.
     *
     * @internal what Langfuse::observe() and its siblings activate
     */
    public function storeInContext(ContextInterface $context): ContextInterface
    {
        // A library's span started inside links to the trace's experiment item
        // as the trace's own spans do.
        return PropagatedAttributes::add(
            $this->span->storeInContext($context),
            $this->trace->project(),
            (new TraceAttributes())->forExperimentRun($this->trace->getBody(), $this->trace->getRootObservationId()),
        );
    }

    /**
     * Folds the fields the body gives into the observation: onto the open
     * span, and into what end() and the children started from now on use. The
     * trace's current user and session go on the span too.
     */
    public function update(SpanBody $body): void
    {
        if ($this->ended) {
            Log::warning('Langfuse span updated after it ended', ['observationId' => $this->getId()]);

            return;
        }

        $this->body = $this->body->mergedWith($body);
        $this->span->rename($body->name);
        $this->span->setAttributes($this->attributes->forUpdate($body, $this->trace->identity()));
    }

    public function span(SpanBody $span): self
    {
        return new self(
            body: $span->withEnvironment($this->body->environment),
            tracing: $this->tracing,
            batcher: $this->batcher,
            trace: $this->trace,
            parent: $this->span,
            registry: $this->registry,
        );
    }

    public function generation(GenerationBody $generation): LangfuseGeneration
    {
        return new LangfuseGeneration(
            body: $generation->withEnvironment($this->body->environment),
            tracing: $this->tracing,
            batcher: $this->batcher,
            trace: $this->trace,
            parent: $this->span,
            registry: $this->registry,
        );
    }

    public function event(EventBody $event): void
    {
        $body = $event->withEnvironment($this->body->environment);

        // Recorded through a handle kept past a manual shutdown, it is still work the unit's end flushes.
        $this->tracing->markInUse(Container::getInstance(), $this->trace->project());

        ObservationSpan::event(
            $this->tracing->tracer($this->trace->project()),
            $this->span,
            $body,
            (new ObservationAttributes())->forObservation($body, $this->trace->getBody(), $this->trace->getRootObservationId()),
        );
    }

    /**
     * Scores this observation: the score points at this span of the trace and
     * takes the trace's environment when it has none. With tracing disabled,
     * when there is no span of its own to point at, it scores the trace.
     */
    public function score(ScoreBody $score): void
    {
        // Scoring after a manual shutdown is still work the unit's end flushes.
        $this->tracing->markInUse(Container::getInstance(), $this->trace->project());
        $target = $this->span->hasOwnSpan()
            ? $score->withObservation($this->getTraceId(), $this->getId())
            : $score->withTraceId($this->getTraceId());

        $this->batcher->enqueueScore($target->withEnvironment($this->trace->getBody()->environment));
    }

    /**
     * A second call is ignored. What waits on the observation's end - an
     * active observation's context, say - runs once the span has ended.
     */
    public function end(
        ?string $endTime = null,
        mixed $output = null,
        ?string $statusMessage = null,
        ?ObservationLevel $level = null,
    ): void {
        if ($this->ended) {
            Log::warning('Langfuse span ended twice', ['observationId' => $this->getId()]);

            return;
        }

        $this->ended = true;

        try {
            $this->body = $this->body->completed(
                endTime: $endTime ?? IdGenerator::timestamp(),
                output: $output,
                statusMessage: $statusMessage,
                level: $level,
            );

            $this->span->setAttributes($this->attributes->forEnd($output, $level, $statusMessage));
            $this->span->end((string) $this->body->endTime, $this->body->level, $this->body->statusMessage);
        } finally {
            $this->registry?->unregister($this);
        }
    }

    public function endOnShutdown(bool $failed = false): void
    {
        $this->end(
            statusMessage: $failed ? 'ended by shutdown after a failure' : 'ended by shutdown',
            level: $failed ? ObservationLevel::ERROR : ObservationLevel::WARNING,
        );
    }
}
