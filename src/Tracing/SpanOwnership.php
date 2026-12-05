<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContextInterface;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use VirgilDotCodes\Langfuse\Config\ProjectsConfig;
use VirgilDotCodes\Langfuse\Version;
use WeakMap;

/**
 * Which Langfuse project each span goes to, decided once when it starts - for
 * every span the span processor sees, whether or not it ends up meant for
 * Langfuse - and kept by its span context, which the copy a span hands to
 * processors when it ends shares. False is no project at all.
 *
 * In order: nothing under a span that goes nowhere or in the package's own
 * delivery to Langfuse (see ProjectFrame::delivering()); the project a
 * package span was traced for (none for a project that is not configured) -
 * a project named explicitly records even in a suppressed frame or under a
 * span that is suppressed; nothing for any other span in a suppressed frame
 * or under a suppressed span; its parent's project - except under the
 * boundary span of a queued job's frame (see ProjectFrame::retaining()); its
 * context's frame; the default project.
 *
 * A span that goes nowhere only because it started in a suppressed frame is
 * recorded as suppressed rather than as going nowhere: it reaches no project
 * either, and neither do its children, except package spans that name one.
 * Only the package's own instrumentation scope names a project, so a library
 * scope carrying the same attribute is routed by its ancestry.
 */
final class SpanOwnership
{
    public const PROJECT_ATTRIBUTE = 'langfuse.project';

    /** The owner recorded for a span suppressed by its frame; never a project's name, which is never empty. */
    private const SUPPRESSED = '';

    /** @var WeakMap<SpanContextInterface, string|false> */
    private WeakMap $owners;

    /**
     * @param list<string> $projects the projects spans can go to
     */
    public function __construct(
        private readonly array $projects,
    ) {
        $this->owners = new WeakMap();
    }

    /**
     * Decides and records the project of a span that starts under the context.
     */
    public function decide(ReadableSpanInterface $span, ContextInterface $parentContext): string|false
    {
        $owner = $this->ownerAtStart($span, $parentContext);
        $this->owners[$span->getContext()] = $owner;

        return $owner === self::SUPPRESSED ? false : $owner;
    }

    /**
     * Whether the default project is the only one spans can go to.
     */
    public function hasOneProject(): bool
    {
        return count($this->projects) === 1;
    }

    /**
     * The project recorded for the span with this context, null for a span
     * this never decided.
     */
    public function projectOf(SpanContextInterface $spanContext): string|false|null
    {
        $owner = $this->owners[$spanContext] ?? null;

        return $owner === self::SUPPRESSED ? false : $owner;
    }

    private function ownerAtStart(ReadableSpanInterface $span, ContextInterface $parentContext): string|false
    {
        $parent = $this->parentProject($parentContext);

        if ($parent === false || ProjectFrame::isDelivering($parentContext)) {
            return false;
        }

        $traced = self::tracedFor($span);

        if ($traced !== null) {
            return $this->configured($traced);
        }

        return $this->inherited($parent, $parentContext);
    }

    /**
     * The project of a span that names none: suppressed in a suppressed
     * frame, otherwise its parent's - suppressed under a suppressed one - or
     * its frame's.
     */
    private function inherited(?string $parent, ContextInterface $parentContext): string|false
    {
        return ProjectFrame::from($parentContext) === ProjectFrame::SUPPRESSED ? self::SUPPRESSED : $parent ?? $this->framed($parentContext);
    }

    /**
     * The project of the context's frame, the default project outside one.
     */
    private function framed(ContextInterface $parentContext): string|false
    {
        $frame = ProjectFrame::from($parentContext);

        return $this->configured(is_string($frame) ? $frame : ProjectsConfig::DEFAULT);
    }

    /**
     * The owner recorded for the parent span, suppressed included; none for
     * the boundary span of the context's frame that went to a project: its
     * children follow the frame.
     */
    private function parentProject(ContextInterface $parentContext): string|false|null
    {
        $span = Span::fromContext($parentContext)->getContext();
        $project = $this->owners[$span] ?? null;

        return $project !== false && ProjectFrame::isBoundary($parentContext, $span) ? null : $project;
    }

    /**
     * The project the package's tracer was obtained for, null for a span of
     * any other instrumentation scope.
     */
    private static function tracedFor(ReadableSpanInterface $span): ?string
    {
        $scope = $span->getInstrumentationScope();

        if ($scope->getName() !== Version::SDK_NAME) {
            return null;
        }

        $project = $scope->getAttributes()->get(self::PROJECT_ATTRIBUTE);

        return is_string($project) ? $project : null;
    }

    private function configured(string $project): string|false
    {
        return in_array($project, $this->projects, true) ? $project : false;
    }
}
