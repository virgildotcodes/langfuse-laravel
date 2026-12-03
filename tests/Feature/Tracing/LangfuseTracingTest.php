<?php

declare(strict_types=1);

use OpenTelemetry\API\Common\Time\ClockInterface;
use OpenTelemetry\API\Common\Time\TestClock;
use OpenTelemetry\API\Trace\NoopTracer;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOffSampler;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\NoopSpanProcessor;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProviderBuilder;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;
use Tests\Support\LangfuseTestState;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;

beforeEach(function () {
    config(['langfuse.enabled' => true, 'langfuse.flush_at' => 10]);

    LangfuseTestState::freshConfig($this->app);

    // What S2 binds to the real Langfuse exporter; the in-memory one records what reaches it.
    $this->langfuse = new InMemoryExporter();
    $this->app->instance('langfuse.span_exporter', $this->langfuse);

    $this->registrations = 0;
});

/**
 * Rebuilds the tracing owner from the current config with a controllable clock
 * and a shutdown registrar that only counts, the seams production fills itself.
 */
function rebuildTracing(?ClockInterface $clock = null): LangfuseTracing
{
    $test = test();

    LangfuseTestState::freshConfig(app());

    $tracing = new LangfuseTracing(
        container: app(),
        config: app(LangfuseConfig::class),
        clock: $clock,
        registerShutdown: function (callable $shutdown) use ($test): void {
            $test->registrations++;
        },
    );

    app()->instance(LangfuseTracing::class, $tracing);

    return $tracing;
}

/**
 * The host application's own provider: an APM processor plus Langfuse's, as the recipe documents.
 */
function hostProvider(InMemoryExporter $apm, ?TracerProviderBuilder $builder = null): TracerProviderInterface
{
    return ($builder ?? new TracerProviderBuilder())
        ->addSpanProcessor(new SimpleSpanProcessor($apm))
        ->addSpanProcessor(Langfuse::spanProcessor())
        ->build();
}

function endSpan(LangfuseTracing $tracing, string $name): void
{
    $tracing->tracer()->spanBuilder($name)->startSpan()->end();
}

/**
 * @return list<string>
 */
function exportedNames(InMemoryExporter $exporter): array
{
    return array_map(fn(SpanDataInterface $span) => $span->getName(), array_values($exporter->getSpans()));
}

it('exports a package span to the bound exporter when flushed', function () {
    $tracing = rebuildTracing();

    endSpan($tracing, 'work');

    expect(exportedNames($this->langfuse))->toBe([]);

    $tracing->forceFlush();

    expect(exportedNames($this->langfuse))->toBe(['work']);
});

it('keeps exporting spans that end after a flush', function () {
    $tracing = rebuildTracing();

    endSpan($tracing, 'first');
    $tracing->forceFlush();

    endSpan($tracing, 'second');
    $tracing->forceFlush();

    expect(exportedNames($this->langfuse))->toBe(['first', 'second']);
});

it('sends a span through a host provider to the APM and to Langfuse exactly once each', function () {
    $tracing = rebuildTracing();
    $apm = new InMemoryExporter();
    $host = hostProvider($apm);

    Langfuse::useTracerProvider($host);

    endSpan($tracing, 'llm-call');
    $tracing->forceFlush();

    expect(exportedNames($apm))->toBe(['llm-call'])
        ->and(exportedNames($this->langfuse))->toBe(['llm-call']);
});

it('leaves the host provider usable after a Langfuse flush', function () {
    $tracing = rebuildTracing();
    $apm = new InMemoryExporter();
    $host = hostProvider($apm);

    $tracing->forceFlush();

    // A gen_ai attribute makes the host span one Langfuse exports.
    $host->getTracer('host')->spanBuilder('after-flush')->setAttribute('gen_ai.request.model', 'gpt-5')->startSpan()->end();
    $tracing->forceFlush();

    expect(exportedNames($apm))->toBe(['after-flush'])
        ->and(exportedNames($this->langfuse))->toBe(['after-flush']);
});

it('builds no package provider and registers no shutdown in app-provider mode', function () {
    $tracing = rebuildTracing();
    $apm = new InMemoryExporter();

    Langfuse::useTracerProvider(hostProvider($apm));

    endSpan($tracing, 'through-host');
    endSpan($tracing, 'again');

    expect($this->registrations)->toBe(0)
        ->and(exportedNames($apm))->toBe(['through-host', 'again']);
});

it('registers the shutdown of the package-owned provider once', function () {
    $tracing = rebuildTracing();

    endSpan($tracing, 'one');
    endSpan($tracing, 'two');

    expect($this->registrations)->toBe(1);
});

it('lets the host sampler decide in app-provider mode', function () {
    $tracing = rebuildTracing();
    $apm = new InMemoryExporter();

    Langfuse::useTracerProvider(hostProvider($apm, (new TracerProviderBuilder())->setSampler(new AlwaysOffSampler())));

    endSpan($tracing, 'sampled-out');
    $tracing->forceFlush();

    expect(exportedNames($apm))->toBe([])
        ->and(exportedNames($this->langfuse))->toBe([]);
});

it('resolves the span processor without constructing the Langfuse client', function () {
    expect(Langfuse::spanProcessor())->not->toBeInstanceOf(NoopSpanProcessor::class)
        ->and($this->app->resolved(LangfuseClientInterface::class))->toBeFalse();
});

it('exports a full batch of flush_at spans as the last one ends', function () {
    config(['langfuse.flush_at' => 3]);
    $tracing = rebuildTracing(new TestClock());

    endSpan($tracing, 'a');
    endSpan($tracing, 'b');

    expect(exportedNames($this->langfuse))->toBe([]);

    endSpan($tracing, 'c');

    expect(exportedNames($this->langfuse))->toBe(['a', 'b', 'c']);
});

it('exports a partial batch at the next span end once five seconds have passed', function () {
    $clock = new TestClock();
    $tracing = rebuildTracing($clock);

    endSpan($tracing, 'a');
    $clock->advanceSeconds(4);
    endSpan($tracing, 'b');

    expect(exportedNames($this->langfuse))->toBe([]);

    $clock->advanceSeconds(2);
    endSpan($tracing, 'c');

    expect(exportedNames($this->langfuse))->toBe(['a', 'b', 'c']);
});

it('exports every span on its own when flush_at is below one', function () {
    config(['langfuse.flush_at' => 0]);
    $tracing = rebuildTracing(new TestClock());

    endSpan($tracing, 'alone');

    expect(exportedNames($this->langfuse))->toBe(['alone']);
});

it('caps the span batch at 2048 when flush_at is larger', function () {
    config(['langfuse.flush_at' => 5000]);
    $tracing = rebuildTracing(new TestClock());

    for ($i = 1; $i < 2048; $i++) {
        endSpan($tracing, "span-{$i}");
    }

    expect($this->langfuse->getSpans())->toHaveCount(0);

    endSpan($tracing, 'span-2048');

    expect($this->langfuse->getSpans())->toHaveCount(2048);
});

it('keeps up to 1024 attributes on a span of the package-owned provider', function () {
    $tracing = rebuildTracing();

    $span = $tracing->tracer()->spanBuilder('wide')->startSpan();

    for ($i = 0; $i < 1100; $i++) {
        $span->setAttribute("key.{$i}", $i);
    }

    $span->end();
    $tracing->forceFlush();

    $exported = array_values($this->langfuse->getSpans())[0];

    expect($exported->getAttributes()->count())->toBe(1024)
        ->and($exported->getAttributes()->getDroppedAttributesCount())->toBe(76);
});

it('builds nothing when Langfuse is disabled while the host APM still receives spans', function () {
    config(['langfuse.enabled' => false]);
    $tracing = rebuildTracing();
    $apm = new InMemoryExporter();

    expect(Langfuse::spanProcessor())->toBeInstanceOf(NoopSpanProcessor::class)
        ->and($tracing->tracer())->toBeInstanceOf(NoopTracer::class);

    hostProvider($apm)->getTracer('host')->spanBuilder('host-only')->startSpan()->end();
    $tracing->forceFlush();

    expect(exportedNames($apm))->toBe(['host-only'])
        ->and(exportedNames($this->langfuse))->toBe([])
        ->and($this->registrations)->toBe(0);
});

it('builds nothing when the OpenTelemetry SDK is disabled while the host APM still receives spans', function () {
    putenv('OTEL_SDK_DISABLED=true');

    try {
        $tracing = rebuildTracing();
        $apm = new InMemoryExporter();

        expect(Langfuse::spanProcessor())->toBeInstanceOf(NoopSpanProcessor::class)
            ->and($tracing->tracer())->toBeInstanceOf(NoopTracer::class);

        hostProvider($apm)->getTracer('host')->spanBuilder('host-only')->startSpan()->end();
        $tracing->forceFlush();

        expect(exportedNames($apm))->toBe(['host-only'])
            ->and(exportedNames($this->langfuse))->toBe([])
            ->and($this->registrations)->toBe(0);
    } finally {
        putenv('OTEL_SDK_DISABLED');
    }
});

it('shares one tracing owner and processor between cloned applications', function () {
    // Resolved once at boot, as the provider does, so every Octane clone inherits it.
    $owner = $this->app->make(LangfuseTracing::class);

    $sandbox = clone $this->app;

    expect($sandbox->make(LangfuseTracing::class))->toBe($owner)
        ->and($sandbox->make(LangfuseTracing::class)->spanProcessor())->toBe($owner->spanProcessor());
});

it('resolves the tracing owner when the application boots', function () {
    // setUp booted the application; forgetting the instance since then leaves it marked resolved.
    expect($this->app->resolved(LangfuseTracing::class))->toBeTrue();
});
