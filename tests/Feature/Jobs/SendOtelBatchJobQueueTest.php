<?php

declare(strict_types=1);

use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\LangfuseTestState;
use VirgilDotCodes\Langfuse\Jobs\SendOtelBatchJob;

const QUEUED_OTEL_URL = 'https://queued-otel.langfuse.com/api/public/otel/v1/traces';
const QUEUED_OTEL_JSON = '{"resourceSpans":[{"scopeSpans":[{"spans":[{"name":"queued"}]}]}]}';

beforeEach(function () {
    config([
        'langfuse.public_key' => 'pk-queued-otel',
        'langfuse.secret_key' => 'sk-queued-otel',
        'langfuse.base_url' => 'https://queued-otel.langfuse.com',
        // A sync connection under a name of its own, so nothing can rely on it being called "sync".
        'queue.connections.inline' => ['driver' => 'sync'],
    ]);

    LangfuseTestState::freshConfig($this->app);
});

it('releases a rate-limited span batch on a database queue for at most five minutes', function () {
    $this->loadLaravelMigrations();
    $this->travelTo('2026-12-03 12:00:00');
    Log::spy();
    Http::fake([QUEUED_OTEL_URL => Http::response('Too Many Requests', 429, ['Retry-After' => '86400'])]);

    Queue::connection('database')->push(new SendOtelBatchJob(QUEUED_OTEL_JSON, 1, 'default'));
    app('queue.worker')->runNextJob('database', 'default', new WorkerOptions());

    $row = DB::table('jobs')->sole();

    expect((int) $row->attempts)->toBe(1)
        ->and((int) $row->available_at)->toBe(now()->getTimestamp() + 300);
});

it('reports a span batch a sync queue cannot retry instead of throwing', function (array $headers) {
    Log::spy();
    Http::fake([QUEUED_OTEL_URL => Http::response('Too Many Requests', 429, $headers)]);

    Bus::dispatch((new SendOtelBatchJob(QUEUED_OTEL_JSON, 4, 'default'))->onConnection('inline'));

    Log::shouldHaveReceived('warning')
        ->with('Langfuse batch dropped: a sync queue cannot retry', ['status' => 429, 'spans' => 4])
        ->once();
    Log::shouldNotHaveReceived('warning', ['Langfuse OTLP batch failed permanently', Mockery::any()]);
})->with([
    'with Retry-After' => [['Retry-After' => '30']],
    'without Retry-After' => [[]],
]);
