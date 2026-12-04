<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Arr;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\ScopeInterface;
use VirgilDotCodes\Langfuse\Config\ProjectsConfig;
use VirgilDotCodes\Langfuse\Jobs\SendOtelBatchJob;
use VirgilDotCodes\Langfuse\Jobs\SendScoresBatchJob;
use VirgilDotCodes\Langfuse\Objects\LangfuseTrace;
use VirgilDotCodes\Langfuse\Projects\LangfuseProjects;
use WeakMap;

/**
 * Carries the W3C trace context - traceparent, tracestate and baggage - and
 * the Langfuse project in use from the code that queues a job to the worker
 * that runs it, so what the job traces joins the dispatching trace in that
 * project.
 *
 * The context travels in the job payload, with the project it belongs to.
 * What is carried is the active span, or - with none - the root of the live
 * current trace of the project in use. Outside a project frame, the active
 * span's own project is carried; with no active span, the one project whose
 * current trace is open, and none when several are. A span sent to the
 * project carries the baggage claim for its trace. The project is carried by
 * name, and only when it is not the default project; a suppressed frame
 * carries the marker false, so in the job, and in what it queues in turn,
 * calls that name no project record nothing. The package's own export jobs carry nothing and
 * run under nothing. While Langfuse is disabled nothing is carried or
 * attached; while OpenTelemetry alone is, only the project is.
 *
 * A worker runs each attempt under what the job carries, from the moment it
 * starts processing until the attempt is over: the carried context in the
 * carried project's frame - the default project's too, when the carrier names
 * none - its claim holding for that project alone. Without a valid
 * traceparent, or with OpenTelemetry disabled on the worker, only the
 * project's frame is restored, over the worker's own context, whose span
 * stays current and whose children take the project (see
 * ProjectFrame::retaining()). A project that is not configured, or a value
 * that names none, is a suppressed frame. A SyncJob runs inside its caller,
 * under the caller's context.
 */
final class QueueTraceContext
{
    public const PAYLOAD_KEY = 'langfuse';

    /** The carrier entry naming the project the job records into. */
    public const PROJECT_KEY = 'project';

    private const EXPORT_JOBS = [SendOtelBatchJob::class, SendScoresBatchJob::class];

    /** @var WeakMap<Job, ScopeInterface> */
    private WeakMap $attached;

    public function __construct()
    {
        $this->attached = new WeakMap();
    }

    /**
     * The queue payload hook: what a job's payload carries, the context to
     * propagate under the payload key, or nothing. Resolves what it needs from
     * the container current when the job is queued.
     *
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") the hook's signature is Laravel's
     *
     * @param array<array-key, mixed> $payload the payload so far; `data.command` is still the job object, and a
     *     handler queued by its "class@method" string has none
     * @return array<string, array<string, string|false>>
     */
    public function payload(?string $connection, ?string $queue, array $payload): array
    {
        $command = Arr::get($payload, 'data.command');

        if (self::isExportJob(is_object($command) ? $command::class : Arr::get($payload, 'data.commandName'))) {
            return [];
        }

        $carrier = $this->carrierToPropagate();

        return $carrier === [] ? [] : [self::PAYLOAD_KEY => $carrier];
    }

    /**
     * Makes what the job carries current for this attempt.
     */
    public function attach(Job $job): void
    {
        if ($job instanceof SyncJob || ! self::tracing()->isLangfuseEnabled()) {
            return;
        }

        $context = self::carriedContext($job->payload());

        if ($context !== null) {
            $this->attached[$job] = $context->activate();
        }
    }

    /**
     * Restores the context that was current before the attempt started.
     */
    public function detach(Job $job): void
    {
        $scope = $this->attached[$job] ?? null;
        unset($this->attached[$job]);

        $scope?->detach();
    }

    private static function isExportJob(mixed $class): bool
    {
        return in_array($class, self::EXPORT_JOBS, true);
    }

    private static function tracing(): LangfuseTracing
    {
        /** @var LangfuseTracing */
        return Container::getInstance()->make(LangfuseTracing::class);
    }

    /**
     * The context a job's payload carries, always in the carried project's
     * frame: none in an export job's payload or one that carries nothing.
     *
     * @param array<array-key, mixed> $payload
     */
    private static function carriedContext(array $payload): ?ContextInterface
    {
        $carrier = self::carrierOf($payload);

        if ($carrier === null) {
            return null;
        }

        $project = self::carriedProject($carrier);
        $remote = self::remoteContext($carrier);

        if ($remote === null) {
            return ProjectFrame::retaining(Context::getCurrent(), $project);
        }

        return self::restoredIn($remote, $project);
    }

    /**
     * What the payload carries, none in an export job's.
     *
     * @param array<array-key, mixed> $payload
     * @return array<array-key, mixed>|null
     */
    private static function carrierOf(array $payload): ?array
    {
        $carrier = $payload[self::PAYLOAD_KEY] ?? null;

        // The real class: other payload hooks may rewrite the display name.
        return is_array($carrier) && ! self::isExportJob(Arr::get($payload, 'data.commandName')) ? $carrier : null;
    }

    /**
     * The carried context in the project's frame - the default project's
     * included, so a worker in another project's frame records the job where
     * it was queued - its claim holding for that project alone. A suppressed
     * frame keeps no claim: it held for a project the worker does not have,
     * and would hide the root of a project named explicitly inside the job.
     */
    private static function restoredIn(ContextInterface $remote, string|false $project): ContextInterface
    {
        $claimed = $project === ProjectFrame::SUPPRESSED ? TraceClaim::withoutClaim($remote) : TraceClaim::restored($remote, $project);

        return ProjectFrame::with($claimed, $project);
    }

    /**
     * The remote parent the carrier holds, none without a valid traceparent
     * or while OpenTelemetry is disabled here.
     *
     * @param array<array-key, mixed> $carrier
     */
    private static function remoteContext(array $carrier): ?ContextInterface
    {
        if (self::tracing()->isDisabled()) {
            return null;
        }

        $context = W3cTraceContext::extract($carrier);

        return Span::fromContext($context)->getContext()->isValid() ? $context : null;
    }

    /**
     * The project the carrier names: the default one when it names none, the
     * suppressed frame's marker for one that is not configured.
     *
     * @param array<array-key, mixed> $carrier
     */
    private static function carriedProject(array $carrier): string|false
    {
        if (! array_key_exists(self::PROJECT_KEY, $carrier)) {
            return ProjectsConfig::DEFAULT;
        }

        $project = $carrier[self::PROJECT_KEY];
        /** @var ProjectsConfig $projects */
        $projects = Container::getInstance()->make(ProjectsConfig::class);

        return is_string($project) && $projects->has($project) ? $project : ProjectFrame::SUPPRESSED;
    }

    /**
     * The trace context headers and project to carry: none while Langfuse is
     * disabled, only the project while OpenTelemetry is.
     *
     * @return array<string, string|false>
     */
    private function carrierToPropagate(): array
    {
        $tracing = self::tracing();

        if (! $tracing->isLangfuseEnabled()) {
            return [];
        }

        [$project, $context] = $this->carried(Container::getInstance(), $tracing);
        $headers = self::headers($tracing, $context, $project);

        return $project === ProjectsConfig::DEFAULT ? $headers : [...$headers, self::PROJECT_KEY => $project];
    }

    /**
     * The trace context headers of the context, claimed for the project; none
     * while OpenTelemetry is disabled.
     *
     * @return array<string, string>
     */
    private static function headers(LangfuseTracing $tracing, ?ContextInterface $context, string|false $project): array
    {
        return $context === null || $tracing->isDisabled() ? [] : W3cTraceContext::inject($tracing->claimed($context, $project));
    }

    /**
     * The project in use and the context to carry, which always go together:
     * in a frame, the frame's project with the active span or the root of
     * that project's open current trace; outside one, the active span with
     * the project it was routed to (the default project for a span routed to
     * none), or - with no active span - the one open current trace with its
     * project.
     *
     * @return array{0: string|false, 1: ?ContextInterface}
     */
    private function carried(Container $container, LangfuseTracing $tracing): array
    {
        $current = Context::getCurrent();
        $frame = ProjectFrame::from($current);
        $active = Span::fromContext($current);

        if ($frame === null && $active->getContext()->isValid()) {
            return [self::routedProject($tracing, $active), $current];
        }

        $trace = $this->soleOpenTrace($container, $tracing, $frame);

        return [$frame ?? $trace?->project() ?? ProjectsConfig::DEFAULT, $active->getContext()->isValid() ? $current : $trace?->storeInContext($current)];
    }

    /**
     * The project the span was routed to, the default one for a span routed
     * to none or one the span processor never saw.
     */
    private static function routedProject(LangfuseTracing $tracing, SpanInterface $span): string
    {
        $project = $tracing->projectOf($span);

        return is_string($project) ? $project : ProjectsConfig::DEFAULT;
    }

    /**
     * The one open current trace of the projects the container's unit of work
     * used - of the frame's project alone, when one is entered - or none when
     * there are several. A container that used none constructs no client.
     */
    private function soleOpenTrace(Container $container, LangfuseTracing $tracing, string|false|null $frame): ?LangfuseTrace
    {
        $projects = self::projectsToLookIn($container, $tracing, $frame);

        if ($projects === []) {
            return null;
        }

        // The "no current trace" sentinel counts as ended.
        $open = array_filter(array_map(self::currentTraceOf($container), $projects), static fn(LangfuseTrace $trace): bool => ! $trace->hasEnded());

        return count($open) === 1 ? reset($open) : null;
    }

    /**
     * @return list<string>
     */
    private static function projectsToLookIn(Container $container, LangfuseTracing $tracing, string|false|null $frame): array
    {
        if ($frame === ProjectFrame::SUPPRESSED || ! $tracing->isInUse($container)) {
            return [];
        }

        return $frame === null ? $tracing->projectsInUse($container) : [$frame];
    }

    /**
     * @return Closure(string): LangfuseTrace
     */
    private static function currentTraceOf(Container $container): Closure
    {
        /** @var LangfuseProjects $projects */
        $projects = $container->make(LangfuseProjects::class);

        return static fn(string $project): LangfuseTrace => $projects->project($project)->currentTrace();
    }
}
