<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Objects;

use Illuminate\Container\Container;
use Illuminate\Support\Facades\Log;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use VirgilDotCodes\Langfuse\Config\ProjectsConfig;
use VirgilDotCodes\Langfuse\Contracts\EndsOnShutdownInterface;
use VirgilDotCodes\Langfuse\Contracts\ScoreBatcherInterface;
use VirgilDotCodes\Langfuse\Dto\EventBody;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\IdGenerator;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\Tracing\Attributes\AttributeEncoder;
use VirgilDotCodes\Langfuse\Tracing\Attributes\ObservationAttributes;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;
use VirgilDotCodes\Langfuse\Tracing\ObservationSpan;
use VirgilDotCodes\Langfuse\Tracing\PropagatedAttributes;

/**
 * A trace and its root observation: an OpenTelemetry span started when the
 * trace is created and exported when it ends. Its trace id is the one the
 * body asks for or, without one, that of the active span it nests under, or a
 * new one.
 *
 * The trace's fields go on its root and on every child as the child starts, so
 * an update reaches the root and the children started after it.
 *
 * @phpstan-import-type AttributeMap from AttributeEncoder
 */
class LangfuseTrace implements EndsOnShutdownInterface
{
    protected TraceBody $body;

    protected LangfuseTracing $tracing;

    protected ScoreBatcherInterface $batcher;

    protected ?OpenObservationRegistry $registry;

    protected string $project = ProjectsConfig::DEFAULT;

    protected ObservationSpan $root;

    protected string $id;

    protected ObservationAttributes $attributes;

    protected bool $ended = false;

    /**
     * @var AttributeMap the user and session the root carries
     */
    protected array $identity = [];

    public function __construct(
        TraceBody $body,
        LangfuseTracing $tracing,
        ScoreBatcherInterface $batcher,
        ?OpenObservationRegistry $registry = null,
        string $project = ProjectsConfig::DEFAULT,
    ) {
        $this->body = $body;
        $this->tracing = $tracing;
        $this->batcher = $batcher;
        $this->registry = $registry;
        $this->project = $project;
        $this->attributes = new ObservationAttributes();

        $this->root = ObservationSpan::root($tracing->tracer($project), $body->name, $body->id, $body->timestamp);
        // With tracing disabled the root has no valid trace id; the trace still
        // needs one of its own, so its scores keep pointing at it alone.
        $this->id = $this->root->hasValidIds() ? $this->root->traceId() : ($body->id ?? IdGenerator::traceId());
        $this->setRootAttributes();

        $this->registry?->register($this);
    }

    public function getId(): string
    {
        return $this->id;
    }

    /**
     * The 16 hex id of the trace's root span, which is what experiment items and
     * trace-level scores point at.
     */
    public function getRootObservationId(): string
    {
        return $this->root->spanId();
    }

    public function getBody(): TraceBody
    {
        return $this->body;
    }

    /**
     * The Langfuse project the trace, its observations and its scores go to.
     */
    public function project(): string
    {
        return $this->project;
    }

    /**
     * The context with the trace's root span as the active one.
     *
     * @internal what a job queued while the trace is current carries to the worker
     */
    public function storeInContext(ContextInterface $context): ContextInterface
    {
        return $this->root->storeInContext($context);
    }

    public function hasEnded(): bool
    {
        return $this->ended;
    }

    /**
     * The user and session the trace's spans carry: what its root carries -
     * the body's, under what Langfuse::propagateAttributes() carried for the
     * trace's project where the root was last set - under what it carries for
     * that project where this is asked.
     *
     * @internal what an update of one of the trace's observations sets on it
     *
     * @return AttributeMap
     */
    public function identity(): array
    {
        return array_merge($this->identity, self::identityOf(PropagatedAttributes::from(Context::getCurrent(), $this->project)));
    }

    /**
     * Folds the given fields into the trace: onto its root, and onto the
     * children started from now on. Children that already ended keep theirs.
     */
    public function update(TraceBody $body): void
    {
        if ($this->ended) {
            Log::warning('Langfuse trace updated after it ended', ['traceId' => $this->getId()]);

            return;
        }

        $this->body = $this->body->mergedWith($body);
        $this->root->rename($body->name);
        $this->setRootAttributes();
    }

    public function span(SpanBody $span): LangfuseSpan
    {
        return new LangfuseSpan(
            body: $span->withEnvironment($this->body->environment),
            tracing: $this->tracing,
            batcher: $this->batcher,
            trace: $this,
            parent: $this->root,
            registry: $this->registry,
        );
    }

    public function generation(GenerationBody $generation): LangfuseGeneration
    {
        return new LangfuseGeneration(
            body: $generation->withEnvironment($this->body->environment),
            tracing: $this->tracing,
            batcher: $this->batcher,
            trace: $this,
            parent: $this->root,
            registry: $this->registry,
        );
    }

    public function event(EventBody $event): void
    {
        $body = $event->withEnvironment($this->body->environment);

        // Recorded through a handle kept past a manual shutdown, it is still work the unit's end flushes.
        $this->tracing->markInUse(Container::getInstance(), $this->project);

        ObservationSpan::event(
            $this->tracing->tracer($this->project),
            $this->root,
            $body,
            (new ObservationAttributes())->forObservation($body, $this->body, $this->getRootObservationId()),
        );
    }

    public function score(ScoreBody $score): void
    {
        // Scoring after a manual shutdown is still work the unit's end flushes.
        $this->tracing->markInUse(Container::getInstance(), $this->project);
        $this->batcher->enqueueScore(
            $score->withTraceId($this->getId())->withEnvironment($this->body->environment),
        );
    }

    /**
     * Ends the root span with the output, level and status given here. A
     * second call is ignored.
     */
    public function end(
        ?string $endTime = null,
        mixed $output = null,
        ?string $statusMessage = null,
        ?ObservationLevel $level = null,
    ): void {
        if ($this->ended) {
            Log::warning('Langfuse trace ended twice', ['traceId' => $this->getId()]);

            return;
        }

        if ($output !== null) {
            $this->body = $this->body->mergedWith(new TraceBody(output: $output));
        }

        $this->ended = true;
        $this->registry?->unregister($this);

        $this->root->setAttributes($this->attributes->forEnd($output, $level, $statusMessage));
        $this->root->end($endTime ?? IdGenerator::timestamp(), $level, $statusMessage);
    }

    /**
     * The trace's fields on its root, under what Langfuse::propagateAttributes()
     * carries for the trace's project where they are set: that wins on the
     * root as it does on every child, whose propagated attributes are stamped
     * when it starts. Another project's never reach it.
     */
    private function setRootAttributes(): void
    {
        $attributes = array_merge(
            $this->attributes->forRoot($this->body, $this->getRootObservationId()),
            PropagatedAttributes::from(Context::getCurrent(), $this->project),
        );

        $this->identity = self::identityOf($attributes);
        $this->root->setAttributes($attributes);
    }

    /**
     * @param AttributeMap $attributes
     * @return AttributeMap
     */
    private static function identityOf(array $attributes): array
    {
        return array_intersect_key($attributes, ['user.id' => true, 'session.id' => true]);
    }

    public function endOnShutdown(bool $failed = false): void
    {
        $this->end(
            statusMessage: $failed ? 'ended by shutdown after a failure' : 'ended by shutdown',
            level: $failed ? ObservationLevel::ERROR : ObservationLevel::WARNING,
        );
    }
}
