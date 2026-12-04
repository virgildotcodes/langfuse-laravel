<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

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
 */
final class ProjectFrame
{
    /** The frame of work that must reach no Langfuse project. */
    public const SUPPRESSED = false;

    /** @var ContextKeyInterface<string|false>|null */
    private static ?ContextKeyInterface $key = null;

    /** @var ContextKeyInterface<SpanContextInterface>|null */
    private static ?ContextKeyInterface $boundaryKey = null;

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
}
