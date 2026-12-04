<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProviderBuilder;
use Tests\Support\LangfuseTestState;
use Tests\Support\OtlpWire;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Dto\Usage;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;

beforeEach(function () {
    config([
        'langfuse.public_key' => 'pk-parity',
        'langfuse.secret_key' => 'sk-parity',
        'langfuse.base_url' => 'https://parity.langfuse.com',
        'langfuse.enabled' => true,
        'langfuse.flush_at' => 100,
        'langfuse.queue' => null,
        'langfuse.environment' => 'staging',
        'langfuse.release' => 'v9',
    ]);

    LangfuseTestState::freshConfig(app());

    app()->instance(LangfuseTracing::class, new LangfuseTracing(
        container: app(),
        config: app(LangfuseConfig::class),
        registerShutdown: static function (callable $shutdown): void {},
    ));

    Http::fake([
        'parity.langfuse.com/api/public/v2/prompts/*' => Http::response(['message' => 'not found'], 404),
        'parity.langfuse.com/*' => Http::response('', 200),
    ]);
});

/**
 * A request's work: one span that ends, one generation and the trace left open
 * for shutdown, a generation after a prompt that falls back.
 */
function parityScenario(): void
{
    $trace = Langfuse::trace(new TraceBody(name: 'parity', userId: 'user-1'));

    $trace->span(new SpanBody(name: 'step', input: 'question'))->end(output: 'answer');

    $prompt = Langfuse::prompt('missing-prompt', fallback: 'Fallback text');
    $trace->generation(new GenerationBody(name: 'llm', model: 'model-a'))
        ->end(output: $prompt->compile(), usage: new Usage(input: 1, output: 2));

    $trace->span(new SpanBody(name: 'unfinished'));

    expect($trace->hasEnded())->toBeFalse();

    Langfuse::shutdown();
}

/**
 * What each observation told Langfuse, by name.
 *
 * @param list<array<string, mixed>> $spans decoded OTLP spans
 * @return array<string, array<string, mixed>>
 */
function parityAttributesByName(array $spans): array
{
    $byName = [];

    foreach ($spans as $span) {
        $byName[$span['name']] = OtlpWire::attributes($span);
    }

    ksort($byName);

    return $byName;
}

/**
 * The bodies with every id replaced by its order of appearance and every
 * timestamp by a placeholder, so two runs compare equal.
 *
 * @param list<array<string, mixed>> $bodies
 * @return list<array<string, mixed>>
 */
function parityNormalised(array $bodies): array
{
    $ids = [];
    $json = json_encode($bodies, JSON_THROW_ON_ERROR);

    $json = preg_replace_callback('/"([0-9a-f]{32}|[0-9a-f]{16})"/', function (array $match) use (&$ids): string {
        $ids[$match[1]] ??= 'id-' . count($ids);

        return '"' . $ids[$match[1]] . '"';
    }, $json);

    $json = preg_replace('/"(start|end)TimeUnixNano":"\d+"/', '"$1TimeUnixNano":"t"', (string) $json);

    return json_decode((string) $json, true, flags: JSON_THROW_ON_ERROR);
}

it('records what the real client sends: created, ended, ended by shutdown and a fallback prompt', function () {
    parityScenario();
    $real = parityAttributesByName(array_values(OtlpWire::spans()));

    $fake = Langfuse::fake();
    parityScenario();

    $fake->assertTraceCreated('parity')
        ->assertTraceEnded('parity')
        ->assertSpanEnded('step')
        ->assertSpanEnded('unfinished')
        ->assertGenerationEnded('llm');

    $recorded = [];

    foreach ($fake->observations() as $observation) {
        $recorded[$observation->name()] = $observation->attributes();
    }

    ksort($recorded);

    expect(array_keys($real))->toBe(['llm', 'parity', 'step', 'unfinished'])
        ->and(array_keys($recorded))->toBe(array_keys($real));

    foreach ($real as $name => $attributes) {
        expect(array_intersect_key($recorded[$name], $attributes))->toEqual($attributes);
    }

    expect($real['parity']['langfuse.observation.level'])->toBe('WARNING')
        ->and($real['unfinished']['langfuse.observation.status_message'])->toBe('ended by shutdown')
        ->and($real['step'])->not->toHaveKey('langfuse.observation.level')
        ->and($real['llm']['langfuse.observation.output'])->toBe('Fallback text');
});

it('exports from the fake the same body the real client posts', function () {
    Langfuse::trace(new TraceBody(name: 'wire', input: ['question' => 'why?']))
        ->generation(new GenerationBody(name: 'llm', model: 'model-a'))
        ->end(output: 'because', level: ObservationLevel::WARNING, statusMessage: 'slow');
    Langfuse::shutdown();
    $real = OtlpWire::bodies();

    $fake = Langfuse::fake();
    Langfuse::trace(new TraceBody(name: 'wire', input: ['question' => 'why?']))
        ->generation(new GenerationBody(name: 'llm', model: 'model-a'))
        ->end(output: 'because', level: ObservationLevel::WARNING, statusMessage: 'slow');
    Langfuse::shutdown();

    expect($real)->toHaveCount(1)
        ->and(parityNormalised($fake->exported()))->toBe(parityNormalised($real));
});

it('applies the mask registered through the facade to what the fake exports', function () {
    $fake = Langfuse::fake();
    Langfuse::mask(fn(mixed $value): string => '[redacted]');

    try {
        Langfuse::trace(new TraceBody(name: 'masked', input: 'secret'))->end();
    } finally {
        $exported = $fake->exported();
        Langfuse::mask(null);
    }

    $attributes = OtlpWire::attributes(OtlpWire::spansOf($exported[0])[0]);

    expect($attributes['langfuse.observation.input'])->toBe('[redacted]');
});

it('posts nothing for package spans under the fake in app-provider mode', function () {
    $apm = new InMemoryExporter();
    $host = (new TracerProviderBuilder())
        ->addSpanProcessor(new SimpleSpanProcessor($apm))
        ->addSpanProcessor(Langfuse::spanProcessor())
        ->build();
    Langfuse::useTracerProvider($host);

    $fake = Langfuse::fake();
    Langfuse::trace(new TraceBody(name: 'faked'))->end();
    Langfuse::flush();
    $host->forceFlush();

    $fake->assertTraceEnded('faked');
    expect(OtlpWire::requestCount())->toBe(0);
});
