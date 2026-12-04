<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanLimitsBuilder;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use OpenTelemetry\SDK\Trace\TracerProviderBuilder;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;
use Tests\Support\LangfuseTestState;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;

const MASKING_URL = 'https://masking.langfuse.com/api/public/otel/v1/traces';
const MASKING_FAKE = 'masking.langfuse.com/api/public/otel/v1/traces';

/**
 * One distinct sentinel per surface the mask covers.
 */
const MASKING_SENTINELS = [
    'langfuse.observation.input' => 'SENTINEL-OBSERVATION-INPUT',
    'langfuse.observation.metadata.customer' => 'SENTINEL-METADATA',
    'gen_ai.input.messages' => 'SENTINEL-INPUT-MESSAGES',
    'gen_ai.prompt.0.content' => 'SENTINEL-FLATTENED-PROMPT',
    'gen_ai.tool.call.arguments' => 'SENTINEL-TOOL-ARGUMENTS',
];

const MASKING_EVENT_SENTINEL = 'SENTINEL-PROMPT-EVENT';

beforeEach(function () {
    config([
        'langfuse.public_key' => 'pk-masking',
        'langfuse.secret_key' => 'sk-masking',
        'langfuse.base_url' => 'https://masking.langfuse.com',
        'langfuse.enabled' => true,
        'langfuse.flush_at' => 100,
        'langfuse.queue' => null,
    ]);

    Http::fake([MASKING_FAKE => Http::response('', 200)]);

    $this->apm = new InMemoryExporter();
});

/**
 * The tracing owner rebuilt from the current config, with the real Langfuse
 * exporter, behind a host provider whose APM processor sees every span.
 */
function maskingHost(InMemoryExporter $apm): TracerProviderInterface
{
    LangfuseTestState::freshConfig(app());

    app()->instance(LangfuseTracing::class, new LangfuseTracing(
        container: app(),
        config: app(LangfuseConfig::class),
        registerShutdown: static function (callable $shutdown): void {},
    ));

    $host = (new TracerProviderBuilder())
        ->addSpanProcessor(new SimpleSpanProcessor($apm))
        ->addSpanProcessor(Langfuse::spanProcessor())
        ->build();

    Langfuse::useTracerProvider($host);

    return $host;
}

/**
 * A package span carrying every masked surface, an untouched attribute and
 * two events, one of them a GenAI event.
 *
 * @param array<string, mixed> $attributes
 */
function maskingSpan(string $name, array $attributes = MASKING_SENTINELS): void
{
    $span = app(LangfuseTracing::class)->tracer()->spanBuilder($name)->startSpan();
    $span->setAttributes($attributes + ['gen_ai.request.model' => 'gpt-test']);
    $span->addEvent('gen_ai.content.prompt', ['gen_ai.prompt' => MASKING_EVENT_SENTINEL]);
    $span->addEvent('checkpoint', ['note' => 'kept as is']);
    $span->end();
}

function maskingFlush(): void
{
    app(LangfuseTracing::class)->forceFlush();
}

/**
 * The raw bodies posted to Langfuse.
 *
 * @return list<string>
 */
function maskingRawBodies(): array
{
    return Http::recorded()
        ->filter(fn(array $pair): bool => $pair[0]->url() === MASKING_URL)
        ->map(fn(array $pair): string => $pair[0]->body())
        ->values()
        ->all();
}

/**
 * Every span Langfuse received, by name.
 *
 * @return array<string, array<string, mixed>>
 */
function maskingWireSpans(): array
{
    $spans = [];

    foreach (maskingRawBodies() as $raw) {
        foreach (json_decode($raw, true, flags: JSON_THROW_ON_ERROR)['resourceSpans'] ?? [] as $resource) {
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
 * @param list<array{key: string, value: array<string, mixed>}> $attributes
 * @return array<string, mixed>
 */
function maskingValues(array $attributes): array
{
    $values = [];

    foreach ($attributes as $attribute) {
        $values[$attribute['key']] = array_values($attribute['value'])[0];
    }

    return $values;
}

/**
 * @return array<string, mixed>
 */
function maskingWireAttributes(string $name): array
{
    return maskingValues(maskingWireSpans()[$name]['attributes'] ?? []);
}

function maskingApmSpan(InMemoryExporter $apm, string $name): SpanDataInterface
{
    foreach ($apm->getSpans() as $span) {
        if ($span->getName() === $name) {
            return $span;
        }
    }

    throw new RuntimeException("The APM received no span named {$name}.");
}

it('masks every content surface on the Langfuse request while the APM keeps the content', function () {
    maskingHost($this->apm);
    Langfuse::mask(fn(mixed $data): string => 'MASKED');

    maskingSpan('chat');
    maskingFlush();

    $wire = maskingWireSpans()['chat'];
    $events = array_column($wire['events'], null, 'name');

    expect(implode('', maskingRawBodies()))->not->toContain('SENTINEL')
        ->and(maskingValues($wire['attributes']))->toMatchArray([
            'langfuse.observation.input' => 'MASKED',
            'langfuse.observation.metadata.customer' => 'MASKED',
            'gen_ai.input.messages' => 'MASKED',
            'gen_ai.prompt.0.content' => 'MASKED',
            'gen_ai.tool.call.arguments' => 'MASKED',
            'gen_ai.request.model' => 'gpt-test',
        ])
        ->and(maskingValues($events['gen_ai.content.prompt']['attributes']))->toBe(['gen_ai.prompt' => 'MASKED'])
        ->and(maskingValues($events['checkpoint']['attributes']))->toBe(['note' => 'kept as is']);

    $apm = maskingApmSpan($this->apm, 'chat');

    expect($apm->getAttributes()->toArray())->toMatchArray(MASKING_SENTINELS)
        ->and($apm->getEvents()[0]->getAttributes()->toArray())->toBe(['gen_ai.prompt' => MASKING_EVENT_SENTINEL]);
});

it('calls the mask once for each selected value', function () {
    maskingHost($this->apm);
    $seen = [];
    Langfuse::mask(function (mixed $data) use (&$seen): string {
        $seen[] = $data;

        return 'MASKED';
    });

    maskingSpan('chat', MASKING_SENTINELS + [
        'langfuse.trace.output' => 'SENTINEL-TRACE-OUTPUT',
        'langfuse.experiment.item.metadata.row' => 'SENTINEL-ITEM-METADATA',
        'gen_ai.completion' => 'SENTINEL-COMPLETION',
        'gen_ai.system_instructions' => 'SENTINEL-INSTRUCTIONS',
        'langfuse.observation.model.name' => 'not content',
    ]);
    maskingFlush();

    sort($seen);

    expect($seen)->toBe([
        'SENTINEL-COMPLETION',
        'SENTINEL-FLATTENED-PROMPT',
        'SENTINEL-INPUT-MESSAGES',
        'SENTINEL-INSTRUCTIONS',
        'SENTINEL-ITEM-METADATA',
        'SENTINEL-METADATA',
        'SENTINEL-OBSERVATION-INPUT',
        'SENTINEL-PROMPT-EVENT',
        'SENTINEL-TOOL-ARGUMENTS',
        'SENTINEL-TRACE-OUTPUT',
    ])->and(maskingWireAttributes('chat')['langfuse.observation.model.name'])->toBe('not content');
});

it('removes an attribute the mask returns null for', function () {
    maskingHost($this->apm);
    Langfuse::mask(fn(mixed $data): ?string => $data === 'SENTINEL-OBSERVATION-INPUT' ? null : 'MASKED');

    maskingSpan('chat');
    maskingFlush();

    expect(maskingWireAttributes('chat'))->not->toHaveKey('langfuse.observation.input')
        ->and(maskingWireAttributes('chat'))->toHaveKey('gen_ai.input.messages', 'MASKED');
});

it('sends a non-scalar mask result as JSON', function () {
    maskingHost($this->apm);
    Langfuse::mask(fn(mixed $data): array => ['redacted' => true, 'length' => 5]);

    maskingSpan('chat');
    maskingFlush();

    expect(maskingWireAttributes('chat'))->toHaveKey('langfuse.observation.input', '{"redacted":true,"length":5}');
});

it('drops only the spans whose mask throws, with one warning for the export, and never sends their content', function () {
    Log::spy();
    maskingHost($this->apm);
    Langfuse::mask(function (mixed $data): string {
        if (is_string($data) && str_starts_with($data, 'UNMASKABLE')) {
            throw new RuntimeException('mask failed');
        }

        return 'MASKED';
    });

    maskingSpan('first-broken', ['langfuse.observation.input' => 'UNMASKABLE-ONE']);
    maskingSpan('sibling');
    maskingSpan('second-broken', ['gen_ai.output.messages' => 'UNMASKABLE-TWO']);
    maskingFlush();

    expect(array_keys(maskingWireSpans()))->toBe(['sibling'])
        ->and(implode('', maskingRawBodies()))->not->toContain('UNMASKABLE');

    Log::shouldHaveReceived('warning')->once();
    Log::shouldHaveReceived('warning')
        ->with('Langfuse mask failed, spans dropped', Mockery::on(fn(array $context): bool => $context['dropped'] === 2));
});

it('applies a mask registered after the span processor was built, until it is cleared', function () {
    maskingHost($this->apm);

    maskingSpan('before');
    maskingFlush();

    Langfuse::mask(fn(mixed $data): string => 'MASKED');
    maskingSpan('masked');
    maskingFlush();

    Langfuse::mask(null);
    maskingSpan('cleared');
    maskingFlush();

    expect(maskingWireAttributes('before'))->toHaveKey('langfuse.observation.input', 'SENTINEL-OBSERVATION-INPUT')
        ->and(maskingWireAttributes('masked'))->toHaveKey('langfuse.observation.input', 'MASKED')
        ->and(maskingWireAttributes('cleared'))->toHaveKey('langfuse.observation.input', 'SENTINEL-OBSERVATION-INPUT');
});

it('masks each span once when the batch is split over several requests', function () {
    config(['langfuse.tracing.max_request_bytes' => 4096]);
    maskingHost($this->apm);
    $calls = 0;
    Langfuse::mask(function (mixed $data) use (&$calls): string {
        $calls++;

        return 'MASKED';
    });

    foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $name) {
        $span = app(LangfuseTracing::class)->tracer()->spanBuilder($name)->startSpan();
        $span->setAttributes(['langfuse.observation.input' => 'SENTINEL', 'padding' => str_repeat('x', 1000)]);
        $span->end();
    }

    maskingFlush();

    expect(count(maskingRawBodies()))->toBeGreaterThan(1)
        ->and(array_keys(maskingWireSpans()))->toHaveCount(6)
        ->and($calls)->toBe(6);
});

it('fills the configured environment and release only where a span has none, on the Langfuse copy only', function () {
    config(['langfuse.environment' => 'staging', 'langfuse.release' => 'v1.2.3']);
    $host = maskingHost($this->apm);
    $tracer = app(LangfuseTracing::class)->tracer();

    $tracer->spanBuilder('plain')->startSpan()->end();
    $tracer->spanBuilder('explicit')
        ->setAttributes(['langfuse.environment' => 'production', 'langfuse.release' => 'v9'])
        ->startSpan()->end();
    $host->getTracer('acme.llm')->spanBuilder('third-party')
        ->setAttributes(['gen_ai.request.model' => 'gpt-test', 'langfuse.release' => 'theirs'])
        ->startSpan()->end();
    maskingFlush();

    expect(maskingWireAttributes('plain'))->toMatchArray(['langfuse.environment' => 'staging', 'langfuse.release' => 'v1.2.3'])
        ->and(maskingWireAttributes('explicit'))->toMatchArray(['langfuse.environment' => 'production', 'langfuse.release' => 'v9'])
        ->and(maskingWireAttributes('third-party'))->toMatchArray(['langfuse.environment' => 'staging', 'langfuse.release' => 'theirs'])
        ->and(maskingApmSpan($this->apm, 'plain')->getAttributes()->toArray())->not->toHaveKeys(['langfuse.environment', 'langfuse.release'])
        ->and(maskingApmSpan($this->apm, 'third-party')->getAttributes()->toArray())->not->toHaveKey('langfuse.environment');
});

it('masks metadata sent as one JSON value under a bare metadata key', function (string $key) {
    maskingHost($this->apm);
    Langfuse::mask(fn(mixed $data): ?string => $data === 'SENTINEL-BARE-METADATA' ? null : 'MASKED');

    maskingSpan('chat', [
        $key => 'SENTINEL-BARE-METADATA',
        'langfuse.metadata_version' => 'near miss',
        'app.metadata' => 'not langfuse',
    ]);
    maskingFlush();

    expect(implode('', maskingRawBodies()))->not->toContain('SENTINEL-BARE-METADATA')
        ->and(maskingWireAttributes('chat'))->not->toHaveKey($key)
        ->and(maskingWireAttributes('chat'))->toMatchArray([
            'langfuse.metadata_version' => 'near miss',
            'app.metadata' => 'not langfuse',
        ]);
})->with([
    'langfuse.observation.metadata',
    'langfuse.trace.metadata',
    'langfuse.metadata',
    'langfuse.experiment.metadata',
    'langfuse.experiment.item.metadata',
]);

it('keeps the attribute counts the host limits dropped on the Langfuse copy', function () {
    LangfuseTestState::freshConfig(app());
    app()->instance(LangfuseTracing::class, new LangfuseTracing(
        container: app(),
        config: app(LangfuseConfig::class),
        registerShutdown: static function (callable $shutdown): void {},
    ));
    Langfuse::useTracerProvider(new TracerProvider(
        spanProcessors: [Langfuse::spanProcessor()],
        spanLimits: (new SpanLimitsBuilder())->setAttributeCountLimit(1)->setAttributePerEventCountLimit(1)->build(),
    ));
    Langfuse::mask(fn(mixed $data): string => 'MASKED');

    $span = app(LangfuseTracing::class)->tracer()->spanBuilder('limited')->startSpan();
    $span->setAttribute('langfuse.observation.input', 'SENTINEL-INPUT');
    $span->setAttribute('over.the.limit', 'dropped by the host');
    $span->addEvent('gen_ai.content.prompt', ['gen_ai.prompt' => 'SENTINEL-EVENT', 'gen_ai.extra' => 'dropped too']);
    $span->end();
    maskingFlush();

    $wire = maskingWireSpans()['limited'];

    expect($wire['droppedAttributesCount'] ?? 0)->toBe(1)
        ->and(maskingValues($wire['attributes']))->toHaveKey('langfuse.observation.input', 'MASKED')
        ->and($wire['events'][0]['droppedAttributesCount'] ?? 0)->toBe(1)
        ->and(maskingValues($wire['events'][0]['attributes']))->toBe(['gen_ai.prompt' => 'MASKED']);
});
