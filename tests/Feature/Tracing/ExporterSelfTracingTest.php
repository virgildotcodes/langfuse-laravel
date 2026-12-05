<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProviderBuilder;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;
use Psr\Http\Message\RequestInterface;
use Tests\Support\LangfuseTestState;
use Tests\Support\OtlpWire;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Jobs\SendOtelBatchJob;
use VirgilDotCodes\Langfuse\Jobs\SendScoresBatchJob;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\Projects\ProjectServices;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;

/*
 * Issue #33: an app that exports its HTTP client's instrumentation scope to
 * Langfuse must not get a span for every request the package itself makes to
 * Langfuse - each would join the next batch, whose delivery makes another.
 */

const SELF_TRACING_HOST = 'self.langfuse.test';
const SELF_TRACING_HTTP_SCOPE = 'acme.http';
const SELF_TRACING_OTLP_DELIVERY = 'POST ' . SELF_TRACING_HOST . '/api/public/otel/v1/traces';
const SELF_TRACING_SCORE_DELIVERY = 'POST ' . SELF_TRACING_HOST . '/api/public/scores';
const SELF_TRACING_APP_REQUEST = 'POST api.example.test/orders';
const SELF_TRACING_TRACE_ID = 'abcdefabcdefabcdefabcdefabcdefab';

beforeEach(function () {
    config([
        'langfuse.public_key' => 'pk-self',
        'langfuse.secret_key' => 'sk-self',
        'langfuse.base_url' => 'https://' . SELF_TRACING_HOST,
        'langfuse.enabled' => true,
        'langfuse.flush_at' => 1,
        'langfuse.queue' => null,
        'langfuse.tracing.export_scope_prefixes' => SELF_TRACING_HTTP_SCOPE,
    ]);

    // How each OTLP delivery is answered, in order; a 200 once they run out.
    $this->otlpAnswers = [];
    Http::fake(function (Request $request) {
        if (str_ends_with($request->url(), '/api/public/otel/v1/traces') && $this->otlpAnswers !== []) {
            return array_shift($this->otlpAnswers)($request);
        }

        return Http::response('', str_ends_with($request->url(), '/api/public/scores') ? 202 : 200);
    });

    $this->apm = new InMemoryExporter();
});

/**
 * The tracing owner rebuilt from the current config, the host's provider feeding
 * its APM and Langfuse, and the host's HTTP client instrumentation: a span from
 * the HTTP scope around every request the Laravel Http client sends, as an
 * OpenTelemetry Guzzle/PSR-18 instrumentation would record it.
 */
function selfTracingHost(): LangfuseTracing
{
    LangfuseTestState::freshConfig(app());
    Langfuse::clearResolvedInstances();

    $tracing = new LangfuseTracing(
        container: app(),
        config: app(LangfuseConfig::class),
        registerShutdown: static function (): void {},
    );
    app()->instance(LangfuseTracing::class, $tracing);

    $host = (new TracerProviderBuilder())
        ->addSpanProcessor(new SimpleSpanProcessor(test()->apm))
        ->addSpanProcessor(Langfuse::spanProcessor())
        ->build();
    Langfuse::useTracerProvider($host);

    Http::globalMiddleware(selfTracingHttpInstrumentation($host));

    return $tracing;
}

function selfTracingHttpInstrumentation(TracerProviderInterface $host): Closure
{
    return fn(callable $handler): Closure => function (RequestInterface $request, array $options) use ($handler, $host) {
        $span = $host->getTracer(SELF_TRACING_HTTP_SCOPE)
            ->spanBuilder($request->getMethod() . ' ' . $request->getUri()->getHost() . $request->getUri()->getPath())
            ->startSpan();

        try {
            $promise = $handler($request, $options);
        } catch (Throwable $throwable) {
            $span->end();

            throw $throwable;
        }

        return $promise->then(
            function ($response) use ($span) {
                $span->end();

                return $response;
            },
            function ($reason) use ($span) {
                $span->end();

                throw $reason;
            },
        );
    };
}

/**
 * @return list<string>
 */
function selfTracingApmNames(): array
{
    return array_map(fn(SpanDataInterface $span): string => $span->getName(), test()->apm->getSpans());
}

function selfTracingAppRequest(): void
{
    Http::post('https://api.example.test/orders', ['id' => 1]);
}

it('keeps a synchronous span delivery out of the spans it sends, and does not loop', function () {
    $tracing = selfTracingHost();

    selfTracingAppRequest();
    $tracing->forceFlush();
    $requests = OtlpWire::requestCount();
    $tracing->forceFlush();

    expect(OtlpWire::names())->toBe([SELF_TRACING_APP_REQUEST])
        ->and($requests)->toBe(1)
        ->and(OtlpWire::requestCount())->toBe(1)
        ->and(selfTracingApmNames())->toBe([SELF_TRACING_APP_REQUEST, SELF_TRACING_OTLP_DELIVERY]);
});

it('keeps a queued span delivery handled by the worker out of Langfuse', function () {
    config(['langfuse.queue' => 'langfuse-export']);
    Queue::fake();
    $tracing = selfTracingHost();

    (new SendOtelBatchJob('{"resourceSpans":[]}', 1, 'default'))->handle(app(ProjectServices::class));
    $tracing->forceFlush();

    expect(OtlpWire::requestCount())->toBe(1)
        ->and(selfTracingApmNames())->toBe([SELF_TRACING_OTLP_DELIVERY]);
    Queue::assertNotPushed(SendOtelBatchJob::class);
});

it('keeps a synchronous score delivery out of Langfuse', function () {
    $tracing = selfTracingHost();

    Langfuse::score(new ScoreBody(name: 'quality', traceId: SELF_TRACING_TRACE_ID, value: 1.0));
    Langfuse::flush();
    $tracing->forceFlush();

    expect(OtlpWire::requestCount())->toBe(0)
        ->and(selfTracingApmNames())->toBe([SELF_TRACING_SCORE_DELIVERY]);
});

it('keeps a queued score delivery handled by the worker out of Langfuse', function () {
    config(['langfuse.queue' => 'langfuse-export']);
    Queue::fake();
    $tracing = selfTracingHost();

    $score = '{"name":"quality","traceId":"' . SELF_TRACING_TRACE_ID . '","value":1}';
    (new SendScoresBatchJob([$score], 'default'))->handle(app(ProjectServices::class));
    $tracing->forceFlush();

    expect(selfTracingApmNames())->toBe([SELF_TRACING_SCORE_DELIVERY]);
    Queue::assertNotPushed(SendOtelBatchJob::class);
});

it('still exports application requests after a delivery that failed', function (Closure $failure) {
    $this->otlpAnswers = [$failure];
    $tracing = selfTracingHost();

    selfTracingAppRequest();
    selfTracingAppRequest();
    $tracing->forceFlush();

    $delivered = array_map(OtlpWire::spansOf(...), OtlpWire::bodies());

    expect($delivered)->toHaveCount(2)
        ->and(array_column($delivered[1], 'name'))->toBe([SELF_TRACING_APP_REQUEST])
        ->and(selfTracingApmNames())->toBe([
            SELF_TRACING_APP_REQUEST,
            SELF_TRACING_OTLP_DELIVERY,
            SELF_TRACING_APP_REQUEST,
            SELF_TRACING_OTLP_DELIVERY,
        ]);
})->with([
    'a 503' => fn() => fn(Request $request) => Http::response('', 503),
    'a connection error' => fn() => fn(Request $request) => Http::failedConnection()($request),
]);
