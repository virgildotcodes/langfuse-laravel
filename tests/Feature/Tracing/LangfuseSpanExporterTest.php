<?php

declare(strict_types=1);

use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use OpenTelemetry\API\Trace\SpanContextInterface;
use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use OpenTelemetry\SDK\Common\Instrumentation\InstrumentationScopeInterface;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use OpenTelemetry\SDK\Trace\StatusDataInterface;
use OpenTelemetry\SDK\Trace\TracerProviderBuilder;
use Tests\Support\LangfuseTestState;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Jobs\SendOtelBatchJob;
use VirgilDotCodes\Langfuse\Jobs\SendScoresBatchJob;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\LangfuseServiceProvider;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;

const SPAN_EXPORT_URL = 'https://exporter.langfuse.com/api/public/otel/v1/traces';
const SPAN_EXPORT_FAKE = 'exporter.langfuse.com/api/public/otel/v1/traces';
const SPAN_EXPORT_QUEUE = 'langfuse-traces';

/**
 * Escapes in the SDK's JSON and again in the queued job's JSON string.
 */
const ESCAPE_HEAVY = '"\\/"\\/"\\/"\\/é';

beforeEach(function () {
    config([
        'langfuse.public_key' => 'pk-exporter',
        'langfuse.secret_key' => 'sk-exporter',
        'langfuse.base_url' => 'https://exporter.langfuse.com',
        'langfuse.enabled' => true,
        'langfuse.flush_at' => 100,
        'langfuse.queue' => null,
    ]);

    spanExportTracing();
});

afterEach(function () {
    // A hook another package installed must not reach the next test.
    Queue::createPayloadUsing(null);
});

/**
 * The tracing owner built from the current config, exporting through the real
 * Langfuse exporter binding; its shutdown is not registered for the end of the
 * test process.
 */
function spanExportTracing(): LangfuseTracing
{
    LangfuseTestState::freshConfig(app());

    $tracing = new LangfuseTracing(
        container: app(),
        config: app(LangfuseConfig::class),
        registerShutdown: static function (callable $shutdown): void {},
    );

    app()->instance(LangfuseTracing::class, $tracing);

    return $tracing;
}

/**
 * @param array<string, mixed> $attributes
 */
function spanExportEnd(string $name, array $attributes = []): SpanContextInterface
{
    $span = app(LangfuseTracing::class)->tracer()->spanBuilder($name)->setAttributes($attributes)->startSpan();
    $span->end();

    return $span->getContext();
}

function spanExportFlush(): void
{
    app(LangfuseTracing::class)->forceFlush();
}

/**
 * The decoded OTLP bodies posted to Langfuse, in order.
 *
 * @return list<array<string, mixed>>
 */
function spanExportBodies(): array
{
    $bodies = [];

    foreach (Http::recorded() as [$request]) {
        if ($request->url() !== SPAN_EXPORT_URL) {
            continue;
        }

        $body = $request->hasHeader('Content-Encoding', 'gzip') ? gzdecode($request->body()) : $request->body();
        $bodies[] = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }

    return $bodies;
}

/**
 * Every span of one decoded body, across all its resources and scopes.
 *
 * @param array<string, mixed> $body
 * @return list<array<string, mixed>>
 */
function spanExportSpansOf(array $body): array
{
    $spans = [];

    foreach ($body['resourceSpans'] ?? [] as $resource) {
        foreach ($resource['scopeSpans'] ?? [] as $scope) {
            array_push($spans, ...($scope['spans'] ?? []));
        }
    }

    return $spans;
}

/**
 * The span names of each request, in order.
 *
 * @return list<list<string>>
 */
function spanExportNamesPerRequest(): array
{
    return array_map(
        fn(array $body): array => array_column(spanExportSpansOf($body), 'name'),
        spanExportBodies(),
    );
}

/**
 * @return list<string>
 */
function spanExportAllNames(): array
{
    $names = array_merge([], ...spanExportNamesPerRequest());
    sort($names);

    return $names;
}

/**
 * @return list<string>
 */
function spanExportStoredPayloads(): array
{
    return DB::table('jobs')->orderBy('id')->pluck('payload')->all();
}

function spanExportWorkQueue(): void
{
    /** @var Worker $worker */
    $worker = app('queue.worker');

    while (DB::table('jobs')->whereNull('reserved_at')->exists()) {
        $worker->runNextJob('database', SPAN_EXPORT_QUEUE, new WorkerOptions());
    }
}

/**
 * Span data whose attributes cannot be read, as a broken processor or span might hand over.
 */
function spanExportUnreadableSpan(SpanDataInterface $span): SpanDataInterface
{
    return new class ($span) implements SpanDataInterface {
        public function __construct(private readonly SpanDataInterface $span) {}

        public function getName(): string
        {
            return $this->span->getName();
        }

        public function getKind(): int
        {
            return $this->span->getKind();
        }

        public function getContext(): SpanContextInterface
        {
            return $this->span->getContext();
        }

        public function getParentContext(): SpanContextInterface
        {
            return $this->span->getParentContext();
        }

        public function getTraceId(): string
        {
            return $this->span->getTraceId();
        }

        public function getSpanId(): string
        {
            return $this->span->getSpanId();
        }

        public function getParentSpanId(): string
        {
            return $this->span->getParentSpanId();
        }

        public function getStatus(): StatusDataInterface
        {
            return $this->span->getStatus();
        }

        public function getStartEpochNanos(): int
        {
            return $this->span->getStartEpochNanos();
        }

        public function getAttributes(): AttributesInterface
        {
            throw new RuntimeException('attributes unavailable');
        }

        public function getEvents(): array
        {
            return $this->span->getEvents();
        }

        public function getLinks(): array
        {
            return $this->span->getLinks();
        }

        public function getEndEpochNanos(): int
        {
            return $this->span->getEndEpochNanos();
        }

        public function hasEnded(): bool
        {
            return $this->span->hasEnded();
        }

        public function getInstrumentationScope(): InstrumentationScopeInterface
        {
            return $this->span->getInstrumentationScope();
        }

        public function getResource(): ResourceInfo
        {
            return $this->span->getResource();
        }

        public function getTotalDroppedEvents(): int
        {
            return $this->span->getTotalDroppedEvents();
        }

        public function getTotalDroppedLinks(): int
        {
            return $this->span->getTotalDroppedLinks();
        }
    };
}

function spanExportData(string $name): SpanDataInterface
{
    $span = app(LangfuseTracing::class)->tracer()->spanBuilder($name)->startSpan();
    $span->end();

    /** @var \OpenTelemetry\SDK\Trace\Span $span */
    return $span->toSpanData();
}

it('posts spans as OTLP JSON with hex ids and string integer values', function () {
    Http::fake([SPAN_EXPORT_FAKE => Http::response('', 200)]);

    $context = spanExportEnd('work', ['gen_ai.usage.input_tokens' => 7]);
    spanExportFlush();

    Http::assertSent(fn($request): bool => $request->url() === SPAN_EXPORT_URL
        && $request->method() === 'POST'
        && $request->hasHeader('Authorization', 'Basic ' . base64_encode('pk-exporter:sk-exporter'))
        && $request->hasHeader('Content-Type', 'application/json')
        && $request->hasHeader('x-langfuse-ingestion-version', '4')
        && ! $request->hasHeader('Content-Encoding')
        && str_contains($request->body(), '"intValue":"7"'));

    $span = spanExportSpansOf(spanExportBodies()[0])[0];

    expect($span['name'])->toBe('work')
        ->and($span['traceId'])->toBe($context->getTraceId())
        ->and($span['spanId'])->toBe($context->getSpanId())
        ->and($span['traceId'])->toMatch('/^[0-9a-f]{32}$/')
        ->and($span['spanId'])->toMatch('/^[0-9a-f]{16}$/')
        ->and($span['attributes'])->toContain(['key' => 'gen_ai.usage.input_tokens', 'value' => ['intValue' => '7']]);
});

it('gzips the spans when compression is enabled', function () {
    config(['langfuse.compression' => true]);
    spanExportTracing();
    Http::fake([SPAN_EXPORT_FAKE => Http::response('', 200)]);

    spanExportEnd('compressed');
    spanExportFlush();

    Http::assertSent(fn($request): bool => $request->hasHeader('Content-Encoding', 'gzip'));

    expect(spanExportAllNames())->toBe(['compressed']);
});

it('treats an empty 2xx response as success without logging', function (string $body) {
    Log::spy();
    Http::fake([SPAN_EXPORT_FAKE => Http::response($body, 200)]);

    spanExportEnd('quiet');
    spanExportFlush();

    Http::assertSentCount(1);
    Log::shouldNotHaveReceived('warning');
})->with([
    'no body' => [''],
    'empty object' => ['{}'],
    'empty array' => ['[]'],
]);

it('logs one warning with the rejected span count of a partial success', function (int|string $rejected) {
    Log::spy();
    Http::fake([SPAN_EXPORT_FAKE => Http::response([
        'partialSuccess' => ['rejectedSpans' => $rejected, 'errorMessage' => 'two spans dropped'],
    ])]);

    spanExportEnd('first');
    spanExportEnd('second');
    spanExportFlush();

    Log::shouldHaveReceived('warning')->once();
    Log::shouldHaveReceived('warning')
        ->with('Langfuse OTLP partial success', Mockery::on(fn(array $context): bool => $context['rejectedSpans'] === 2
            && $context['errorMessage'] === 'two spans dropped'));
})->with([
    'number' => [2],
    'int64 string' => ['2'],
]);

it('drops spans the server rejects with a 400 and logs one warning', function () {
    Log::spy();
    Http::fake([SPAN_EXPORT_FAKE => Http::response('Bad Request', 400)]);

    spanExportEnd('rejected');
    spanExportFlush();

    Http::assertSentCount(1);
    Log::shouldHaveReceived('warning')->once();
    Log::shouldHaveReceived('warning')
        ->with('Langfuse OTLP export failed', Mockery::on(fn(array $context): bool => $context['status'] === 400));
});

it('makes a single request when the server is unavailable', function () {
    Http::fake([SPAN_EXPORT_FAKE => Http::response('', 503)]);

    spanExportEnd('unavailable');
    spanExportFlush();

    Http::assertSentCount(1);
});

it('splits spans over the request budget into several requests that carry each span once', function () {
    config(['langfuse.tracing.max_request_bytes' => 4096]);
    spanExportTracing();
    Http::fake([SPAN_EXPORT_FAKE => Http::response('', 200)]);

    foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $name) {
        spanExportEnd($name, ['langfuse.observation.input' => str_repeat('x', 1000)]);
    }

    spanExportFlush();

    $sizes = Http::recorded()->map(fn(array $pair): int => strlen($pair[0]->body()))->all();

    expect(count($sizes))->toBeGreaterThan(1)
        ->and(max($sizes))->toBeLessThanOrEqual(4096)
        ->and(spanExportAllNames())->toBe(['a', 'b', 'c', 'd', 'e', 'f']);
});

it('sends a span larger than the request budget on its own', function () {
    config(['langfuse.tracing.max_request_bytes' => 4096]);
    spanExportTracing();
    Http::fake([SPAN_EXPORT_FAKE => Http::response('', 200)]);

    spanExportEnd('before');
    spanExportEnd('huge', ['langfuse.observation.input' => str_repeat('x', 8000)]);
    spanExportEnd('after');
    spanExportFlush();

    expect(spanExportNamesPerRequest())->toContain(['huge'])
        ->and(spanExportAllNames())->toBe(['after', 'before', 'huge']);
});

it('still sends the next request when an earlier one fails', function () {
    config(['langfuse.tracing.max_request_bytes' => 4096]);
    spanExportTracing();
    Http::fake([SPAN_EXPORT_FAKE => Http::sequence()->push('', 503)->push('', 202)]);

    spanExportEnd('first', ['langfuse.observation.input' => str_repeat('x', 3000)]);
    spanExportEnd('second', ['langfuse.observation.input' => str_repeat('y', 3000)]);
    spanExportFlush();

    expect(spanExportNamesPerRequest())->toBe([['first'], ['second']]);
});

it('reports a failed export and logs one warning when span data cannot be read', function () {
    Log::spy();
    Http::fake([SPAN_EXPORT_FAKE => Http::response('', 200)]);

    /** @var SpanExporterInterface $exporter */
    $exporter = app(LangfuseTracing::SPAN_EXPORTER);

    expect($exporter->export([spanExportUnreadableSpan(spanExportData('broken'))])->await())->toBeFalse();

    Http::assertNothingSent();
    Log::shouldHaveReceived('warning')->once();
    Log::shouldHaveReceived('warning')
        ->with('Langfuse span export error', Mockery::on(fn(array $context): bool => $context['message'] === 'attributes unavailable'));

    expect($exporter->export([spanExportData('next')])->await())->toBeTrue()
        ->and(spanExportAllNames())->toBe(['next']);
});

it('reports a failed export when the batch itself throws while iterated', function () {
    Log::spy();
    Http::fake([SPAN_EXPORT_FAKE => Http::response('', 200)]);

    /** @var SpanExporterInterface $exporter */
    $exporter = app(LangfuseTracing::SPAN_EXPORTER);
    $data = spanExportData('partial');

    $batch = (function () use ($data): Generator {
        yield $data;

        throw new RuntimeException('batch unavailable');
    })();

    expect($exporter->export($batch)->await())->toBeFalse();

    Http::assertNothingSent();
    Log::shouldHaveReceived('warning')
        ->with('Langfuse span export error', ['message' => 'batch unavailable'])
        ->once();
});

it('queues one job per chunk with every stored payload inside the queue budget', function () {
    $this->loadLaravelMigrations();
    config([
        'queue.default' => 'database',
        'langfuse.queue' => SPAN_EXPORT_QUEUE,
        'langfuse.queue_max_payload_bytes' => 12 * 1024,
    ]);
    spanExportTracing();
    Http::fake([SPAN_EXPORT_FAKE => Http::response('', 200)]);

    // Another package's hook adds to every payload, within the envelope allowance.
    Queue::createPayloadUsing(fn(): array => ['foreign' => str_repeat('"', 400)]);

    foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $name) {
        spanExportEnd($name, ['langfuse.observation.input' => str_repeat(ESCAPE_HEAVY, 120)]);
    }

    spanExportFlush();

    $payloads = spanExportStoredPayloads();

    Http::assertNothingSent();

    expect(count($payloads))->toBeGreaterThan(1)
        ->and(max(array_map(strlen(...), $payloads)))->toBeLessThanOrEqual(12 * 1024);

    spanExportWorkQueue();

    expect(spanExportAllNames())->toBe(['a', 'b', 'c', 'd', 'e', 'f']);
});

it('drops a span too large to queue on its own and still queues its siblings', function () {
    Log::spy();
    $this->loadLaravelMigrations();
    config([
        'queue.default' => 'database',
        'langfuse.queue' => SPAN_EXPORT_QUEUE,
        'langfuse.queue_max_payload_bytes' => 12 * 1024,
    ]);
    spanExportTracing();
    Http::fake([SPAN_EXPORT_FAKE => Http::response('', 200)]);

    spanExportEnd('small');
    spanExportEnd('huge', ['langfuse.observation.input' => str_repeat('x', 16 * 1024)]);
    spanExportFlush();

    expect(spanExportStoredPayloads())->toHaveCount(1);

    Log::shouldHaveReceived('warning')
        ->with('Langfuse span too large to queue, dropped', Mockery::on(fn(array $context): bool => $context['budget'] === 12 * 1024
            && $context['bytes'] > 12 * 1024))
        ->once();

    spanExportWorkQueue();

    expect(spanExportAllNames())->toBe(['small']);
});

it('warns when a queued span job fits but its final payload is over the queue budget', function () {
    Log::spy();
    $this->loadLaravelMigrations();
    config([
        'queue.default' => 'database',
        'langfuse.queue' => SPAN_EXPORT_QUEUE,
        'langfuse.queue_max_payload_bytes' => 12 * 1024,
    ]);
    spanExportTracing();

    // Larger than the envelope allowance, so only the stored payload shows it.
    Queue::createPayloadUsing(fn(): array => ['foreign' => str_repeat('z', 20 * 1024)]);

    spanExportEnd('crowded');
    spanExportFlush();

    $payloads = spanExportStoredPayloads();

    expect($payloads)->toHaveCount(1);

    Log::shouldHaveReceived('warning')
        ->with('Langfuse queued job payload is over the queue budget', [
            'job' => SendOtelBatchJob::class,
            'bytes' => strlen($payloads[0]),
            'budget' => 12 * 1024,
        ])
        ->once();
});

it('keeps every stored score job payload inside the same queue budget', function () {
    $this->loadLaravelMigrations();
    config([
        'queue.default' => 'database',
        'langfuse.queue' => SPAN_EXPORT_QUEUE,
        'langfuse.queue_max_payload_bytes' => 12 * 1024,
    ]);
    spanExportTracing();

    Queue::createPayloadUsing(fn(): array => ['foreign' => str_repeat('"', 400)]);

    foreach (range(1, 6) as $index) {
        Langfuse::score(new ScoreBody(
            name: 'score-' . $index,
            traceId: 'abcdefabcdefabcdefabcdefabcdefab',
            value: 1.0,
            metadata: ['blob' => str_repeat(ESCAPE_HEAVY, 120)],
        ));
    }

    Langfuse::flush();

    $payloads = spanExportStoredPayloads();

    expect(count($payloads))->toBeGreaterThan(1)
        ->and(max(array_map(strlen(...), $payloads)))->toBeLessThanOrEqual(12 * 1024);
});

it('warns when a queued score job fits but its final payload is over the queue budget', function () {
    Log::spy();
    $this->loadLaravelMigrations();
    config([
        'queue.default' => 'database',
        'langfuse.queue' => SPAN_EXPORT_QUEUE,
        'langfuse.queue_max_payload_bytes' => 12 * 1024,
    ]);
    spanExportTracing();

    Queue::createPayloadUsing(fn(): array => ['foreign' => str_repeat('z', 20 * 1024)]);

    Langfuse::score(new ScoreBody(name: 'crowded', traceId: 'abcdefabcdefabcdefabcdefabcdefab', value: 1.0));
    Langfuse::flush();

    $payloads = spanExportStoredPayloads();

    expect($payloads)->toHaveCount(1);

    Log::shouldHaveReceived('warning')
        ->with('Langfuse queued job payload is over the queue budget', [
            'job' => SendScoresBatchJob::class,
            'bytes' => strlen($payloads[0]),
            'budget' => 12 * 1024,
        ])
        ->once();
});

it('warns once about a queued job over the queue budget however often the provider boots', function () {
    Log::spy();
    $this->loadLaravelMigrations();
    config([
        'queue.default' => 'database',
        'langfuse.queue' => SPAN_EXPORT_QUEUE,
        'langfuse.queue_max_payload_bytes' => 12 * 1024,
    ]);
    spanExportTracing();
    $this->app->getProvider(LangfuseServiceProvider::class)->boot();

    Queue::createPayloadUsing(fn(): array => ['foreign' => str_repeat('z', 20 * 1024)]);

    Langfuse::score(new ScoreBody(name: 'crowded', traceId: 'abcdefabcdefabcdefabcdefabcdefab', value: 1.0));
    Langfuse::flush();

    Log::shouldHaveReceived('warning')
        ->with('Langfuse queued job payload is over the queue budget', Mockery::any())
        ->once();
});

it('exports through the documented app-provider recipe in an unmodified container', function () {
    LangfuseTestState::freshConfig($this->app);
    Http::fake([SPAN_EXPORT_FAKE => Http::response('', 200)]);

    $provider = (new TracerProviderBuilder())
        ->addSpanProcessor(Langfuse::spanProcessor())
        ->build();

    Langfuse::useTracerProvider($provider);

    spanExportEnd('recipe');
    $provider->forceFlush();

    expect(spanExportAllNames())->toBe(['recipe']);
});
