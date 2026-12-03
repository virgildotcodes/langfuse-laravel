<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use OpenTelemetry\API\LoggerHolder;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProviderBuilder;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;
use Psr\Log\NullLogger;
use Tests\Support\LangfuseTestState;
use Tests\Support\OtlpWire;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Dto\ExperimentContext;
use VirgilDotCodes\Langfuse\Dto\ExperimentItemContext;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\Enums\ObservationType;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\Objects\LangfuseGeneration;
use VirgilDotCodes\Langfuse\Objects\LangfuseSpan;
use VirgilDotCodes\Langfuse\Testing\RecordedObservation;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;

beforeEach(function () {
    config([
        'langfuse.public_key' => 'pk-context',
        'langfuse.secret_key' => 'sk-context',
        'langfuse.base_url' => 'https://context.langfuse.com',
        'langfuse.enabled' => true,
        'langfuse.flush_at' => 100,
        'langfuse.queue' => null,
    ]);

    LangfuseTestState::freshConfig(app());

    app()->instance(LangfuseTracing::class, new LangfuseTracing(
        container: app(),
        config: app(LangfuseConfig::class),
        registerShutdown: static function (callable $shutdown): void {},
    ));

    Http::fake(['context.langfuse.com/*' => Http::response('', 200)]);
});

/**
 * The posted span of the observation with the given name. Started with nothing
 * active, an observation is the child of a trace of the same name; this is the
 * child, not the trace's root.
 *
 * @return array<string, mixed>
 */
function contextApiObservation(string $name): array
{
    $spans = OtlpWire::spans();
    $matching = array_values(array_filter(
        $spans,
        fn(array $span): bool => $span['name'] === $name
            && ($spans[$span['parentSpanId'] ?? '']['name'] ?? null) !== null,
    ));

    if (count($matching) !== 1) {
        throw new RuntimeException(sprintf('Expected one observation named "%s", found %d.', $name, count($matching)));
    }

    return $matching[0];
}

/**
 * @return array<string, mixed>
 */
function contextApiAttributes(string $name): array
{
    return OtlpWire::attributes(contextApiObservation($name));
}

it('rethrows the original exception from nested observe() calls and ends every level once as an ERROR', function () {
    Log::spy();
    $failure = new RuntimeException('model unavailable');

    try {
        Langfuse::observe('pipeline', fn() => Langfuse::observe('retrieval', fn() => Langfuse::observe(
            'llm',
            function () use ($failure): never {
                throw $failure;
            },
            ObservationType::Generation,
        )));

        $this->fail('The exception was swallowed.');
    } catch (RuntimeException $caught) {
        expect($caught)->toBe($failure);
    }

    Langfuse::flush();

    $names = OtlpWire::names();
    sort($names);

    expect($names)->toBe(['llm', 'pipeline', 'pipeline', 'retrieval'])
        ->and(OtlpWire::spans())->toHaveCount(4);

    foreach (OtlpWire::spans() as $span) {
        expect(OtlpWire::attributes($span)['langfuse.observation.level'])->toBe('ERROR')
            ->and(OtlpWire::attributes($span)['langfuse.observation.status_message'])->toBe('model unavailable')
            ->and($span['status']['code'] ?? null)->toBe(2);
    }

    expect(contextApiAttributes('llm')['langfuse.observation.type'])->toBe('generation')
        ->and(contextApiAttributes('retrieval')['langfuse.observation.type'])->toBe('span');

    Log::shouldNotHaveReceived('warning');
});

/**
 * A stream observed as a generator: each item reports the span active while
 * the stream produced it.
 *
 * @return Generator<int, string>
 */
function contextApiStream(string $name, int $items): Generator
{
    return Langfuse::observe($name, function () use ($items): Generator {
        for ($item = 1; $item <= $items; $item++) {
            yield Span::getCurrent()->getContext()->getSpanId();
        }

        return $items;
    });
}

it('activates two interleaved streams on each resume and ends an abandoned one at shutdown', function () {
    $root = Context::getCurrent();
    $first = contextApiStream('first', 2);
    $second = contextApiStream('second', 2);
    $abandoned = contextApiStream('abandoned', 3);

    $seen = [];

    foreach ([$first, $second, $first, $second, $abandoned] as $stream) {
        $seen[] = $stream->current();
        expect(Context::getCurrent())->toBe($root, 'The caller context is restored at every yield.');
        $stream->next();
    }

    expect(Context::getCurrent())->toBe($root)
        ->and($first->valid())->toBeFalse()
        ->and($first->getReturn())->toBe(2)
        ->and($second->valid())->toBeFalse()
        ->and($abandoned->valid())->toBeTrue();

    Langfuse::shutdown();

    $first = contextApiObservation('first');
    $second = contextApiObservation('second');
    $abandonedSpan = contextApiObservation('abandoned');

    expect($seen)->toBe([
        $first['spanId'], $second['spanId'], $first['spanId'], $second['spanId'], $abandonedSpan['spanId'],
    ])
        ->and(OtlpWire::attributes($first))->not->toHaveKey('langfuse.observation.level')
        ->and(OtlpWire::attributes($first)['langfuse.observation.output'])->toBe('2')
        ->and(OtlpWire::attributes($abandonedSpan)['langfuse.observation.level'])->toBe('WARNING')
        ->and(OtlpWire::attributes($abandonedSpan)['langfuse.observation.status_message'])->toBe('ended by shutdown')
        ->and(Context::getCurrent())->toBe($root);
});

it('passes sent values and thrown exceptions through an observed stream, which ends as an ERROR', function () {
    $stream = Langfuse::observe('echo', function (): Generator {
        $received = yield 'ready';

        try {
            yield "got {$received}";
        } catch (LogicException $exception) {
            throw new RuntimeException('stream failed: ' . $exception->getMessage());
        }
    });

    expect($stream->current())->toBe('ready')
        ->and($stream->send('ping'))->toBe('got ping');

    expect(fn() => $stream->throw(new LogicException('cancelled')))
        ->toThrow(RuntimeException::class, 'stream failed: cancelled');

    Langfuse::flush();

    expect(contextApiAttributes('echo')['langfuse.observation.level'])->toBe('ERROR')
        ->and(contextApiAttributes('echo')['langfuse.observation.status_message'])->toBe('stream failed: cancelled');
});

it('ends an active observation left open at shutdown as a WARNING and restores the host span it started under', function () {
    $host = (new TracerProviderBuilder())->build()->getTracer('host')->spanBuilder('GET /reports')->startSpan();
    $hostScope = $host->activate();

    try {
        $entered = Context::getCurrent();
        $observation = Langfuse::startActiveObservation('report');

        // The host span belongs to another tracer provider, so it stays the active span.
        expect(Span::getCurrent())->toBe($host)
            ->and(Langfuse::currentObservation())->toBe($observation);

        Langfuse::shutdown();

        expect(Context::getCurrent())->toBe($entered)
            ->and(Langfuse::currentObservation())->toBeNull();
    } finally {
        $hostScope->detach();
    }

    $report = contextApiObservation('report');
    $trace = OtlpWire::spans()[$report['parentSpanId']];

    expect(OtlpWire::attributes($report)['langfuse.observation.level'])->toBe('WARNING')
        ->and(OtlpWire::attributes($report)['langfuse.observation.status_message'])->toBe('ended by shutdown')
        ->and($trace['parentSpanId'])->toBe($host->getContext()->getSpanId())
        ->and($report['traceId'])->toBe($host->getContext()->getTraceId());
});

it('leaves an APM span of its own provider active inside observe(), while observations still nest under each other', function () {
    $apm = new InMemoryExporter();
    $tracer = (new TracerProviderBuilder())->addSpanProcessor(new SimpleSpanProcessor($apm))->build()->getTracer('apm');
    $request = $tracer->spanBuilder('GET /orders')->startSpan();
    $scope = $request->activate();

    try {
        $current = Langfuse::observe('outer', function (LangfuseSpan $outer) use ($tracer): ?LangfuseSpan {
            $tracer->spanBuilder('apm query')->startSpan()->end();
            Langfuse::propagateAttributes(['userId' => 'user-9'], fn() => Langfuse::observe('inner', fn() => null));

            return Langfuse::currentObservation() === $outer ? $outer : null;
        });
    } finally {
        $scope->detach();
        $request->end();
    }

    Langfuse::flush();

    expect(contextApiRecorded($apm, 'apm query')->getParentSpanId())->toBe($request->getContext()->getSpanId())
        ->and($current)->not->toBeNull()
        ->and(contextApiObservation('inner')['parentSpanId'])->toBe($current?->getId())
        ->and(contextApiAttributes('inner')['user.id'])->toBe('user-9')
        ->and(contextApiAttributes('outer')['user.id'])->toBe('user-9')
        ->and(contextApiObservation('outer')['traceId'])->toBe($request->getContext()->getTraceId());
});

it('restores the right context and logs a warning when active observations end out of order', function () {
    Log::spy();
    $outer = Langfuse::startActiveObservation('outer');
    $inner = Langfuse::startActiveObservation('inner', ObservationType::Generation);

    expect($inner)->toBeInstanceOf(LangfuseGeneration::class)
        ->and(Langfuse::currentObservation())->toBe($inner);

    $outer->end();

    expect(Langfuse::currentObservation())->toBe($inner)
        ->and(Span::getCurrent()->getContext()->getSpanId())->toBe($inner->getId());

    $inner->end();

    expect(Context::getCurrent())->toBe(Context::getRoot())
        ->and(Langfuse::currentObservation())->toBeNull();

    Langfuse::flush();

    expect(contextApiObservation('inner')['parentSpanId'])->toBe($outer->getId());

    Log::shouldHaveReceived('warning')
        ->once()
        ->with('Langfuse active observation ended before the ones started inside it', ['open' => 1]);
});

it('nests observations started inside an active one under it and ends them in order', function () {
    $outer = Langfuse::startActiveObservation('agent', ObservationType::Agent);

    $result = Langfuse::observe('tool', function (LangfuseSpan $tool) use ($outer): string {
        expect(Langfuse::currentObservation())->toBe($tool);

        return Langfuse::observe('lookup', fn(): string => 'found', ObservationType::Retriever);
    }, ObservationType::Tool);

    expect(Langfuse::currentObservation())->toBe($outer);

    $outer->end(output: $result);
    Langfuse::flush();

    $spans = OtlpWire::spans();
    $tool = contextApiObservation('tool');
    $lookup = contextApiObservation('lookup');

    expect($result)->toBe('found')
        ->and($tool['parentSpanId'])->toBe($outer->getId())
        ->and($lookup['parentSpanId'])->toBe($tool['spanId'])
        ->and(OtlpWire::attributes($tool)['langfuse.observation.type'])->toBe('tool')
        ->and(OtlpWire::attributes($lookup)['langfuse.observation.type'])->toBe('retriever')
        ->and(OtlpWire::attributes($lookup)['langfuse.observation.output'])->toBe('found')
        ->and(OtlpWire::attributes($spans[$outer->getId()])['langfuse.observation.type'])->toBe('agent')
        ->and(Context::getCurrent())->toBe(Context::getRoot());
});

/**
 * App-provider mode: the host's provider feeds its APM and Langfuse.
 */
function contextApiHostProvider(InMemoryExporter $apm): TracerProviderInterface
{
    $host = (new TracerProviderBuilder())
        ->addSpanProcessor(new SimpleSpanProcessor($apm))
        ->addSpanProcessor(Langfuse::spanProcessor())
        ->build();

    Langfuse::useTracerProvider($host);

    return $host;
}

function contextApiRecorded(InMemoryExporter $exporter, string $name): SpanDataInterface
{
    foreach ($exporter->getSpans() as $span) {
        if ($span->getName() === $name) {
            return $span;
        }
    }

    throw new RuntimeException("No span named {$name} was recorded.");
}

const CONTEXT_API_PROPAGATED = [
    'user.id' => 'user-7',
    'session.id' => 'session-3',
    'langfuse.trace.tags' => ['beta', 'eu'],
    'langfuse.trace.metadata.plan' => 'pro',
    'langfuse.experiment.id' => 'exp-1',
    'langfuse.experiment.name' => 'Prompt v2',
    'langfuse.experiment.dataset.id' => 'dataset-9',
];

function contextApiPropagate(callable $fn): mixed
{
    return Langfuse::propagateAttributes([
        'userId' => 'user-7',
        'sessionId' => 'session-3',
        'tags' => ['beta', 'eu'],
        'metadata' => ['plan' => 'pro'],
        'experiment' => new ExperimentContext(id: 'exp-1', name: 'Prompt v2', datasetId: 'dataset-9'),
    ], $fn);
}

it('propagates identity, tags, metadata and the experiment to the active span and every span started inside', function () {
    $apm = new InMemoryExporter();
    $host = contextApiHostProvider($apm);

    Langfuse::observe('request', fn() => contextApiPropagate(function () use ($host): void {
        Langfuse::observe('child', fn() => null);

        $host->getTracer('acme.llm')->spanBuilder('chat model')
            ->setAttribute('gen_ai.request.model', 'model-a')
            ->startSpan()
            ->end();
    }));

    Langfuse::flush();

    foreach (['request', 'child', 'chat model'] as $name) {
        $attributes = $name === 'chat model'
            ? OtlpWire::attributes(OtlpWire::named($name))
            : contextApiAttributes($name);

        expect(array_intersect_key($attributes, CONTEXT_API_PROPAGATED))->toEqual(CONTEXT_API_PROPAGATED);
    }

    expect(contextApiRecorded($apm, 'chat model')->getAttributes()->get('user.id'))->toBe('user-7')
        ->and(Context::getCurrent())->toBe(Context::getRoot());
});

it('combines nested propagated attributes and stops propagating when the callback returns', function () {
    Langfuse::observe('outer', fn() => Langfuse::propagateAttributes(
        ['userId' => 'user-1', 'tags' => ['a'], 'metadata' => ['region' => 'eu']],
        fn() => Langfuse::propagateAttributes(
            ['sessionId' => 'session-2', 'tags' => ['b'], 'metadata' => ['tier' => 'gold']],
            fn() => Langfuse::observe('inner', fn() => null),
        ),
    ));
    Langfuse::observe('after', fn() => null);
    Langfuse::flush();

    $inner = contextApiAttributes('inner');

    expect($inner['user.id'])->toBe('user-1')
        ->and($inner['session.id'])->toBe('session-2')
        ->and($inner['langfuse.trace.tags'])->toBe(['a', 'b'])
        ->and($inner['langfuse.trace.metadata.region'])->toBe('eu')
        ->and($inner['langfuse.trace.metadata.tier'])->toBe('gold')
        ->and(contextApiAttributes('after'))->not->toHaveKey('user.id');
});

it('gives the active observation the combined values of nested propagateAttributes() calls, as its children get them', function () {
    Langfuse::observe('active', fn() => Langfuse::propagateAttributes(
        ['tags' => ['outer']],
        fn() => Langfuse::propagateAttributes(
            ['tags' => ['inner']],
            fn() => Langfuse::observe('child', fn() => null),
        ),
    ));
    Langfuse::flush();

    expect(contextApiAttributes('active')['langfuse.trace.tags'])->toBe(['outer', 'inner'])
        ->and(contextApiAttributes('child')['langfuse.trace.tags'])->toBe(['outer', 'inner']);
});

it('keeps a span\'s propagated and own trace metadata together within the cap, and its name and late output', function () {
    Log::spy();
    $own = [];
    $propagated = [];

    for ($index = 0; $index < 64; $index++) {
        $own["own_{$index}"] = $index;
        $propagated["propagated_{$index}"] = $index;
    }

    Langfuse::propagateAttributes(['metadata' => $propagated], function () use ($own): void {
        $trace = Langfuse::trace(new TraceBody(name: 'crowded', metadata: $own));
        $trace->generation(new GenerationBody(name: 'llm'))->end(output: 'generated');
        $trace->end(output: 'late output');
    });
    Langfuse::flush();

    $traceMetadataKeys = fn(array $attributes): array => array_filter(
        array_keys($attributes),
        fn(string $key): bool => str_starts_with($key, 'langfuse.trace.metadata.'),
    );
    $root = OtlpWire::attributes(OtlpWire::named('crowded'));
    $generation = OtlpWire::attributes(OtlpWire::named('llm'));

    expect($traceMetadataKeys($root))->toHaveCount(64)
        ->and($traceMetadataKeys($generation))->toHaveCount(64)
        ->and($root['langfuse.trace.name'])->toBe('crowded')
        ->and($root['langfuse.observation.output'])->toBe('late output')
        ->and($generation['langfuse.observation.output'])->toBe('generated');

    Log::shouldHaveReceived('warning')->with('Langfuse metadata keys dropped', Mockery::any())->twice();
});

it('keeps the own attributes of host spans already at their attribute limit', function () {
    $apm = new InMemoryExporter();
    $host = contextApiHostProvider($apm);
    $tracer = $host->getTracer('host');

    $own = [];
    for ($index = 0; $index < 128; $index++) {
        $own["host.attribute.{$index}"] = $index;
    }

    // The SDK reports each dropped attribute; the drop is what this test expects.
    LoggerHolder::set(new NullLogger());
    $active = $tracer->spanBuilder('active at limit')->setAttributes($own)->startSpan();
    $scope = $active->activate();

    try {
        contextApiPropagate(function () use ($tracer, $own): void {
            $tracer->spanBuilder('started at limit')->setAttributes($own)->startSpan()->end();
        });
    } finally {
        $scope->detach();
        $active->end();
        LoggerHolder::unset();
    }

    foreach (['active at limit', 'started at limit'] as $name) {
        $attributes = contextApiRecorded($apm, $name)->getAttributes();

        expect($attributes->toArray())->toBe($own)
            ->and($attributes->getDroppedAttributesCount())->toBeGreaterThan(0);
    }
});

it('sends an attribute a library sets on the active generation to Langfuse', function () {
    Langfuse::observe('completion', function (): void {
        Span::getCurrent()->setAttribute('gen_ai.usage.input_tokens', 12);
    }, ObservationType::Generation);

    Langfuse::flush();

    $attributes = contextApiAttributes('completion');

    expect($attributes['gen_ai.usage.input_tokens'])->toBe(12)
        ->and($attributes['langfuse.observation.type'])->toBe('generation');
});

/**
 * Observed work: a propagated user, a generation, a tool that fails and an
 * active observation left open for shutdown.
 */
function contextApiParityScenario(): void
{
    Langfuse::observe('pipeline', fn() => Langfuse::propagateAttributes(
        ['userId' => 'user-1', 'tags' => ['parity'], 'metadata' => ['tier' => 'gold']],
        function (): string {
            try {
                Langfuse::observe('tool', function (): never {
                    throw new RuntimeException('tool failed');
                }, ObservationType::Tool);
            } catch (RuntimeException) {
            }

            return Langfuse::observe('llm', fn(): string => 'answer', ObservationType::Generation);
        },
    ));

    Langfuse::startActiveObservation('left open');
    Langfuse::shutdown();
}

/**
 * Each span as its name, its parent's name and its attributes, in a stable order.
 *
 * @param list<array{name: string, spanId: string, parentSpanId: ?string, attributes: array<string, mixed>}> $spans
 * @return list<array{string, ?string, array<string, mixed>}>
 */
function contextApiShape(array $spans): array
{
    $names = array_column($spans, 'name', 'spanId');
    $shape = array_map(fn(array $span): array => [
        $span['name'],
        $names[$span['parentSpanId'] ?? ''] ?? null,
        $span['attributes'],
    ], $spans);

    usort($shape, fn(array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

    return $shape;
}

it('records with the fake what the real client sends for observe() and propagateAttributes()', function () {
    contextApiParityScenario();

    $real = contextApiShape(array_values(array_map(fn(array $span): array => [
        'name' => $span['name'],
        'spanId' => $span['spanId'],
        'parentSpanId' => $span['parentSpanId'] ?? null,
        'attributes' => OtlpWire::attributes($span),
    ], OtlpWire::spans())));

    $fake = Langfuse::fake();
    contextApiParityScenario();

    $recorded = contextApiShape(array_map(fn(RecordedObservation $observation): array => [
        'name' => $observation->name(),
        'spanId' => $observation->spanId(),
        'parentSpanId' => $observation->parentSpanId(),
        'attributes' => $observation->attributes(),
    ], $fake->observations()));

    expect($real)->toHaveCount(6)
        ->and($recorded)->toEqual($real)
        ->and(Context::getCurrent())->toBe(Context::getRoot());

    $fake->assertSpanEnded('tool')->assertGenerationEnded('llm');
});

it('nests an observation started inside a generation under that generation', function () {
    Langfuse::observe('llm', fn() => Langfuse::observe('tool call', function (LangfuseSpan $tool): void {
        expect(Langfuse::currentObservation())->toBe($tool);
    }, ObservationType::Tool), ObservationType::Generation);

    Langfuse::flush();

    expect(contextApiObservation('tool call')['parentSpanId'])->toBe(contextApiObservation('llm')['spanId']);
});

it('ends the implicit trace with the output and level an observe() callback only updated', function () {
    Langfuse::observe('answer', function (LangfuseSpan $span): void {
        $span->update(new SpanBody(output: 'the answer', level: ObservationLevel::WARNING, statusMessage: 'slow'));
    });

    Langfuse::flush();

    $observation = contextApiObservation('answer');
    $root = OtlpWire::spans()[$observation['parentSpanId']];

    foreach ([$observation, $root] as $span) {
        expect(OtlpWire::attributes($span))->toMatchArray([
            'langfuse.observation.output' => 'the answer',
            'langfuse.observation.level' => 'WARNING',
            'langfuse.observation.status_message' => 'slow',
        ]);
    }
});

it('keeps an observation a stream started and left open across a yield out of the caller, and current in the stream', function () {
    Log::spy();
    $entered = Context::getCurrent();

    $stream = Langfuse::observe('outer', function (): Generator {
        $inner = Langfuse::startActiveObservation('inner');

        yield Langfuse::currentObservation()?->getBody()->name;
        yield Langfuse::currentObservation()?->getBody()->name;

        $inner->end();

        yield Langfuse::currentObservation()?->getBody()->name;
    });

    $seen = [];

    foreach ($stream as $name) {
        $seen[] = $name;
        expect(Context::getCurrent())->toBe($entered, 'The caller context is restored at every yield.');
    }

    Langfuse::flush();

    expect($seen)->toBe(['inner', 'inner', 'outer'])
        ->and(contextApiObservation('inner')['parentSpanId'])->toBe(contextApiObservation('outer')['spanId']);

    Log::shouldNotHaveReceived('warning');
});

it('lets propagated attributes win over the trace\'s own on its root, as they do on its children', function () {
    Langfuse::propagateAttributes(['userId' => 'user-propagated', 'tags' => ['propagated']], function (): void {
        $trace = Langfuse::trace(new TraceBody(name: 'own-values', userId: 'user-own', tags: ['own']));
        $trace->span(new SpanBody(name: 'child'))->end();
        $trace->end();
    });

    Langfuse::flush();

    foreach (['own-values', 'child'] as $name) {
        expect(OtlpWire::attributes(OtlpWire::named($name)))->toMatchArray([
            'user.id' => 'user-propagated',
            'langfuse.trace.tags' => ['propagated'],
        ]);
    }
});

it('keeps the propagated user on a generation an update changes, as on its root', function () {
    $generation = Langfuse::propagateAttributes(['userId' => 'delegated'], function () {
        $trace = Langfuse::trace(new TraceBody(name: 'delegated-run', userId: 'account'));
        $generation = $trace->generation(new GenerationBody(name: 'llm', model: 'm1'));
        $generation->update(new GenerationBody(model: 'm2'));

        return $generation;
    });

    $generation->update(new GenerationBody(metadata: ['late' => true]));
    $generation->end();
    Langfuse::shutdown();

    expect(OtlpWire::attributes(OtlpWire::named('delegated-run'))['user.id'])->toBe('delegated')
        ->and(OtlpWire::attributes(OtlpWire::named('llm')))->toMatchArray([
            'user.id' => 'delegated',
            'langfuse.observation.model.name' => 'm2',
        ]);
});

it('only runs the callback, stamping nothing, when Langfuse is disabled', function (Closure $disable) {
    $restore = $disable();

    try {
        LangfuseTestState::freshConfig(app());
        app()->instance(LangfuseTracing::class, new LangfuseTracing(
            container: app(),
            config: app(LangfuseConfig::class),
            registerShutdown: static function (callable $shutdown): void {},
        ));

        $apm = new InMemoryExporter();
        $host = contextApiHostProvider($apm);
        $active = $host->getTracer('host')->spanBuilder('GET /orders')->startSpan();
        $scope = $active->activate();

        try {
            $result = contextApiPropagate(function () use ($host): string {
                $host->getTracer('host')->spanBuilder('inside')->startSpan()->end();

                return 'ran';
            });
        } finally {
            $scope->detach();
            $active->end();
        }
    } finally {
        $restore();
    }

    expect($result)->toBe('ran');

    foreach (['GET /orders', 'inside'] as $name) {
        expect(contextApiRecorded($apm, $name)->getAttributes()->toArray())
            ->not->toHaveKeys(['user.id', 'session.id', 'langfuse.trace.metadata.plan', 'langfuse.experiment.id']);
    }
})->with([
    'LANGFUSE_ENABLED=false' => [function (): Closure {
        config(['langfuse.enabled' => false]);

        return static function (): void {};
    }],
    'OTEL_SDK_DISABLED=true' => [function (): Closure {
        putenv('OTEL_SDK_DISABLED=true');

        return static function (): void {
            putenv('OTEL_SDK_DISABLED');
        };
    }],
]);

it('leaves the host span active inside observe() and startActiveObservation() when Langfuse is disabled', function (Closure $disable) {
    $restore = $disable();

    try {
        LangfuseTestState::freshConfig(app());
        app()->instance(LangfuseTracing::class, new LangfuseTracing(
            container: app(),
            config: app(LangfuseConfig::class),
            registerShutdown: static function (callable $shutdown): void {},
        ));

        $apm = new InMemoryExporter();
        $host = contextApiHostProvider($apm);
        $active = $host->getTracer('host')->spanBuilder('GET /orders')->startSpan();
        $scope = $active->activate();

        try {
            $result = Langfuse::observe('work', function (): string {
                Span::getCurrent()->setAttribute('app.observed', 'kept');

                return 'ran';
            });

            $observation = Langfuse::startActiveObservation('step');
            Span::getCurrent()->setAttribute('app.started', 'kept');
            $observation->end();
        } finally {
            $scope->detach();
            $active->end();
        }
    } finally {
        $restore();
    }

    expect($result)->toBe('ran')
        ->and(contextApiRecorded($apm, 'GET /orders')->getAttributes()->toArray())->toMatchArray([
            'app.observed' => 'kept',
            'app.started' => 'kept',
        ]);
})->with([
    'LANGFUSE_ENABLED=false' => [function (): Closure {
        config(['langfuse.enabled' => false]);

        return static function (): void {};
    }],
    'OTEL_SDK_DISABLED=true' => [function (): Closure {
        putenv('OTEL_SDK_DISABLED=true');

        return static function (): void {
            putenv('OTEL_SDK_DISABLED');
        };
    }],
]);

it('links a library span inside an activated observation of an experiment item trace to the item', function () {
    $apm = new InMemoryExporter();
    $host = contextApiHostProvider($apm);

    $trace = Langfuse::trace((new TraceBody(name: 'item-run'))->forExperimentItem(
        new ExperimentContext(id: 'exp-1', name: 'Experiment', metadata: ['trial' => 'b']),
        new ExperimentItemContext(itemId: 'item-7', version: 'v3'),
    ));
    $generation = $trace->generation(new GenerationBody(name: 'llm'));

    Langfuse::activeObservations()->run($generation, function () use ($host): void {
        $host->getTracer('acme.llm')->spanBuilder('chat model')
            ->setAttribute('gen_ai.request.model', 'model-a')
            ->startSpan()
            ->end();
    });

    $generation->end();
    $trace->end();
    Langfuse::flush();

    $child = OtlpWire::named('chat model');

    expect($child['parentSpanId'])->toBe($generation->getId())
        ->and(OtlpWire::attributes($child))->toMatchArray([
            'langfuse.experiment.item.id' => 'item-7',
            'langfuse.experiment.item.root_observation_id' => $trace->getRootObservationId(),
            'langfuse.experiment.item.version' => 'v3',
            'langfuse.experiment.metadata.trial' => 'b',
        ]);
});
