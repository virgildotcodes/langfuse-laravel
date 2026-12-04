<?php

declare(strict_types=1);

use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Testing\RecordingScoreBatcher;

it('records enqueued scores', function () {
    $batcher = new RecordingScoreBatcher();
    $score = new ScoreBody(traceId: 'abcdefabcdefabcdefabcdefabcdefab', name: 'accuracy', value: 1.0);

    $batcher->enqueueScore($score);

    expect($batcher->scores())->toBe([$score])
        ->and($batcher->count())->toBe(1);
});

it('keeps the scores when flushed, since nothing is sent', function () {
    $batcher = new RecordingScoreBatcher();
    $batcher->enqueueScore(new ScoreBody(name: 'accuracy', value: 1.0));

    $batcher->flush();

    expect($batcher->count())->toBe(1);
});

it('forgets the scores when reset', function () {
    $batcher = new RecordingScoreBatcher();
    $batcher->enqueueScore(new ScoreBody(name: 'accuracy', value: 1.0));

    $batcher->reset();

    expect($batcher->scores())->toBe([])
        ->and($batcher->count())->toBe(0);
});
