<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Arr;
use OpenTelemetry\API\Baggage\Propagation\BaggagePropagator;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\Propagation\MultiTextMapPropagator;
use OpenTelemetry\Context\Propagation\TextMapPropagatorInterface;
use OpenTelemetry\Context\ScopeInterface;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Jobs\SendOtelBatchJob;
use VirgilDotCodes\Langfuse\Jobs\SendScoresBatchJob;
use WeakMap;

/**
 * Carries the W3C trace context - traceparent, tracestate and baggage - from
 * the code that queues a job to the worker that runs it, so what the job
 * traces joins the dispatching trace.
 *
 * The context travels in the job payload. What is carried is the active span,
 * or - with none - the root of the live current trace of a container that used
 * Langfuse; a span Langfuse is sent carries the baggage claim for its trace. The package's own export jobs carry nothing and run under nothing.
 * While tracing is disabled nothing is carried or attached.
 * A worker runs each attempt under the context the job carries, from the
 * moment it starts processing until the attempt is over; a SyncJob runs inside
 * its caller, under the caller's context.
 */
final class QueueTraceContext
{
    public const PAYLOAD_KEY = 'langfuse';

    private const EXPORT_JOBS = [SendOtelBatchJob::class, SendScoresBatchJob::class];

    private readonly TextMapPropagatorInterface $propagator;

    /** @var WeakMap<Job, ScopeInterface> */
    private WeakMap $attached;

    public function __construct()
    {
        $this->propagator = new MultiTextMapPropagator([
            TraceContextPropagator::getInstance(),
            BaggagePropagator::getInstance(),
        ]);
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
     * @return array<string, array<string, string>>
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
     * Makes the context the job carries the current one for this attempt. A
     * carrier without a valid traceparent, or one read while tracing is
     * disabled, leaves the worker's own context current.
     */
    public function attach(Job $job): void
    {
        if ($job instanceof SyncJob || self::tracing()->isDisabled()) {
            return;
        }

        $context = $this->carriedContext($job->payload());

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
     * The context a job's payload carries: none in an export job's payload or
     * one without a valid traceparent.
     *
     * @param array<array-key, mixed> $payload
     */
    private function carriedContext(array $payload): ?ContextInterface
    {
        $carrier = $payload[self::PAYLOAD_KEY] ?? null;

        // The real class: other payload hooks may rewrite the display name.
        if (! is_array($carrier) || self::isExportJob(Arr::get($payload, 'data.commandName'))) {
            return null;
        }

        $context = $this->propagator->extract($carrier, null, Context::getRoot());

        return Span::fromContext($context)->getContext()->isValid() ? $context : null;
    }

    /**
     * The trace context headers to carry: none while tracing is disabled or
     * when nothing valid is active.
     *
     * @return array<string, string>
     */
    private function carrierToPropagate(): array
    {
        $tracing = self::tracing();

        if ($tracing->isDisabled()) {
            return [];
        }

        $context = $this->activeContext(Container::getInstance(), $tracing);
        $carrier = [];

        if ($context !== null) {
            $this->propagator->inject($carrier, null, $tracing->claimed($context));
        }

        return $carrier;
    }

    private function activeContext(Container $container, LangfuseTracing $tracing): ?ContextInterface
    {
        $current = Context::getCurrent();

        if (Span::fromContext($current)->getContext()->isValid()) {
            return $current;
        }

        if (! $tracing->isInUse($container)) {
            return null;
        }

        /** @var LangfuseClientInterface $langfuse */
        $langfuse = $container->make(LangfuseClientInterface::class);
        $trace = $langfuse->currentTrace();

        // The "no current trace" sentinel counts as ended.
        return $trace->hasEnded() ? null : $trace->storeInContext($current);
    }
}
