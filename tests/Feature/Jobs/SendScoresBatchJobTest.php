<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\Job as QueueJobContract;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\LangfuseTestState;
use VirgilDotCodes\Langfuse\Exceptions\LangfuseExportRetryException;
use VirgilDotCodes\Langfuse\Jobs\SendScoresBatchJob;
use VirgilDotCodes\Langfuse\Projects\ProjectServices;

const QUEUED_SCORES_URL = 'https://queued-scores.langfuse.com/api/public/scores';

beforeEach(function () {
    config([
        'langfuse.public_key' => 'pk-queued',
        'langfuse.secret_key' => 'sk-queued',
        'langfuse.base_url' => 'https://queued-scores.langfuse.com',
        // A sync connection under a name of its own, so nothing can rely on it being called "sync".
        'queue.connections.inline' => ['driver' => 'sync'],
    ]);

    LangfuseTestState::freshConfig($this->app);
});

/**
 * @return list<array<string, mixed>>
 */
function queuedScoreItems(): array
{
    return [
        ['id' => 'score-1', 'traceId' => 'abcdefabcdefabcdefabcdefabcdefab', 'name' => 'accuracy', 'timestamp' => '2024-01-01T23:59:59.999999Z', 'value' => 0.9],
        ['id' => 'score-2', 'name' => 'tone', 'timestamp' => '2024-01-01T23:59:59.999999Z', 'value' => 'friendly', 'sessionId' => 'session-1'],
    ];
}

/**
 * @return list<string>
 */
function encodedQueuedScoreItems(): array
{
    return array_map(fn(array $item): string => json_encode($item, JSON_THROW_ON_ERROR), queuedScoreItems());
}

/**
 * Runs one attempt of the job against the container's project services.
 */
function attemptScoresJob(SendScoresBatchJob $job): void
{
    $job->handle(app(ProjectServices::class));
}

/**
 * The job as the worker sees it on its next attempt: unserialized from the payload.
 */
function redeliveredScoresJob(SendScoresBatchJob $job): SendScoresBatchJob
{
    /** @var SendScoresBatchJob $redelivered */
    $redelivered = unserialize(serialize($job));

    return $redelivered;
}

it('retries a queued score batch on 503', function () {
    Http::fake([QUEUED_SCORES_URL => Http::response('unavailable', 503)]);

    attemptScoresJob(new SendScoresBatchJob(encodedQueuedScoreItems(), 'default'));
})->throws(LangfuseExportRetryException::class);

it('retries a queued score batch on 429, 502 and 504', function (int $status) {
    Http::fake([QUEUED_SCORES_URL => Http::response('try again', $status)]);

    attemptScoresJob(new SendScoresBatchJob(encodedQueuedScoreItems(), 'default'));
})->with([429, 502, 504])->throws(LangfuseExportRetryException::class);

it('retries a queued score batch after a transport error', function () {
    Http::fake([QUEUED_SCORES_URL => fn() => throw new ConnectionException('Connection refused')]);

    attemptScoresJob(new SendScoresBatchJob(encodedQueuedScoreItems(), 'default'));
})->throws(LangfuseExportRetryException::class);

it('retries with an increasing backoff', function () {
    $job = new SendScoresBatchJob(encodedQueuedScoreItems(), 'default');

    expect($job->tries)->toBe(3)
        ->and($job->backoff())->toBe([10, 60, 300]);
});

it('honours Retry-After seconds', function () {
    Http::fake([QUEUED_SCORES_URL => Http::response('slow down', 429, ['Retry-After' => '30'])]);

    $queueJob = Mockery::mock(QueueJobContract::class);
    $queueJob->shouldReceive('release')->once()->with(30);
    $queueJob->shouldReceive('isReleased')->andReturn(true);

    $job = new SendScoresBatchJob(encodedQueuedScoreItems(), 'default');
    $job->setJob($queueJob);

    attemptScoresJob($job);
});

it('releases a rate-limited score batch on a database queue for at most five minutes', function () {
    $this->loadLaravelMigrations();
    $this->travelTo('2026-12-03 12:00:00');
    Log::spy();
    Http::fake([QUEUED_SCORES_URL => Http::response('slow down', 429, ['Retry-After' => '86400'])]);

    Queue::connection('database')->push(new SendScoresBatchJob(encodedQueuedScoreItems(), 'default'));
    app('queue.worker')->runNextJob('database', 'default', new WorkerOptions());

    $row = DB::table('jobs')->sole();

    expect((int) $row->attempts)->toBe(1)
        ->and((int) $row->available_at)->toBe(now()->getTimestamp() + 300);
});

it('reports a score batch a sync queue cannot retry instead of throwing', function (array $headers) {
    Log::spy();
    Http::fake([QUEUED_SCORES_URL => Http::response('slow down', 429, $headers)]);

    Bus::dispatch((new SendScoresBatchJob(encodedQueuedScoreItems(), 'default'))->onConnection('inline'));

    Log::shouldHaveReceived('warning')
        ->with('Langfuse batch dropped: a sync queue cannot retry', ['status' => 429, 'scores' => 2])
        ->once();
    Log::shouldNotHaveReceived('warning', ['Langfuse score batch failed permanently', Mockery::any()]);
})->with([
    'with Retry-After' => [['Retry-After' => '30']],
    'without Retry-After' => [[]],
]);

it('does not retry on 500, 4xx or 207', function (int $status, mixed $body) {
    Log::spy();
    Http::fake([QUEUED_SCORES_URL => Http::response($body, $status)]);

    $queueJob = Mockery::mock(QueueJobContract::class);
    $queueJob->shouldNotReceive('release');

    $job = new SendScoresBatchJob(encodedQueuedScoreItems(), 'default');
    $job->setJob($queueJob);

    attemptScoresJob($job);

    Http::assertSentCount(1);
})->with([
    '500' => [500, 'Internal Server Error'],
    '400' => [400, 'Invalid request'],
    '401' => [401, 'Unauthorized'],
    '404' => [404, 'Not found'],
    '207' => [207, ['accepted' => 1, 'rejected' => 1, 'errors' => [['message' => 'Trace not found']]]],
]);

it('logs a dropped score batch', function () {
    Log::spy();
    Http::fake([QUEUED_SCORES_URL => Http::response('Invalid request', 400)]);

    attemptScoresJob(new SendScoresBatchJob(encodedQueuedScoreItems(), 'default'));

    Log::shouldHaveReceived('warning')
        ->with('Langfuse score batch dropped', ['status' => 400, 'scores' => 2, 'message' => 'Invalid request'])
        ->once();
});

it('resends the same ids and timestamps on retry', function () {
    Http::fake([QUEUED_SCORES_URL => Http::sequence()
        ->push('unavailable', 503)
        ->push(['message' => 'ok'], 202)]);

    $job = new SendScoresBatchJob(encodedQueuedScoreItems(), 'default');

    expect(fn() => attemptScoresJob($job))->toThrow(LangfuseExportRetryException::class);

    attemptScoresJob(redeliveredScoresJob($job));

    $bodies = Http::recorded()->map(fn(array $pair): string => $pair[0]->body())->values()->all();

    expect($bodies)->toHaveCount(2)
        ->and($bodies[1])->toBe($bodies[0])
        ->and(json_decode($bodies[1], true))->toBe(queuedScoreItems());
});

it('logs the dropped score count when it fails permanently', function () {
    Log::spy();

    (new SendScoresBatchJob(encodedQueuedScoreItems(), 'default'))->failed(new RuntimeException('gone'));

    Log::shouldHaveReceived('warning')
        ->with('Langfuse score batch failed permanently', ['message' => 'gone', 'scores' => 2])
        ->once();
});
