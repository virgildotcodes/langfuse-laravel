<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

use Closure;
use Generator;
use JsonSerializable;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\ContextKeyInterface;
use Throwable;
use VirgilDotCodes\Langfuse\Config\ProjectsConfig;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\Enums\ObservationType;
use VirgilDotCodes\Langfuse\Objects\LangfuseGeneration;
use VirgilDotCodes\Langfuse\Objects\LangfuseSpan;
use VirgilDotCodes\Langfuse\Objects\LangfuseTrace;
use VirgilDotCodes\Langfuse\Objects\OpenObservationRegistry;
use VirgilDotCodes\Langfuse\Tracing\Attributes\AttributeEncoder;
use VirgilDotCodes\Langfuse\Tracing\Attributes\MetadataCap;

/**
 * Observations that are the active OpenTelemetry span while code runs, so
 * whatever starts a span in that code - the package, an instrumented library,
 * the application - nests under them. An integration that opens its own
 * observation activates it with run() or stepping().
 *
 * The span of another tracer provider - an APM's, alongside the package's own
 * provider - stays the active one instead (see LangfuseTracing::activates()):
 * the observation is still the current one, and observations started inside
 * still nest under it, but the APM's spans nest under its own.
 *
 * An observation starts under the active one, or - with none - as the child
 * of a new trace named after it, nested under any active span of the
 * application, which ends when the observation does.
 *
 * Each client - each Langfuse project's, and a fake apart from a real one -
 * has its own: one sees only the observations it activated itself, so another
 * project's, or a real client's under a fake, never become the parent of its
 * own. Activating an observation puts the code it runs in the client's
 * project frame (see ProjectFrame), so calls that name no project follow it,
 * before the observation's spans start. Entering another project's frame
 * leaves behind, for the code inside, the claim the baggage makes on the
 * trace, the attributes other projects propagate and their current
 * observation; their span stays the parent of the new project's spans. A
 * client of a project named explicitly leaves a suppressed frame the same
 * way; the suppressed client's (project false) never does, and enters one.
 *
 * @phpstan-import-type Propagated from PropagatedAttributes
 * @phpstan-import-type AttributeMap from AttributeEncoder
 */
final class ActiveObservations
{
    /** @var ContextKeyInterface<array{observation: LangfuseSpan|LangfuseGeneration, activeSpanId: string, owner: self}|null>|null */
    private static ?ContextKeyInterface $observationKey = null;

    /**
     * @param OpenObservationRegistry $registry the registry the client's handles register in
     * @param Closure(string): LangfuseTrace $startTrace starts a trace with the given name through the client
     * @param LangfuseTracing $tracing decides whether an observation is activated: never while tracing is off
     * @param string|false $project the Langfuse project of the client, false for the suppressed client
     * @param ScopeStack $scopes the unit of work's stack, which every client attaches its contexts to
     */
    public function __construct(
        private readonly OpenObservationRegistry $registry,
        private readonly Closure $startTrace,
        private readonly LangfuseTracing $tracing,
        private readonly string|false $project = ProjectsConfig::DEFAULT,
        private readonly ScopeStack $scopes = new ScopeStack(),
    ) {}

    /**
     * @param callable(LangfuseSpan|LangfuseGeneration): mixed $fn
     * @return mixed what $fn returns, or a generator that runs the one it returns
     */
    public function observe(string $name, callable $fn, ObservationType $asType): mixed
    {
        $entered = $this->enteredContext();
        $observation = $this->startIn($entered, $name, $asType);
        $context = $this->activatedContext($observation, $entered);

        try {
            $result = $this->runIn($context, static fn(): mixed => $fn($observation));
        } catch (Throwable $throwable) {
            $this->finish($observation, $throwable);

            throw $throwable;
        }

        if ($result instanceof Generator) {
            return ObservedGenerator::wrap(
                $result,
                $this->steppingIn($context ?? ProjectFrame::with($entered, $this->project), $result),
                fn(?Throwable $failure, mixed $returned) => $this->finish($observation, $failure, $returned),
            );
        }

        $this->finish($observation, null, $result);

        return $result;
    }

    /**
     * An observation that is the active one until it ends. With tracing off
     * its project's frame is still attached until then, even when that frame
     * is current already, so the project stays in use while the observation
     * is open, whichever enclosing one ends first.
     */
    public function startActive(string $name, ObservationType $asType): LangfuseSpan|LangfuseGeneration
    {
        $entered = $this->enteredContext();
        $observation = $this->startIn($entered, $name, $asType);
        $scope = $this->scopes->attach($this->activatedContext($observation, $entered) ?? ProjectFrame::with($entered, $this->project), $this);

        $this->registry->whenEnded($observation, fn() => $this->scopes->detach($scope));

        return $observation;
    }

    /**
     * Runs the call with an observation an integration opened itself as the
     * active one, as observe() runs its callback.
     *
     * @internal for the package's integrations
     *
     * @template T
     *
     * @param Closure(): T $call
     * @return T
     */
    public function run(LangfuseSpan|LangfuseGeneration $observation, Closure $call): mixed
    {
        return $this->runIn($this->activatedContext($observation, $this->enteredContext()), $call);
    }

    /**
     * Runs each step of a generator with an observation an integration opened
     * itself as the active one, as observe() runs a generator its callback
     * returns: what a step leaves active - an observation it started with
     * startActiveObservation(), say - is set aside while the generator is
     * suspended and active again when it resumes.
     *
     * @internal for the package's integrations
     *
     * @param Generator<mixed, mixed, mixed, mixed> $generator
     * @return Closure(Closure(): mixed): mixed
     */
    public function stepping(LangfuseSpan|LangfuseGeneration $observation, Generator $generator): Closure
    {
        $entered = $this->enteredContext();

        return $this->steppingIn($this->activatedContext($observation, $entered) ?? ProjectFrame::with($entered, $this->project), $generator);
    }

    /**
     * The observation this client activated last, while the span active with
     * it - its own, or the one left active over it - still is.
     */
    public function current(): LangfuseSpan|LangfuseGeneration|null
    {
        $context = Context::getCurrent();
        $current = $context->get(self::observationKey());

        if ($current === null || $current['owner'] !== $this) {
            return null;
        }

        return Span::fromContext($context)->getContext()->getSpanId() === $current['activeSpanId'] ? $current['observation'] : null;
    }

    /**
     * @template T
     *
     * @param Propagated $attributes
     * @param callable(): T $fn
     * @return T
     */
    public function propagate(array $attributes, callable $fn): mixed
    {
        if ($this->project === ProjectFrame::SUPPRESSED) {
            return $fn();
        }

        $context = PropagatedAttributes::add(Context::getCurrent(), $this->project, PropagatedAttributes::map($attributes));

        // The active span takes what every span started inside takes: these values combined with the outer calls'
        // - unless it goes to another project. So does the current observation when another span is active over it.
        $values = PropagatedAttributes::from($context, $this->project);
        $active = Span::getCurrent();

        if ($this->tracing->goesToProjectOrNone($active, $this->project)) {
            MetadataCap::set($active, $values);
        }

        $this->propagateToObservation($active, $values);

        return $this->scopes->run($context, $fn, $this);
    }

    /**
     * Sets the values on the current observation's span when another span is
     * active over it.
     *
     * @param AttributeMap $values
     */
    private function propagateToObservation(SpanInterface $active, array $values): void
    {
        $observed = $this->current()?->storeInContext(Context::getRoot());

        if ($observed !== null && Span::fromContext($observed) !== $active) {
            MetadataCap::set(Span::fromContext($observed), $values);
        }
    }

    /**
     * Detaches the contexts these observations made current, leaving every
     * other client's attached: what the client's shutdown leaves behind.
     */
    public function detachOwn(): void
    {
        $this->scopes->detachOwnedBy($this);
    }

    /**
     * The current context in this client's project frame: the current context
     * itself when it already is, otherwise one that leaves behind the other
     * project's claim on the trace, propagated attributes and current
     * observation, but keeps its active span.
     */
    private function enteredContext(): ContextInterface
    {
        $current = Context::getCurrent();
        $frame = ProjectFrame::from($current);

        if ($frame === $this->project) {
            return $current;
        }

        if ($this->entersFrameOnly($frame)) {
            return ProjectFrame::with($current, $this->project);
        }

        $context = PropagatedAttributes::only($current, $this->project)->with(self::observationKey(), null);

        return ProjectFrame::with(TraceClaim::withoutClaim($context), $this->project);
    }

    /**
     * Whether entering the client's frame leaves nothing behind: outside any
     * frame the default project is the one in use already, and the suppressed
     * client takes nothing anywhere. The frame is still entered, so it - not
     * whatever current trace another project holds open - is the project in
     * use for the code inside, OpenTelemetry disabled or not.
     *
     * @phpstan-assert-if-false string $this->project
     */
    private function entersFrameOnly(string|false|null $frame): bool
    {
        return $frame === null && $this->project === ProjectsConfig::DEFAULT || $this->project === ProjectFrame::SUPPRESSED;
    }

    /**
     * Starts the observation with the entered context current, so its spans
     * start in the client's project frame.
     */
    private function startIn(ContextInterface $entered, string $name, ObservationType $type): LangfuseSpan|LangfuseGeneration
    {
        return $this->runIn(
            $entered === Context::getCurrent() ? null : $entered,
            fn(): LangfuseSpan|LangfuseGeneration => $this->start($name, $type),
        );
    }

    /**
     * The context that makes the observation the current one. With tracing
     * off its span records nothing, and activating it would hide the
     * application's own active span from the code inside: only the project
     * frame is entered then, or nothing when it already is.
     */
    private function activatedContext(LangfuseSpan|LangfuseGeneration $observation, ContextInterface $entered): ?ContextInterface
    {
        if ($this->tracing->isDisabled()) {
            return $entered === Context::getCurrent() ? null : $entered;
        }

        return $this->contextOf($observation, $entered);
    }

    /**
     * @template T
     *
     * @param Closure(): T $fn
     * @return T
     */
    private function runIn(?ContextInterface $context, Closure $fn): mixed
    {
        return $context === null ? $fn() : $this->scopes->run($context, $fn, $this);
    }

    /**
     * With tracing off a generator's steps still run in the project frame it
     * was created in - the entered context, framed even when that frame was
     * already current - so one resumed in another project's frame, or after
     * the observation that created it returned, records into its own project.
     *
     * @param Generator<mixed, mixed, mixed, mixed> $generator
     * @return Closure(Closure(): mixed): mixed
     */
    private function steppingIn(ContextInterface $context, Generator $generator): Closure
    {
        return $this->scopes->stepping($context, $generator, $this);
    }

    private function start(string $name, ObservationType $type): LangfuseSpan|LangfuseGeneration
    {
        $parent = $this->current();

        if ($parent !== null) {
            return $this->child($parent, $name, $type);
        }

        $trace = ($this->startTrace)($name);
        $observation = $this->child($trace, $name, $type);

        $this->registry->whenEnded($observation, static function () use ($trace, $observation): void {
            $ended = $observation->getBody();

            $trace->end(output: $ended->output, statusMessage: $ended->statusMessage, level: $ended->level);
        });

        return $observation;
    }

    private function child(
        LangfuseTrace|LangfuseSpan|LangfuseGeneration $parent,
        string $name,
        ObservationType $type,
    ): LangfuseSpan|LangfuseGeneration {
        return $type === ObservationType::Generation
            ? $parent->generation(new GenerationBody(name: $name))
            : $parent->span(new SpanBody(name: $name, type: $type));
    }

    /**
     * The entered context with the observation as the one currentObservation()
     * returns, and its span as the active one unless the span active now stays.
     */
    private function contextOf(LangfuseSpan|LangfuseGeneration $observation, ContextInterface $entered): ContextInterface
    {
        $context = $observation->storeInContext($entered);

        if (! $this->tracing->activates(Span::fromContext($context), $entered)) {
            $context = Span::fromContext($entered)->storeInContext($context);
        }

        return $context->with(self::observationKey(), [
            'observation' => $observation,
            'activeSpanId' => Span::fromContext($context)->getContext()->getSpanId(),
            'owner' => $this,
        ]);
    }

    /**
     * Ends the observation unless the code it ran already did: as an ERROR
     * when that code threw, otherwise with what it returned as the output.
     */
    private function finish(LangfuseSpan|LangfuseGeneration $observation, ?Throwable $failure, mixed $result = null): void
    {
        if ($observation->hasEnded()) {
            return;
        }

        if ($failure !== null) {
            $this->end($observation, null, $failure->getMessage(), ObservationLevel::ERROR);

            return;
        }

        $this->end($observation, $this->output($result), null, null);
    }

    private function end(
        LangfuseSpan|LangfuseGeneration $observation,
        mixed $output,
        ?string $statusMessage,
        ?ObservationLevel $level,
    ): void {
        // Split by type only for PHPStan, which rejects named arguments on a union whose end() parameters differ.
        if ($observation instanceof LangfuseGeneration) {
            $observation->end(output: $output, statusMessage: $statusMessage, level: $level);

            return;
        }

        $observation->end(output: $output, statusMessage: $statusMessage, level: $level);
    }

    /**
     * Data is sent as the output; objects that do not describe themselves as
     * data are not.
     */
    private function output(mixed $result): mixed
    {
        return is_scalar($result) || is_array($result) || $result instanceof JsonSerializable ? $result : null;
    }

    /**
     * @return ContextKeyInterface<array{observation: LangfuseSpan|LangfuseGeneration, activeSpanId: string, owner: self}|null>
     */
    private static function observationKey(): ContextKeyInterface
    {
        return self::$observationKey ??= Context::createKey('langfuse.observation');
    }
}
