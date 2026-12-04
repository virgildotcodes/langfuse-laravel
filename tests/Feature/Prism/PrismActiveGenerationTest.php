<?php

declare(strict_types=1);

use Generator as PhpGenerator;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProviderBuilder;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\PrismManager;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Testing\StructuredResponseFake;
use Prism\Prism\Testing\TextResponseFake;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\ValueObjects\Usage;
use Tests\Support\LangfuseTestState;
use Tests\Support\OtlpWire;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseTrace;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;

beforeEach(function () {
    $this->app->register(\Prism\Prism\PrismServiceProvider::class);

    config([
        'langfuse.public_key' => 'pk-prism-active',
        'langfuse.secret_key' => 'sk-prism-active',
        'langfuse.base_url' => 'https://prism-active.langfuse.com',
        'langfuse.enabled' => true,
        'langfuse.flush_at' => 100,
        'langfuse.queue' => null,
        'langfuse.prism_enabled' => true,
    ]);

    LangfuseTestState::freshConfig($this->app);

    $provider = new \VirgilDotCodes\Langfuse\LangfuseServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    $this->app->instance(LangfuseTracing::class, new LangfuseTracing(
        container: $this->app,
        config: $this->app->make(LangfuseConfig::class),
        registerShutdown: static function (callable $shutdown): void {},
    ));

    Http::fake(['prism-active.langfuse.com/*' => Http::response([])]);

    $this->apm = new InMemoryExporter();
    $host = (new TracerProviderBuilder())
        ->addSpanProcessor(new SimpleSpanProcessor($this->apm))
        ->addSpanProcessor(Langfuse::spanProcessor())
        ->build();

    Langfuse::useTracerProvider($host);

    $this->hostTracer = $host->getTracer('acme.http');
    $this->calls = new ArrayObject();

    $this->app->make(PrismManager::class)
        ->extend('active', fn() => prismActiveProvider($this->hostTracer, $this->calls));
});

/**
 * A provider whose calls make an HTTP request the host's instrumentation
 * records as a gen_ai span: what a real provider's HTTP client does.
 *
 * @param ArrayObject<int, string> $calls
 */
function prismActiveProvider(TracerInterface $tracer, ArrayObject $calls): Provider
{
    return new class ($tracer, $calls) extends Provider {
        /**
         * @param ArrayObject<int, string> $calls
         */
        public function __construct(private readonly TracerInterface $tracer, private readonly ArrayObject $calls) {}

        public function text(TextRequest $request): TextResponse
        {
            $this->calls[] = 'text';
            $this->request('POST /v1/chat/completions');

            return TextResponseFake::make()->withText('Hello back');
        }

        public function structured(StructuredRequest $request): StructuredResponse
        {
            $this->calls[] = 'structured';
            $this->request('POST /v1/structured');
            Langfuse::observe('tool call', fn() => null);

            return StructuredResponseFake::make()->withStructured(['answer' => 'yes']);
        }

        public function stream(TextRequest $request): PhpGenerator
        {
            $this->calls[] = 'stream';
            $this->request('POST /v1/stream');

            yield new TextDeltaEvent(id: '1', timestamp: time(), delta: 'Hello ', messageId: 'msg-1');

            $this->request('stream chunk');

            yield new TextDeltaEvent(id: '2', timestamp: time(), delta: 'back', messageId: 'msg-1');
            yield new StreamEndEvent(
                id: '3',
                timestamp: time(),
                finishReason: FinishReason::Stop,
                usage: new Usage(promptTokens: 1, completionTokens: 2),
            );
        }

        private function request(string $name): void
        {
            $this->tracer->spanBuilder($name)
                ->setAttribute('gen_ai.request.model', 'active-model')
                ->startSpan()
                ->end();
        }
    };
}

/**
 * Every span with the given name across every OTLP request, duplicates kept.
 *
 * @return list<array<string, mixed>>
 */
function prismActiveSent(string $name): array
{
    $sent = [];

    foreach (OtlpWire::bodies() as $body) {
        foreach (OtlpWire::spansOf($body) as $span) {
            if ($span['name'] === $name) {
                $sent[] = $span;
            }
        }
    }

    return $sent;
}

/**
 * @return list<string>
 */
function prismActiveApmNames(InMemoryExporter $apm): array
{
    return array_map(fn(SpanDataInterface $span): string => $span->getName(), $apm->getSpans());
}

function prismActiveTextRequest(): TextRequest
{
    return Prism::text()->using('active', 'active-model')->withPrompt('Hello')->toRequest();
}

it('nests a span the provider starts with the host tracer inside the Prism generation', function () {
    Prism::text()->using('active', 'active-model')->withPrompt('Hello')->asText();

    Langfuse::flush();

    $generation = prismActiveSent('active-model');
    $child = prismActiveSent('POST /v1/chat/completions');

    expect($generation)->toHaveCount(1)
        ->and($child)->toHaveCount(1)
        ->and($child[0]['parentSpanId'] ?? null)->toBe($generation[0]['spanId'])
        ->and($child[0]['traceId'])->toBe($generation[0]['traceId'])
        ->and(prismActiveApmNames($this->apm))->toContain('active-model', 'POST /v1/chat/completions');
});

it('opens a structured call\'s generation when the call starts', function () {
    Prism::structured()
        ->using('active', 'active-model')
        ->withPrompt('Hello')
        ->withSchema(new ObjectSchema('reply', 'The reply', [new StringSchema('answer', 'yes or no')]))
        ->asStructured();

    Langfuse::flush();

    $generation = prismActiveSent('active-model');
    $request = prismActiveSent('POST /v1/structured');
    $tool = prismActiveSent('tool call');

    expect($generation)->toHaveCount(1)
        ->and($request)->toHaveCount(1)
        ->and($request[0]['parentSpanId'] ?? null)->toBe($generation[0]['spanId'])
        ->and($tool)->toHaveCount(1, 'An observation started inside the call nests under the generation.')
        ->and($tool[0]['parentSpanId'] ?? null)->toBe($generation[0]['spanId'])
        ->and(OtlpWire::attributes($generation[0])['langfuse.observation.output'])->toBe('{"answer":"yes"}');
});

it('nests spans started between stream chunks under the generation and restores the caller\'s context at each yield', function () {
    $root = Context::getCurrent();
    $deltas = [];

    foreach (Prism::text()->using('active', 'active-model')->withPrompt('Hello')->asStream() as $event) {
        expect(Context::getCurrent())->toBe($root, 'The caller context is restored at every yield.');

        if ($event instanceof TextDeltaEvent) {
            $deltas[] = $event->delta;
        }
    }

    Langfuse::flush();

    $generation = prismActiveSent('active-model');

    expect($deltas)->toBe(['Hello ', 'back'])
        ->and($generation)->toHaveCount(1)
        ->and(OtlpWire::attributes($generation[0])['langfuse.observation.output'])->toBe('Hello back');

    foreach (['POST /v1/stream', 'stream chunk'] as $name) {
        $child = prismActiveSent($name);

        expect($child)->toHaveCount(1)
            ->and($child[0]['parentSpanId'] ?? null)->toBe($generation[0]['spanId'], "{$name} nests under the generation.");
    }

    expect(prismActiveApmNames($this->apm))->toContain('active-model', 'POST /v1/stream', 'stream chunk');
});

it('ends an abandoned stream\'s generation at shutdown', function () {
    $stream = $this->app->make(PrismManager::class)->resolve('active')->stream(prismActiveTextRequest());

    expect($stream->current())->toBeInstanceOf(TextDeltaEvent::class);

    Langfuse::shutdown();

    $generation = prismActiveSent('active-model');

    expect($generation)->toHaveCount(1)
        ->and(OtlpWire::attributes($generation[0])['langfuse.observation.level'])->toBe('WARNING')
        ->and(OtlpWire::attributes($generation[0])['langfuse.observation.status_message'])->toBe('ended by shutdown')
        ->and(Context::getCurrent())->toBe(Context::getRoot());
});

it('runs the provider exactly once and returns normally when tracing cannot be resolved', function () {
    Log::spy();
    $this->app->bind(LangfuseClientInterface::class, fn() => throw new RuntimeException('client unavailable'));
    $provider = $this->app->make(PrismManager::class)->resolve('active');

    $response = $provider->text(prismActiveTextRequest());
    $events = iterator_to_array($provider->stream(prismActiveTextRequest()), false);

    expect($response->text)->toBe('Hello back')
        ->and($events)->toHaveCount(3)
        ->and($this->calls->getArrayCopy())->toBe(['text', 'stream']);

    Log::shouldHaveReceived('warning')->twice();
});

it('keeps interleaved standalone streams in their own traces and the caller\'s current trace unchanged between chunks', function () {
    $provider = $this->app->make(PrismManager::class)->resolve('active');
    $request = fn(string $model): TextRequest => Prism::text()->using('active', $model)->withPrompt('Hello')->toRequest();

    $first = $provider->stream($request('model-a'));
    $first->current();

    expect(Langfuse::currentTrace())->toBeInstanceOf(NullLangfuseTrace::class, 'A suspended stream\'s trace is not current.');

    iterator_to_array($provider->stream($request('model-b')), false);

    expect(Langfuse::currentTrace())->toBeInstanceOf(NullLangfuseTrace::class);

    while ($first->valid()) {
        $first->next();
    }

    $abandoned = $provider->stream($request('model-c'));
    $abandoned->current();

    expect(Langfuse::currentTrace())->toBeInstanceOf(NullLangfuseTrace::class);

    Langfuse::shutdown();

    $traceIds = [];

    foreach (['model-a', 'model-b', 'model-c'] as $model) {
        $generation = prismActiveSent($model);
        $root = prismActiveSent('prism-' . $model);

        expect($generation)->toHaveCount(1)
            ->and($root)->toHaveCount(1, "{$model} has its own root.")
            ->and($root[0]['parentSpanId'] ?? '')->toBe('')
            ->and($generation[0]['traceId'])->toBe($root[0]['traceId'])
            ->and($generation[0]['parentSpanId'] ?? null)->toBe($root[0]['spanId'], "{$model}'s generation is under its own root.");

        $traceIds[] = $generation[0]['traceId'];
    }

    expect(array_unique($traceIds))->toHaveCount(3)
        ->and(OtlpWire::attributes(prismActiveSent('model-c')[0])['langfuse.observation.status_message'])->toBe('ended by shutdown');
});

it('sets aside an observation a stream step left open while the caller has the stream, and makes it current again on the next resume', function () {
    $tracer = $this->hostTracer;
    $seen = new ArrayObject();

    $this->app->make(PrismManager::class)->extend('tooling', fn() => new class ($tracer, $seen) extends Provider {
        /**
         * @param ArrayObject<int, string|null> $seen
         */
        public function __construct(private readonly TracerInterface $tracer, private readonly ArrayObject $seen) {}

        public function stream(TextRequest $request): PhpGenerator
        {
            $tool = Langfuse::startActiveObservation('tool');

            yield new TextDeltaEvent(id: '1', timestamp: time(), delta: 'Hello ', messageId: 'msg-1');

            $this->seen[] = Langfuse::currentObservation()?->getBody()->name;
            $this->tracer->spanBuilder('tool request')->setAttribute('gen_ai.request.model', 'tool-model')->startSpan()->end();
            $tool->end();

            yield new StreamEndEvent(
                id: '2',
                timestamp: time(),
                finishReason: FinishReason::Stop,
                usage: new Usage(promptTokens: 1, completionTokens: 2),
            );
        }
    });

    $root = Context::getCurrent();
    $between = [];

    foreach (Prism::text()->using('tooling', 'tooling-model')->withPrompt('Hello')->asStream() as $event) {
        expect(Context::getCurrent())->toBe($root, 'The caller context is restored at every yield.');

        $between[] = Langfuse::currentObservation();
        $this->hostTracer->spanBuilder('caller work')->setAttribute('gen_ai.request.model', 'caller-model')->startSpan()->end();
    }

    Langfuse::flush();

    $tool = prismActiveSent('tool');

    expect($between)->toBe([null, null])
        ->and($seen->getArrayCopy())->toBe(['tool'])
        ->and($tool)->toHaveCount(1)
        ->and($tool[0]['parentSpanId'] ?? null)->toBe(prismActiveSent('tooling-model')[0]['spanId'])
        ->and(prismActiveSent('tool request')[0]['parentSpanId'] ?? null)->toBe($tool[0]['spanId'])
        ->and(array_column(prismActiveSent('caller work'), 'parentSpanId'))->toBe([], 'Work between chunks is not inside the tool.');
});

it('nests the generation of a Prism call the provider makes inside the calling generation', function () {
    $this->app->make(PrismManager::class)->extend('delegating', fn() => new class () extends Provider {
        public function text(TextRequest $request): TextResponse
        {
            Prism::text()->using('active', 'active-model')->withPrompt('Inner')->asText();

            return TextResponseFake::make()->withText('Outer reply');
        }
    });

    Prism::text()->using('delegating', 'delegating-model')->withPrompt('Outer')->asText();

    Langfuse::flush();

    $outer = prismActiveSent('delegating-model');
    $inner = prismActiveSent('active-model');

    expect($outer)->toHaveCount(1)
        ->and($inner)->toHaveCount(1)
        ->and($inner[0]['parentSpanId'] ?? null)->toBe($outer[0]['spanId'])
        ->and($inner[0]['traceId'])->toBe($outer[0]['traceId'])
        ->and(OtlpWire::names())->not->toContain('prism-active-model');
});
