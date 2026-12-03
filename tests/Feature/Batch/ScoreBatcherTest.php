<?php

declare(strict_types=1);

use VirgilDotCodes\Langfuse\Batch\NullScoreBatcher;
use VirgilDotCodes\Langfuse\Batch\ScoreBatcher;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Contracts\ScoreApiClientInterface;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Dto\ScoreWriteResult;

function batcherConfig(int $flushAt = 10): LangfuseConfig
{
    return new LangfuseConfig(publicKey: 'pk', secretKey: 'sk', flushAt: $flushAt);
}

function makeBatcher(LangfuseConfig $config, $scoreClient): ScoreBatcher
{
    return new ScoreBatcher(
        scoreApiClient: $scoreClient,
        config: $config,
    );
}

function batcherScore(string $name = 'accuracy'): ScoreBody
{
    return new ScoreBody(traceId: 'abcdefabcdefabcdefabcdefabcdefab', name: $name, value: 1.0);
}

it('queues scores and tracks the count', function () {
    $batcher = makeBatcher(batcherConfig(), Mockery::mock(ScoreApiClientInterface::class));

    $batcher->enqueueScore(batcherScore('one'));
    $batcher->enqueueScore(batcherScore('two'));

    expect($batcher->count())->toBe(2);
});

it('auto flushes when flush_at scores are queued', function () {
    $scores = Mockery::mock(ScoreApiClientInterface::class);
    $scores->shouldReceive('send')->once()->andReturn(ScoreWriteResult::accepted(202, 3));

    $batcher = makeBatcher(batcherConfig(3), $scores);

    $batcher->enqueueScore(batcherScore('one'));
    $batcher->enqueueScore(batcherScore('two'));

    expect($batcher->count())->toBe(2);

    $batcher->enqueueScore(batcherScore('three'));

    expect($batcher->count())->toBe(0);
});

it('sends each score as its encoded json object', function () {
    $scores = Mockery::mock(ScoreApiClientInterface::class);
    $scores->shouldReceive('send')
        ->once()
        ->with(['{"id":"score-1","traceId":"abcdefabcdefabcdefabcdefabcdefab","name":"accuracy","timestamp":"2024-01-01T00:00:00Z","value":1.0}'])
        ->andReturn(ScoreWriteResult::accepted(202, 1));

    $batcher = makeBatcher(batcherConfig(100), $scores);

    $batcher->enqueueScore(new ScoreBody(traceId: 'abcdefabcdefabcdefabcdefabcdefab', name: 'accuracy', id: 'score-1', value: 1.0, timestamp: '2024-01-01T00:00:00Z'));
    $batcher->flush();
});

it('does not send when the queue is empty', function () {
    $scores = Mockery::mock(ScoreApiClientInterface::class);
    $scores->shouldNotReceive('send');

    makeBatcher(batcherConfig(), $scores)->flush();
});

it('resets the queue after flush even on error', function () {
    $scores = Mockery::mock(ScoreApiClientInterface::class);
    $scores->shouldReceive('send')->once()->andThrow(new RuntimeException('Network error'));

    $batcher = makeBatcher(batcherConfig(), $scores);

    $batcher->enqueueScore(batcherScore());
    $batcher->flush();

    expect($batcher->count())->toBe(0);
});

describe('NullScoreBatcher', function () {
    it('does nothing on enqueue', function () {
        $batcher = new NullScoreBatcher();
        $batcher->enqueueScore(batcherScore());

        expect($batcher->count())->toBe(0);
    });

    it('does nothing on flush', function () {
        $batcher = new NullScoreBatcher();
        $batcher->flush();

        expect($batcher->count())->toBe(0);
    });
});
