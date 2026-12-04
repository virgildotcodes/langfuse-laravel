<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\Context\Context;
use Tests\Support\LangfuseTestState;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Dto\EventBody;
use VirgilDotCodes\Langfuse\Dto\ExperimentContext;
use VirgilDotCodes\Langfuse\Dto\ExperimentItemContext;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Dto\Usage;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\Enums\ObservationType;
use VirgilDotCodes\Langfuse\Tracing\Attributes\ObservationAttributes;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;

const ATTRIBUTE_CONTRACT_URL = 'https://attributes.langfuse.com/api/public/otel/v1/traces';
const ATTRIBUTE_CONTRACT_FAKE = 'attributes.langfuse.com/api/public/otel/v1/traces';

beforeEach(function () {
    config([
        'langfuse.public_key' => 'pk-attributes',
        'langfuse.secret_key' => 'sk-attributes',
        'langfuse.base_url' => 'https://attributes.langfuse.com',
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

    Http::fake([ATTRIBUTE_CONTRACT_FAKE => Http::response('', 200)]);
});

/**
 * A root span started through the package tracer and given the trace's root attributes.
 */
function attributeContractRoot(TraceBody $trace, string $name = 'root'): SpanInterface
{
    $root = app(LangfuseTracing::class)->tracer()->spanBuilder($name)->startSpan();
    $root->setAttributes((new ObservationAttributes())->forRoot($trace, $root->getContext()->getSpanId()));

    return $root;
}

/**
 * A child of the root, started with its observation attributes on the span builder.
 */
function attributeContractChild(
    SpanInterface $root,
    TraceBody $trace,
    SpanBody|GenerationBody|EventBody $body,
    string $name,
): SpanInterface {
    return app(LangfuseTracing::class)->tracer()
        ->spanBuilder($name)
        ->setParent($root->storeInContext(Context::getRoot()))
        ->setAttributes((new ObservationAttributes())->forObservation($body, $trace, $root->getContext()->getSpanId()))
        ->startSpan();
}

/**
 * Every span posted to Langfuse after a flush, keyed by span name.
 *
 * @return array<string, array<string, mixed>>
 */
function attributeContractWire(): array
{
    app(LangfuseTracing::class)->forceFlush();

    $spans = [];

    foreach (Http::recorded() as [$request]) {
        if ($request->url() !== ATTRIBUTE_CONTRACT_URL) {
            continue;
        }

        $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);

        foreach ($body['resourceSpans'] ?? [] as $resource) {
            foreach ($resource['scopeSpans'] ?? [] as $scope) {
                foreach ($scope['spans'] ?? [] as $span) {
                    $spans[$span['name']] = $span;
                }
            }
        }
    }

    return $spans;
}

/**
 * The span's attributes as they went over the wire, in order: key => OTLP value.
 *
 * @param array<string, mixed> $span
 * @return array<string, array<string, mixed>>
 */
function attributeContractAttributes(array $span): array
{
    return array_column($span['attributes'] ?? [], 'value', 'key');
}

it('puts the trace fields on the root with identity first and typed metadata last', function () {
    $trace = new TraceBody(
        name: 'checkout',
        userId: 'user-7',
        sessionId: 'session-9',
        release: 'r-42',
        version: 'v3',
        input: 'What is the total?',
        output: ['total' => 15],
        metadata: ['count' => 3, 'ratio' => 0.5, 'flag' => true, 'label' => 'blue', 'nested' => ['a' => 1]],
        tags: ['beta', 'eu'],
        public: true,
        environment: 'staging',
    );

    attributeContractRoot($trace)->end();

    $attributes = attributeContractAttributes(attributeContractWire()['root']);

    expect(array_slice(array_keys($attributes), 0, 4))->toBe([
        'langfuse.trace.name',
        'user.id',
        'session.id',
        'langfuse.observation.type',
    ])
        ->and(array_slice(array_keys($attributes), -5))->toBe([
            'langfuse.trace.metadata.count',
            'langfuse.trace.metadata.ratio',
            'langfuse.trace.metadata.flag',
            'langfuse.trace.metadata.label',
            'langfuse.trace.metadata.nested',
        ])
        ->and($attributes['langfuse.trace.name'])->toBe(['stringValue' => 'checkout'])
        ->and($attributes['user.id'])->toBe(['stringValue' => 'user-7'])
        ->and($attributes['session.id'])->toBe(['stringValue' => 'session-9'])
        ->and($attributes['langfuse.observation.type'])->toBe(['stringValue' => 'span'])
        ->and($attributes['langfuse.trace.tags'])->toBe(['arrayValue' => ['values' => [
            ['stringValue' => 'beta'],
            ['stringValue' => 'eu'],
        ]]])
        ->and($attributes['langfuse.trace.public'])->toBe(['boolValue' => true])
        ->and($attributes['langfuse.version'])->toBe(['stringValue' => 'v3'])
        ->and($attributes['langfuse.release'])->toBe(['stringValue' => 'r-42'])
        ->and($attributes['langfuse.environment'])->toBe(['stringValue' => 'staging'])
        ->and($attributes['langfuse.observation.input'])->toBe(['stringValue' => 'What is the total?'])
        ->and($attributes['langfuse.observation.output'])->toBe(['stringValue' => '{"total":15}'])
        ->and($attributes['langfuse.trace.metadata.count'])->toBe(['intValue' => '3'])
        ->and($attributes['langfuse.trace.metadata.ratio'])->toBe(['doubleValue' => 0.5])
        ->and($attributes['langfuse.trace.metadata.flag'])->toBe(['boolValue' => true])
        ->and($attributes['langfuse.trace.metadata.label'])->toBe(['stringValue' => 'blue'])
        ->and($attributes['langfuse.trace.metadata.nested'])->toBe(['stringValue' => '{"a":1}'])
        ->and($attributes)->not->toHaveKeys([
            'langfuse.user.id',
            'langfuse.session.id',
            'langfuse.observation.level',
            'langfuse.observation.status_message',
        ]);
});

it('marks each observation type and carries the trace identity onto the child', function (
    SpanBody|GenerationBody|EventBody $body,
    string $type,
) {
    $trace = new TraceBody(name: 'checkout', userId: 'user-7', sessionId: 'session-9');
    $root = attributeContractRoot($trace);
    attributeContractChild($root, $trace, $body, 'child')->end();
    $root->end();

    $attributes = attributeContractAttributes(attributeContractWire()['child']);

    expect(array_slice($attributes, 0, 4, true))->toBe([
        'langfuse.trace.name' => ['stringValue' => 'checkout'],
        'user.id' => ['stringValue' => 'user-7'],
        'session.id' => ['stringValue' => 'session-9'],
        'langfuse.observation.type' => ['stringValue' => $type],
    ]);
})->with([
    'span' => [new SpanBody(), 'span'],
    'generation' => [new GenerationBody(), 'generation'],
    'event' => [new EventBody(), 'event'],
    'agent' => [new SpanBody(type: ObservationType::Agent), 'agent'],
    'tool' => [new SpanBody(type: ObservationType::Tool), 'tool'],
    'chain' => [new SpanBody(type: ObservationType::Chain), 'chain'],
    'retriever' => [new SpanBody(type: ObservationType::Retriever), 'retriever'],
    'evaluator' => [new SpanBody(type: ObservationType::Evaluator), 'evaluator'],
    'embedding' => [new SpanBody(type: ObservationType::Embedding), 'embedding'],
    'guardrail' => [new SpanBody(type: ObservationType::Guardrail), 'guardrail'],
]);

it('puts the observation fields on a child, its version and environment winning over the trace', function () {
    $trace = new TraceBody(name: 'checkout', version: 'trace-v', metadata: ['tenant' => 'acme'], environment: 'production');
    $root = attributeContractRoot($trace);
    attributeContractChild($root, $trace, new SpanBody(
        input: ['question' => 'total?'],
        output: 'fifteen',
        metadata: ['attempt' => 2, 'cached' => false],
        level: ObservationLevel::WARNING,
        statusMessage: 'retried once',
        version: 'span-v',
        environment: 'staging',
    ), 'child')->end();
    $root->end();

    $attributes = attributeContractAttributes(attributeContractWire()['child']);

    expect(array_slice(array_keys($attributes), -3))->toBe([
        'langfuse.trace.metadata.tenant',
        'langfuse.observation.metadata.attempt',
        'langfuse.observation.metadata.cached',
    ])
        ->and($attributes['langfuse.observation.type'])->toBe(['stringValue' => 'span'])
        ->and($attributes['langfuse.observation.level'])->toBe(['stringValue' => 'WARNING'])
        ->and($attributes['langfuse.observation.status_message'])->toBe(['stringValue' => 'retried once'])
        ->and($attributes['langfuse.observation.input'])->toBe(['stringValue' => '{"question":"total?"}'])
        ->and($attributes['langfuse.observation.output'])->toBe(['stringValue' => 'fifteen'])
        ->and($attributes['langfuse.version'])->toBe(['stringValue' => 'span-v'])
        ->and($attributes['langfuse.environment'])->toBe(['stringValue' => 'staging'])
        ->and($attributes['langfuse.trace.metadata.tenant'])->toBe(['stringValue' => 'acme'])
        ->and($attributes['langfuse.observation.metadata.attempt'])->toBe(['intValue' => '2'])
        ->and($attributes['langfuse.observation.metadata.cached'])->toBe(['boolValue' => false]);
});

it('puts the generation fields on a generation', function () {
    $trace = new TraceBody(name: 'checkout');
    $root = attributeContractRoot($trace);
    attributeContractChild($root, $trace, new GenerationBody(
        completionStartTime: '2026-12-03T10:00:01.250Z',
        model: 'gpt-5',
        modelParameters: ['temperature' => 0.2, 'max_tokens' => 400],
        usage: new Usage(input: 10, output: 20, total: 30, inputCost: 0.001, details: ['cached' => 4]),
        promptName: 'checkout-prompt',
        promptVersion: 3,
    ), 'generation')->end();
    $root->end();

    $attributes = attributeContractAttributes(attributeContractWire()['generation']);

    expect($attributes['langfuse.observation.type'])->toBe(['stringValue' => 'generation'])
        ->and($attributes['langfuse.observation.model.name'])->toBe(['stringValue' => 'gpt-5'])
        ->and($attributes['langfuse.observation.model.parameters'])
        ->toBe(['stringValue' => '{"temperature":0.2,"max_tokens":400}'])
        ->and($attributes['langfuse.observation.usage_details'])
        ->toBe(['stringValue' => '{"input":10,"output":20,"total":30,"cached":4}'])
        ->and($attributes['langfuse.observation.cost_details'])->toBe(['stringValue' => '{"input":0.001}'])
        ->and($attributes['langfuse.observation.prompt.name'])->toBe(['stringValue' => 'checkout-prompt'])
        ->and($attributes['langfuse.observation.prompt.version'])->toBe(['intValue' => '3'])
        ->and($attributes['langfuse.observation.completion_start_time'])
        ->toBe(['stringValue' => '2026-12-03T10:00:01.250Z']);
});

it('links the item root and its descendants to the experiment, describing the item on the root only', function () {
    $trace = (new TraceBody(name: 'experiment run'))->forExperimentItem(
        new ExperimentContext(
            id: 'exp-1',
            name: 'Prompt v2',
            datasetId: 'dataset-3',
            description: 'Compares prompt v2',
            metadata: ['model' => 'gpt-5'],
        ),
        new ExperimentItemContext(
            itemId: 'item-5',
            expectedOutput: ['answer' => 15],
            version: '2026-12-01T00:00:00Z',
            metadata: ['difficulty' => 'hard'],
        ),
    );
    $root = attributeContractRoot($trace);
    $rootId = $root->getContext()->getSpanId();
    $child = attributeContractChild($root, $trace, new SpanBody(), 'child');
    app(LangfuseTracing::class)->tracer()
        ->spanBuilder('grandchild')
        ->setParent($child->storeInContext(Context::getRoot()))
        ->setAttributes((new ObservationAttributes())->forObservation(new EventBody(), $trace, $rootId))
        ->startSpan()
        ->end();
    $child->end();
    $root->end();

    $wire = attributeContractWire();
    $everySpan = [
        'langfuse.experiment.id' => ['stringValue' => 'exp-1'],
        'langfuse.experiment.name' => ['stringValue' => 'Prompt v2'],
        'langfuse.experiment.dataset.id' => ['stringValue' => 'dataset-3'],
        'langfuse.experiment.item.id' => ['stringValue' => 'item-5'],
        'langfuse.experiment.item.root_observation_id' => ['stringValue' => $rootId],
        'langfuse.experiment.item.version' => ['stringValue' => '2026-12-01T00:00:00Z'],
        'langfuse.experiment.metadata.model' => ['stringValue' => 'gpt-5'],
    ];
    $itemRootOnly = [
        'langfuse.experiment.description' => ['stringValue' => 'Compares prompt v2'],
        'langfuse.experiment.item.expected_output' => ['stringValue' => '{"answer":15}'],
        'langfuse.experiment.item.metadata.difficulty' => ['stringValue' => 'hard'],
    ];

    expect(attributeContractAttributes($wire['root']))->toMatchArray([...$everySpan, ...$itemRootOnly]);

    foreach (['child', 'grandchild'] as $descendant) {
        expect(attributeContractAttributes($wire[$descendant]))
            ->toMatchArray($everySpan)
            ->not->toHaveKeys(array_keys($itemRootOnly));
    }
});

it('keeps 64 metadata keys with one warning, leaving room for identity and an output written at the end', function () {
    Log::spy();
    $metadata = [];

    for ($key = 1; $key <= 1100; $key++) {
        $metadata["key{$key}"] = $key;
    }

    $trace = new TraceBody(name: 'checkout', userId: 'user-7', sessionId: 'session-9');
    $root = attributeContractRoot($trace);
    $child = attributeContractChild($root, $trace, new SpanBody(metadata: $metadata), 'child');
    $outputAtStart = $child->getAttribute('langfuse.observation.output');
    $child->setAttributes((new ObservationAttributes())->forObservation(
        new SpanBody(output: 'fifteen'),
        $trace,
        $root->getContext()->getSpanId(),
    ));
    $child->end();
    $root->end();

    $attributes = attributeContractAttributes(attributeContractWire()['child']);
    $metadataKeys = array_filter(
        array_keys($attributes),
        fn(string $key): bool => str_starts_with($key, 'langfuse.observation.metadata.'),
    );

    expect($outputAtStart)->toBeNull()
        ->and($metadataKeys)->toHaveCount(64)
        ->and($attributes['langfuse.observation.metadata.key1'])->toBe(['intValue' => '1'])
        ->and($attributes['langfuse.observation.metadata.key64'])->toBe(['intValue' => '64'])
        ->and($attributes)->not->toHaveKey('langfuse.observation.metadata.key65')
        ->and($attributes)->toMatchArray([
            'langfuse.trace.name' => ['stringValue' => 'checkout'],
            'user.id' => ['stringValue' => 'user-7'],
            'session.id' => ['stringValue' => 'session-9'],
            'langfuse.observation.type' => ['stringValue' => 'span'],
            'langfuse.observation.output' => ['stringValue' => 'fifteen'],
        ]);

    Log::shouldHaveReceived('warning')->once();
    Log::shouldHaveReceived('warning')
        ->with('Langfuse metadata keys dropped', ['dropped' => 1036, 'limit' => 64]);
});
