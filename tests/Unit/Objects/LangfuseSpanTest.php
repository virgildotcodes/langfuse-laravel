<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Tests\Support\InMemoryTracing;
use VirgilDotCodes\Langfuse\Dto\EventBody;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\Enums\ObservationType;
use VirgilDotCodes\Langfuse\Objects\LangfuseGeneration;
use VirgilDotCodes\Langfuse\Objects\LangfuseSpan;
use VirgilDotCodes\Langfuse\Objects\LangfuseTrace;
use VirgilDotCodes\Langfuse\Objects\OpenObservationRegistry;
use VirgilDotCodes\Langfuse\Testing\RecordingScoreBatcher;

beforeEach(function () {
    $this->tracing = new InMemoryTracing();
});

function spanOn(InMemoryTracing $tracing, ?SpanBody $body = null, ?OpenObservationRegistry $registry = null, ?string $environment = null): LangfuseSpan
{
    $trace = new LangfuseTrace(
        body: new TraceBody(name: 'trace', environment: $environment),
        tracing: $tracing->tracing,
        batcher: new RecordingScoreBatcher(),
        registry: $registry,
    );

    return $trace->span($body ?? new SpanBody(name: 'span'));
}

it('exports nothing while the span is open', function () {
    spanOn($this->tracing, new SpanBody(name: 'test'));

    expect($this->tracing->observations())->toBeEmpty();
});

it('exposes the ids OpenTelemetry gave its span', function () {
    $span = spanOn($this->tracing);
    $span->end();

    expect($span->getId())->toBe($this->tracing->named('span')->spanId())
        ->and($span->getId())->toMatch('/^[0-9a-f]{16}$/')
        ->and($span->getTraceId())->toBe($this->tracing->named('span')->traceId());
});

it('stamps a start time at creation', function () {
    $span = spanOn($this->tracing);

    expect($span->getBody()->startTime)->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/');
});

it('keeps an explicit start time', function () {
    $span = spanOn($this->tracing, new SpanBody(startTime: '2024-01-01T00:00:00Z'));

    expect($span->getBody()->startTime)->toBe('2024-01-01T00:00:00Z');
});

it('exports its span once, on end', function () {
    $span = spanOn($this->tracing, new SpanBody(name: 'work', startTime: '2024-01-01T00:00:00Z'));

    $span->end(endTime: '2024-01-01T00:00:05Z', output: 'done');

    $exported = $this->tracing->named('work');

    expect($this->tracing->observations())->toHaveCount(1)
        ->and($exported->spanId())->toBe($span->getId())
        ->and($exported->type())->toBe(ObservationType::Span)
        ->and($exported->span()->getStartEpochNanos())->toBe(1704067200000000000)
        ->and($exported->span()->getEndEpochNanos())->toBe(1704067205000000000)
        ->and($exported->output())->toBe('done');
});

it('carries the span type override into the exported observation', function () {
    $span = spanOn($this->tracing, new SpanBody(name: 'search', type: ObservationType::Retriever));

    $span->end();

    expect($this->tracing->named('search')->type())->toBe(ObservationType::Retriever);
});

it('warns and does nothing when a span ends twice', function () {
    Log::shouldReceive('warning')->once()->with('Langfuse span ended twice', Mockery::any());

    $span = spanOn($this->tracing);

    $span->end();
    $span->end();

    expect($this->tracing->observations())->toHaveCount(1);
});

it('sets an update on the open span, keeping its type', function () {
    $span = spanOn($this->tracing, new SpanBody(name: 'search', type: ObservationType::Retriever));

    $span->update(new SpanBody(output: 'found', metadata: ['hits' => 3]));
    $span->end();

    $exported = $this->tracing->named('search');

    expect($exported->output())->toBe('found')
        ->and($exported->metadata())->toBe(['hits' => 3])
        ->and($exported->type())->toBe(ObservationType::Retriever);
});

it('warns and ignores an update after the span ended', function () {
    Log::shouldReceive('warning')->once()->with('Langfuse span updated after it ended', Mockery::any());

    $span = spanOn($this->tracing);
    $span->end();

    $span->update(new SpanBody(output: 'late'));

    expect($this->tracing->named('span')->output())->toBeNull();
});

it('creates nested spans and generations with itself as parent', function () {
    $span = spanOn($this->tracing);

    $child = $span->span(new SpanBody(name: 'nested'));
    $generation = $span->generation(new GenerationBody(name: 'gen'));
    $child->end();
    $generation->end();

    expect($child)->toBeInstanceOf(LangfuseSpan::class)
        ->and($generation)->toBeInstanceOf(LangfuseGeneration::class)
        ->and($this->tracing->named('nested')->parentSpanId())->toBe($span->getId())
        ->and($child->getTraceId())->toBe($span->getTraceId())
        ->and($this->tracing->named('gen')->parentSpanId())->toBe($span->getId());
});

it('exports a child event at once with itself as parent', function () {
    $span = spanOn($this->tracing);

    $span->event(new EventBody(name: 'child-event'));

    expect($this->tracing->named('child-event')->type())->toBe(ObservationType::Event)
        ->and($this->tracing->named('child-event')->parentSpanId())->toBe($span->getId());
});

it('propagates the environment to nested observations and to its own export', function () {
    $span = spanOn($this->tracing, new SpanBody(name: 'span'), null, 'staging');

    $nested = $span->span(new SpanBody());
    $generation = $span->generation(new GenerationBody());
    $span->event(new EventBody(name: 'evt'));
    $span->end();

    expect($nested->getBody()->environment)->toBe('staging')
        ->and($generation->getBody()->environment)->toBe('staging')
        ->and($this->tracing->named('evt')->attribute('langfuse.environment'))->toBe('staging')
        ->and($this->tracing->named('span')->attribute('langfuse.environment'))->toBe('staging');
});

it('registers itself and unregisters when it ends', function () {
    $registry = new OpenObservationRegistry();

    $span = spanOn($this->tracing, null, $registry);

    expect($registry->open())->toContain($span);

    $span->end();

    expect($registry->open())->not->toContain($span)
        ->and($registry->all())->toContain($span)
        ->and($span->hasEnded())->toBeTrue();
});

it('marks a span ended by shutdown with a warning level', function () {
    $span = spanOn($this->tracing);

    $span->endOnShutdown();

    expect($this->tracing->named('span')->level())->toBe(ObservationLevel::WARNING)
        ->and($this->tracing->named('span')->statusMessage())->toBe('ended by shutdown');
});
