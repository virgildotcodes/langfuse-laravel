<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Trace\TracerProviderBuilder;
use Tests\Support\LangfuseTestState;
use Tests\Support\OtlpWire;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Dto\EventBody;
use VirgilDotCodes\Langfuse\Dto\ExperimentContext;
use VirgilDotCodes\Langfuse\Dto\ExperimentItemContext;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\IdGenerator;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Dto\Usage;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;

/*
 * Golden trace ids for a sample rate of 0.5 (see LangfuseSpanProcessorTest):
 * the first is kept, the second dropped.
 */
const SDK_HANDLES_KEPT_TRACE_ID = '0af7651916cd43dd0080000000000000';
const SDK_HANDLES_DROPPED_TRACE_ID = '0af7651916cd43dd007fffffffffffff';

const SDK_HANDLES_AS_ROOT = 'langfuse.internal.as_root';

beforeEach(function () {
    config([
        'langfuse.public_key' => 'pk-handles',
        'langfuse.secret_key' => 'sk-handles',
        'langfuse.base_url' => 'https://handles.langfuse.com',
        'langfuse.enabled' => true,
        'langfuse.flush_at' => 100,
        'langfuse.queue' => null,
    ]);

    sdkHandlesFreshTracing();

    Http::fake(['handles.langfuse.com/*' => Http::response('', 200)]);
});

/**
 * Langfuse rebuilt from the current config; the tracing owner's shutdown is not
 * registered for the end of the test process.
 */
function sdkHandlesFreshTracing(): void
{
    LangfuseTestState::freshConfig(app());

    app()->instance(LangfuseTracing::class, new LangfuseTracing(
        container: app(),
        config: app(LangfuseConfig::class),
        registerShutdown: static function (callable $shutdown): void {},
    ));
}

it('gives every handle the ids of the span the SDK exported for it', function () {
    $trace = Langfuse::trace(new TraceBody(name: 'ids'));
    $span = $trace->span(new SpanBody(name: 'step'));
    $generation = $span->generation(new GenerationBody(name: 'llm'));

    $generation->end();
    $span->end();
    $trace->end();
    Langfuse::flush();

    $spans = OtlpWire::spans();
    $root = $spans[$trace->getRootObservationId()];

    expect($root['name'])->toBe('ids')
        ->and($root['traceId'])->toBe($trace->getId())
        ->and($root)->not->toHaveKey('parentSpanId')
        ->and($spans[$span->getId()]['name'])->toBe('step')
        ->and($spans[$span->getId()]['parentSpanId'])->toBe($trace->getRootObservationId())
        ->and($spans[$generation->getId()]['parentSpanId'])->toBe($span->getId())
        ->and($span->getTraceId())->toBe($trace->getId())
        ->and($generation->getTraceId())->toBe($trace->getId());
});

it('roots a trace with an explicit id on that id, even under an active host span', function () {
    $host = (new TracerProviderBuilder())->build()->getTracer('host')->spanBuilder('GET /checkout')->startSpan();
    $scope = $host->activate();

    try {
        $trace = Langfuse::trace(new TraceBody(id: 'order-42', name: 'seeded'));
        $trace->end();
    } finally {
        $scope->detach();
    }

    Langfuse::flush();

    $root = OtlpWire::named('seeded');

    expect($trace->getId())->toBe(IdGenerator::traceIdFromSeed('order-42'))
        ->and($root['traceId'])->toBe(IdGenerator::traceIdFromSeed('order-42'))
        ->and($root['parentSpanId'])->not->toBe($host->getContext()->getSpanId())
        ->and(OtlpWire::attributes($root)[SDK_HANDLES_AS_ROOT])->toBeTrue();
});

it('nests an ordinary trace under the active host span', function () {
    $host = (new TracerProviderBuilder())->build()->getTracer('host')->spanBuilder('GET /orders')->startSpan();
    $scope = $host->activate();

    try {
        $trace = Langfuse::trace(new TraceBody(name: 'adopted'));
        $trace->end();
    } finally {
        $scope->detach();
    }

    Langfuse::flush();

    $root = OtlpWire::named('adopted');

    expect($trace->getId())->toBe($host->getContext()->getTraceId())
        ->and($root['parentSpanId'])->toBe($host->getContext()->getSpanId())
        ->and(OtlpWire::attributes($root))->not->toHaveKey(SDK_HANDLES_AS_ROOT);
});

it('keeps a seeded trace at a sample rate of 1', function () {
    $trace = Langfuse::trace(new TraceBody(id: SDK_HANDLES_DROPPED_TRACE_ID, name: 'always'));
    $trace->end();
    Langfuse::flush();

    expect(OtlpWire::named('always')['traceId'])->toBe(SDK_HANDLES_DROPPED_TRACE_ID);
});

it('samples seeded traces by their id at a sample rate of 0.5', function () {
    config(['langfuse.tracing.sample_rate' => 0.5]);
    sdkHandlesFreshTracing();

    Langfuse::trace(new TraceBody(id: SDK_HANDLES_KEPT_TRACE_ID, name: 'kept'))->end();
    Langfuse::trace(new TraceBody(id: SDK_HANDLES_DROPPED_TRACE_ID, name: 'dropped'))->end();
    Langfuse::flush();

    expect(OtlpWire::names())->toBe(['kept']);
});

it('sends the level and status a trace ends with on its root', function () {
    $trace = Langfuse::trace(new TraceBody(name: 'failing'));
    $trace->end(output: 'partial', statusMessage: 'boom', level: ObservationLevel::ERROR);
    Langfuse::flush();

    $root = OtlpWire::named('failing');
    $attributes = OtlpWire::attributes($root);

    expect($attributes['langfuse.observation.level'])->toBe('ERROR')
        ->and($attributes['langfuse.observation.status_message'])->toBe('boom')
        ->and($attributes['langfuse.observation.output'])->toBe('partial')
        ->and($root['status'])->toEqual(['message' => 'boom', 'code' => 2]);
});

it('links the children of an experiment item trace to the item and its root', function () {
    $trace = Langfuse::trace((new TraceBody(name: 'item-run'))->forExperimentItem(
        new ExperimentContext(id: 'exp-1', name: 'Experiment'),
        new ExperimentItemContext(itemId: 'item-7', version: 'v3'),
    ));
    $trace->span(new SpanBody(name: 'step'))->end();
    $trace->generation(new GenerationBody(name: 'llm'))->end();
    $trace->end();
    Langfuse::flush();

    expect(OtlpWire::attributes(OtlpWire::named('item-run'))['langfuse.experiment.item.root_observation_id'])
        ->toBe($trace->getRootObservationId());

    foreach (['step', 'llm'] as $name) {
        $attributes = OtlpWire::attributes(OtlpWire::named($name));

        expect($attributes['langfuse.experiment.item.id'])->toBe('item-7')
            ->and($attributes['langfuse.experiment.item.version'])->toBe('v3')
            ->and($attributes['langfuse.experiment.item.root_observation_id'])->toBe($trace->getRootObservationId());
    }
});

it('puts a trace update on the root and later children, not on children that already ended', function () {
    $trace = Langfuse::trace(new TraceBody(name: 'before', userId: 'user-old'));
    $trace->span(new SpanBody(name: 'a'))->end();

    $trace->update(new TraceBody(name: 'after', userId: 'user-new'));

    $trace->span(new SpanBody(name: 'b'))->end();
    $trace->end();
    Langfuse::flush();

    $a = OtlpWire::attributes(OtlpWire::named('a'));
    $b = OtlpWire::attributes(OtlpWire::named('b'));
    $root = OtlpWire::attributes(OtlpWire::spans()[$trace->getRootObservationId()]);

    expect([$a['langfuse.trace.name'], $a['user.id']])->toBe(['before', 'user-old'])
        ->and([$b['langfuse.trace.name'], $b['user.id']])->toBe(['after', 'user-new'])
        ->and([$root['langfuse.trace.name'], $root['user.id']])->toBe(['after', 'user-new']);
});

it('counts flush_at separately for spans and scores', function () {
    Http::fake(['handles.langfuse.com/*' => Http::response('', 200)]);
    config(['langfuse.flush_at' => 2]);
    sdkHandlesFreshTracing();

    $trace = Langfuse::trace(new TraceBody(name: 'thresholds'));
    $trace->span(new SpanBody(name: 'first'))->end();
    Langfuse::score(new ScoreBody(name: 'quality', value: 1));

    expect(Http::recorded())->toHaveCount(0);

    $trace->span(new SpanBody(name: 'second'))->end();

    expect(OtlpWire::names())->toBe(['first', 'second'])
        ->and(Http::recorded())->toHaveCount(1);

    Langfuse::score(new ScoreBody(name: 'speed', value: 2));

    expect(Http::recorded())->toHaveCount(2)
        ->and(Http::recorded()[1][0]->url())->toBe('https://handles.langfuse.com/api/public/scores');
});

it('ends every open handle at shutdown with a warning, the root included', function () {
    $trace = Langfuse::trace(new TraceBody(name: 'unfinished'));
    $span = $trace->span(new SpanBody(name: 'open-span'));
    $span->generation(new GenerationBody(name: 'open-generation'));

    Langfuse::shutdown();

    foreach (['unfinished', 'open-span', 'open-generation'] as $name) {
        $attributes = OtlpWire::attributes(OtlpWire::named($name));

        expect($attributes['langfuse.observation.level'])->toBe('WARNING')
            ->and($attributes['langfuse.observation.status_message'])->toBe('ended by shutdown');
    }
});

it('drops spans but still posts scores when the OpenTelemetry SDK is disabled', function () {
    putenv('OTEL_SDK_DISABLED=true');

    try {
        sdkHandlesFreshTracing();

        $trace = Langfuse::trace(new TraceBody(name: 'disabled'));
        $trace->span(new SpanBody(name: 'step'))->end();
        $trace->score(new ScoreBody(name: 'quality', value: 1));
        $trace->end();
        Langfuse::flush();
    } finally {
        putenv('OTEL_SDK_DISABLED');
    }

    expect(OtlpWire::requestCount())->toBe(0);
    Http::assertSent(fn($request) => $request->url() === 'https://handles.langfuse.com/api/public/scores');
});

it('ends two interleaved generations in either order', function () {
    $trace = Langfuse::trace(new TraceBody(name: 'interleaved'));
    $first = $trace->generation(new GenerationBody(name: 'first', model: 'model-a'));
    $second = $trace->generation(new GenerationBody(name: 'second', model: 'model-b'));

    $second->end(output: 'second answer', usage: new Usage(input: 2, output: 3));
    $first->end(output: 'first answer');
    $trace->end();
    Langfuse::flush();

    $firstSpan = OtlpWire::named('first');
    $secondSpan = OtlpWire::named('second');

    expect($firstSpan['parentSpanId'])->toBe($trace->getRootObservationId())
        ->and($secondSpan['parentSpanId'])->toBe($trace->getRootObservationId())
        ->and(OtlpWire::attributes($firstSpan)['langfuse.observation.output'])->toBe('first answer')
        ->and(OtlpWire::attributes($firstSpan)['langfuse.observation.model.name'])->toBe('model-a')
        ->and(OtlpWire::attributes($secondSpan)['langfuse.observation.output'])->toBe('second answer')
        ->and(OtlpWire::attributes($secondSpan)['langfuse.observation.usage_details'])->toBe('{"input":2,"output":3}');
});

it('sends the start and end times a body gives as nanoseconds', function () {
    $trace = Langfuse::trace(new TraceBody(name: 'timed', timestamp: '2024-01-01T00:00:00Z'));
    $trace->span(new SpanBody(name: 'step', startTime: '2024-01-01T00:00:00.250Z'))->end(endTime: '2024-01-01T00:00:01Z');
    $trace->end(endTime: '2024-01-01T00:00:02Z');
    Langfuse::flush();

    $step = OtlpWire::named('step');
    $root = OtlpWire::named('timed');

    expect($root['startTimeUnixNano'])->toBe('1704067200000000000')
        ->and($root['endTimeUnixNano'])->toBe('1704067202000000000')
        ->and($step['startTimeUnixNano'])->toBe('1704067200250000000')
        ->and($step['endTimeUnixNano'])->toBe('1704067201000000000');
});

it('uses the current time with a warning for a timestamp that cannot be parsed', function () {
    Log::spy();
    $before = (int) (microtime(true) * 1_000_000_000) - 1_000_000_000;

    $trace = Langfuse::trace(new TraceBody(name: 'untimed'));
    $trace->span(new SpanBody(name: 'step', startTime: 'not-a-date'))->end();
    $trace->end();
    Langfuse::flush();

    expect((int) OtlpWire::named('step')['startTimeUnixNano'])->toBeGreaterThan($before);
    Log::shouldHaveReceived('warning')->with('Langfuse timestamp could not be parsed', ['timestamp' => 'not-a-date']);
});

it('sends an event as a span that starts and ends at the same moment', function () {
    $trace = Langfuse::trace(new TraceBody(name: 'with-event'));
    $trace->event(new EventBody(name: 'clicked', startTime: '2024-01-01T00:00:03Z', input: ['button' => 'buy']));
    $trace->end();
    Langfuse::flush();

    $event = OtlpWire::named('clicked');

    expect($event['startTimeUnixNano'])->toBe('1704067203000000000')
        ->and($event['endTimeUnixNano'])->toBe('1704067203000000000')
        ->and($event['parentSpanId'])->toBe($trace->getRootObservationId())
        ->and(OtlpWire::attributes($event)['langfuse.observation.type'])->toBe('event')
        ->and(OtlpWire::attributes($event)['langfuse.observation.input'])->toBe('{"button":"buy"}');
});

it('sets an update on an open span and generation', function () {
    $trace = Langfuse::trace(new TraceBody(name: 'updates'));
    $span = $trace->span(new SpanBody(name: 'step'));
    $generation = $span->generation(new GenerationBody(name: 'llm', model: 'model-a'));

    $span->update(new SpanBody(metadata: ['conversation' => 'c-1']));
    $generation->update(new GenerationBody(model: 'model-b', metadata: ['attempt' => 2]));

    $generation->end();
    $span->end();
    $trace->end();
    Langfuse::flush();

    expect(OtlpWire::attributes(OtlpWire::named('step'))['langfuse.observation.metadata.conversation'])->toBe('c-1')
        ->and(OtlpWire::attributes(OtlpWire::named('llm'))['langfuse.observation.model.name'])->toBe('model-b')
        ->and(OtlpWire::attributes(OtlpWire::named('llm'))['langfuse.observation.metadata.attempt'])->toBe(2);
});

it('renames the exported span of a trace, span and generation an update renames', function () {
    $trace = Langfuse::trace(new TraceBody(name: 'before'));
    $span = $trace->span(new SpanBody(name: 'step-before'));
    $generation = $span->generation(new GenerationBody(name: 'llm-before'));

    $trace->update(new TraceBody(name: 'after'));
    $span->update(new SpanBody(name: 'step-after'));
    $generation->update(new GenerationBody(name: 'llm-after'));
    $span->update(new SpanBody(metadata: ['unnamed' => true]));

    $generation->end();
    $span->end();
    $trace->end();
    Langfuse::flush();

    expect(array_column(OtlpWire::spans(), 'name'))->toEqualCanonicalizing(['after', 'step-after', 'llm-after'])
        ->and(OtlpWire::attributes(OtlpWire::named('after'))['langfuse.trace.name'])->toBe('after');
});

it('creates random and seeded trace ids', function () {
    expect(Langfuse::createTraceId())->toMatch('/^[0-9a-f]{32}$/')
        ->and(Langfuse::createTraceId())->not->toBe(Langfuse::createTraceId())
        ->and(Langfuse::createTraceId('order-42'))->toBe(IdGenerator::traceIdFromSeed('order-42'))
        ->and(Langfuse::createTraceId('order-42'))->toBe(substr(hash('sha256', 'order-42'), 0, 32));
});

it('gives a dashed seed that is not a uuid the trace id createTraceId() gives it, and a uuid its undashed id', function () {
    $seed = '-0123456789abcdef0123456789abcdef';

    $seeded = Langfuse::trace(new TraceBody(id: $seed, name: 'dashed-seed'));
    $uuid = Langfuse::trace(new TraceBody(id: '0AF76519-16CD-43DD-8448-EB211C80319C', name: 'uuid'));

    expect($seeded->getId())->toBe(Langfuse::createTraceId($seed))
        ->and($seeded->getId())->not->toBe('0123456789abcdef0123456789abcdef')
        ->and($uuid->getId())->toBe('0af7651916cd43dd8448eb211c80319c');
});

it('ends a span and a generation with the level, status and output an update gave them', function () {
    $trace = Langfuse::trace(new TraceBody(name: 'updated-failure'));
    $span = $trace->span(new SpanBody(name: 'step'));
    $generation = $trace->generation(new GenerationBody(name: 'llm'));

    $span->update(new SpanBody(output: 'partial step', level: ObservationLevel::ERROR, statusMessage: 'step failed'));
    $generation->update(new GenerationBody(output: 'partial answer', level: ObservationLevel::ERROR, statusMessage: 'llm failed'));

    $span->end();
    $generation->end();
    $trace->end();
    Langfuse::flush();

    foreach (['step' => ['partial step', 'step failed'], 'llm' => ['partial answer', 'llm failed']] as $name => [$output, $status]) {
        $wire = OtlpWire::named($name);

        expect(OtlpWire::attributes($wire))->toMatchArray([
            'langfuse.observation.level' => 'ERROR',
            'langfuse.observation.status_message' => $status,
            'langfuse.observation.output' => $output,
        ])->and($wire['status'])->toEqual(['message' => $status, 'code' => 2]);
    }

    expect($span->getBody()->output)->toBe('partial step')
        ->and($generation->getBody()->level)->toBe(ObservationLevel::ERROR);
});

it('gives the children of an updated span its updated environment', function () {
    $trace = Langfuse::trace(new TraceBody(name: 'environments'));
    $span = $trace->span(new SpanBody(name: 'step'));

    $span->update(new SpanBody(environment: 'staging'));
    $span->span(new SpanBody(name: 'child'))->end();
    $span->end();
    $trace->end();
    Langfuse::flush();

    expect(OtlpWire::attributes(OtlpWire::named('child'))['langfuse.environment'])->toBe('staging');
});

it('caps the metadata keys of a span across all its updates, keeping room for what it ends with', function () {
    Log::spy();
    $trace = Langfuse::trace(new TraceBody(name: 'chatty'));
    $span = $trace->span(new SpanBody(name: 'step'));

    for ($update = 0; $update < 16; $update++) {
        $metadata = [];

        for ($key = 0; $key < 64; $key++) {
            $metadata["key_{$update}_{$key}"] = $key;
        }

        $span->update(new SpanBody(metadata: $metadata));
    }

    $span->end(output: 'final answer', level: ObservationLevel::ERROR);
    $trace->end();
    Langfuse::flush();

    $attributes = OtlpWire::attributes(OtlpWire::named('step'));
    $metadataKeys = array_filter(
        array_keys($attributes),
        fn(string $key): bool => str_starts_with($key, 'langfuse.observation.metadata.'),
    );

    expect($metadataKeys)->toHaveCount(64)
        ->and($attributes)->toHaveKey('langfuse.observation.metadata.key_0_0')
        ->and($attributes)->not->toHaveKey('langfuse.observation.metadata.key_1_0')
        ->and($attributes['langfuse.observation.output'] ?? null)->toBe('final answer')
        ->and($attributes['langfuse.observation.level'] ?? null)->toBe('ERROR');

    Log::shouldHaveReceived('warning')->with('Langfuse metadata keys dropped', Mockery::any())->once();
});

it('gives each trace its own valid id, and its scores their own target, when the OpenTelemetry SDK is disabled', function () {
    putenv('OTEL_SDK_DISABLED=true');

    try {
        sdkHandlesFreshTracing();

        $first = Langfuse::trace(new TraceBody(name: 'first'));
        $second = Langfuse::trace(new TraceBody(name: 'second'));
        $seeded = Langfuse::trace(new TraceBody(id: 'order-42', name: 'seeded'));
        $first->score(new ScoreBody(name: 'quality', value: 1));
        $second->score(new ScoreBody(name: 'quality', value: 2));
        Langfuse::flush();
    } finally {
        putenv('OTEL_SDK_DISABLED');
    }

    $scored = [];

    foreach (Http::recorded() as [$request]) {
        if ($request->url() === 'https://handles.langfuse.com/api/public/scores') {
            $scored = [...$scored, ...array_column(json_decode($request->body(), true), 'traceId')];
        }
    }

    expect($first->getId())->toMatch('/^[0-9a-f]{32}$/')->not->toBe(str_repeat('0', 32))
        ->and($second->getId())->toMatch('/^[0-9a-f]{32}$/')->not->toBe(str_repeat('0', 32))
        ->and($first->getId())->not->toBe($second->getId())
        ->and($seeded->getId())->toBe(IdGenerator::traceIdFromSeed('order-42'))
        ->and($scored)->toBe([$first->getId(), $second->getId()]);
});

it('points the scores of each trace\'s observations at that trace when the OpenTelemetry SDK is disabled', function () {
    putenv('OTEL_SDK_DISABLED=true');

    try {
        sdkHandlesFreshTracing();

        $first = Langfuse::trace(new TraceBody(name: 'first'));
        $second = Langfuse::trace(new TraceBody(name: 'second'));
        $firstGeneration = $first->generation(new GenerationBody(name: 'answer'));
        $secondSpan = $second->span(new SpanBody(name: 'step'));
        $firstGeneration->score(new ScoreBody(name: 'quality', value: 1));
        $secondSpan->score(new ScoreBody(name: 'quality', value: 2));
        Langfuse::flush();
    } finally {
        putenv('OTEL_SDK_DISABLED');
    }

    $scored = [];

    foreach (Http::recorded() as [$request]) {
        if ($request->url() === 'https://handles.langfuse.com/api/public/scores') {
            $scored = [...$scored, ...array_column(json_decode($request->body(), true), 'traceId')];
        }
    }

    expect($first->getId())->not->toBe($second->getId())
        ->and($firstGeneration->getTraceId())->toBe($first->getId())
        ->and($secondSpan->getTraceId())->toBe($second->getId())
        ->and($scored)->toBe([$first->getId(), $second->getId()]);
});

it('scores an observation as its trace, not the upstream span, when the OpenTelemetry SDK is disabled under a remote parent', function () {
    $upstreamTraceId = '0af7651916cd43dd8448eb211c80319c';
    $upstreamSpanId = 'b7ad6b7169203331';
    $scope = Span::wrap(SpanContext::createFromRemoteParent($upstreamTraceId, $upstreamSpanId, TraceFlags::SAMPLED))
        ->storeInContext(Context::getRoot())
        ->activate();
    putenv('OTEL_SDK_DISABLED=true');

    try {
        sdkHandlesFreshTracing();

        $trace = Langfuse::trace(new TraceBody(name: 'downstream'));
        $generation = $trace->generation(new GenerationBody(name: 'answer'));
        $span = $trace->span(new SpanBody(name: 'step'));
        $generation->score(new ScoreBody(name: 'quality', id: 'score-generation', value: 1));
        $span->score(new ScoreBody(name: 'quality', id: 'score-span', value: 2));
        Langfuse::flush();
    } finally {
        putenv('OTEL_SDK_DISABLED');
        $scope->detach();
    }

    $scores = [];

    foreach (Http::recorded() as [$request]) {
        if ($request->url() === 'https://handles.langfuse.com/api/public/scores') {
            $scores = [...$scores, ...array_column(json_decode($request->body(), true), null, 'id')];
        }
    }

    expect($generation->getId())->not->toBe($upstreamSpanId)
        ->and($span->getId())->not->toBe($upstreamSpanId)
        ->and($scores['score-generation']['traceId'])->toBe($trace->getId())
        ->and($scores['score-generation'])->not->toHaveKey('observationId')
        ->and($scores['score-span']['traceId'])->toBe($trace->getId())
        ->and($scores['score-span'])->not->toHaveKey('observationId');
});
