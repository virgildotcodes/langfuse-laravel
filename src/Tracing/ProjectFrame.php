<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\ContextKeyInterface;

/**
 * The Langfuse project the work in a context records into, carried in the
 * OpenTelemetry context: a project's name, or a suppressed frame whose work
 * reaches no project at all. A span with no Langfuse ancestor starts in its
 * context's frame.
 */
final class ProjectFrame
{
    /** The frame of work that must reach no Langfuse project. */
    public const SUPPRESSED = false;

    /** @var ContextKeyInterface<string|false>|null */
    private static ?ContextKeyInterface $key = null;

    /**
     * @param string|self::SUPPRESSED $project
     */
    public static function with(ContextInterface $context, string|false $project): ContextInterface
    {
        return $context->with(self::key(), $project);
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
}
