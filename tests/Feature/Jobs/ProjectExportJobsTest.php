<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\LangfuseTestState;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Jobs\SendOtelBatchJob;
use VirgilDotCodes\Langfuse\Jobs\SendScoresBatchJob;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;

const PROJECT_EXPORT_QUEUE = 'langfuse-export';
const PROJECT_EXPORT_ESCAPE_HEAVY = '"\\/"\\/"\\/"\\/é';

beforeEach(function () {
    $this->loadLaravelMigrations();
    Http::fake([
        '*/api/public/scores' => Http::response([], 202),
        '*' => Http::response('', 200),
    ]);

    projectExportConfigure(['b' => ['base_url' => 'https://b.langfuse.test', 'public_key' => 'pk-b', 'secret_key' => 'sk-b']]);
});

/**
 * Langfuse queueing its exports on the database queue, with the default
 * project on its own host and the given named projects.
 *
 * @param array<string, array{base_url: string, public_key: string, secret_key: string}> $projects
 * @param array<string, mixed> $overrides
 */
function projectExportConfigure(array $projects, array $overrides = []): void
{
    config([
        'langfuse.public_key' => 'pk-default',
        'langfuse.secret_key' => 'sk-default',
        'langfuse.base_url' => 'https://default.langfuse.test',
        'langfuse.enabled' => true,
        'langfuse.flush_at' => 100,
        'langfuse.queue' => PROJECT_EXPORT_QUEUE,
        'langfuse.projects' => $projects,
        'queue.default' => 'database',
        ...$overrides,
    ]);

    LangfuseTestState::freshConfig(app());

    app()->instance(LangfuseTracing::class, new LangfuseTracing(
        container: app(),
        config: app(LangfuseConfig::class),
        registerShutdown: static function (callable $shutdown): void {},
    ));
}

/**
 * Pushes a job serialized by an earlier release, as that release's worker stored it.
 */
function projectExportPushFixture(string $fixture, string $jobClass, string $queue): void
{
    Queue::connection('database')->pushRaw(json_encode([
        'uuid' => '7b4c3a2e-0d1f-4e5a-9b8c-6d7e8f9a0b1d',
        'displayName' => $jobClass,
        'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
        'maxTries' => 3,
        'maxExceptions' => null,
        'failOnTimeout' => false,
        'backoff' => null,
        'timeout' => null,
        'retryUntil' => null,
        'data' => ['commandName' => $jobClass, 'command' => (string) file_get_contents(__DIR__ . '/../../Fixtures/Queue/' . $fixture)],
    ], JSON_THROW_ON_ERROR), $queue);
}

/**
 * Runs every job waiting on the queue, as `queue:work` does.
 */
function projectExportWorkQueue(string $queue = PROJECT_EXPORT_QUEUE): void
{
    /** @var Worker $worker */
    $worker = app('queue.worker');

    while (DB::table('jobs')->where('queue', $queue)->whereNull('reserved_at')->exists()) {
        $worker->runNextJob('database', $queue, new WorkerOptions());
        LangfuseTestState::newUnitOfWork(app());
    }
}

/**
 * @return list<string>
 */
function projectExportStoredPayloads(): array
{
    return DB::table('jobs')->orderBy('id')->pluck('payload')->all();
}

/**
 * Where each request went - path, host and Authorization - in order.
 *
 * @return list<string>
 */
function projectExportDestinations(): array
{
    return Http::recorded()->map(function (array $pair): string {
        /** @var Request $request */
        $request = $pair[0];

        return parse_url($request->url(), PHP_URL_PATH) . ' ' . parse_url($request->url(), PHP_URL_HOST)
            . ' ' . ($request->header('Authorization')[0] ?? '');
    })->values()->all();
}

function projectExportAuth(string $publicKey, string $secretKey): string
{
    return 'Basic ' . base64_encode($publicKey . ':' . $secretKey);
}

it('drains a span job that 0.6.0 queued to the default project, posting its json byte for byte', function () {
    projectExportPushFixture('send-otel-batch-job-0.6.0.txt', SendOtelBatchJob::class, 'langfuse-traces');

    /** @var SendOtelBatchJob $job */
    $job = unserialize((string) file_get_contents(__DIR__ . '/../../Fixtures/Queue/send-otel-batch-job-0.6.0.txt'));

    expect($job->spanCount)->toBe(2)
        ->and($job->queue)->toBe('langfuse-traces')
        ->and($job->project)->toBeNull();

    projectExportWorkQueue('langfuse-traces');

    $recorded = Http::recorded()->values();

    expect($recorded)->toHaveCount(1)
        ->and(projectExportDestinations())->toBe([
            '/api/public/otel/v1/traces default.langfuse.test ' . projectExportAuth('pk-default', 'sk-default'),
        ])
        ->and($recorded[0][0]->body())->toBe($job->payload)
        ->and($recorded[0][0]->body())->toContain('"stringValue":"café \"quoted\" / path"')
        ->and(Queue::connection('database')->size('langfuse-traces'))->toBe(0);
});

it('drains a score job that 0.6.0 queued to the default project, posting its scores byte for byte', function () {
    projectExportPushFixture('send-scores-batch-job-0.6.0.txt', SendScoresBatchJob::class, 'langfuse-scores');

    /** @var SendScoresBatchJob $job */
    $job = unserialize((string) file_get_contents(__DIR__ . '/../../Fixtures/Queue/send-scores-batch-job-0.6.0.txt'));

    expect($job->scores)->toHaveCount(2)
        ->and($job->queue)->toBe('langfuse-scores')
        ->and($job->project)->toBeNull();

    projectExportWorkQueue('langfuse-scores');

    $recorded = Http::recorded()->values();

    expect($recorded)->toHaveCount(1)
        ->and(projectExportDestinations())->toBe([
            '/api/public/scores default.langfuse.test ' . projectExportAuth('pk-default', 'sk-default'),
        ])
        ->and($recorded[0][0]->body())->toBe('[' . implode(',', $job->scores) . ']')
        ->and(Queue::connection('database')->size('langfuse-scores'))->toBe(0);
});

it('queues a named project\'s spans and scores under its name alone and drains them to it with its own credentials', function () {
    $b = Langfuse::project('b');
    $trace = $b->trace(new TraceBody(name: 'b-trace'));
    $trace->span(new SpanBody(name: 'b-span'))->end();
    $b->score(new ScoreBody(name: 'b-quality', traceId: $trace->getId(), value: 1.0));
    $trace->end();
    $b->flush();

    $payloads = projectExportStoredPayloads();
    $commands = array_map(fn(string $payload): string => json_decode($payload, true)['data']['command'], $payloads);

    expect($payloads)->toHaveCount(2)
        ->and(array_map(fn(string $payload): string => json_decode($payload, true)['data']['commandName'], $payloads))
        ->toEqualCanonicalizing([SendOtelBatchJob::class, SendScoresBatchJob::class]);

    foreach ($commands as $command) {
        expect($command)->toContain('s:7:"project";s:1:"b";');
    }

    foreach ($payloads as $payload) {
        expect($payload)->not->toContain('pk-b')
            ->and($payload)->not->toContain('sk-b')
            ->and($payload)->not->toContain('Basic');
    }

    Http::assertNothingSent();

    projectExportWorkQueue();

    expect(projectExportDestinations())->toEqualCanonicalizing([
        '/api/public/otel/v1/traces b.langfuse.test ' . projectExportAuth('pk-b', 'sk-b'),
        '/api/public/scores b.langfuse.test ' . projectExportAuth('pk-b', 'sk-b'),
    ]);
});

it('drops a queued batch whose project is no longer configured, with one warning and no request', function (Closure $enqueue, string $message, string $countKey, int $count) {
    $enqueue();

    expect(projectExportStoredPayloads())->toHaveCount(1);

    projectExportConfigure([]);
    Log::spy();

    projectExportWorkQueue();

    Http::assertNothingSent();
    Log::shouldHaveReceived('warning')->with($message, ['project' => 'b', $countKey => $count])->once();
    Log::shouldHaveReceived('warning')->once();

    expect(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
})->with([
    'spans' => [
        function (): void {
            Langfuse::project('b')->trace(new TraceBody(name: 'b-trace'))->end();
            Langfuse::project('b')->flush();
        },
        'Langfuse OTLP batch dropped: its project is not configured',
        'spans',
        1,
    ],
    'scores' => [
        function (): void {
            Langfuse::project('b')->score(new ScoreBody(name: 'one', traceId: 'abcdefabcdefabcdefabcdefabcdefab', value: 1.0));
            Langfuse::project('b')->score(new ScoreBody(name: 'two', traceId: 'abcdefabcdefabcdefabcdefabcdefab', value: 1.0));
            Langfuse::project('b')->flush();
        },
        'Langfuse score batch dropped: its project is not configured',
        'scores',
        2,
    ],
]);

it('keeps every stored job of a project with a long name inside the queue budget', function (Closure $export) {
    $name = 'project-' . str_repeat('x', 3000);
    projectExportConfigure(
        [$name => ['base_url' => 'https://long.langfuse.test', 'public_key' => 'pk-long', 'secret_key' => 'sk-long']],
        ['langfuse.queue_max_payload_bytes' => 16 * 1024],
    );

    $export(Langfuse::project($name));
    Langfuse::project($name)->flush();

    $payloads = projectExportStoredPayloads();

    expect(count($payloads))->toBeGreaterThan(1)
        ->and(max(array_map(strlen(...), $payloads)))->toBeLessThanOrEqual(16 * 1024);

    projectExportWorkQueue();

    expect(array_unique(projectExportDestinations()))->toHaveCount(1)
        ->and(projectExportDestinations()[0])->toContain('long.langfuse.test ' . projectExportAuth('pk-long', 'sk-long'));
})->with([
    'spans' => [function (object $project): void {
        foreach (range(1, 40) as $index) {
            $project->trace(new TraceBody(name: 'trace-' . $index, input: str_repeat(PROJECT_EXPORT_ESCAPE_HEAVY, 10)))->end();
        }
    }],
    'scores' => [function (object $project): void {
        foreach (range(1, 60) as $index) {
            $project->score(new ScoreBody(
                name: 'score-' . $index,
                traceId: 'abcdefabcdefabcdefabcdefabcdefab',
                value: 1.0,
                metadata: ['blob' => str_repeat(PROJECT_EXPORT_ESCAPE_HEAVY, 20)],
            ));
        }
    }],
]);
