<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

use OpenTelemetry\API\Baggage\Baggage;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use OpenTelemetry\SDK\Trace\ReadWriteSpanInterface;
use OpenTelemetry\SDK\Trace\SpanProcessorInterface;
use VirgilDotCodes\Langfuse\Tracing\Attributes\AttributeEncoder;
use VirgilDotCodes\Langfuse\Tracing\Attributes\MetadataCap;
use VirgilDotCodes\Langfuse\Version;
use WeakMap;

/**
 * The span processor that carries spans to Langfuse, in the package-owned
 * provider or added to the application's own provider.
 *
 * Only spans meant for Langfuse reach the batch processor that exports them:
 * the package's own spans, spans with a `gen_ai.*` attribute, and spans of an
 * instrumentation scope under one of the configured prefixes. A span meant for
 * Langfuse whose parent is not (an incoming request, a host span left out) is
 * marked as the application's root, as the official SDKs do, unless the W3C
 * baggage already claims its trace for a Langfuse root upstream. A parent only
 * counts as sent when this processor saw it start: a span of another tracer
 * provider never reaches Langfuse through it, whatever its attributes.
 *
 * Every span that starts - meant for Langfuse or not - takes the attributes
 * Langfuse::propagateAttributes() carries where it starts, best effort: a span
 * already at its attribute limit keeps its own, and each metadata map stays
 * within its cap across what the span carries and what is propagated.
 *
 * @phpstan-import-type AttributeMap from AttributeEncoder
 */
final class LangfuseSpanProcessor implements SpanProcessorInterface
{
    public const APP_ROOT_ATTRIBUTE = 'langfuse.internal.is_app_root';

    public const TRACE_ID_BAGGAGE_KEY = 'langfuse_trace_id';

    /** @var WeakMap<ReadableSpanInterface, true> the spans this processor saw start */
    private WeakMap $started;

    /**
     * @param list<string> $exportScopePrefixes instrumentation scopes, besides the package's own, whose spans are exported
     */
    public function __construct(
        private readonly SpanProcessorInterface $batch,
        private readonly array $exportScopePrefixes = [],
    ) {
        $this->started = new WeakMap();
    }

    /**
     * Whether the span started on a tracer provider this processor is part of.
     */
    public function sawStart(SpanInterface $span): bool
    {
        return $span instanceof ReadableSpanInterface && isset($this->started[$span]);
    }

    public function onStart(ReadWriteSpanInterface $span, ContextInterface $parentContext): void
    {
        $this->started[$span] = true;
        MetadataCap::set($span, $this->propagatedAttributes($parentContext));

        if ($this->isAppRoot($span, $parentContext)) {
            $span->setAttribute(self::APP_ROOT_ATTRIBUTE, true);
        }

        $this->batch->onStart($span, $parentContext);
    }

    public function onEnd(ReadableSpanInterface $span): void
    {
        if (self::isMeantForLangfuse($span, $this->exportScopePrefixes)) {
            $this->batch->onEnd($span);
        }
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return $this->batch->forceFlush($cancellation);
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return $this->batch->shutdown($cancellation);
    }

    /**
     * What Langfuse::propagateAttributes() carries for the span: through its
     * parent context, or - for a span given a parent outside it, as the
     * package's own spans are - through the context current where it starts.
     *
     * @return AttributeMap
     */
    private function propagatedAttributes(ContextInterface $parentContext): array
    {
        $attributes = PropagatedAttributes::from($parentContext);

        return $attributes !== [] ? $attributes : PropagatedAttributes::from(Context::getCurrent());
    }

    private function isAppRoot(ReadWriteSpanInterface $span, ContextInterface $parentContext): bool
    {
        $parent = Span::fromContext($parentContext);

        if (
            ! $parent->getContext()->isValid()
            || ! self::isMeantForLangfuse($span, $this->exportScopePrefixes)
            || $this->exports($parent)
        ) {
            return false;
        }

        return ! $this->isClaimedByBaggage($span->getContext()->getTraceId(), $parentContext);
    }

    /**
     * Whether this processor sends the span to Langfuse: one it saw start, that
     * was sampled and that is meant for Langfuse as it stands now. A remote or
     * non-recording span, one recorded without being sampled - which the batch
     * processor drops - or one of another tracer provider never is.
     */
    public function exports(SpanInterface $span): bool
    {
        return $span instanceof ReadableSpanInterface
            && isset($this->started[$span])
            && $span->getContext()->isSampled()
            && self::isMeantForLangfuse($span, $this->exportScopePrefixes);
    }

    private function isClaimedByBaggage(string $traceId, ContextInterface $parentContext): bool
    {
        $claimed = Baggage::fromContext($parentContext)->getValue(self::TRACE_ID_BAGGAGE_KEY);

        return is_string($claimed) && strtolower($claimed) === $traceId;
    }

    /**
     * @param list<string> $exportScopePrefixes
     */
    private static function isMeantForLangfuse(ReadableSpanInterface $span, array $exportScopePrefixes): bool
    {
        $scope = $span->getInstrumentationScope()->getName();

        return $scope === Version::SDK_NAME
            || self::matchesExportScope($scope, $exportScopePrefixes)
            || self::hasGenAiAttribute($span);
    }

    /**
     * A prefix matches its own scope and the scopes nested under it, never a
     * scope that merely starts with the same letters.
     *
     * @param list<string> $exportScopePrefixes
     */
    private static function matchesExportScope(string $scope, array $exportScopePrefixes): bool
    {
        foreach ($exportScopePrefixes as $prefix) {
            if ($scope === $prefix || str_starts_with($scope, $prefix . '.')) {
                return true;
            }
        }

        return false;
    }

    private static function hasGenAiAttribute(ReadableSpanInterface $span): bool
    {
        foreach (array_keys($span->toSpanData()->getAttributes()->toArray()) as $key) {
            if (str_starts_with((string) $key, 'gen_ai.')) {
                return true;
            }
        }

        return false;
    }
}
