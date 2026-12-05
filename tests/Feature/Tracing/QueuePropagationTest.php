<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use OpenTelemetry\API\Baggage\Baggage;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\API\Trace\TraceState;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOnSampler;
use OpenTelemetry\SDK\Trace\Sampler\ParentBased;
use OpenTelemetry\SDK\Trace\SamplerInterface;
use OpenTelemetry\SDK\Trace\SamplingResult;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProviderBuilder;
use Tests\Fixtures\Queue\MimicsExportJob;
use Tests\Fixtures\Queue\RunsCallbackHandler;
use Tests\Fixtures\Queue\RunsCallbackJob;
use Tests\Support\LangfuseTestState;
use Tests\Support\OtlpWire;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Jobs\SendOtelBatchJob;
use VirgilDotCodes\Langfuse\Jobs\SendScoresBatchJob;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\LangfuseServiceProvider;
use VirgilDotCodes\Langfuse\Objects\LangfuseSpan;
use VirgilDotCodes\Langfuse\Tracing\LangfuseSpanProcessor;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;

const QUEUE_PROPAGATION_UPSTREAM_SPAN_ID = 'b7ad6b7169203331';

// Kept and dropped at a sample rate of 0.5 by the package's sampler.
const QUEUE_PROPAGATION_KEPT_TRACE_ID = '0af7651916cd43dd0080000000000000';
const QUEUE_PROPAGATION_DROPPED_TRACE_ID = '0af7651916cd43dd007fffffffffffff';

beforeEach(function () {
    $this->requestTraceIds = queuePropagationConfigure($this->app);

    $this->loadLaravelMigrations();
});

afterEach(function () {
    RunsCallbackJob::$callbacks = [];
});

/**
 * Configures Langfuse for a freshly started process and fakes its endpoints.
 * Returns the trace id active as each request to Langfuse was sent.
 *
 * @param array<string, mixed> $config
 * @return ArrayObject<int, string>
 */
function queuePropagationConfigure(Application $app, array $config = []): ArrayObject
{
    config([
        'langfuse.public_key' => 'pk-queue-propagation',
        'langfuse.secret_key' => 'sk-queue-propagation',
        'langfuse.base_url' => 'https://queue-propagation.langfuse.com',
        'langfuse.enabled' => true,
        'langfuse.flush_at' => 100,
        'langfuse.queue' => null,
        ...$config,
    ]);

    LangfuseTestState::freshConfig($app);

    $app->instance(LangfuseTracing::class, new LangfuseTracing(
        container: $app,
        config: $app->make(LangfuseConfig::class),
        registerShutdown: static function (callable $shutdown): void {},
    ));

    /** @var ArrayObject<int, string> $traceIds */
    $traceIds = new ArrayObject();

    Http::fake(['queue-propagation.langfuse.com/*' => function () use ($traceIds) {
        $traceIds[] = Span::getCurrent()->getContext()->getTraceId();

        return Http::response([]);
    }]);

    return $traceIds;
}

/**
 * Queues a job on the database queue that runs the given callback when the
 * worker picks it up.
 */
function queuePropagationPush(string $name, ?Closure $callback = null): void
{
    RunsCallbackJob::$callbacks[$name] = $callback ?? static function (): void {};

    Queue::connection('database')->push(new RunsCallbackJob($name));
}

/**
 * The stored payload of the one job waiting on the database queue.
 *
 * @return array<string, mixed>
 */
function queuePropagationStoredPayload(): array
{
    $payloads = DB::table('jobs')->pluck('payload')->all();

    expect($payloads)->toHaveCount(1);

    return json_decode($payloads[0], true, flags: JSON_THROW_ON_ERROR);
}

/**
 * Runs one attempt of the next job on the database queue, as `queue:work --once` does.
 */
function queuePropagationWork(): void
{
    /** @var Worker $worker */
    $worker = app('queue.worker');
    $worker->runNextJob('database', 'default', new WorkerOptions());
}

/**
 * Runs the callback with an upstream span - one another service started - as
 * the active span.
 */
function queuePropagationUnderUpstream(
    string $traceId,
    int $flags,
    Closure $callback,
    ?TraceState $traceState = null,
): void {
    $scope = queuePropagationUpstream($traceId, $flags, $traceState)->activate();

    try {
        $callback();
    } finally {
        $scope->detach();
    }
}

function queuePropagationUpstream(string $traceId, int $flags, ?TraceState $traceState = null): ContextInterface
{
    return Span::wrap(SpanContext::createFromRemoteParent($traceId, QUEUE_PROPAGATION_UPSTREAM_SPAN_ID, $flags, $traceState))
        ->storeInContext(Context::getRoot());
}

/**
 * Runs the callback with the W3C baggage claiming the trace for a Langfuse root upstream.
 */
function queuePropagationClaimingTrace(string $traceId, Closure $callback): void
{
    $scope = Baggage::getBuilder()
        ->set(LangfuseSpanProcessor::TRACE_ID_BAGGAGE_KEY, $traceId)
        ->build()
        ->storeInContext(Context::getCurrent())
        ->activate();

    try {
        $callback();
    } finally {
        $scope->detach();
    }
}

/**
 * A job callback that traces a generation under a trace of the given name.
 */
function queuePropagationTracesGeneration(string $name): Closure
{
    return static function () use ($name): void {
        $trace = Langfuse::trace(new TraceBody(name: $name));
        $trace->generation(new GenerationBody(name: $name . '-generation'))->end();
        $trace->end();
    };
}

it('carries the dispatching span\'s traceparent, tracestate and baggage claim in the stored job payload', function () {
    $traceState = new TraceState('upstream=kept');

    queuePropagationUnderUpstream(QUEUE_PROPAGATION_KEPT_TRACE_ID, TraceFlags::SAMPLED, function () {
        Langfuse::observe('dispatcher', function (LangfuseSpan $dispatcher) {
            queuePropagationPush('carried');

            $carried = queuePropagationStoredPayload()['langfuse'] ?? [];

            expect($carried)->toMatchArray([
                'traceparent' => sprintf('00-%s-%s-01', $dispatcher->getTraceId(), $dispatcher->getId()),
                'tracestate' => 'upstream=kept',
                'baggage' => LangfuseSpanProcessor::TRACE_ID_BAGGAGE_KEY . '=' . $dispatcher->getTraceId(),
            ]);
        });
    }, $traceState);
});

it('traces a queued job under the span that dispatched it, claimed by the carried baggage so it is not an app root', function () {
    $dispatcherId = Langfuse::observe('dispatcher', function (LangfuseSpan $dispatcher) {
        queuePropagationPush('worker', queuePropagationTracesGeneration('worker'));

        return $dispatcher->getId();
    });

    queuePropagationWork();

    $dispatcher = OtlpWire::spans()[$dispatcherId];
    $workerRoot = OtlpWire::named('worker');
    $generation = OtlpWire::named('worker-generation');

    expect($workerRoot['traceId'])->toBe($dispatcher['traceId'])
        ->and($workerRoot['parentSpanId'])->toBe($dispatcher['spanId'])
        ->and($generation['traceId'])->toBe($dispatcher['traceId'])
        ->and($generation['parentSpanId'])->toBe($workerRoot['spanId'])
        ->and(OtlpWire::attributes($workerRoot))->not->toHaveKey(LangfuseSpanProcessor::APP_ROOT_ATTRIBUTE)
        ->and(OtlpWire::attributes($generation))->not->toHaveKey(LangfuseSpanProcessor::APP_ROOT_ATTRIBUTE);
});

it('carries the context to a handler queued by its class@method string, whose trace continues it', function () {
    RunsCallbackJob::$callbacks['handler'] = queuePropagationTracesGeneration('handler');

    $dispatcherId = Langfuse::observe('dispatcher', function (LangfuseSpan $dispatcher) {
        Queue::connection('database')->push(RunsCallbackHandler::class . '@handle', ['callback' => 'handler']);

        expect(queuePropagationStoredPayload()['langfuse']['traceparent'] ?? '')
            ->toStartWith(sprintf('00-%s-%s-', $dispatcher->getTraceId(), $dispatcher->getId()));

        return $dispatcher->getId();
    });

    queuePropagationWork();

    $dispatcher = OtlpWire::spans()[$dispatcherId];
    $handlerRoot = OtlpWire::named('handler');

    expect($handlerRoot['traceId'])->toBe($dispatcher['traceId'])
        ->and($handlerRoot['parentSpanId'])->toBe($dispatcher['spanId']);
});

it('keeps a claim the dispatching context\'s baggage already carries for its trace', function () {
    queuePropagationUnderUpstream(QUEUE_PROPAGATION_KEPT_TRACE_ID, TraceFlags::SAMPLED, function () {
        queuePropagationClaimingTrace(strtoupper(QUEUE_PROPAGATION_KEPT_TRACE_ID), function () {
            Langfuse::observe('dispatcher', fn() => queuePropagationPush('carried'));
        });
    });

    expect(queuePropagationStoredPayload()['langfuse']['baggage'])
        ->toBe(LangfuseSpanProcessor::TRACE_ID_BAGGAGE_KEY . '=' . strtoupper(QUEUE_PROPAGATION_KEPT_TRACE_ID));
});

// A claim for another trace is stale: forwarded as it is, the next service would mark a second app root for this trace.
it('replaces a claim the dispatching context\'s baggage carries for another trace with its own', function () {
    queuePropagationUnderUpstream(QUEUE_PROPAGATION_KEPT_TRACE_ID, TraceFlags::SAMPLED, function () {
        queuePropagationClaimingTrace(QUEUE_PROPAGATION_DROPPED_TRACE_ID, function () {
            Langfuse::observe('dispatcher', fn() => queuePropagationPush('carried'));
        });
    });

    expect(queuePropagationStoredPayload()['langfuse']['baggage'])
        ->toBe(LangfuseSpanProcessor::TRACE_ID_BAGGAGE_KEY . '=' . QUEUE_PROPAGATION_KEPT_TRACE_ID);
});

it('drops a claim for another trace from a job queued under a span Langfuse is not sent', function () {
    $host = (new TracerProviderBuilder())->addSpanProcessor(new SimpleSpanProcessor(new InMemoryExporter()))->build();
    $request = $host->getTracer('app')->spanBuilder('handle request')->startSpan();
    $scope = $request->activate();

    try {
        queuePropagationClaimingTrace(QUEUE_PROPAGATION_DROPPED_TRACE_ID, function () {
            queuePropagationPush('consumer', queuePropagationTracesGeneration('consumer'));
        });
    } finally {
        $scope->detach();
        $request->end();
    }

    expect(queuePropagationStoredPayload()['langfuse'])->not->toHaveKey('baggage');

    queuePropagationWork();

    expect(OtlpWire::attributes(OtlpWire::named('consumer')))->toHaveKey(LangfuseSpanProcessor::APP_ROOT_ATTRIBUTE);
});

it('claims nothing for a job queued under an application span Langfuse is not sent, so its root is an app root', function () {
    $host = (new TracerProviderBuilder())->addSpanProcessor(new SimpleSpanProcessor(new InMemoryExporter()))->build();
    $request = $host->getTracer('app')->spanBuilder('handle request')->startSpan();
    $scope = $request->activate();

    try {
        queuePropagationPush('consumer', queuePropagationTracesGeneration('consumer'));
    } finally {
        $scope->detach();
        $request->end();
    }

    $carried = queuePropagationStoredPayload()['langfuse'];

    expect($carried['traceparent'])->toStartWith(sprintf('00-%s-%s-', $request->getContext()->getTraceId(), $request->getContext()->getSpanId()))
        ->and($carried)->not->toHaveKey('baggage');

    queuePropagationWork();

    expect(OtlpWire::named('consumer')['traceId'])->toBe($request->getContext()->getTraceId())
        ->and(OtlpWire::attributes(OtlpWire::named('consumer')))->toHaveKey(LangfuseSpanProcessor::APP_ROOT_ATTRIBUTE);
});

it('claims nothing for a job queued under a gen_ai span of another tracer provider, which Langfuse is not sent', function () {
    $host = (new TracerProviderBuilder())->addSpanProcessor(new SimpleSpanProcessor(new InMemoryExporter()))->build();
    $chat = $host->getTracer('acme.llm')->spanBuilder('chat model')->startSpan();
    $chat->setAttribute('gen_ai.request.model', 'model-a');
    $scope = $chat->activate();

    try {
        queuePropagationPush('consumer');
    } finally {
        $scope->detach();
        $chat->end();
    }

    $carried = queuePropagationStoredPayload()['langfuse'];

    expect($carried['traceparent'])->toStartWith(sprintf('00-%s-%s-', $chat->getContext()->getTraceId(), $chat->getContext()->getSpanId()))
        ->and($carried)->not->toHaveKey('baggage');
});

it('claims nothing for a job queued under a span the application\'s sampler recorded but did not sample', function () {
    $host = (new TracerProviderBuilder())
        ->addSpanProcessor(Langfuse::spanProcessor())
        ->setSampler(new class () implements SamplerInterface {
            public function shouldSample(
                ContextInterface $parentContext,
                string $traceId,
                string $spanName,
                int $spanKind,
                AttributesInterface $attributes,
                array $links,
            ): SamplingResult {
                return new SamplingResult(SamplingResult::RECORD_ONLY);
            }

            public function getDescription(): string
            {
                return 'record only';
            }
        })
        ->build();
    Langfuse::useTracerProvider($host);

    Langfuse::observe('recorded only', fn() => queuePropagationPush('consumer'));

    $carried = queuePropagationStoredPayload()['langfuse'];

    expect($carried)->toHaveKey('traceparent')
        ->and($carried)->not->toHaveKey('baggage');
});

it('keeps or drops a queued job\'s spans together with the seeded trace that dispatched it', function (string $traceId, bool $kept) {
    queuePropagationConfigure($this->app, ['langfuse.tracing.sample_rate' => 0.5]);

    $producer = Langfuse::trace(new TraceBody(id: $traceId, name: 'producer'));
    Langfuse::setCurrentTrace($producer);
    queuePropagationPush('consumer', queuePropagationTracesGeneration('consumer'));
    $producer->end();

    queuePropagationWork();

    if (! $kept) {
        expect(OtlpWire::spans())->toBe([]);

        return;
    }

    expect(OtlpWire::named('consumer')['traceId'])->toBe($traceId)
        ->and(OtlpWire::named('consumer')['parentSpanId'])->toBe(OtlpWire::named('producer')['spanId'])
        ->and(OtlpWire::named('consumer-generation')['traceId'])->toBe($traceId);
})->with([
    'kept' => [QUEUE_PROPAGATION_KEPT_TRACE_ID, true],
    'dropped, though seeded under a sampled parent' => [QUEUE_PROPAGATION_DROPPED_TRACE_ID, false],
]);

it('decides a queued job\'s spans by the sample rate whatever upstream flag the job carries', function (string $traceId, int $flags, bool $kept) {
    queuePropagationConfigure($this->app, ['langfuse.tracing.sample_rate' => 0.5]);

    queuePropagationUnderUpstream($traceId, $flags, fn() => queuePropagationPush(
        'consumer',
        queuePropagationTracesGeneration('consumer'),
    ));

    expect(queuePropagationStoredPayload()['langfuse']['traceparent'])
        ->toBe(sprintf('00-%s-%s-%02x', $traceId, QUEUE_PROPAGATION_UPSTREAM_SPAN_ID, $flags));

    queuePropagationWork();

    expect(OtlpWire::names())->toEqualCanonicalizing($kept ? ['consumer', 'consumer-generation'] : []);
})->with([
    'sampled upstream, dropped by the rate' => [QUEUE_PROPAGATION_DROPPED_TRACE_ID, TraceFlags::SAMPLED, false],
    'not sampled upstream, kept by the rate' => [QUEUE_PROPAGATION_KEPT_TRACE_ID, TraceFlags::DEFAULT, true],
]);

it('lets the application\'s parent-based sampler follow the upstream flag across the queue', function (string $traceId, int $flags, bool $kept) {
    queuePropagationConfigure($this->app, ['langfuse.tracing.sample_rate' => 0.5]);

    Langfuse::useTracerProvider((new TracerProviderBuilder())
        ->addSpanProcessor(Langfuse::spanProcessor())
        ->setSampler(new ParentBased(new AlwaysOnSampler()))
        ->build());

    queuePropagationUnderUpstream($traceId, $flags, fn() => queuePropagationPush(
        'consumer',
        queuePropagationTracesGeneration('consumer'),
    ));

    queuePropagationWork();

    expect(OtlpWire::names())->toEqualCanonicalizing($kept ? ['consumer', 'consumer-generation'] : []);
})->with([
    'sampled upstream' => [QUEUE_PROPAGATION_DROPPED_TRACE_ID, TraceFlags::SAMPLED, true],
    'not sampled upstream' => [QUEUE_PROPAGATION_KEPT_TRACE_ID, TraceFlags::DEFAULT, false],
]);

it('carries the root of the live current trace, claimed for Langfuse, when no span is active', function () {
    $current = Langfuse::trace(new TraceBody(name: 'current'));
    Langfuse::setCurrentTrace($current);

    queuePropagationPush('consumer', queuePropagationTracesGeneration('consumer'));

    $carried = queuePropagationStoredPayload()['langfuse'];

    expect($carried['traceparent'])->toStartWith(sprintf('00-%s-%s-', $current->getId(), $current->getRootObservationId()))
        ->and($carried['baggage'])->toBe(LangfuseSpanProcessor::TRACE_ID_BAGGAGE_KEY . '=' . $current->getId());

    $current->end();
    queuePropagationWork();

    expect(OtlpWire::named('consumer')['traceId'])->toBe($current->getId())
        ->and(OtlpWire::named('consumer')['parentSpanId'])->toBe($current->getRootObservationId())
        ->and(OtlpWire::attributes(OtlpWire::named('consumer')))->not->toHaveKey(LangfuseSpanProcessor::APP_ROOT_ATTRIBUTE);
});

it('carries nothing once the current trace has ended', function () {
    $current = Langfuse::trace(new TraceBody(name: 'current'));
    Langfuse::setCurrentTrace($current);
    $current->end();

    queuePropagationPush('consumer');

    expect(queuePropagationStoredPayload())->not->toHaveKey('langfuse');
});

it('carries nothing and constructs no client when nothing is active and Langfuse is unused', function () {
    $constructions = 0;
    $this->app->resolving(LangfuseClientInterface::class, function () use (&$constructions): void {
        $constructions++;
    });

    queuePropagationPush('untraced');

    expect(queuePropagationStoredPayload())->not->toHaveKey('langfuse')
        ->and($constructions)->toBe(0);
});

it('carries nothing in the package\'s own export jobs', function (object $job) {
    Langfuse::observe('dispatcher', fn() => Queue::connection('database')->push($job));

    expect(queuePropagationStoredPayload())->not->toHaveKey('langfuse');
})->with([
    'spans' => fn() => new SendOtelBatchJob('{"resourceSpans":[]}', 0, 'default'),
    'scores' => fn() => new SendScoresBatchJob([], 'default'),
]);

it('runs an export job under no carried context, even one another hook disguised as an application job', function () {
    Queue::createPayloadUsing(static fn(?string $connection, ?string $queue, array $payload): array => [
        'displayName' => 'App\\Jobs\\ApplicationJob',
        'langfuse' => ['traceparent' => sprintf('00-%s-%s-01', QUEUE_PROPAGATION_KEPT_TRACE_ID, QUEUE_PROPAGATION_UPSTREAM_SPAN_ID)],
    ]);

    Queue::connection('database')->push(new SendOtelBatchJob('{"resourceSpans":[]}', 0, 'default'));

    $payload = queuePropagationStoredPayload();

    expect($payload['displayName'])->toBe('App\\Jobs\\ApplicationJob')
        ->and($payload['data']['commandName'])->toBe(SendOtelBatchJob::class)
        ->and($payload)->toHaveKey('langfuse');

    queuePropagationWork();

    expect($this->requestTraceIds->getArrayCopy())->toBe([SpanContext::getInvalid()->getTraceId()]);
});

it('carries the context into an application job whose display name mimics an export job', function () {
    $traceIdInJob = null;

    queuePropagationUnderUpstream(QUEUE_PROPAGATION_KEPT_TRACE_ID, TraceFlags::SAMPLED, function () use (&$traceIdInJob) {
        RunsCallbackJob::$callbacks['mimic'] = function () use (&$traceIdInJob): void {
            $traceIdInJob = Span::getCurrent()->getContext()->getTraceId();
        };

        Queue::connection('database')->push(new MimicsExportJob('mimic'));
    });

    expect(queuePropagationStoredPayload()['displayName'])->toBe(SendOtelBatchJob::class);

    queuePropagationWork();

    expect($traceIdInJob)->toBe(QUEUE_PROPAGATION_KEPT_TRACE_ID);
});

it('carries the context once per job however often the provider boots', function () {
    // A hook registered after the package's sees, and here replaces, what the
    // package's added; booting again must not register the package's after it.
    Queue::createPayloadUsing(static fn(?string $connection, ?string $queue, array $payload): array => [
        'langfuse' => ['traceparent' => 'replaced by a later hook', 'seen' => $payload['langfuse']['traceparent'] ?? null],
    ]);

    $this->app->getProvider(LangfuseServiceProvider::class)->boot();

    queuePropagationUnderUpstream(QUEUE_PROPAGATION_KEPT_TRACE_ID, TraceFlags::SAMPLED, fn() => queuePropagationPush('once'));

    expect(queuePropagationStoredPayload()['langfuse'])->toBe([
        'traceparent' => 'replaced by a later hook',
        'seen' => sprintf('00-%s-%s-01', QUEUE_PROPAGATION_KEPT_TRACE_ID, QUEUE_PROPAGATION_UPSTREAM_SPAN_ID),
    ]);

    // Attached once, the carried context is detached once: the test ends on the root context.
    queuePropagationWork();
});

it('carries the context in each application booted in the process', function () {
    queuePropagationUnderUpstream(QUEUE_PROPAGATION_KEPT_TRACE_ID, TraceFlags::SAMPLED, fn() => queuePropagationPush('first'));

    expect(queuePropagationStoredPayload()['langfuse']['traceparent'])
        ->toBe(sprintf('00-%s-%s-01', QUEUE_PROPAGATION_KEPT_TRACE_ID, QUEUE_PROPAGATION_UPSTREAM_SPAN_ID));

    // What Laravel's test teardown does before the next application boots.
    Queue::createPayloadUsing(null);
    $this->refreshApplication();
    queuePropagationConfigure($this->app);
    $this->loadLaravelMigrations();

    queuePropagationUnderUpstream(QUEUE_PROPAGATION_DROPPED_TRACE_ID, TraceFlags::SAMPLED, fn() => queuePropagationPush('second'));

    expect(queuePropagationStoredPayload()['langfuse']['traceparent'])
        ->toBe(sprintf('00-%s-%s-01', QUEUE_PROPAGATION_DROPPED_TRACE_ID, QUEUE_PROPAGATION_UPSTREAM_SPAN_ID));
});

it('runs a SyncJob in its caller\'s context and leaves the caller\'s observation open', function () {
    Langfuse::observe('caller', function (LangfuseSpan $caller) {
        $callerContext = Context::getCurrent();
        $contextInJob = null;
        RunsCallbackJob::$callbacks['sync'] = function () use (&$contextInJob): void {
            $contextInJob = Context::getCurrent();
        };

        Bus::dispatchSync(new RunsCallbackJob('sync'));

        expect($contextInJob)->toBe($callerContext)
            ->and($caller->hasEnded())->toBeFalse();
    });
});

it('returns the worker to the context it entered the attempt with', function (bool $throws) {
    $traceIdInJob = null;

    $dispatcherTraceId = Langfuse::observe('dispatcher', function (LangfuseSpan $dispatcher) use (&$traceIdInJob, $throws) {
        queuePropagationPush('attempt', function () use (&$traceIdInJob, $throws): void {
            $traceIdInJob = Span::getCurrent()->getContext()->getTraceId();

            if ($throws) {
                throw new RuntimeException('The attempt failed.');
            }
        });

        return $dispatcher->getTraceId();
    });

    $entering = Baggage::getBuilder()->set('entering', 'worker')->build()->storeInContext(Context::getRoot());
    $scope = $entering->activate();

    try {
        queuePropagationWork();

        expect(Context::getCurrent())->toBe($entering)
            ->and($traceIdInJob)->toBe($dispatcherTraceId);
    } finally {
        $scope->detach();
    }
})->with([
    'completed' => false,
    'failed' => true,
]);

it('carries nothing while the OpenTelemetry SDK is disabled, though a current trace is open', function () {
    putenv('OTEL_SDK_DISABLED=true');

    try {
        queuePropagationConfigure($this->app);

        $current = Langfuse::trace(new TraceBody(name: 'current'));
        Langfuse::setCurrentTrace($current);

        queuePropagationPush('consumer');

        expect(queuePropagationStoredPayload())->not->toHaveKey('langfuse');
    } finally {
        putenv('OTEL_SDK_DISABLED');
    }
});

it('carries nothing while Langfuse is disabled, though an application span is active', function () {
    queuePropagationConfigure($this->app, ['langfuse.enabled' => false]);

    $host = (new TracerProviderBuilder())->addSpanProcessor(new SimpleSpanProcessor(new InMemoryExporter()))->build();
    $request = $host->getTracer('app')->spanBuilder('handle request')->startSpan();
    $scope = $request->activate();

    try {
        queuePropagationPush('consumer');
    } finally {
        $scope->detach();
        $request->end();
    }

    expect(queuePropagationStoredPayload())->not->toHaveKey('langfuse');
});

it('leaves the worker\'s own span current for a job whose carried context it does not attach', function (array $config, array $carrier) {
    queuePropagationConfigure($this->app, $config);

    Queue::createPayloadUsing(static fn(): array => ['langfuse' => $carrier]);
    queuePropagationPush('consumer', static function (): void {
        Span::getCurrent()->setAttribute('job.attribute', 'written in the job');
    });

    $exporter = new InMemoryExporter();
    $host = (new TracerProviderBuilder())->addSpanProcessor(new SimpleSpanProcessor($exporter))->build();
    $consumer = $host->getTracer('app')->spanBuilder('consume job')->startSpan();
    $scope = $consumer->activate();

    try {
        queuePropagationWork();
    } finally {
        $scope->detach();
        $consumer->end();
    }

    expect($exporter->getSpans())->toHaveCount(1)
        ->and($exporter->getSpans()[0]->getAttributes()->get('job.attribute'))->toBe('written in the job');
})->with([
    'an empty carrier' => [[], []],
    'a carrier without a valid traceparent' => [[], ['traceparent' => 'not a traceparent', 'baggage' => 'key=value']],
    'a valid carrier while Langfuse is disabled' => [
        ['langfuse.enabled' => false],
        ['traceparent' => sprintf('00-%s-%s-01', QUEUE_PROPAGATION_KEPT_TRACE_ID, QUEUE_PROPAGATION_UPSTREAM_SPAN_ID)],
    ],
]);
