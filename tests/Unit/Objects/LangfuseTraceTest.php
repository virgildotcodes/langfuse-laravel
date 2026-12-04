<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Tests\Support\InMemoryTracing;
use VirgilDotCodes\Langfuse\Dto\EventBody;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\IdGenerator;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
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
    $this->scores = new RecordingScoreBatcher();
});

function traceOn(InMemoryTracing $tracing, RecordingScoreBatcher $scores, ?TraceBody $body = null, ?OpenObservationRegistry $registry = null): LangfuseTrace
{
    return new LangfuseTrace(
        body: $body ?? new TraceBody(name: 'trace'),
        tracing: $tracing->tracing,
        batcher: $scores,
        registry: $registry,
    );
}

it('exports nothing while the trace is open', function () {
    traceOn($this->tracing, $this->scores, new TraceBody(name: 'test'));

    expect($this->tracing->observations())->toBeEmpty();
});

it('takes its ids from the root span OpenTelemetry starts', function () {
    $trace = traceOn($this->tracing, $this->scores);
    $trace->end();

    $root = $this->tracing->named('trace');

    expect($trace->getId())->toBe($root->traceId())
        ->and($trace->getId())->toMatch('/^[0-9a-f]{32}$/')
        ->and($trace->getRootObservationId())->toBe($root->spanId())
        ->and($trace->getRootObservationId())->toMatch('/^[0-9a-f]{16}$/');
});

it('starts the trace a requested id names, marked as the root', function () {
    $trace = traceOn($this->tracing, $this->scores, new TraceBody(id: 'trace-1', name: 'seeded'));
    $trace->end();

    $root = $this->tracing->named('seeded');

    expect($trace->getId())->toBe(IdGenerator::traceIdFromSeed('trace-1'))
        ->and($root->traceId())->toBe(IdGenerator::traceIdFromSeed('trace-1'))
        ->and($root->attribute('langfuse.internal.as_root'))->toBeTrue()
        ->and($root->isRoot())->toBeTrue();
});

it('exports the root span once when the trace ends', function () {
    $trace = traceOn($this->tracing, $this->scores, new TraceBody(name: 'checkout', input: 'question', timestamp: '2024-01-01T00:00:00Z'));

    $trace->end(endTime: '2024-01-01T00:00:05Z', output: 'answer');

    $root = $this->tracing->named('checkout');

    expect($this->tracing->observations())->toHaveCount(1)
        ->and($root->isRoot())->toBeTrue()
        ->and($root->parentSpanId())->toBeNull()
        ->and($root->type())->toBe(ObservationType::Span)
        ->and($root->input())->toBe('question')
        ->and($root->output())->toBe('answer')
        ->and($root->span()->getStartEpochNanos())->toBe(1704067200000000000)
        ->and($root->span()->getEndEpochNanos())->toBe(1704067205000000000)
        ->and($trace->getBody()->output)->toBe('answer');
});

it('ends the root with a level and status message', function () {
    $trace = traceOn($this->tracing, $this->scores);

    $trace->end(statusMessage: 'boom', level: ObservationLevel::ERROR);

    $root = $this->tracing->named('trace');

    expect($root->level())->toBe(ObservationLevel::ERROR)
        ->and($root->statusMessage())->toBe('boom')
        ->and($root->span()->getStatus()->getCode())->toBe('Error')
        ->and($root->span()->getStatus()->getDescription())->toBe('boom');
});

it('warns and does nothing when a trace ends twice', function () {
    Log::shouldReceive('warning')->once()->with('Langfuse trace ended twice', Mockery::any());

    $trace = traceOn($this->tracing, $this->scores);

    $trace->end();
    $trace->end();

    expect($this->tracing->observations())->toHaveCount(1);
});

it('warns and ignores an update after the trace ended', function () {
    Log::shouldReceive('warning')->once()->with('Langfuse trace updated after it ended', Mockery::any());

    $trace = traceOn($this->tracing, $this->scores, new TraceBody(name: 'original'));

    $trace->end();
    $trace->update(new TraceBody(name: 'renamed'));

    expect($this->tracing->named('original')->attribute('langfuse.trace.name'))->toBe('original')
        ->and($trace->getBody()->name)->toBe('original');
});

it('merges an update into the trace and onto its root', function () {
    $trace = traceOn($this->tracing, $this->scores, new TraceBody(name: 'original', metadata: ['source' => 'test']));

    $trace->update(new TraceBody(userId: 'user-1', output: 'result', metadata: ['step' => 2]));

    expect($this->tracing->observations())->toBeEmpty();

    $trace->end();

    $root = $this->tracing->named('original');

    expect($trace->getBody()->metadata)->toBe(['source' => 'test', 'step' => 2])
        ->and($root->attribute('user.id'))->toBe('user-1')
        ->and($root->output())->toBe('result')
        ->and($root->metadata())->toBe(['source' => 'test', 'step' => 2]);
});

it('keeps the trace id and timestamp on update', function () {
    $trace = traceOn($this->tracing, $this->scores, new TraceBody(id: 'trace-1', timestamp: '2024-01-01T00:00:00Z'));

    $trace->update(new TraceBody(id: 'ignored-id', output: 'result'));

    expect($trace->getId())->toBe(IdGenerator::traceIdFromSeed('trace-1'))
        ->and($trace->getBody()->timestamp)->toBe('2024-01-01T00:00:00Z')
        ->and($trace->getBody()->output)->toBe('result');
});

it('nests children under the root observation', function () {
    $trace = traceOn($this->tracing, $this->scores);

    $span = $trace->span(new SpanBody(name: 'child-span'));
    $generation = $trace->generation(new GenerationBody(name: 'child-generation'));
    $span->end();
    $generation->end();

    expect($span)->toBeInstanceOf(LangfuseSpan::class)
        ->and($generation)->toBeInstanceOf(LangfuseGeneration::class)
        ->and($span->getTraceId())->toBe($trace->getId())
        ->and($generation->getTraceId())->toBe($trace->getId())
        ->and($this->tracing->named('child-span')->parentSpanId())->toBe($trace->getRootObservationId())
        ->and($this->tracing->named('child-generation')->parentSpanId())->toBe($trace->getRootObservationId());
});

it('exports an event at once with equal start and end times', function () {
    $trace = traceOn($this->tracing, $this->scores);

    $trace->event(new EventBody(name: 'child-event', startTime: '2024-01-01T00:00:00Z'));

    $event = $this->tracing->named('child-event');

    expect($event->type())->toBe(ObservationType::Event)
        ->and($event->traceId())->toBe($trace->getId())
        ->and($event->parentSpanId())->toBe($trace->getRootObservationId())
        ->and($event->span()->getStartEpochNanos())->toBe(1704067200000000000)
        ->and($event->span()->getEndEpochNanos())->toBe(1704067200000000000);
});

it('creates a score referencing the trace', function () {
    $trace = traceOn($this->tracing, $this->scores);

    $trace->score(new ScoreBody(id: 'score-1', name: 'accuracy'));

    expect($this->scores->scores())->toHaveCount(1)
        ->and($this->scores->scores()[0]->traceId)->toBe($trace->getId());
});

it('propagates the trace environment to child observations and scores', function () {
    $trace = traceOn($this->tracing, $this->scores, new TraceBody(name: 'trace', environment: 'staging'));

    $span = $trace->span(new SpanBody(name: 'span'));
    $generation = $trace->generation(new GenerationBody(name: 'gen'));
    $trace->event(new EventBody(name: 'evt'));
    $trace->score(new ScoreBody(name: 'accuracy', value: 1.0));

    expect($span->getBody()->environment)->toBe('staging')
        ->and($generation->getBody()->environment)->toBe('staging')
        ->and($this->tracing->named('evt')->attribute('langfuse.environment'))->toBe('staging')
        ->and($this->scores->scores()[0]->environment)->toBe('staging');
});

it('keeps an explicit child environment over the trace environment', function () {
    $trace = traceOn($this->tracing, $this->scores, new TraceBody(name: 'trace', environment: 'staging'));

    $generation = $trace->generation(new GenerationBody(name: 'gen', environment: 'production'));
    $generation->end();

    expect($generation->getBody()->environment)->toBe('production')
        ->and($this->tracing->named('gen')->attribute('langfuse.environment'))->toBe('production');
});

it('leaves children without environment when the trace has none', function () {
    $trace = traceOn($this->tracing, $this->scores);

    expect($trace->generation(new GenerationBody())->getBody()->environment)->toBeNull();
});

it('registers itself and unregisters when it ends', function () {
    $registry = new OpenObservationRegistry();

    $trace = traceOn($this->tracing, $this->scores, null, $registry);

    expect($registry->count())->toBe(1)
        ->and($trace->hasEnded())->toBeFalse();

    $trace->end();

    expect($registry->count())->toBe(0)
        ->and($trace->hasEnded())->toBeTrue()
        ->and($registry->all())->toHaveCount(1);
});

it('gives children started after an update the updated trace fields', function () {
    $trace = traceOn($this->tracing, $this->scores);

    $trace->span(new SpanBody(name: 'before'))->end();
    $trace->update(new TraceBody(userId: 'user-late'));
    $trace->span(new SpanBody(name: 'after'))->end();

    expect($this->tracing->named('before')->attribute('user.id'))->toBeNull()
        ->and($this->tracing->named('after')->attribute('user.id'))->toBe('user-late');
});

it('ends the root with a warning when shut down', function () {
    $trace = traceOn($this->tracing, $this->scores);

    $trace->endOnShutdown();

    expect($this->tracing->named('trace')->level())->toBe(ObservationLevel::WARNING)
        ->and($this->tracing->named('trace')->statusMessage())->toBe('ended by shutdown');
});
