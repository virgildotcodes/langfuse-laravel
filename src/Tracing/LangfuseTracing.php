<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

use Closure;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use OpenTelemetry\API\Baggage\Baggage;
use OpenTelemetry\API\Baggage\BaggageInterface;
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
use VirgilDotCodes\Langfuse\Version;
use WeakMap;

/**
 * Owns the OpenTelemetry pieces that carry spans to Langfuse for the lifetime of
 * the worker: resolved once when the application boots, so Octane's per-request
 * clones share it. The only request state it holds is which containers - the
 * application, or each Octane clone - have used Langfuse in their unit of work.
 *
 * Nothing is built until first used. The span processor exports through the
 * exporter bound as `langfuse.span_exporter`. Spans are traced with a provider
 * the package owns, unless the application hands over its own provider - which
 * then carries the span processor - through useTracerProvider().
 */
final class LangfuseTracing
{
    public const SPAN_EXPORTER = 'langfuse.span_exporter';

    /**
     * Room for Langfuse's own attributes on top of whatever an application or
     * library sets, above the SDK's default of 128.
     */
    private const SPAN_ATTRIBUTE_COUNT_LIMIT = 1024;

    private readonly ClockInterface $clock;

    /** @var Closure(callable): void */
    private readonly Closure $registerShutdown;

    /** @var Closure(SpanExporterInterface): SpanProcessorInterface */
    private readonly Closure $exportProcessor;

    private ?LangfuseSpanProcessor $processor = null;

    private ?TracerProviderInterface $appProvider = null;

    private ?TracerProviderInterface $ownedProvider = null;

    /** @var (callable(mixed): mixed)|null */
    private $mask = null;

    /** @var WeakMap<Container, true> */
    private WeakMap $inUse;

    /**
     * @param ClockInterface|null $clock drives the batch processor's scheduled export, the system clock by default
     * @param (Closure(callable): void)|null $registerShutdown registers the owned provider's shutdown for the end of the process
     * @param (Closure(SpanExporterInterface): SpanProcessorInterface)|null $exportProcessor
     *     builds the processor that hands Langfuse's spans to the exporter, a batch processor by default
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
     * rate.
     */
    public static function recordingTo(SpanExporterInterface $exporter, LangfuseConfig $config): self
    {
        $container = new IlluminateContainer();
        $container->instance(self::SPAN_EXPORTER, $exporter);

        return new self(
            container: $container,
            config: $config,
            registerShutdown: static function (): void {},
            exportProcessor: static fn(SpanExporterInterface $exporter): SpanProcessorInterface => new SimpleSpanProcessor($exporter),
            recordsEverything: true,
        );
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

    public function tracer(): TracerInterface
    {
        if ($this->isDisabled()) {
            return NoopTracer::getInstance();
        }

        $provider = $this->appProvider ?? $this->ownedProvider ??= $this->buildOwnedProvider();

        return $provider->getTracer(Version::SDK_NAME, Version::SDK_VERSION);
    }

    /**
     * The context to carry to another process. When its span is one the span
     * processor sends to Langfuse - judged as it judges a parent: seen by it,
     * sampled and meant for Langfuse - the W3C baggage claims its trace for a
     * Langfuse root, so the other process does not mark its own root as the
     * application's. A claim the baggage already carries from upstream is kept
     * when it is for this trace; one for another trace is stale, and is
     * replaced by this trace's claim or, when there is none, dropped.
     */
    public function claimed(ContextInterface $context): ContextInterface
    {
        $span = Span::fromContext($context);
        $traceId = $span->getContext()->getTraceId();
        $baggage = Baggage::fromContext($context);
        $carried = $baggage->getValue(LangfuseSpanProcessor::TRACE_ID_BAGGAGE_KEY);

        if (self::isClaimFor($carried, $traceId)) {
            return $context;
        }

        $claim = $this->processor?->exports($span) === true ? $traceId : null;

        return $claim === $carried ? $context : self::withClaim($baggage, $claim)->storeInContext($context);
    }

    private static function isClaimFor(mixed $claim, string $traceId): bool
    {
        return is_string($claim) && strtolower($claim) === $traceId;
    }

    /**
     * The baggage claiming the trace for a Langfuse root, or claiming none.
     */
    private static function withClaim(BaggageInterface $baggage, ?string $traceId): BaggageInterface
    {
        $builder = $baggage->toBuilder();

        return ($traceId === null
            ? $builder->remove(LangfuseSpanProcessor::TRACE_ID_BAGGAGE_KEY)
            : $builder->set(LangfuseSpanProcessor::TRACE_ID_BAGGAGE_KEY, $traceId)
        )->build();
    }

    /**
     * Records that Langfuse was used in the container's current unit of work,
     * so the end of that unit shuts its client down.
     */
    public function markInUse(Container $container): void
    {
        $this->inUse[$container] = true;
    }

    public function isInUse(Container $container): bool
    {
        return isset($this->inUse[$container]);
    }

    public function clearInUse(Container $container): void
    {
        unset($this->inUse[$container]);
    }

    /**
     * Exports the spans that have ended so far. The processor stays usable,
     * and one that was never built stays unbuilt.
     */
    public function forceFlush(): bool
    {
        return $this->processor?->forceFlush() ?? true;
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
        $exporter = $this->container->make(self::SPAN_EXPORTER);

        if (! $exporter instanceof SpanExporterInterface) {
            throw new UnexpectedValueException(sprintf(
                'The "%s" binding must resolve to a %s.',
                self::SPAN_EXPORTER,
                SpanExporterInterface::class,
            ));
        }

        return new LangfuseSpanProcessor(
            ($this->exportProcessor)($exporter),
            $this->config->tracing->exportScopePrefixes,
        );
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
