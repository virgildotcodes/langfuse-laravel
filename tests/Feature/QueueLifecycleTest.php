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
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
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

    $this->app->forgetInstance(\VirgilDotCodes\Langfuse\Config\LangfuseConfig::class);
    $this->app->forgetInstance(\VirgilDotCodes\Langfuse\Contracts\EventBatcherInterface::class);
    $this->app->forgetInstance(\VirgilDotCodes\Langfuse\Contracts\OtelTraceApiClientInterface::class);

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

        foreach (json_decode($request->body(), true)['resourceSpans'][0]['scopeSpans'][0]['spans'] as $span) {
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
    $this->app->forgetInstance(\VirgilDotCodes\Langfuse\Config\LangfuseConfig::class);

    Queue::connection('database')->push(new TracesLangfuseJob('sync-export-trace'));

    workNextDatabaseJob();

    expect(queueLifecycleOtlpRequestCount())->toBe(1)
        ->and(queueLifecycleExportedSpanNames())->toContain('sync-export-trace', 'sync-export-trace-span');
});
