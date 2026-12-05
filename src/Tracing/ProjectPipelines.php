<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

use Closure;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use OpenTelemetry\SDK\Trace\SpanProcessorInterface;
use Throwable;

/**
 * One export pipeline per Langfuse project, each built when the first span for
 * its project ends, so a project nothing sends to builds nothing. Flushing and
 * shutting down visit every pipeline built, whatever an earlier one reports or
 * throws, and report false when any failed or threw; once shut down, no new
 * pipeline is built.
 */
final class ProjectPipelines
{
    /** @var array<string, SpanProcessorInterface> */
    private array $pipelines = [];

    private bool $closed = false;

    /**
     * @param Closure(string): SpanProcessorInterface $build builds a project's pipeline
     */
    public function __construct(
        private readonly Closure $build,
    ) {}

    public function export(string $project, ReadableSpanInterface $span): void
    {
        if ($this->closed) {
            return;
        }

        ($this->pipelines[$project] ??= ($this->build)($project))->onEnd($span);
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return $this->visitAll(static fn(SpanProcessorInterface $pipeline): bool => $pipeline->forceFlush($cancellation));
    }

    /**
     * Flushes one project's pipeline; one that was never built has nothing to
     * flush. A pipeline that fails or throws reports false, like forceFlush().
     */
    public function forceFlushProject(string $project, ?CancellationInterface $cancellation = null): bool
    {
        $pipeline = $this->pipelines[$project] ?? null;

        return $pipeline === null
            || self::visit($project, $pipeline, static fn(SpanProcessorInterface $pipeline): bool => $pipeline->forceFlush($cancellation));
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        $this->closed = true;

        return $this->visitAll(static fn(SpanProcessorInterface $pipeline): bool => $pipeline->shutdown($cancellation));
    }

    /**
     * Visits every pipeline: true when each reported success. A pipeline that
     * throws counts as a failure and never stops the next, nor reaches the
     * tracer provider calling in - the application's own, in app-provider mode.
     *
     * @param Closure(SpanProcessorInterface): bool $visit
     */
    private function visitAll(Closure $visit): bool
    {
        $succeeded = true;

        foreach ($this->pipelines as $project => $pipeline) {
            // A numeric project name is an integer key.
            $succeeded = self::visit((string) $project, $pipeline, $visit) && $succeeded;
        }

        return $succeeded;
    }

    /**
     * @param Closure(SpanProcessorInterface): bool $visit
     */
    private static function visit(string $project, SpanProcessorInterface $pipeline, Closure $visit): bool
    {
        try {
            return $visit($pipeline);
        } catch (Throwable $throwable) {
            self::warn($project, $throwable);

            return false;
        }
    }

    /**
     * Logged once per throw where Laravel's log is available; a tracing owner
     * without an application (the testing fake's) stays silent.
     */
    private static function warn(string $project, Throwable $throwable): void
    {
        if (Facade::getFacadeApplication() === null) {
            return;
        }

        Log::warning('Langfuse span pipeline error', [
            'project' => $project,
            'message' => $throwable->getMessage(),
        ]);
    }
}
