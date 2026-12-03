<?php

declare(strict_types=1);

use Tests\Support\InMemoryTracing;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Objects\LangfuseTrace;
use VirgilDotCodes\Langfuse\Objects\OpenObservationRegistry;
use VirgilDotCodes\Langfuse\Testing\RecordedObservation;
use VirgilDotCodes\Langfuse\Testing\RecordingScoreBatcher;

it('starts empty', function () {
    expect((new OpenObservationRegistry())->count())->toBe(0)
        ->and((new OpenObservationRegistry())->all())->toBeEmpty();
});

it('tracks open observations and remembers everything registered', function () {
    $registry = new OpenObservationRegistry();
    $tracing = new InMemoryTracing();

    $trace = new LangfuseTrace(new TraceBody(name: 'root'), $tracing->tracing, new RecordingScoreBatcher(), $registry);
    $span = $trace->span(new SpanBody(name: 'work'));

    expect($registry->count())->toBe(2)
        ->and($registry->all())->toHaveCount(2);

    $span->end();

    expect($registry->count())->toBe(1)
        ->and($registry->open())->toBe([$trace])
        ->and($registry->all())->toHaveCount(2);
});

it('ends children before their trace', function () {
    $registry = new OpenObservationRegistry();
    $tracing = new InMemoryTracing();

    $trace = new LangfuseTrace(new TraceBody(name: 'root'), $tracing->tracing, new RecordingScoreBatcher(), $registry);
    $trace->span(new SpanBody(name: 'work'));
    $trace->generation(new GenerationBody(name: 'gen'));

    $registry->endAll();

    $names = array_map(fn(RecordedObservation $observation): string => $observation->name(), $tracing->observations());

    expect($names)->toBe(['gen', 'work', 'root'])
        ->and($registry->count())->toBe(0);
});

it('does not end the same observation twice', function () {
    $registry = new OpenObservationRegistry();
    $tracing = new InMemoryTracing();

    $trace = new LangfuseTrace(new TraceBody(name: 'root'), $tracing->tracing, new RecordingScoreBatcher(), $registry);
    $trace->end();

    $registry->endAll();

    expect($tracing->observations())->toHaveCount(1);
});

it('can be reset', function () {
    $registry = new OpenObservationRegistry();
    $tracing = new InMemoryTracing();

    new LangfuseTrace(new TraceBody(name: 'root'), $tracing->tracing, new RecordingScoreBatcher(), $registry);

    $registry->reset();

    expect($registry->count())->toBe(0)
        ->and($registry->all())->toBeEmpty();
});
