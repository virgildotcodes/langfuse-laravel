<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProviderBuilder;
use Tests\Fixtures\Queue\RunsCallbackJob;
use Tests\Support\LangfuseTestState;
use Tests\Support\OtlpWire;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Http\Middleware\LangfuseMiddleware;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\Objects\LangfuseSpan;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseTrace;
use VirgilDotCodes\Langfuse\Tracing\LangfuseSpanProcessor;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;

const MIDDLEWARE_UPSTREAM_TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
const MIDDLEWARE_UPSTREAM_SPAN_ID = '00f067aa0ba902b7';
const MIDDLEWARE_UPSTREAM_TRACEPARENT = '00-' . MIDDLEWARE_UPSTREAM_TRACE_ID . '-' . MIDDLEWARE_UPSTREAM_SPAN_ID . '-01';

afterEach(function () {
    RunsCallbackJob::$callbacks = [];
});

it('creates a trace for the request', function () {
    $fake = Langfuse::fake();

    $middleware = app(LangfuseMiddleware::class);
    $request = Request::create('/api/chat', 'POST');

    $middleware->handle($request, fn() => new Response('OK'));

    $fake->assertTraceCreated('POST api/chat');
});

it('uses route name when available', function () {
    $fake = Langfuse::fake();

    $middleware = app(LangfuseMiddleware::class);
    $request = Request::create('/api/chat', 'POST');

    $route = new \Illuminate\Routing\Route('POST', '/api/chat', fn() => 'ok');
    $route->name('api.chat');
    $request->setRouteResolver(fn() => $route);

    $middleware->handle($request, fn() => new Response('OK'));

    $fake->assertTraceCreated('api.chat');
});

it('sets current trace on the client', function () {
    $fake = Langfuse::fake();

    $middleware = app(LangfuseMiddleware::class);
    $request = Request::create('/test', 'GET');

    $middleware->handle($request, fn() => new Response('OK'));

    expect($fake->currentTrace())->not->toBeInstanceOf(NullLangfuseTrace::class);
});

it('skips trace creation when disabled', function () {
    config(['langfuse.enabled' => false]);

    $this->app->forgetScopedInstances();
    LangfuseTestState::freshConfig($this->app);

    $middleware = app(LangfuseMiddleware::class);
    $request = Request::create('/test', 'GET');

    $response = $middleware->handle($request, fn() => new Response('OK'));

    expect($response->getStatusCode())->toBe(200);
});

it('passes response through unchanged', function () {
    Langfuse::fake();

    $middleware = app(LangfuseMiddleware::class);
    $request = Request::create('/test', 'GET');
    $expectedResponse = new Response('Hello World', 200);

    $response = $middleware->handle($request, fn() => $expectedResponse);

    expect($response)->toBe($expectedResponse);
});

it('includes metadata in trace', function () {
    $fake = Langfuse::fake();

    $middleware = app(LangfuseMiddleware::class);
    $request = Request::create('/api/chat', 'POST');

    $middleware->handle($request, fn() => new Response('OK'));

    $metadata = $fake->observations()[0]->metadata();

    expect($metadata)->toHaveKey('method')
        ->and($metadata['method'])->toBe('POST')
        ->and($metadata)->toHaveKey('source')
        ->and($metadata['source'])->toBe('langfuse-middleware');
});

it('ends the root observation once the response is ready', function () {
    $fake = Langfuse::fake();

    $middleware = app(LangfuseMiddleware::class);
    $request = Request::create('/api/chat', 'POST');

    $middleware->handle($request, fn() => new Response('OK', 201));

    $fake->assertTraceEnded('POST api/chat');

    expect($fake->observations())->toHaveCount(1)
        ->and($fake->observations()[0]->isRoot())->toBeTrue()
        ->and($fake->observations()[0]->output())->toBe('{"status":201}');
});

/**
 * Configures the real client for a freshly started process and fakes the
 * Langfuse endpoint, so what the middleware traced can be read off the wire.
 */
function middlewareConfigure(Application $app): void
{
    config([
        'langfuse.public_key' => 'pk-middleware',
        'langfuse.secret_key' => 'sk-middleware',
        'langfuse.base_url' => 'https://middleware.langfuse.com',
        'langfuse.enabled' => true,
        'langfuse.flush_at' => 100,
        'langfuse.queue' => null,
    ]);

    LangfuseTestState::freshConfig($app);

    $app->instance(LangfuseTracing::class, new LangfuseTracing(
        container: $app,
        config: $app->make(LangfuseConfig::class),
        registerShutdown: static function (callable $shutdown): void {},
    ));

    Http::fake(['middleware.langfuse.com/*' => Http::response([])]);
}

/**
 * Handles one request through the middleware and ends the unit of work the
 * way the application does once the response is sent.
 *
 * @param array<string, string> $headers
 */
function middlewareRequest(Application $app, array $headers = [], ?Closure $route = null): void
{
    $request = Request::create('/api/chat', 'POST');
    $request->headers->add($headers);

    try {
        app(LangfuseMiddleware::class)->handle($request, $route ?? fn() => new Response('OK'));
    } finally {
        $app->terminate();
    }
}

it('continues the trace of a valid incoming traceparent as an app root', function () {
    middlewareConfigure($this->app);

    middlewareRequest($this->app, ['traceparent' => MIDDLEWARE_UPSTREAM_TRACEPARENT]);

    $root = OtlpWire::named('POST api/chat');

    expect($root['traceId'])->toBe(MIDDLEWARE_UPSTREAM_TRACE_ID)
        ->and($root['parentSpanId'])->toBe(MIDDLEWARE_UPSTREAM_SPAN_ID)
        ->and(OtlpWire::attributes($root))->toHaveKey(LangfuseSpanProcessor::APP_ROOT_ATTRIBUTE);
});

it('does not mark the root as an app root when the caller\'s baggage already claims the trace', function () {
    middlewareConfigure($this->app);

    middlewareRequest($this->app, [
        'traceparent' => MIDDLEWARE_UPSTREAM_TRACEPARENT,
        'baggage' => LangfuseSpanProcessor::TRACE_ID_BAGGAGE_KEY . '=' . MIDDLEWARE_UPSTREAM_TRACE_ID,
    ]);

    $root = OtlpWire::named('POST api/chat');

    expect($root['traceId'])->toBe(MIDDLEWARE_UPSTREAM_TRACE_ID)
        ->and(OtlpWire::attributes($root))->not->toHaveKey(LangfuseSpanProcessor::APP_ROOT_ATTRIBUTE);
});

it('combines tracestate and baggage headers sent as several lines', function () {
    middlewareConfigure($this->app);

    middlewareRequest($this->app, [
        'traceparent' => MIDDLEWARE_UPSTREAM_TRACEPARENT,
        'tracestate' => ['vendora=first', 'vendorb=second'],
        'baggage' => ['tenant=acme', LangfuseSpanProcessor::TRACE_ID_BAGGAGE_KEY . '=' . MIDDLEWARE_UPSTREAM_TRACE_ID],
    ]);

    $root = OtlpWire::named('POST api/chat');

    expect($root['traceId'])->toBe(MIDDLEWARE_UPSTREAM_TRACE_ID)
        ->and($root['traceState'] ?? '')->toBe('vendora=first,vendorb=second')
        ->and(OtlpWire::attributes($root))->not->toHaveKey(LangfuseSpanProcessor::APP_ROOT_ATTRIBUTE);
});

it('nests the root under the application\'s own server span instead of the incoming headers', function () {
    middlewareConfigure($this->app);

    $host = (new TracerProviderBuilder())->addSpanProcessor(new SimpleSpanProcessor(new InMemoryExporter()))->build();
    $server = $host->getTracer('host-http')->spanBuilder('POST /api/chat')->setSpanKind(SpanKind::KIND_SERVER)->startSpan();
    $scope = $server->activate();

    try {
        middlewareRequest($this->app, ['traceparent' => MIDDLEWARE_UPSTREAM_TRACEPARENT]);
    } finally {
        $scope->detach();
        $server->end();
    }

    $root = OtlpWire::named('POST api/chat');

    expect($root['traceId'])->toBe($server->getContext()->getTraceId())
        ->and($root['traceId'])->not->toBe(MIDDLEWARE_UPSTREAM_TRACE_ID)
        ->and($root['parentSpanId'])->toBe($server->getContext()->getSpanId());
});

/**
 * An APM with its own tracer provider, which Langfuse is not given: its server
 * span is active while the request is handled through the middleware.
 *
 * @param Closure(TracerInterface): Response $route
 * @return array{SpanInterface, InMemoryExporter}
 */
function middlewareRequestUnderApm(Application $app, Closure $route, bool $langfuseProcessor = false): array
{
    $apm = new InMemoryExporter();
    $builder = (new TracerProviderBuilder())->addSpanProcessor(new SimpleSpanProcessor($apm));

    if ($langfuseProcessor) {
        $builder->addSpanProcessor(Langfuse::spanProcessor());
    }

    $provider = $builder->build();

    if ($langfuseProcessor) {
        Langfuse::useTracerProvider($provider);
    }

    $tracer = $provider->getTracer('apm');
    $server = $tracer->spanBuilder('POST /api/chat')->setSpanKind(SpanKind::KIND_SERVER)->startSpan();
    $scope = $server->activate();

    try {
        middlewareRequest($app, [], fn() => $route($tracer));
    } finally {
        $scope->detach();
        $server->end();
    }

    return [$server, $apm];
}

function middlewareApmSpan(InMemoryExporter $apm, string $name): SpanDataInterface
{
    foreach ($apm->getSpans() as $span) {
        if ($span->getName() === $name) {
            return $span;
        }
    }

    throw new RuntimeException("The APM recorded no span named {$name}.");
}

it('leaves the server span of an APM with its own provider active, while the root still nests under it', function () {
    middlewareConfigure($this->app);
    Http::fake(['downstream.test/*' => Http::response('answered')]);

    $current = null;

    [$server, $apm] = middlewareRequestUnderApm($this->app, function (TracerInterface $tracer) use (&$current): Response {
        $tracer->spanBuilder('apm query')->startSpan()->end();
        $current = Langfuse::currentTrace();
        Langfuse::observe('lookup', fn() => null);
        Http::withLangfuseTracing()->get('https://downstream.test/answers');

        return new Response('OK');
    });

    $root = OtlpWire::named('POST api/chat');
    $sent = Http::recorded(fn(ClientRequest $request) => str_starts_with($request->url(), 'https://downstream.test/'));

    expect(middlewareApmSpan($apm, 'apm query')->getParentSpanId())->toBe($server->getContext()->getSpanId())
        ->and($root['traceId'])->toBe($server->getContext()->getTraceId())
        ->and($root['parentSpanId'])->toBe($server->getContext()->getSpanId())
        ->and($current?->getRootObservationId())->toBe($root['spanId'])
        ->and(array_column(array_filter(OtlpWire::spans(), fn(array $span): bool => $span['name'] === 'lookup'), 'parentSpanId'))
        ->toContain($server->getContext()->getSpanId())
        ->and($sent[0][0]->header('baggage'))->toBe([LangfuseSpanProcessor::TRACE_ID_BAGGAGE_KEY . '=' . $root['traceId']]);
});

it('leaves the server span of an APM with its own provider active when the sample rate leaves the root out', function () {
    config(['langfuse.tracing.sample_rate' => 0.0]);
    middlewareConfigure($this->app);

    [$server, $apm] = middlewareRequestUnderApm($this->app, function (TracerInterface $tracer): Response {
        $tracer->spanBuilder('apm query')->startSpan()->end();

        return new Response('OK');
    });

    expect(middlewareApmSpan($apm, 'apm query')->getParentSpanId())->toBe($server->getContext()->getSpanId())
        ->and(OtlpWire::requestCount())->toBe(0);
});

it('nests the application\'s spans under the root when Langfuse traces through the application\'s provider', function () {
    middlewareConfigure($this->app);

    [, $apm] = middlewareRequestUnderApm($this->app, function (TracerInterface $tracer): Response {
        $tracer->spanBuilder('apm query')->startSpan()->end();

        return new Response('OK');
    }, langfuseProcessor: true);

    expect(middlewareApmSpan($apm, 'apm query')->getParentSpanId())->toBe(OtlpWire::named('POST api/chat')['spanId']);
});

it('continues the incoming traceparent under an active span of the application that is not a server span', function () {
    middlewareConfigure($this->app);

    $host = (new TracerProviderBuilder())->addSpanProcessor(new SimpleSpanProcessor(new InMemoryExporter()))->build();
    $worker = $host->getTracer('host-worker')->spanBuilder('worker loop')->setSpanKind(SpanKind::KIND_INTERNAL)->startSpan();
    $scope = $worker->activate();

    try {
        middlewareRequest($this->app, ['traceparent' => MIDDLEWARE_UPSTREAM_TRACEPARENT]);
    } finally {
        $scope->detach();
        $worker->end();
    }

    $root = OtlpWire::named('POST api/chat');

    expect($root['traceId'])->toBe(MIDDLEWARE_UPSTREAM_TRACE_ID)
        ->and($root['traceId'])->not->toBe($worker->getContext()->getTraceId())
        ->and($root['parentSpanId'])->toBe(MIDDLEWARE_UPSTREAM_SPAN_ID);
});

it('starts a fresh trace for a malformed traceparent after a request that continued one', function () {
    middlewareConfigure($this->app);

    middlewareRequest($this->app, ['traceparent' => MIDDLEWARE_UPSTREAM_TRACEPARENT]);
    LangfuseTestState::newUnitOfWork($this->app);
    middlewareRequest($this->app, [
        'traceparent' => '00-not-a-trace-id-01',
        'tracestate' => 'upstream=kept',
    ]);

    $roots = array_values(OtlpWire::spans());

    expect($roots)->toHaveCount(2)
        ->and($roots[0]['traceId'])->toBe(MIDDLEWARE_UPSTREAM_TRACE_ID)
        ->and($roots[1]['traceId'])->not->toBe(MIDDLEWARE_UPSTREAM_TRACE_ID)
        ->and($roots[1]['parentSpanId'] ?? '')->toBe('')
        ->and($roots[1]['traceState'] ?? '')->toBe('');
});

it('exports a request whose caller did not sample it, at a sample rate of 1', function () {
    middlewareConfigure($this->app);

    middlewareRequest($this->app, [
        'traceparent' => sprintf('00-%s-%s-00', MIDDLEWARE_UPSTREAM_TRACE_ID, MIDDLEWARE_UPSTREAM_SPAN_ID),
    ]);

    expect(OtlpWire::named('POST api/chat')['traceId'])->toBe(MIDDLEWARE_UPSTREAM_TRACE_ID);
});

it('ends the root as an ERROR and restores the context when the route throws', function () {
    middlewareConfigure($this->app);

    expect(fn() => middlewareRequest(
        $this->app,
        ['traceparent' => MIDDLEWARE_UPSTREAM_TRACEPARENT],
        fn() => throw new RuntimeException('The route failed'),
    ))->toThrow(RuntimeException::class, 'The route failed');

    expect(Context::getCurrent())->toBe(Context::getRoot())
        ->and(OtlpWire::attributes(OtlpWire::named('POST api/chat')))->toMatchArray([
            'langfuse.observation.level' => 'ERROR',
            'langfuse.observation.status_message' => 'The route failed',
        ]);
});

it('sends the active observation\'s trace context with outgoing requests made with Langfuse tracing', function () {
    middlewareConfigure($this->app);
    Http::fake(['downstream.test/*' => Http::response('answered')]);

    $call = null;

    middlewareRequest($this->app, ['traceparent' => MIDDLEWARE_UPSTREAM_TRACEPARENT], function () use (&$call) {
        return Langfuse::observe('call downstream', function (LangfuseSpan $span) use (&$call) {
            $call = $span;
            Http::withLangfuseTracing()->get('https://downstream.test/answers');

            return new Response('OK');
        });
    });

    $sent = Http::recorded(fn(ClientRequest $request) => str_starts_with($request->url(), 'https://downstream.test/'));

    expect($sent)->toHaveCount(1)
        ->and($sent[0][0]->header('traceparent'))->toBe([sprintf('00-%s-%s-01', MIDDLEWARE_UPSTREAM_TRACE_ID, $call->getId())])
        ->and($sent[0][0]->header('baggage'))->toBe([LangfuseSpanProcessor::TRACE_ID_BAGGAGE_KEY . '=' . MIDDLEWARE_UPSTREAM_TRACE_ID]);
});

it('replaces the trace context headers a request already had with the active observation\'s', function () {
    middlewareConfigure($this->app);
    Http::fake(['downstream.test/*' => Http::response('answered')]);

    $call = Langfuse::observe('call downstream', function (LangfuseSpan $span) {
        Http::withHeaders([
            'traceparent' => '00-' . str_repeat('1', 32) . '-' . str_repeat('2', 16) . '-01',
            'tracestate' => 'stale=1',
            'baggage' => 'stale=1',
            'x-kept' => 'yes',
        ])->withLangfuseTracing()->get('https://downstream.test/answers');

        return $span;
    });

    $sent = Http::recorded(fn(ClientRequest $request) => str_starts_with($request->url(), 'https://downstream.test/'));
    $request = $sent[0][0];

    expect($request->header('traceparent'))->toHaveCount(1)
        ->and($request->header('traceparent')[0])->toStartWith(sprintf('00-%s-%s-', $call->getTraceId(), $call->getId()))
        ->and($request->hasHeader('tracestate'))->toBeFalse()
        ->and($request->header('baggage'))->toBe([LangfuseSpanProcessor::TRACE_ID_BAGGAGE_KEY . '=' . $call->getTraceId()])
        ->and($request->header('x-kept'))->toBe(['yes']);
});

it('claims no trace in outgoing requests from a request its sample rate leaves out of Langfuse', function () {
    config(['langfuse.tracing.sample_rate' => 0.0]);
    middlewareConfigure($this->app);
    Http::fake(['downstream.test/*' => Http::response('answered')]);

    middlewareRequest($this->app, ['traceparent' => MIDDLEWARE_UPSTREAM_TRACEPARENT], function () {
        Http::withLangfuseTracing()->get('https://downstream.test/answers');

        return new Response('OK');
    });

    $sent = Http::recorded(fn(ClientRequest $request) => str_starts_with($request->url(), 'https://downstream.test/'));

    expect($sent)->toHaveCount(1)
        ->and($sent[0][0]->header('traceparent'))->toHaveCount(1)
        ->and(implode(',', $sent[0][0]->header('baggage')))->not->toContain(LangfuseSpanProcessor::TRACE_ID_BAGGAGE_KEY)
        ->and(OtlpWire::requestCount())->toBe(0);
});

it('claims the trace for Langfuse in outgoing requests made inside an observation outside any request', function () {
    middlewareConfigure($this->app);
    Http::fake(['downstream.test/*' => Http::response('answered')]);

    $traceId = Langfuse::observe('call downstream', function (LangfuseSpan $span) {
        Http::withLangfuseTracing()->get('https://downstream.test/answers');

        return $span->getTraceId();
    });

    $sent = Http::recorded(fn(ClientRequest $request) => str_starts_with($request->url(), 'https://downstream.test/'));

    expect($sent)->toHaveCount(1)
        ->and($sent[0][0]->header('baggage'))->toBe([LangfuseSpanProcessor::TRACE_ID_BAGGAGE_KEY . '=' . $traceId]);
});

it('traces a job queued by the request in the request\'s trace', function () {
    middlewareConfigure($this->app);
    $this->loadLaravelMigrations();

    RunsCallbackJob::$callbacks['job'] = static function (): void {
        $trace = Langfuse::trace(new TraceBody(name: 'job'));
        $trace->generation(new GenerationBody(name: 'job-generation'))->end();
        $trace->end();
    };

    middlewareRequest($this->app, ['traceparent' => MIDDLEWARE_UPSTREAM_TRACEPARENT], function () {
        Queue::connection('database')->push(new RunsCallbackJob('job'));

        return new Response('Queued');
    });

    LangfuseTestState::newUnitOfWork($this->app);

    /** @var Worker $worker */
    $worker = app('queue.worker');
    $worker->runNextJob('database', 'default', new WorkerOptions());

    $root = OtlpWire::named('POST api/chat');
    $job = OtlpWire::named('job');

    expect(OtlpWire::named('job-generation')['traceId'])->toBe(MIDDLEWARE_UPSTREAM_TRACE_ID)
        ->and($job['traceId'])->toBe(MIDDLEWARE_UPSTREAM_TRACE_ID)
        ->and($job['parentSpanId'])->toBe($root['spanId'])
        ->and(OtlpWire::attributes($job))->not->toHaveKey(LangfuseSpanProcessor::APP_ROOT_ATTRIBUTE);
});
