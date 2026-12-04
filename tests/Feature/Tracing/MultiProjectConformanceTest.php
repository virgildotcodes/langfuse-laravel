<?php

declare(strict_types=1);

use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProviderBuilder;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;
use Tests\Fixtures\Queue\RunsCallbackJob;
use Tests\Support\LangfuseTestState;
use Tests\Support\OtlpWire;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Enums\ObservationType;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\Objects\LangfuseGeneration;
use VirgilDotCodes\Langfuse\Objects\LangfuseSpan;
use VirgilDotCodes\Langfuse\Tracing\LangfuseSpanProcessor;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;

const MULTI_PROJECT_EXPORT_QUEUE = 'langfuse-export';
const MULTI_PROJECT_JOB_DELAY_SECONDS = 60;

/**
 * Each project on its own host.
 *
 * @var array<string, array{base_url: string, public_key: string, secret_key: string}>
 */
const MULTI_PROJECT_HOSTS = [
    'default' => ['base_url' => 'https://default.langfuse.test', 'public_key' => 'pk-default', 'secret_key' => 'sk-default'],
    'a' => ['base_url' => 'https://a.langfuse.test', 'public_key' => 'pk-a', 'secret_key' => 'sk-a'],
    'b' => ['base_url' => 'https://b.langfuse.test', 'public_key' => 'pk-b', 'secret_key' => 'sk-b'],
];

/**
 * Every project on one host, told apart by its keys alone.
 *
 * @var array<string, array{base_url: string, public_key: string, secret_key: string}>
 */
const MULTI_PROJECT_SHARED_HOST = [
    'default' => ['base_url' => 'https://shared.langfuse.test', 'public_key' => 'pk-default', 'secret_key' => 'sk-default'],
    'a' => ['base_url' => 'https://shared.langfuse.test', 'public_key' => 'pk-a', 'secret_key' => 'sk-a'],
    'b' => ['base_url' => 'https://shared.langfuse.test', 'public_key' => 'pk-b', 'secret_key' => 'sk-b'],
];

beforeEach(function () {
    $this->loadLaravelMigrations();
    Http::fake([
        '*/api/public/scores' => Http::response([], 202),
        '*' => Http::response('', 200),
    ]);
});

afterEach(function () {
    RunsCallbackJob::$callbacks = [];
});

/**
 * The default project and A and B as named projects, Langfuse queueing its
 * exports on their own queue of the database connection, and a tracing owner
 * built from that config, as in a freshly started process.
 *
 * @param array<string, array{base_url: string, public_key: string, secret_key: string}> $projects
 */
function multiProjectConfigure(array $projects): void
{
    $default = $projects['default'];
    unset($projects['default']);

    config([
        'langfuse.public_key' => $default['public_key'],
        'langfuse.secret_key' => $default['secret_key'],
        'langfuse.base_url' => $default['base_url'],
        'langfuse.enabled' => true,
        'langfuse.flush_at' => 100,
        'langfuse.queue' => MULTI_PROJECT_EXPORT_QUEUE,
        'langfuse.projects' => $projects,
        'queue.default' => 'database',
    ]);

    LangfuseTestState::freshConfig(app());

    app()->instance(LangfuseTracing::class, new LangfuseTracing(
        container: app(),
        config: app(LangfuseConfig::class),
        registerShutdown: static function (callable $shutdown): void {},
    ));
}

/**
 * The application's own provider, feeding its APM and Langfuse.
 */
function multiProjectHost(InMemoryExporter $apm): TracerProviderInterface
{
    $host = (new TracerProviderBuilder())
        ->addSpanProcessor(new SimpleSpanProcessor($apm))
        ->addSpanProcessor(Langfuse::spanProcessor())
        ->build();

    Langfuse::useTracerProvider($host);

    return $host;
}

/**
 * A model call the host's own instrumentation traces under the current
 * context, meant for Langfuse by its `gen_ai.*` attribute.
 */
function multiProjectModelCall(TracerProviderInterface $host, string $name): void
{
    $host->getTracer('acme.llm')->spanBuilder($name)
        ->setAttribute('gen_ai.request.model', 'model-x')
        ->startSpan()
        ->end();
}

/**
 * One project's work in the producer: a generation observed in the project,
 * calling the model directly and once more through a host span Langfuse
 * filters out, scored through its handle, and queuing a job - delayed when
 * a delay is given - whose unqualified work is again observed, scored and
 * calls the model. The names are the same whichever project runs it.
 *
 * @param array<string, array<string, string>> $seen what each project's job saw, filled when it runs
 * @return array{trace: string, generation: string}
 */
function multiProjectProduce(string $project, TracerProviderInterface $host, ?int $delay, array &$seen): array
{
    return Langfuse::project($project)->observe('chat', function (LangfuseGeneration $generation) use ($project, $host, $delay, &$seen): array {
        multiProjectModelCall($host, 'model-call');

        $retrieval = $host->getTracer('acme.retrieval')->spanBuilder('retrieve')->startSpan();
        $scope = $retrieval->activate();

        try {
            multiProjectModelCall($host, 'model-call');
        } finally {
            $scope->detach();
            $retrieval->end();
        }

        $generation->score(new ScoreBody(name: 'quality', value: 1.0));

        RunsCallbackJob::$callbacks[$project . '-job'] = static function () use ($project, $host, &$seen): void {
            Langfuse::observe('job-work', function (LangfuseSpan $span) use ($project, $host, &$seen): void {
                multiProjectModelCall($host, 'job-call');
                Langfuse::score(new ScoreBody(
                    name: 'job-quality',
                    traceId: $span->getTraceId(),
                    value: 1.0,
                    observationId: $span->getId(),
                ));

                $seen[$project] = ['trace' => $span->getTraceId(), 'observation' => $span->getId()];
            });
        };

        $job = new RunsCallbackJob($project . '-job');

        if ($delay === null) {
            Queue::connection('database')->push($job);
        } else {
            Queue::connection('database')->later($delay, $job);
        }

        return ['trace' => $generation->getTraceId(), 'generation' => $generation->getId()];
    }, ObservationType::Generation);
}

/**
 * The rows waiting on one queue of the database connection, in order, each as
 * its command name, the project its command carries, what the package carries
 * beside it, when it becomes available, and its raw payload.
 *
 * @return list<array{command: string, project: ?string, langfuse: mixed, available_at: int, payload: string}>
 */
function multiProjectRows(string $queue, int $afterId = 0): array
{
    return DB::table('jobs')->where('queue', $queue)->where('id', '>', $afterId)->orderBy('id')->get()
        ->map(function (object $row): array {
            /** @var array<string, mixed> $payload */
            $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            preg_match('/s:7:"project";(?:s:\d+:"([^"]*)";|N;)/', $payload['data']['command'], $project);

            return [
                'command' => $payload['data']['commandName'],
                'project' => $project[1] ?? null,
                'langfuse' => $payload['langfuse'] ?? null,
                'available_at' => (int) $row->available_at,
                'payload' => $row->payload,
            ];
        })->values()->all();
}

/**
 * The export jobs queued after the given row, as command and project pairs.
 *
 * @return list<string>
 */
function multiProjectExports(int $afterId = 0): array
{
    return array_map(
        fn(array $row): string => class_basename($row['command']) . ' ' . $row['project'],
        multiProjectRows(MULTI_PROJECT_EXPORT_QUEUE, $afterId),
    );
}

function multiProjectLastJobId(): int
{
    return (int) DB::table('jobs')->max('id');
}

/**
 * Runs the next job waiting on the queue as the worker does, then starts the
 * worker's next unit of work.
 */
function multiProjectRunNext(Worker $worker, string $queue): void
{
    $worker->runNextJob('database', $queue, new WorkerOptions());

    LangfuseTestState::newUnitOfWork(app());
}

function multiProjectAuthorization(array $settings): string
{
    return 'Basic ' . base64_encode($settings['public_key'] . ':' . $settings['secret_key']);
}

/**
 * Every request sent, as its URL and Authorization header together.
 *
 * @return list<string>
 */
function multiProjectDestinations(): array
{
    return Http::recorded()->map(
        fn(array $pair): string => OtlpWire::destination($pair[0]->url(), $pair[0]->header('Authorization')[0] ?? ''),
    )->values()->all();
}

/**
 * The request bodies posted to one project's endpoint, told apart by URL and
 * Authorization together.
 *
 * @param array{base_url: string, public_key: string, secret_key: string} $settings
 * @return list<array<mixed>>
 */
function multiProjectBodies(array $settings, string $path): array
{
    $destination = OtlpWire::destination($settings['base_url'] . $path, multiProjectAuthorization($settings));

    return Http::recorded()
        ->filter(fn(array $pair): bool => OtlpWire::destination(
            $pair[0]->url(),
            $pair[0]->header('Authorization')[0] ?? '',
        ) === $destination)
        ->map(fn(array $pair): array => json_decode($pair[0]->body(), true, flags: JSON_THROW_ON_ERROR))
        ->values()->all();
}

/**
 * Every span one project received, as often as it received it.
 *
 * @param array{base_url: string, public_key: string, secret_key: string} $settings
 * @return list<array<string, mixed>>
 */
function multiProjectSpans(array $settings): array
{
    $spans = [];

    foreach (multiProjectBodies($settings, '/api/public/otel/v1/traces') as $body) {
        array_push($spans, ...OtlpWire::spansOf($body));
    }

    return $spans;
}

/**
 * How many times one project received each span id.
 *
 * @param list<array<string, mixed>> $spans
 * @return array<string, int>
 */
function multiProjectCounts(array $spans): array
{
    $counts = array_count_values(array_column($spans, 'spanId'));
    ksort($counts);

    return $counts;
}

/**
 * Every score one project received, as often as it received it.
 *
 * @param array{base_url: string, public_key: string, secret_key: string} $settings
 * @return list<array<string, mixed>>
 */
function multiProjectScores(array $settings): array
{
    return array_merge(...multiProjectBodies($settings, '/api/public/scores'));
}

/**
 * The one span among them with the given name and parent.
 *
 * @param list<array<string, mixed>> $spans
 * @return array<string, mixed>
 */
function multiProjectSpan(array $spans, string $name, string $parentId): array
{
    $matching = array_values(array_filter(
        $spans,
        fn(array $span): bool => $span['name'] === $name && ($span['parentSpanId'] ?? '') === $parentId,
    ));

    expect($matching)->toHaveCount(1);

    return $matching[0];
}

it('sends each of two interleaved projects its own work, its job\'s work and its scores, once each, through the queue', function (array $projects) {
    multiProjectConfigure($projects);
    $apm = new InMemoryExporter();
    $host = multiProjectHost($apm);
    $seen = [];

    // The producer: A's work queues a delayed job, then B's an immediate one.
    $produced = [
        'a' => multiProjectProduce('a', $host, MULTI_PROJECT_JOB_DELAY_SECONDS, $seen),
        'b' => multiProjectProduce('b', $host, null, $seen),
    ];
    app()->terminate();

    expect($produced['a']['trace'])->not->toBe($produced['b']['trace']);

    // What the producer stored: each job carries its project and its producer's
    // trace, each export job names its project, and nothing carries a secret.
    $applicationJobs = multiProjectRows('default');

    expect($applicationJobs)->toHaveCount(2)
        ->and(array_column($applicationJobs, 'command'))->toBe([RunsCallbackJob::class, RunsCallbackJob::class])
        ->and($applicationJobs[0]['langfuse']['project'] ?? null)->toBe('a')
        ->and($applicationJobs[0]['langfuse']['traceparent'] ?? '')->toStartWith(sprintf('00-%s-%s-', $produced['a']['trace'], $produced['a']['generation']))
        ->and($applicationJobs[0]['available_at'])->toBeGreaterThan(now()->getTimestamp())
        ->and($applicationJobs[1]['langfuse']['project'] ?? null)->toBe('b')
        ->and($applicationJobs[1]['langfuse']['traceparent'] ?? '')->toStartWith(sprintf('00-%s-%s-', $produced['b']['trace'], $produced['b']['generation']))
        ->and($applicationJobs[1]['available_at'])->toBeLessThanOrEqual(now()->getTimestamp())
        ->and(multiProjectExports())->toEqualCanonicalizing([
            'SendOtelBatchJob a',
            'SendOtelBatchJob b',
            'SendScoresBatchJob a',
            'SendScoresBatchJob b',
        ])
        ->and(array_column(multiProjectRows(MULTI_PROJECT_EXPORT_QUEUE), 'langfuse'))->toBe([null, null, null, null]);

    Http::assertNothingSent();

    /** @var Worker $worker */
    $worker = app('queue.worker');
    LangfuseTestState::newUnitOfWork(app());

    // B's job runs first; A's is not due yet.
    $before = multiProjectLastJobId();
    multiProjectRunNext($worker, 'default');

    expect(array_keys($seen))->toBe(['b'])
        ->and(multiProjectRows('default'))->toHaveCount(1)
        ->and(multiProjectExports($before))->toEqualCanonicalizing(['SendOtelBatchJob b', 'SendScoresBatchJob b']);

    // Past the delay, A's job runs on the same worker.
    $this->travel(MULTI_PROJECT_JOB_DELAY_SECONDS + 1)->seconds();
    $before = multiProjectLastJobId();
    multiProjectRunNext($worker, 'default');

    expect(array_keys($seen))->toBe(['b', 'a'])
        ->and(multiProjectRows('default'))->toBe([])
        ->and(multiProjectExports($before))->toEqualCanonicalizing(['SendOtelBatchJob a', 'SendScoresBatchJob a']);

    // No stored row carries a secret: neither the application jobs the
    // producer queued nor any export job queued by the producer or the jobs.
    $storedPayloads = [
        ...array_column($applicationJobs, 'payload'),
        ...DB::table('jobs')->pluck('payload')->all(),
    ];

    expect($storedPayloads)->toHaveCount(2 + 8);

    foreach ($storedPayloads as $payload) {
        foreach ($projects as $settings) {
            expect($payload)->not->toContain($settings['public_key'])
                ->not->toContain($settings['secret_key'])
                ->not->toContain(multiProjectAuthorization($settings));
        }
    }

    Http::assertNothingSent();

    // The same worker drains the exports.
    while (multiProjectRows(MULTI_PROJECT_EXPORT_QUEUE) !== []) {
        multiProjectRunNext($worker, MULTI_PROJECT_EXPORT_QUEUE);
    }

    expect(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);

    // Every request went to A or B, with that project's own credentials.
    $expectedDestinations = [];

    foreach (['a', 'b'] as $project) {
        foreach (['/api/public/otel/v1/traces', '/api/public/scores'] as $path) {
            $expectedDestinations[] = OtlpWire::destination(
                $projects[$project]['base_url'] . $path,
                multiProjectAuthorization($projects[$project]),
            );
        }
    }

    expect(array_values(array_unique(multiProjectDestinations())))->toEqualCanonicalizing($expectedDestinations);

    /** @var list<SpanDataInterface> $apmSpans */
    $apmSpans = array_values($apm->getSpans());
    $retrievals = array_values(array_filter($apmSpans, fn(SpanDataInterface $span): bool => $span->getName() === 'retrieve'));

    // The APM got every span once, the filtered host spans included.
    expect(array_count_values(array_map(fn(SpanDataInterface $span): string => $span->getSpanId(), $apmSpans)))
        ->each->toBe(1)
        ->and($retrievals)->toHaveCount(2);

    foreach (['a' => 'b', 'b' => 'a'] as $project => $other) {
        $trace = $produced[$project]['trace'];
        $generationId = $produced[$project]['generation'];
        $spans = multiProjectSpans($projects[$project]);

        // Exactly the spans of its own trace the APM saw, less the filtered
        // host span, once each - and so nothing of the other project's trace.
        $own = array_values(array_filter(
            $apmSpans,
            fn(SpanDataInterface $span): bool => $span->getTraceId() === $trace && $span->getName() !== 'retrieve',
        ));
        $retrieval = array_values(array_filter(
            $retrievals,
            fn(SpanDataInterface $span): bool => $span->getTraceId() === $trace,
        ));

        expect(multiProjectCounts($spans))->toBe(multiProjectCounts(array_map(
            fn(SpanDataInterface $span): array => ['spanId' => $span->getSpanId()],
            $own,
        )))
            ->and(array_column($spans, 'name'))->toEqualCanonicalizing([
                'chat', 'chat', 'model-call', 'model-call', 'job-work', 'job-work', 'job-call',
            ])
            ->and(array_unique(array_column($spans, 'traceId')))->toBe([$trace])
            ->and($trace)->not->toBe($produced[$other]['trace'])
            ->and($retrieval)->toHaveCount(1);

        // Parents line up: the generation under its wrapper, the model calls
        // under the generation (one through the filtered host span), the job
        // under the generation that queued it, claimed by the project.
        $wrapper = multiProjectSpan($spans, 'chat', '');
        $generation = multiProjectSpan($spans, 'chat', $wrapper['spanId']);
        $retrievalId = $retrieval[0]->getSpanId();
        $jobRoot = multiProjectSpan($spans, 'job-work', $generationId);
        $jobWork = multiProjectSpan($spans, 'job-work', $jobRoot['spanId']);

        expect($generation['spanId'])->toBe($generationId)
            ->and($retrieval[0]->getParentSpanId())->toBe($generationId)
            ->and(multiProjectSpan($spans, 'model-call', $generationId))->toBeArray()
            ->and(multiProjectSpan($spans, 'model-call', $retrievalId))->toBeArray()
            ->and(multiProjectSpan($spans, 'job-call', $jobWork['spanId']))->toBeArray()
            ->and($jobWork['spanId'])->toBe($seen[$project]['observation'])
            ->and($seen[$project]['trace'])->toBe($trace)
            ->and(OtlpWire::attributes($jobRoot))->not->toHaveKey(LangfuseSpanProcessor::APP_ROOT_ATTRIBUTE);

        // Its two scores, once each, on its own generation and job observation.
        $scores = multiProjectScores($projects[$project]);
        usort($scores, fn(array $one, array $two): int => strcmp($one['name'], $two['name']));

        expect(array_map(fn(array $score): array => [
            'name' => $score['name'],
            'traceId' => $score['traceId'],
            'observationId' => $score['observationId'] ?? null,
        ], $scores))->toBe([
            ['name' => 'job-quality', 'traceId' => $trace, 'observationId' => $jobWork['spanId']],
            ['name' => 'quality', 'traceId' => $trace, 'observationId' => $generationId],
        ]);
    }
})->with([
    'projects on their own hosts' => [MULTI_PROJECT_HOSTS],
    'projects on one host' => [MULTI_PROJECT_SHARED_HOST],
]);
