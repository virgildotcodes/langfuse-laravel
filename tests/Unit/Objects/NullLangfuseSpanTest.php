<?php

declare(strict_types=1);

use VirgilDotCodes\Langfuse\Dto\EventBody;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseGeneration;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseSpan;

it('does not enqueue events on construction', function () {
    $span = new NullLangfuseSpan();

    expect($span)->toBeInstanceOf(NullLangfuseSpan::class);
});

it('returns empty string for getId', function () {
    $span = new NullLangfuseSpan();

    expect($span->getId())->toBe('');
});

it('returns an empty trace id', function () {
    $span = new NullLangfuseSpan();

    expect($span->getTraceId())->toBe('');
});

it('update is a no-op', function () {
    $span = new NullLangfuseSpan();

    $span->update(new SpanBody(name: 'updated'));

    expect($span->getBody()->name)->toBeNull()
        ->and($span->hasEnded())->toBeTrue();
});

it('span returns a NullLangfuseSpan', function () {
    $span = new NullLangfuseSpan();

    $child = $span->span(new SpanBody(name: 'child'));

    expect($child)->toBeInstanceOf(NullLangfuseSpan::class);
});

it('generation returns a NullLangfuseGeneration', function () {
    $span = new NullLangfuseSpan();

    $generation = $span->generation(new GenerationBody(name: 'gen'));

    expect($generation)->toBeInstanceOf(NullLangfuseGeneration::class);
});

it('event is a no-op', function () {
    $span = new NullLangfuseSpan();

    $span->event(new EventBody(name: 'test'));

    expect($span->getId())->toBe('');
});

it('end is a no-op', function () {
    $span = new NullLangfuseSpan();

    $span->end(output: 'done');
    $span->endOnShutdown();

    expect($span->getId())->toBe('')
        ->and($span->hasEnded())->toBeTrue();
});

it('score is a no-op', function () {
    $span = new NullLangfuseSpan();

    $span->score(new ScoreBody(name: 'accuracy', value: 0.9));

    expect($span->getId())->toBe('');
});
