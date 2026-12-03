<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

use Closure;
use Illuminate\Contracts\Container\Container;
use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Common\Time\ClockInterface;
use OpenTelemetry\API\Trace\NoopTracer;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Util\ShutdownHandler;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;
use OpenTelemetry\SDK\Sdk;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use OpenTelemetry\SDK\Trace\SpanLimitsBuilder;
use OpenTelemetry\SDK\Trace\SpanProcessor\BatchSpanProcessor;
use OpenTelemetry\SDK\Trace\SpanProcessor\NoopSpanProcessor;
use OpenTelemetry\SDK\Trace\SpanProcessorInterface;
use OpenTelemetry\SDK\Trace\TracerProvider;
use UnexpectedValueException;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Version;

/**
 * Owns the OpenTelemetry pieces that carry spans to Langfuse for the lifetime of
 * the worker: resolved once when the application boots, so Octane's per-request
 * clones share it, and holding no request state.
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

    private ?SpanProcessorInterface $processor = null;

    private ?TracerProviderInterface $appProvider = null;

    private ?TracerProviderInterface $ownedProvider = null;

    /** @var (callable(mixed): mixed)|null */
    private $mask = null;

    /**
     * @param ClockInterface|null $clock drives the batch processor's scheduled export, the system clock by default
     * @param (Closure(callable): void)|null $registerShutdown registers the owned provider's shutdown for the end of the process
     */
    public function __construct(
        private readonly Container $container,
        private readonly LangfuseConfig $config,
        ?ClockInterface $clock = null,
        ?Closure $registerShutdown = null,
    ) {
        $this->clock = $clock ?? Clock::getDefault();
        $this->registerShutdown = $registerShutdown ?? static function (callable $shutdown): void {
            ShutdownHandler::register($shutdown);
        };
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

    public function tracer(): TracerInterface
    {
        if ($this->isDisabled()) {
            return NoopTracer::getInstance();
        }

        $provider = $this->appProvider ?? $this->ownedProvider ??= $this->buildOwnedProvider();

        return $provider->getTracer(Version::SDK_NAME, Version::SDK_VERSION);
    }

    /**
     * Exports the spans that have ended so far. The processor stays usable.
     */
    public function forceFlush(): bool
    {
        return $this->processor?->forceFlush() ?? true;
    }

    private function isDisabled(): bool
    {
        return ! $this->config->enabled || Sdk::isDisabled();
    }

    private function buildProcessor(): SpanProcessorInterface
    {
        $exporter = $this->container->make(self::SPAN_EXPORTER);

        if (! $exporter instanceof SpanExporterInterface) {
            throw new UnexpectedValueException(sprintf(
                'The "%s" binding must resolve to a %s.',
                self::SPAN_EXPORTER,
                SpanExporterInterface::class,
            ));
        }

        // The batch processor exports under the context it is constructed in;
        // the root one keeps whatever span is active now out of every later export.
        $scope = Context::getRoot()->activate();

        try {
            $batch = new BatchSpanProcessor(
                exporter: $exporter,
                clock: $this->clock,
                maxExportBatchSize: $this->maxExportBatchSize(),
                autoFlush: true,
            );
        } finally {
            $scope->detach();
        }

        return new LangfuseSpanProcessor($batch, $this->config->tracing->exportScopePrefixes);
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
            sampler: new LangfuseSampler($this->config->tracing->sampleRate),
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
