<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

use Closure;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Common\Time\ClockInterface;
use OpenTelemetry\API\Trace\NoopTracer;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Util\ShutdownHandler;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;
use OpenTelemetry\SDK\Sdk;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use OpenTelemetry\SDK\Trace\SpanLimitsBuilder;
use OpenTelemetry\SDK\Trace\SpanProcessor\BatchSpanProcessor;
use OpenTelemetry\SDK\Trace\SpanProcessor\NoopSpanProcessor;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\SpanProcessorInterface;
use OpenTelemetry\SDK\Trace\TracerProvider;
use UnexpectedValueException;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Config\ProjectsConfig;
use VirgilDotCodes\Langfuse\Version;
use WeakMap;

/**
 * Owns the OpenTelemetry pieces that carry spans to Langfuse for the lifetime of
 * the worker: resolved once when the application boots, so Octane's per-request
 * clones share it. The only request state it holds is which containers - the
 * application, or each Octane clone - have used which Langfuse projects in
 * their unit of work.
 *
 * Nothing is built until first used. The span processor routes each span to
 * its Langfuse project's pipeline, built when the project's first span ends.
 * The default project exports through the exporter bound as
 * `langfuse.span_exporter`; another project through the same exporter when
 * that binding is an instance (as in tests), otherwise through one built for
 * it by `langfuse.project_span_exporter`. Spans are traced with a provider the
 * package owns, shared by every project, unless the application hands over its
 * own provider - which then carries the span processor - through
 * useTracerProvider().
 */
final class LangfuseTracing
{
    public const SPAN_EXPORTER = 'langfuse.span_exporter';

    /** Builds a project's exporter, resolved with the parameter `project`. */
    public const PROJECT_SPAN_EXPORTER = 'langfuse.project_span_exporter';

    /**
     * Room for Langfuse's own attributes on top of whatever an application or
     * library sets, above the SDK's default of 128.
     */
    private const SPAN_ATTRIBUTE_COUNT_LIMIT = 1024;

    private readonly ClockInterface $clock;

    /** @var Closure(callable): void */
    private readonly Closure $registerShutdown;

    /** @var Closure(SpanExporterInterface, string): SpanProcessorInterface */
    private readonly Closure $exportProcessor;

    private ?LangfuseSpanProcessor $processor = null;

    private ?TracerProviderInterface $appProvider = null;

    private ?TracerProviderInterface $ownedProvider = null;

    /** @var (callable(mixed): mixed)|null */
    private $mask = null;

    /** @var WeakMap<Container, array<string, true>> */
    private WeakMap $inUse;

    /** The application's owner a recording owner stands in for, if any. */
    private ?self $application = null;

    /**
     * @param ClockInterface|null $clock drives the batch processor's scheduled export, the system clock by default
     * @param (Closure(callable): void)|null $registerShutdown registers the owned provider's shutdown for the end of the process
     * @param (Closure(SpanExporterInterface, string): SpanProcessorInterface)|null $exportProcessor
     *     builds the processor that hands a project's spans to its exporter, given the exporter and
     *     the project's name; a batch processor by default
     * @param bool $recordsEverything traces even when OpenTelemetry is disabled, and keeps every trace whatever the sample rate
     */
    public function __construct(
        private readonly Container $container,
        private readonly LangfuseConfig $config,
        ?ClockInterface $clock = null,
        ?Closure $registerShutdown = null,
        ?Closure $exportProcessor = null,
        private readonly bool $recordsEverything = false,
    ) {
        $this->clock = $clock ?? Clock::getDefault();
        $this->registerShutdown = $registerShutdown ?? static function (callable $shutdown): void {
            ShutdownHandler::register($shutdown);
        };
        $this->exportProcessor = $exportProcessor ?? $this->batchProcessor(...);
        $this->inUse = new WeakMap();
    }

    /**
     * An owner for no application that hands each Langfuse span to the exporter
     * the moment it ends, and registers nothing for the end of the process: what
     * the testing fake records through. Like the fake, it records whether or
     * not OpenTelemetry is disabled, and keeps every trace whatever the sample
     * rate. Spans traced for the given project are recorded too.
     *
     * Given the application's owner, the projects it traces are marked in use
     * there, so the end of the application's unit of work ends them, and the
     * application's spans are known as not its own.
     */
    public static function recordingTo(
        SpanExporterInterface $exporter,
        LangfuseConfig $config,
        string $project = ProjectsConfig::DEFAULT,
        ?self $application = null,
    ): self {
        $container = new IlluminateContainer();
        $container->instance(self::SPAN_EXPORTER, $exporter);
        $container->instance(ProjectsConfig::class, ProjectsConfig::fromArray(['projects' => $project === ProjectsConfig::DEFAULT ? [] : [
            $project => ['public_key' => $config->publicKey, 'secret_key' => $config->secretKey, 'base_url' => $config->baseUrl],
        ]]));

        $tracing = new self(
            container: $container,
            config: $config,
            registerShutdown: static function (): void {},
            exportProcessor: static fn(SpanExporterInterface $exporter): SpanProcessorInterface => new SimpleSpanProcessor($exporter),
            recordsEverything: true,
        );
        $tracing->application = $application;

        return $tracing;
    }

    /**
     * The processor that exports spans to Langfuse, for an application that adds
     * it to its own tracer provider.
     */
    public function spanProcessor(): SpanProcessorInterface
    {
        if ($this->isDisabled()) {
            return NoopSpanProcessor::getInstance();
        }

        return $this->processor ??= $this->buildProcessor();
    }

    /**
     * Traces through the application's own provider instead of one the package
     * owns. That provider decides sampling and limits, and its shutdown stays
     * the application's.
     */
    public function useTracerProvider(TracerProviderInterface $provider): void
    {
        $this->appProvider = $provider;
    }

    /**
     * Masks span content on its way to Langfuse; null stops masking. Read on
     * every export, so it applies to a span processor built before it was set.
     *
     * @param (callable(mixed): mixed)|null $mask
     */
    public function mask(?callable $mask): void
    {
        $this->mask = $mask;
    }

    /**
     * @return (callable(mixed): mixed)|null
     */
    public function currentMask(): ?callable
    {
        return $this->mask;
    }

    /**
     * Whether a Langfuse span is made the active span over the context's own.
     * It is not when that span records for another tracer provider - an APM
     * alongside the package's own provider, whose spans started inside would
     * then get a parent it never receives - or when the Langfuse span records
     * nothing and would hide it. Spans the package's provider or the
     * application's provider carrying the span processor started are seen,
     * so in app-provider mode Langfuse spans are made active over them.
     */
    public function activates(SpanInterface $langfuseSpan, ContextInterface $current): bool
    {
        $active = Span::fromContext($current);

        if (! $active->isRecording()) {
            return true;
        }

        return $langfuseSpan->isRecording() && $this->processor?->sawStart($active) === true;
    }

    /**
     * The Langfuse project the span processor routed the span to: false for
     * none, null for a span it never saw start - one of another tracer
     * provider, or any span while the processor is not built.
     */
    public function projectOf(SpanInterface $span): string|false|null
    {
        return $this->processor?->projectOf($span);
    }

    /**
     * Whether the span is one the application's own owner traced, for a
     * recording owner standing in for it.
     */
    public function isTracedByApplication(SpanInterface $span): bool
    {
        return $this->application?->projectOf($span) !== null;
    }

    /**
     * Whether the span goes to the Langfuse project or is not routed to a
     * project at all - an APM's, say. For a recording owner, the spans of the
     * application it stands in for never go to its project.
     */
    public function goesToProjectOrNone(SpanInterface $span, string $project): bool
    {
        $owner = $this->projectOf($span);

        if ($owner === null) {
            return ! $this->isTracedByApplication($span);
        }

        return ! is_string($owner) || $owner === $project;
    }

    /**
     * The package's tracer for a Langfuse project: its spans, and the spans
     * started under them, go to that project. One that is not configured
     * receives nothing.
     */
    public function tracer(string $project = ProjectsConfig::DEFAULT): TracerInterface
    {
        if ($this->isDisabled()) {
            return NoopTracer::getInstance();
        }

        $provider = $this->appProvider ?? $this->ownedProvider ??= $this->buildOwnedProvider();

        return $provider->getTracer(Version::SDK_NAME, Version::SDK_VERSION, null, [
            SpanOwnership::PROJECT_ATTRIBUTE => $project,
        ]);
    }

    /**
     * The context to carry to another process, claiming its trace for the
     * Langfuse project's root when the context already holds that claim, or
     * when its span is one the span processor sends to the project - judged
     * as it judges a parent: seen by it for that project, sampled and meant
     * for Langfuse - so the other process does not mark its own root as the
     * application's in that project. Any other claim - for another trace, for
     * another project, or one a caller sent while several projects are
     * configured - is dropped. A suppressed frame (false) claims nothing.
     * The claim names no project on the wire (see TraceClaim).
     */
    public function claimed(ContextInterface $context, string|false $project = ProjectsConfig::DEFAULT): ContextInterface
    {
        $span = Span::fromContext($context);
        $traceId = $span->getContext()->getTraceId();

        if ($project === false) {
            return TraceClaim::withoutClaim($context);
        }

        if (TraceClaim::covers($context, $traceId, $project, $this->hasOneProject())) {
            return $context;
        }

        return $this->processor?->exports($span, $project) === true
            ? TraceClaim::minted($context, $project, $traceId)
            : TraceClaim::withoutClaim($context);
    }

    private function hasOneProject(): bool
    {
        /** @var ProjectsConfig $projects */
        $projects = $this->container->make(ProjectsConfig::class);

        return $projects->names() === [ProjectsConfig::DEFAULT];
    }

    /**
     * Records that a Langfuse project was used in the container's current
     * unit of work, so the end of that unit shuts its client down.
     */
    public function markInUse(Container $container, string $project = ProjectsConfig::DEFAULT): void
    {
        $inUse = $this->inUseOwner()->inUse;
        $projects = $inUse[$container] ?? [];
        $projects[$project] = true;
        $inUse[$container] = $projects;
    }

    /**
     * Whether any project was used in the container's current unit of work.
     */
    public function isInUse(Container $container): bool
    {
        return isset($this->inUseOwner()->inUse[$container]);
    }

    /**
     * The projects used in the container's current unit of work.
     *
     * @return list<string>
     */
    public function projectsInUse(Container $container): array
    {
        return array_map(strval(...), array_keys($this->inUseOwner()->inUse[$container] ?? []));
    }

    /**
     * Clears the mark of one project, leaving the others' in place.
     */
    public function clearInUse(Container $container, string $project = ProjectsConfig::DEFAULT): void
    {
        $inUse = $this->inUseOwner()->inUse;
        $projects = $inUse[$container] ?? [];
        unset($projects[$project]);

        if ($projects === []) {
            unset($inUse[$container]);

            return;
        }

        $inUse[$container] = $projects;
    }

    /**
     * Where the projects in use are recorded: the application's owner for a
     * recording owner standing in for it.
     */
    private function inUseOwner(): self
    {
        return $this->application ?? $this;
    }

    /**
     * Exports the spans that have ended so far - every project's, or the named
     * project's alone. The processor stays usable, and one that was never
     * built stays unbuilt.
     */
    public function forceFlush(?string $project = null): bool
    {
        if ($project === null) {
            return $this->processor?->forceFlush() ?? true;
        }

        return $this->processor?->forceFlushProject($project) ?? true;
    }

    /**
     * Whether Langfuse is turned on, whatever the state of OpenTelemetry.
     */
    public function isLangfuseEnabled(): bool
    {
        return $this->recordsEverything || $this->config->enabled;
    }

    /**
     * Whether nothing is traced: Langfuse or OpenTelemetry is turned off.
     */
    public function isDisabled(): bool
    {
        return ! $this->recordsEverything && (! $this->config->enabled || Sdk::isDisabled());
    }

    private function buildProcessor(): LangfuseSpanProcessor
    {
        /** @var ProjectsConfig $projects */
        $projects = $this->container->make(ProjectsConfig::class);

        return new LangfuseSpanProcessor(
            new ProjectPipelines($this->buildPipeline(...)),
            new SpanOwnership($projects->names()),
            $this->config->tracing->exportScopePrefixes,
        );
    }

    private function buildPipeline(string $project): SpanProcessorInterface
    {
        return ($this->exportProcessor)($this->exporterFor($project), $project);
    }

    /**
     * The default project's exporter is the `langfuse.span_exporter` binding.
     * So is every project's when that binding is an instance: resolved without
     * parameters, which the container would otherwise build anew.
     */
    private function exporterFor(string $project): SpanExporterInterface
    {
        if ($project === ProjectsConfig::DEFAULT || $this->sharesExporter()) {
            return self::exporter(self::SPAN_EXPORTER, $this->container->make(self::SPAN_EXPORTER));
        }

        return self::exporter(
            self::PROJECT_SPAN_EXPORTER,
            $this->container->make(self::PROJECT_SPAN_EXPORTER, ['project' => $project]),
        );
    }

    private static function exporter(string $binding, mixed $exporter): SpanExporterInterface
    {
        if (! $exporter instanceof SpanExporterInterface) {
            throw new UnexpectedValueException(sprintf(
                'The "%s" binding must resolve to a %s.',
                $binding,
                SpanExporterInterface::class,
            ));
        }

        return $exporter;
    }

    /**
     * Whether `langfuse.span_exporter` is an instance registered with
     * instance(), whose exporter every project shares. A singleton binding's
     * exporter, like a plain binding's, is built for the default project
     * alone: the container counts both an instance and a singleton binding as
     * shared, so shared without a singleton binding is an instance.
     */
    private function sharesExporter(): bool
    {
        return $this->container instanceof IlluminateContainer
            && $this->container->isShared(self::SPAN_EXPORTER)
                !== ($this->container->getBindings()[self::SPAN_EXPORTER]['shared'] ?? false);
    }

    private function batchProcessor(SpanExporterInterface $exporter): SpanProcessorInterface
    {
        // The batch processor exports under the context it is constructed in;
        // the root one keeps whatever span is active now out of every later export.
        $scope = Context::getRoot()->activate();

        try {
            return new BatchSpanProcessor(
                exporter: $exporter,
                clock: $this->clock,
                maxExportBatchSize: $this->maxExportBatchSize(),
                autoFlush: true,
            );
        } finally {
            $scope->detach();
        }
    }

    /**
     * flush_at spans make a batch, kept within what the batch processor accepts.
     */
    private function maxExportBatchSize(): int
    {
        return max(1, min($this->config->flushAt, BatchSpanProcessor::DEFAULT_MAX_QUEUE_SIZE));
    }

    private function buildOwnedProvider(): TracerProviderInterface
    {
        $provider = new TracerProvider(
            spanProcessors: $this->spanProcessor(),
            sampler: new LangfuseSampler($this->recordsEverything ? 1.0 : $this->config->tracing->sampleRate),
            resource: ResourceInfoFactory::defaultResource()->merge(ResourceInfo::create(Attributes::create([
                'service.name' => $this->config->serviceName,
            ]))),
            spanLimits: (new SpanLimitsBuilder())
                ->setAttributeCountLimit(self::SPAN_ATTRIBUTE_COUNT_LIMIT)
                ->build(),
        );

        ($this->registerShutdown)($provider->shutdown(...));

        return $provider;
    }
}
