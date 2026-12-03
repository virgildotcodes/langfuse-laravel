<?php

declare(strict_types=1);

use OpenTelemetry\Context\Context;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseGeneration;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseSpan;

it('does not enqueue events on construction', function () {
    $generation = new NullLangfuseGeneration();

    expect($generation)->toBeInstanceOf(NullLangfuseGeneration::class);
});

it('returns empty string for getId', function () {
    $generation = new NullLangfuseGeneration();

    expect($generation->getId())->toBe('');
});

it('returns an empty trace id', function () {
    $generation = new NullLangfuseGeneration();

    expect($generation->getTraceId())->toBe('');
});

it('update is a no-op', function () {
    $generation = new NullLangfuseGeneration();

    $generation->update(new GenerationBody(name: 'updated'));

    expect($generation->getBody()->name)->toBeNull()
        ->and($generation->hasEnded())->toBeTrue();
});

it('end is a no-op', function () {
    $generation = new NullLangfuseGeneration();

    $generation->end(output: 'test');
    $generation->endOnShutdown();

    expect($generation->getId())->toBe('')
        ->and($generation->hasEnded())->toBeTrue();
});

it('score is a no-op', function () {
    $generation = new NullLangfuseGeneration();

    $generation->score(new ScoreBody(name: 'accuracy', value: 0.9));

    expect($generation->getId())->toBe('');
});

it('starts only null children', function () {
    $generation = new NullLangfuseGeneration();

    expect($generation->span(new SpanBody(name: 'tool')))->toBeInstanceOf(NullLangfuseSpan::class)
        ->and($generation->generation(new GenerationBody(name: 'retry')))->toBeInstanceOf(NullLangfuseGeneration::class);
});

it('leaves a context it is stored in unchanged', function () {
    $context = Context::getRoot();

    expect((new NullLangfuseGeneration())->storeInContext($context))->toBe($context)
        ->and((new NullLangfuseSpan())->storeInContext($context))->toBe($context);
});
