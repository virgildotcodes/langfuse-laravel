<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use VirgilDotCodes\Langfuse\Batch\QueuedScoreBatcher;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Jobs\SendOtelBatchJob;
use VirgilDotCodes\Langfuse\Jobs\SendScoresBatchJob;

function queuedScore(string $name = 'accuracy'): ScoreBody
{
    return new ScoreBody(traceId: 'abcdefabcdefabcdefabcdefabcdefab', name: $name, value: 1.0);
}

function queuedBatcher(LangfuseConfig $config): QueuedScoreBatcher
{
    return new QueuedScoreBatcher(config: $config);
}

it('queues scores and tracks count without dispatching', function () {
    Queue::fake();

    $batcher = queuedBatcher(new LangfuseConfig(publicKey: 'pk', secretKey: 'sk', flushAt: 10, queue: 'langfuse'));

    $batcher->enqueueScore(queuedScore('one'));
    $batcher->enqueueScore(queuedScore('two'));

    expect($batcher->count())->toBe(2);

    Queue::assertNothingPushed();
});

it('dispatches the score job with each score as its encoded json object', function () {
    Queue::fake();

    $batcher = queuedBatcher(new LangfuseConfig(publicKey: 'pk-test', secretKey: 'sk', flushAt: 100, queue: 'langfuse'));

    $batcher->enqueueScore(new ScoreBody(traceId: 'abcdefabcdefabcdefabcdefabcdefab', name: 'accuracy', id: 'score-1', value: 1.0, timestamp: '2024-01-01T00:00:00Z'));
    $batcher->flush();

    Queue::assertNotPushed(SendOtelBatchJob::class);

    Queue::assertPushed(SendScoresBatchJob::class, function (SendScoresBatchJob $job) {
        return $job->queue === 'langfuse'
            && $job->scores === ['{"id":"score-1","traceId":"abcdefabcdefabcdefabcdefabcdefab","name":"accuracy","timestamp":"2024-01-01T00:00:00Z","value":1.0}'];
    });
});

it('auto flushes when flush_at scores are queued', function () {
    Queue::fake();

    $batcher = queuedBatcher(new LangfuseConfig(publicKey: 'pk', secretKey: 'sk', flushAt: 3, queue: 'langfuse'));

    $batcher->enqueueScore(queuedScore('one'));
    $batcher->enqueueScore(queuedScore('two'));

    expect($batcher->count())->toBe(2);
    Queue::assertNothingPushed();

    $batcher->enqueueScore(queuedScore('three'));

    expect($batcher->count())->toBe(0);

    Queue::assertPushed(SendScoresBatchJob::class, fn(SendScoresBatchJob $job): bool => count($job->scores) === 3);
});

it('does not dispatch when the queue is empty', function () {
    Queue::fake();

    queuedBatcher(new LangfuseConfig(publicKey: 'pk', secretKey: 'sk', queue: 'langfuse'))->flush();

    Queue::assertNothingPushed();
});

it('dispatches to the default queue when the queue config is null', function () {
    Queue::fake();

    $batcher = queuedBatcher(new LangfuseConfig(publicKey: 'pk', secretKey: 'sk', queue: null));

    $batcher->enqueueScore(queuedScore());
    $batcher->flush();

    Queue::assertPushed(SendScoresBatchJob::class, fn(SendScoresBatchJob $job): bool => $job->queue === null);
});

it('resets queue after flush even on dispatch error', function () {
    $dispatcher = Mockery::mock(\Illuminate\Contracts\Bus\Dispatcher::class);
    $dispatcher->shouldReceive('dispatch')
        ->once()
        ->andThrow(new RuntimeException('Queue connection failed'));
    $this->app->instance(\Illuminate\Contracts\Bus\Dispatcher::class, $dispatcher);

    Log::shouldReceive('warning')
        ->once()
        ->with('Langfuse flush error', Mockery::on(function (array $context) {
            return $context['message'] === 'Queue connection failed';
        }));

    $batcher = queuedBatcher(new LangfuseConfig(publicKey: 'pk', secretKey: 'sk', queue: 'langfuse'));

    $batcher->enqueueScore(queuedScore());
    $batcher->flush();

    expect($batcher->count())->toBe(0);
});
