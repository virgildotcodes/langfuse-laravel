<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

use Closure;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContextInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\ContextKeyInterface;

/**
 * The Langfuse project the work in a context records into, carried in the
 * OpenTelemetry context: a project's name, or a suppressed frame whose work
 * reaches no project at all. A span with no Langfuse ancestor starts in its
 * context's frame.
 *
 * A frame a queued job restores over the worker's own span keeps that span
 * as its boundary: what starts directly under it, inside the frame, takes the
 * frame's project, whatever project the worker's span went to.
 *
 * The package's own requests to Langfuse run in a delivery context: like a
 * suppressed frame, what starts in it reaches no project (a span the host's
 * HTTP instrumentation records for the request would otherwise be sent in
 * the next batch, whose delivery records another), but it leaves the project
 * in use as it is.
 */
final class ProjectFrame
{
    /** The frame of work that must reach no Langfuse project. */
    public const SUPPRESSED = false;

    /** @var ContextKeyInterface<string|false>|null */
    private static ?ContextKeyInterface $key = null;

    /** @var ContextKeyInterface<SpanContextInterface>|null */
    private static ?ContextKeyInterface $boundaryKey = null;

    /** @var ContextKeyInterface<true>|null */
    private static ?ContextKeyInterface $deliveryKey = null;

    /**
     * @param string|self::SUPPRESSED $project
     */
    public static function with(ContextInterface $context, string|false $project): ContextInterface
    {
        return $context->with(self::key(), $project);
    }

    /**
     * The frame over the context, with the span active in it as the
     * boundary whose children take the frame's project.
     *
     * @param string|self::SUPPRESSED $project
     */
    public static function retaining(ContextInterface $context, string|false $project): ContextInterface
    {
        return self::with($context, $project)->with(self::boundaryKey(), Span::fromContext($context)->getContext());
    }

    /**
     * Whether the span is the boundary of the context's frame.
     */
    public static function isBoundary(ContextInterface $context, SpanContextInterface $span): bool
    {
        return $context->get(self::boundaryKey()) === $span;
    }

    /**
     * Runs a delivery to Langfuse in a delivery context over the current one,
     * restored however the delivery ends.
     *
     * @template T
     * @param Closure(): T $delivery
     * @return T
     */
    public static function delivering(Closure $delivery): mixed
    {
        $scope = Context::getCurrent()->with(self::deliveryKey(), true)->activate();

        try {
            return $delivery();
        } finally {
            $scope->detach();
        }
    }

    /**
     * Whether what starts in the context reaches no project: a suppressed
     * frame or a delivery to Langfuse.
     */
    public static function isSuppressed(ContextInterface $context): bool
    {
        return self::from($context) === self::SUPPRESSED || $context->get(self::deliveryKey()) === true;
    }

    /**
     * The context's project, SUPPRESSED for a suppressed frame, null when the
     * context has no frame.
     */
    public static function from(ContextInterface $context): string|false|null
    {
        return $context->get(self::key());
    }

    /**
     * @return ContextKeyInterface<string|false>
     */
    private static function key(): ContextKeyInterface
    {
        return self::$key ??= Context::createKey('langfuse.project');
    }

    /**
     * @return ContextKeyInterface<SpanContextInterface>
     */
    private static function boundaryKey(): ContextKeyInterface
    {
        return self::$boundaryKey ??= Context::createKey('langfuse.project.boundary');
    }

    /**
     * @return ContextKeyInterface<true>
     */
    private static function deliveryKey(): ContextKeyInterface
    {
        return self::$deliveryKey ??= Context::createKey('langfuse.delivery');
    }
}
