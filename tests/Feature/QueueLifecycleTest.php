<?php

declare(strict_types=1);

use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\Queue\PlainJob;
use Tests\Fixtures\Queue\SpansCurrentTraceJob;
use Tests\Fixtures\Queue\ThrowsAfterTracingJob;
use Tests\Fixtures\Queue\TracesLangfuseJob;
use Tests\Support\LangfuseTestState;
use Tests\Support\OtlpWire;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Jobs\SendOtelBatchJob;
use VirgilDotCodes\Langfuse\LangfuseFacade;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseTrace;

const QUEUE_LIFECYCLE_OTEL_URL = 'https://queue-lifecycle.langfuse.com/api/public/otel/v1/traces';

beforeEach(function () {
    config([
        'langfuse.public_key' => 'pk-queue-lifecycle',
        'langfuse.secret_key' => 'sk-queue-lifecycle',
        'langfuse.base_url' => 'https://queue-lifecycle.langfuse.com',
        'langfuse.enabled' => true,
        'langfuse.flush_at' => 100,
    ]);

    LangfuseTestState::freshConfig($this->app);

    $this->loadLaravelMigrations();

    Http::fake(['queue-lifecycle.langfuse.com/*' => Http::response([])]);
});

/**
 * Runs one attempt of the next job on the database queue, as `queue:work --once` does.
 */
function workNextDatabaseJob(): void
{
    /** @var Worker $worker */
    $worker = app('queue.worker');
    $worker->runNextJob('database', 'default', new WorkerOptions());
}

/**
 * Names of the spans exported to the OTLP endpoint so far.
 *
 * @return array<int, string>
 */
function queueLifecycleExportedSpanNames(): array
{
    $names = [];

    foreach (Http::recorded() as [$request]) {
        if ($request->url() !== QUEUE_LIFECYCLE_OTEL_URL) {
            continue;
        }

        foreach (OtlpWire::spansOf(json_decode($request->body(), true)) as $span) {
            $names[] = $span['name'];
        }
    }

    return $names;
}

function queueLifecycleOtlpRequestCount(): int
{
    return Http::recorded()
        ->filter(fn(array $pair): bool => $pair[0]->url() === QUEUE_LIFECYCLE_OTEL_URL)
        ->count();
}

it('exports buffered observations after a queue job attempt', function () {
    Queue::connection('database')->push(new TracesLangfuseJob('worker-trace'));

    workNextDatabaseJob();

    expect(queueLifecycleExportedSpanNames())->toContain('worker-trace', 'worker-trace-span')
        ->and(LangfuseFacade::currentTrace())->toBeInstanceOf(NullLangfuseTrace::class);
});

it('exports buffered observations after a queue job attempt on the fake', function () {
    $fake = LangfuseFacade::fake();
    Queue::connection('database')->push(new TracesLangfuseJob('fake-worker-trace'));

    workNextDatabaseJob();

    $fake->assertTraceEnded('fake-worker-trace');
    expect($fake->currentTrace())->toBeInstanceOf(NullLangfuseTrace::class);
});

it('exports buffered observations from an attempt that is released for retry before the next job runs', function () {
    Queue::connection('database')->push(new TracesLangfuseJob('released-trace', releaseForRetry: true));
    Queue::connection('database')->push(new PlainJob());

    workNextDatabaseJob();

    expect(queueLifecycleExportedSpanNames())->toContain('released-trace', 'released-trace-span')
        ->and(Queue::connection('database')->size('default'))->toBe(2);
});

it('exports buffered observations from an attempt that throws and is released for retry', function () {
    Queue::connection('database')->push(new ThrowsAfterTracingJob());

    workNextDatabaseJob();

    expect(queueLifecycleExportedSpanNames())->toContain('throwing-trace', 'throwing-trace-span')
        ->and(Queue::connection('database')->size('default'))->toBe(1);
});

it('keeps an HTTP request\'s trace open across dispatchSync', function () {
    $trace = LangfuseFacade::trace(new TraceBody(name: 'request-trace'));
    LangfuseFacade::setCurrentTrace($trace);

    Bus::dispatchSync(new SpansCurrentTraceJob());

    expect(LangfuseFacade::currentTrace())->toBe($trace)
        ->and($trace->hasEnded())->toBeFalse()
        ->and(queueLifecycleExportedSpanNames())->toBe([]);
});

it('keeps the trace open when a sync-driver connection has another name', function () {
    config(['queue.connections.inline' => ['driver' => 'sync']]);

    $trace = LangfuseFacade::trace(new TraceBody(name: 'inline-trace'));
    LangfuseFacade::setCurrentTrace($trace);

    Queue::connection('inline')->push(new SpansCurrentTraceJob());

    expect(LangfuseFacade::currentTrace())->toBe($trace)
        ->and($trace->hasEnded())->toBeFalse()
        ->and(queueLifecycleExportedSpanNames())->toBe([]);
});

it('does nothing for queue jobs that never used Langfuse', function () {
    Queue::connection('database')->push(new PlainJob());

    workNextDatabaseJob();

    expect($this->app->resolved(LangfuseClientInterface::class))->toBeFalse()
        ->and(Http::recorded())->toHaveCount(0);
});

it('does not loop when the package\'s own export job runs on the sync queue', function () {
    config(['langfuse.queue' => 'langfuse', 'queue.default' => 'sync']);
    LangfuseTestState::freshConfig($this->app);

    Queue::connection('database')->push(new TracesLangfuseJob('sync-export-trace'));

    workNextDatabaseJob();

    expect(queueLifecycleOtlpRequestCount())->toBe(1)
        ->and(queueLifecycleExportedSpanNames())->toContain('sync-export-trace', 'sync-export-trace-span');
});

it('drains a span job that 0.5.0 queued, posting its original payload', function () {
    $command = (string) file_get_contents(__DIR__ . '/../Fixtures/Queue/send-otel-batch-job-0.5.0.txt');

    Queue::connection('database')->pushRaw(json_encode([
        'uuid' => '7b4c3a2e-0d1f-4e5a-9b8c-6d7e8f9a0b1c',
        'displayName' => SendOtelBatchJob::class,
        'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
        'maxTries' => 3,
        'maxExceptions' => null,
        'failOnTimeout' => false,
        'backoff' => null,
        'timeout' => null,
        'retryUntil' => null,
        'data' => ['commandName' => SendOtelBatchJob::class, 'command' => $command],
    ], JSON_THROW_ON_ERROR), 'langfuse-traces');

    app('queue.worker')->runNextJob('database', 'langfuse-traces', new WorkerOptions());

    expect(queueLifecycleExportedSpanNames())->toBe(['queued-work', 'child'])
        ->and(Queue::connection('database')->size('langfuse-traces'))->toBe(0);

    Http::assertSent(fn($request): bool => $request->url() === QUEUE_LIFECYCLE_OTEL_URL
        && str_contains($request->body(), '"name":"langfuse-laravel","version":"0.5.0"'));
});
