<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Tests\Support\InMemoryTracing;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Dto\Usage;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\Enums\ObservationType;
use VirgilDotCodes\Langfuse\Objects\LangfuseGeneration;
use VirgilDotCodes\Langfuse\Objects\LangfuseTrace;
use VirgilDotCodes\Langfuse\Objects\OpenObservationRegistry;
use VirgilDotCodes\Langfuse\Testing\RecordingScoreBatcher;

beforeEach(function () {
    $this->tracing = new InMemoryTracing();
});

function generationOn(InMemoryTracing $tracing, ?GenerationBody $body = null, ?OpenObservationRegistry $registry = null): LangfuseGeneration
{
    $trace = new LangfuseTrace(
        body: new TraceBody(name: 'trace'),
        tracing: $tracing->tracing,
        batcher: new RecordingScoreBatcher(),
        registry: $registry,
    );

    return $trace->generation($body ?? new GenerationBody(name: 'generation'));
}

it('exports nothing while the generation is open', function () {
    generationOn($this->tracing, new GenerationBody(model: 'gpt-4'));

    expect($this->tracing->observations())->toBeEmpty();
});

it('exposes the ids OpenTelemetry gave its span', function () {
    $generation = generationOn($this->tracing);
    $generation->end();

    expect($generation->getId())->toBe($this->tracing->named('generation')->spanId())
        ->and($generation->getTraceId())->toBe($this->tracing->named('generation')->traceId())
        ->and($generation->getTraceId())->toMatch('/^[0-9a-f]{32}$/');
});

it('stamps a start time at creation', function () {
    $generation = generationOn($this->tracing);

    expect($generation->getBody()->startTime)->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/');
});

it('exports its span once, on end, with the model, output and usage', function () {
    $generation = generationOn($this->tracing, new GenerationBody(
        name: 'chat',
        model: 'gpt-4',
        startTime: '2024-01-01T00:00:00Z',
    ));

    $generation->end(
        endTime: '2024-01-01T00:00:02Z',
        output: 'answer',
        usage: new Usage(input: 10, output: 20, total: 30),
        statusMessage: 'stop',
    );

    $exported = $this->tracing->named('chat');

    expect($this->tracing->observations())->toHaveCount(1)
        ->and($exported->type())->toBe(ObservationType::Generation)
        ->and($exported->span()->getStartEpochNanos())->toBe(1704067200000000000)
        ->and($exported->span()->getEndEpochNanos())->toBe(1704067202000000000)
        ->and($exported->output())->toBe('answer')
        ->and($exported->attribute('langfuse.observation.usage_details'))->toBe('{"input":10,"output":20,"total":30}')
        ->and($exported->statusMessage())->toBe('stop')
        ->and($exported->attribute('langfuse.observation.model.name'))->toBe('gpt-4');
});

it('drops the start cost when end replaces the usage with one that has none', function () {
    $generation = generationOn($this->tracing, new GenerationBody(name: 'chat', usage: new Usage(input: 30, totalCost: 2.0)));

    $generation->end(usage: new Usage(input: 90));

    $exported = $this->tracing->named('chat');

    expect($exported->attribute('langfuse.observation.usage_details'))->toBe('{"input":90}')
        ->and($exported->attribute('langfuse.observation.cost_details'))->toBe('{}');
});

it('exports the cost of the usage end replaces it with', function () {
    $generation = generationOn($this->tracing, new GenerationBody(name: 'chat', usage: new Usage(input: 30, totalCost: 2.0)));

    $generation->end(usage: new Usage(input: 90, totalCost: 5.5));

    $exported = $this->tracing->named('chat');

    expect($exported->attribute('langfuse.observation.usage_details'))->toBe('{"input":90}')
        ->and($exported->attribute('langfuse.observation.cost_details'))->toBe('{"total":5.5}');
});

it('drops the start usage when end replaces it with a cost-only usage', function () {
    $generation = generationOn($this->tracing, new GenerationBody(name: 'chat', usage: new Usage(input: 30, totalCost: 2.0)));

    $generation->end(usage: new Usage(totalCost: 5.5));

    $exported = $this->tracing->named('chat');

    expect($exported->attribute('langfuse.observation.usage_details'))->toBe('{}')
        ->and($exported->attribute('langfuse.observation.cost_details'))->toBe('{"total":5.5}');
});

it('keeps the start usage and cost when end gives no usage', function () {
    $generation = generationOn($this->tracing, new GenerationBody(name: 'chat', usage: new Usage(input: 30, totalCost: 2.0)));

    $generation->end(output: 'answer');

    $exported = $this->tracing->named('chat');

    expect($exported->attribute('langfuse.observation.usage_details'))->toBe('{"input":30}')
        ->and($exported->attribute('langfuse.observation.cost_details'))->toBe('{"total":2}');
});

it('drops the start cost when an update replaces the usage with one that has none', function () {
    $generation = generationOn($this->tracing, new GenerationBody(name: 'chat', usage: new Usage(input: 30, totalCost: 2.0)));

    $generation->update(new GenerationBody(usage: new Usage(input: 90)));
    $generation->end();

    $exported = $this->tracing->named('chat');

    expect($exported->attribute('langfuse.observation.usage_details'))->toBe('{"input":90}')
        ->and($exported->attribute('langfuse.observation.cost_details'))->toBe('{}');
});

it('records an error level on end and marks its span failed', function () {
    $generation = generationOn($this->tracing);

    $generation->end(statusMessage: 'boom', level: ObservationLevel::ERROR);

    $exported = $this->tracing->named('generation');

    expect($exported->level())->toBe(ObservationLevel::ERROR)
        ->and($exported->statusMessage())->toBe('boom')
        ->and($exported->span()->getStatus()->getCode())->toBe('Error');
});

it('warns and does nothing when a generation ends twice', function () {
    Log::shouldReceive('warning')->once()->with('Langfuse generation ended twice', Mockery::any());

    $generation = generationOn($this->tracing);

    $generation->end();
    $generation->end();

    expect($this->tracing->observations())->toHaveCount(1);
});

it('defaults the end time to now', function () {
    $before = (int) (microtime(true) * 1_000_000_000) - 1_000_000_000;

    generationOn($this->tracing)->end();

    expect($this->tracing->named('generation')->span()->getEndEpochNanos())->toBeGreaterThan($before);
});

it('sets an update on the open generation', function () {
    $generation = generationOn($this->tracing, new GenerationBody(name: 'chat', model: 'gpt-4'));

    $generation->update(new GenerationBody(model: 'gpt-4o', modelParameters: ['temperature' => 0]));
    $generation->end();

    $exported = $this->tracing->named('chat');

    expect($exported->attribute('langfuse.observation.model.name'))->toBe('gpt-4o')
        ->and($exported->attribute('langfuse.observation.model.parameters'))->toBe('{"temperature":0}')
        ->and($exported->type())->toBe(ObservationType::Generation);
});

it('registers itself and unregisters when it ends', function () {
    $registry = new OpenObservationRegistry();

    $generation = generationOn($this->tracing, null, $registry);

    expect($registry->open())->toContain($generation);

    $generation->end();

    expect($registry->open())->not->toContain($generation)
        ->and($generation->hasEnded())->toBeTrue();
});

it('marks a generation ended by shutdown with a warning level', function () {
    generationOn($this->tracing)->endOnShutdown();

    expect($this->tracing->named('generation')->level())->toBe(ObservationLevel::WARNING)
        ->and($this->tracing->named('generation')->statusMessage())->toBe('ended by shutdown');
});
