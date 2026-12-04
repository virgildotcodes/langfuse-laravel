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
use VirgilDotCodes\Langfuse\Config\ProjectsConfig;
use VirgilDotCodes\Langfuse\Tracing\Attributes\AttributeEncoder;
use VirgilDotCodes\Langfuse\Tracing\Attributes\MetadataCap;
use VirgilDotCodes\Langfuse\Version;
use WeakMap;

/**
 * The span processor that carries spans to Langfuse, in the package-owned
 * provider or added to the application's own provider.
 *
 * Each span goes to one Langfuse project, decided when it starts (see
 * SpanOwnership), and only spans meant for Langfuse reach that project's export
 * pipeline: the package's own spans, spans with a `gen_ai.*` attribute, and
 * spans of an instrumentation scope under one of the configured prefixes. A span
 * meant for Langfuse whose parent is not sent to the same project (an incoming
 * request, a host span left out, a span of another project) is marked as the
 * application's root in its project, as the official SDKs do, unless the W3C
 * baggage already claims its trace for a Langfuse root upstream. A parent only
 * counts as sent when this processor saw it start: a span of another tracer
 * provider never reaches Langfuse through it, whatever its attributes.
 *
 * Every span that starts - meant for Langfuse or not - takes the attributes
 * Langfuse::propagateAttributes() carries for its project where it starts,
 * best effort: a span already at its attribute limit keeps its own, and each
 * metadata map stays within its cap across what the span carries and what is
 * propagated. Another project's never reach it.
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
        private readonly ProjectPipelines $pipelines,
        private readonly SpanOwnership $ownership,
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
        $project = $this->ownership->decide($span, $parentContext);
        MetadataCap::set($span, $this->propagatedAttributes($parentContext, $project));

        if ($project !== false && $this->isAppRoot($span, $parentContext, $project)) {
            $span->setAttribute(self::APP_ROOT_ATTRIBUTE, true);
        }
    }

    /**
     * A sampled span meant for Langfuse - judged now, so attributes set while
     * it ran count - goes to its project's pipeline.
     */
    public function onEnd(ReadableSpanInterface $span): void
    {
        $project = $this->ownership->projectOf($span->getContext());

        if (is_string($project) && $this->isSentAsItStands($span)) {
            $this->pipelines->export($project, $span);
        }
    }

    /**
     * Flushes every project's pipeline.
     */
    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return $this->pipelines->forceFlush($cancellation);
    }

    /**
     * Flushes one project's pipeline, leaving the others' spans buffered.
     */
    public function forceFlushProject(string $project, ?CancellationInterface $cancellation = null): bool
    {
        return $this->pipelines->forceFlushProject($project, $cancellation);
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return $this->pipelines->shutdown($cancellation);
    }

    /**
     * The project the span with this context was routed to: false for none,
     * null for a span this processor never saw start.
     */
    public function projectOf(SpanInterface $span): string|false|null
    {
        return $this->ownership->projectOf($span->getContext());
    }

    /**
     * What Langfuse::propagateAttributes() carries for the span's project:
     * through its parent context, or - for a span given a parent outside it, as
     * the package's own spans are - through the context current where it
     * starts. A span that goes to no project takes none.
     *
     * @return AttributeMap
     */
    private function propagatedAttributes(ContextInterface $parentContext, string|false $project): array
    {
        if ($project === false) {
            return [];
        }

        $attributes = PropagatedAttributes::from($parentContext, $project);

        return $attributes !== [] ? $attributes : PropagatedAttributes::from(Context::getCurrent(), $project);
    }

    private function isAppRoot(ReadWriteSpanInterface $span, ContextInterface $parentContext, string $project): bool
    {
        $parent = Span::fromContext($parentContext);

        if (
            ! $parent->getContext()->isValid()
            || ! self::isMeantForLangfuse($span, $this->exportScopePrefixes)
            || $this->exports($parent, $project)
        ) {
            return false;
        }

        return ! $this->isClaimedByBaggage($span->getContext()->getTraceId(), $parentContext);
    }

    /**
     * Whether this processor sends the span to the Langfuse project: one it saw
     * start for that project, that was sampled and that is meant for Langfuse
     * as it stands now. A remote or non-recording span, one recorded without
     * being sampled - which the pipeline drops - or one of another tracer
     * provider never is.
     */
    public function exports(SpanInterface $span, string $project = ProjectsConfig::DEFAULT): bool
    {
        return $span instanceof ReadableSpanInterface
            && isset($this->started[$span])
            && $this->ownership->projectOf($span->getContext()) === $project
            && $this->isSentAsItStands($span);
    }

    /**
     * Sampled, and meant for Langfuse as the span stands now.
     */
    private function isSentAsItStands(ReadableSpanInterface $span): bool
    {
        return $span->getContext()->isSampled() && self::isMeantForLangfuse($span, $this->exportScopePrefixes);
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
