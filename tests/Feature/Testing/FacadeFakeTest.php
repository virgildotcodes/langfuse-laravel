<?php

declare(strict_types=1);

use Tests\Support\LangfuseTestState;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Dto\TextPrompt;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\LangfuseFacade;
use VirgilDotCodes\Langfuse\Prompt\CurrentPromptRegistry;
use VirgilDotCodes\Langfuse\Testing\LangfuseFake;
use VirgilDotCodes\Langfuse\Testing\RecordedObservation;

it('swaps facade with fake', function () {
    $fake = LangfuseFacade::fake();

    expect($fake)->toBeInstanceOf(LangfuseFake::class)
        ->and(LangfuseFacade::getFacadeRoot())->toBe($fake);
});

it('records traces via facade fake', function () {
    $fake = LangfuseFacade::fake();

    LangfuseFacade::trace(new TraceBody(id: 'trace-1', name: 'test'));

    $fake->assertTraceCreated('test');
});

it('records scores via facade fake', function () {
    $fake = LangfuseFacade::fake();

    LangfuseFacade::score(new ScoreBody(traceId: 'abcdefabcdefabcdefabcdefabcdefab', id: 'score-1', name: 'accuracy', value: 0.9));

    $fake->assertScoreCreated('accuracy');
});

it('records complete flow via facade fake', function () {
    $fake = LangfuseFacade::fake();

    $trace = LangfuseFacade::trace(new TraceBody(id: 'trace-1', name: 'flow'));
    $trace->generation(new GenerationBody(name: 'llm'));

    $fake->assertTraceCreated('flow')
        ->assertGenerationCreated('llm');
});

it('asserts nothing sent via facade fake', function () {
    $fake = LangfuseFacade::fake();

    $fake->assertNothingSent();
});

it('fake is enabled by default', function () {
    LangfuseFacade::fake();

    expect(LangfuseFacade::isEnabled())->toBeTrue();
});

it('shares the container prompt registry so fake prompts link to generations', function () {
    $fake = LangfuseFacade::fake();
    $fake->withPrompt(new TextPrompt(name: 'movie-critic', version: 7, prompt: 'text'));

    LangfuseFacade::prompt('movie-critic');

    expect($this->app->make(CurrentPromptRegistry::class)->current()?->getName())->toBe('movie-critic');
});

it('records traces when the OpenTelemetry SDK is disabled', function () {
    putenv('OTEL_SDK_DISABLED=true');

    try {
        $fake = LangfuseFacade::fake();

        LangfuseFacade::trace(new TraceBody(name: 'recorded anyway'))->end();
    } finally {
        putenv('OTEL_SDK_DISABLED');
    }

    expect(array_map(fn(RecordedObservation $observation): string => $observation->name(), $fake->observations()))
        ->toBe(['recorded anyway']);
});

it('records every trace whatever the sample rate', function () {
    config(['langfuse.tracing.sample_rate' => 0.0]);
    LangfuseTestState::freshConfig(app());

    $fake = LangfuseFacade::fake();

    LangfuseFacade::trace(new TraceBody(name: 'never sampled out'))->end();

    expect(array_map(fn(RecordedObservation $observation): string => $observation->name(), $fake->observations()))
        ->toBe(['never sampled out']);
});
