<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\LangfuseTestState;
use Tests\Support\OtlpWire;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Contracts\PromptCacheInterface;
use VirgilDotCodes\Langfuse\Dto\EventBody;
use VirgilDotCodes\Langfuse\Dto\ExperimentQuery;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\MetricQuery;
use VirgilDotCodes\Langfuse\Dto\ObservationQuery;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Dto\ScoreQuery;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Jobs\SendScoresBatchJob;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\Testing\LangfuseFake;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;

/**
 * Each project on its own host.
 *
 * @var array<string, array{base_url: string, public_key: string, secret_key: string}>
 */
const SELECTION_PROJECTS = [
    'default' => ['base_url' => 'https://default.langfuse.test', 'public_key' => 'pk-default', 'secret_key' => 'sk-default'],
    'b' => ['base_url' => 'https://b.langfuse.test', 'public_key' => 'pk-b', 'secret_key' => 'sk-b'],
];

/**
 * Both projects on one host, told apart by their keys alone.
 *
 * @var array<string, array{base_url: string, public_key: string, secret_key: string}>
 */
const SELECTION_SHARED_HOST_PROJECTS = [
    'default' => ['base_url' => 'https://shared.langfuse.test', 'public_key' => 'pk-default', 'secret_key' => 'sk-default'],
    'b' => ['base_url' => 'https://shared.langfuse.test', 'public_key' => 'pk-b', 'secret_key' => 'sk-b'],
];

beforeEach(function () {
    // What each Langfuse host answers, by path, unless a test says otherwise.
    $this->prompts = [];
    $this->promptStatus = 200;
    $this->projectsStatus = 200;
    Http::fake(fn(Request $request) => selectionResponse($this, $request));

    selectionConfigure(SELECTION_PROJECTS);
});

/**
 * @param array<string, array{base_url: string, public_key: string, secret_key: string}> $projects
 * @param array<string, mixed> $overrides
 */
function selectionConfigure(array $projects, array $overrides = []): void
{
    $default = $projects['default'];
    unset($projects['default']);

    config([
        'langfuse.public_key' => $default['public_key'],
        'langfuse.secret_key' => $default['secret_key'],
        'langfuse.base_url' => $default['base_url'],
        'langfuse.enabled' => true,
        'langfuse.flush_at' => 100,
        'langfuse.queue' => null,
        'langfuse.projects' => $projects,
        ...$overrides,
    ]);

    LangfuseTestState::freshConfig(app());

    app()->instance(LangfuseTracing::class, new LangfuseTracing(
        container: app(),
        config: app(LangfuseConfig::class),
        registerShutdown: static function (callable $shutdown): void {},
    ));
}

function selectionResponse(object $test, Request $request): mixed
{
    $path = (string) parse_url($request->url(), PHP_URL_PATH);
    $auth = $request->header('Authorization')[0] ?? '';

    if (str_starts_with($path, '/api/public/v2/prompts/')) {
        $body = $test->prompts[$auth] ?? null;

        return $test->promptStatus === 200 && $body !== null
            ? Http::response(['name' => 'welcome', 'version' => 1, 'type' => 'text', 'prompt' => $body])
            : Http::response('Error', $test->promptStatus === 200 ? 404 : $test->promptStatus);
    }

    if ($path === '/api/public/projects') {
        return $test->projectsStatus === 200
            ? Http::response(['data' => [['id' => 'project-id']]])
            : Http::response(['message' => 'Invalid credentials'], $test->projectsStatus);
    }

    return Http::response('', 200);
}

/**
 * Basic auth for a project's keys.
 */
function selectionAuth(string $project, array $projects = SELECTION_PROJECTS): string
{
    return 'Basic ' . base64_encode($projects[$project]['public_key'] . ':' . $projects[$project]['secret_key']);
}

/**
 * Where every request went - host and Authorization together - in order.
 *
 * @return list<string>
 */
function selectionDestinations(?string $pathPrefix = null): array
{
    $destinations = [];

    foreach (Http::recorded() as [$request]) {
        /** @var Request $request */
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        if ($pathPrefix === null || str_starts_with($path, $pathPrefix)) {
            $destinations[] = parse_url($request->url(), PHP_URL_HOST) . ' ' . ($request->header('Authorization')[0] ?? '');
        }
    }

    return $destinations;
}

function selectionDestination(string $project, array $projects = SELECTION_PROJECTS): string
{
    return parse_url($projects[$project]['base_url'], PHP_URL_HOST) . ' ' . selectionAuth($project, $projects);
}

function selectionOtlpDestination(string $project, array $projects = SELECTION_PROJECTS): string
{
    return OtlpWire::destination($projects[$project]['base_url'] . '/api/public/otel/v1/traces', selectionAuth($project, $projects));
}

it('sends a project\'s traces, generations, events and scores with its own credentials', function (array $projects) {
    selectionConfigure($projects);

    $b = Langfuse::project('b');
    $trace = $b->trace(new TraceBody(name: 'b-trace'));
    $trace->generation(new GenerationBody(name: 'b-generation'))->end();
    $trace->event(new EventBody(name: 'b-event'));
    $b->score(new ScoreBody(name: 'quality', traceId: $trace->getId(), value: 1.0));
    $trace->end();

    $b->flush();

    expect(OtlpWire::namesByDestination())->toEqualCanonicalizing([
        selectionOtlpDestination('b', $projects) => ['b-generation', 'b-event', 'b-trace'],
    ])
        ->and(selectionDestinations())->not->toBeEmpty()
        ->and(array_unique(selectionDestinations()))->toBe([selectionDestination('b', $projects)])
        ->and(selectionDestinations('/api/public/scores'))->toBe([selectionDestination('b', $projects)]);
})->with([
    'on their own hosts' => [SELECTION_PROJECTS],
    'on one host' => [SELECTION_SHARED_HOST_PROJECTS],
]);

it('sends a score made through a project\'s retained handle to that project', function () {
    $trace = Langfuse::project('b')->trace(new TraceBody(name: 'b-trace'));
    $span = $trace->span(new SpanBody(name: 'b-span'));

    $trace->score(new ScoreBody(name: 'trace-quality', value: 1.0));
    $span->score(new ScoreBody(name: 'span-quality', value: 0.5));
    Langfuse::project('b')->flush();

    expect(selectionDestinations('/api/public/scores'))->toBe([selectionDestination('b')]);
});

it('reads each project\'s prompt with its own credentials and caches them apart', function () {
    selectionConfigure(SELECTION_PROJECTS, ['langfuse.prompt_cache_ttl' => 60]);
    $this->prompts = [selectionAuth('default') => 'Hello from default', selectionAuth('b') => 'Hello from b'];

    $fresh = [Langfuse::prompt('welcome')->compile(), Langfuse::project('b')->prompt('welcome')->compile()];
    $cached = [Langfuse::prompt('welcome')->compile(), Langfuse::project('b')->prompt('welcome')->compile()];

    expect($fresh)->toBe(['Hello from default', 'Hello from b'])
        ->and($cached)->toBe($fresh)
        ->and(selectionDestinations('/api/public/v2/prompts'))->toBe([selectionDestination('default'), selectionDestination('b')])
        ->and(app(PromptCacheInterface::class)->has('prompt:welcome'))->toBeTrue()
        ->and(app(PromptCacheInterface::class)->has('project:b:prompt:welcome'))->toBeTrue();
});

it('falls back to each project\'s own stale prompt when its fetch fails', function () {
    selectionConfigure(SELECTION_PROJECTS, ['langfuse.prompt_cache_ttl' => 0]);
    $this->prompts = [selectionAuth('default') => 'Hello from default', selectionAuth('b') => 'Hello from b'];

    Langfuse::prompt('welcome');
    Langfuse::project('b')->prompt('welcome');

    // The cache clock is microtime(): with a TTL of 0 both entries are stale a moment later.
    usleep(1000);
    $this->promptStatus = 500;

    expect(Langfuse::prompt('welcome')->compile())->toBe('Hello from default')
        ->and(Langfuse::project('b')->prompt('welcome')->compile())->toBe('Hello from b')
        ->and(selectionDestinations('/api/public/v2/prompts'))->toBe([
            selectionDestination('default'),
            selectionDestination('b'),
            selectionDestination('default'),
            selectionDestination('b'),
        ]);
});

it('reads a project\'s scores, datasets, observations, metrics and experiments with its own credentials', function () {
    $b = Langfuse::project('b');

    $b->getScores(new ScoreQuery());
    $b->getDataset('dataset');
    $b->getDatasetItem('item');
    $b->getObservations(new ObservationQuery());
    $b->queryMetrics(new MetricQuery(
        view: 'observations',
        metrics: [['measure' => 'count', 'aggregation' => 'count']],
        fromTimestamp: '2026-01-01T00:00:00Z',
        toTimestamp: '2026-01-02T00:00:00Z',
    ));
    $b->listExperiments(new ExperimentQuery(fromStartTime: '2026-01-01T00:00:00Z'));

    expect(selectionDestinations())->toBe(array_fill(0, 6, selectionDestination('b')));
});

it('refuses a project that is not configured', function () {
    Langfuse::project('nope');
})->throws(InvalidArgumentException::class, 'nope');

it('gives the injected client as the default project', function () {
    expect(Langfuse::project('default'))->toBe(app(LangfuseClientInterface::class))
        ->and(Langfuse::project('default'))->toBe(Langfuse::getFacadeRoot())
        ->and(Langfuse::project('b'))->toBe(Langfuse::project('b'))
        ->and(Langfuse::project('b'))->not->toBe(Langfuse::project('default'));
});

it('checks a project\'s own credentials', function () {
    expect(Langfuse::project('b')->authCheck())->toBeTrue()
        ->and(selectionDestinations())->toBe([selectionDestination('b')]);
});

it('names the project when its credentials check fails', function () {
    $this->projectsStatus = 401;
    Log::spy();

    expect(Langfuse::project('b')->authCheck())->toBeFalse();

    Log::shouldHaveReceived('warning')
        ->with('Langfuse auth check failed', ['project' => 'b', 'status' => 401])
        ->once();
});

it('still sends unqualified calls to the default project', function () {
    Langfuse::project('b');

    Langfuse::trace(new TraceBody(name: 'default-trace'))->end();
    Langfuse::score(new ScoreBody(name: 'quality', traceId: 'trace-1', value: 1.0));
    Langfuse::flush();

    expect(OtlpWire::namesByDestination())->toBe([selectionOtlpDestination('default') => ['default-trace']])
        ->and(array_unique(selectionDestinations()))->toBe([selectionDestination('default')]);
});

it('flushes only its own project', function () {
    Langfuse::trace(new TraceBody(name: 'default-trace'))->end();
    Langfuse::score(new ScoreBody(name: 'default-quality', traceId: 'trace-1', value: 1.0));
    Langfuse::project('b')->trace(new TraceBody(name: 'b-trace'))->end();
    Langfuse::project('b')->score(new ScoreBody(name: 'b-quality', traceId: 'trace-2', value: 1.0));

    Langfuse::project('b')->flush();

    expect(array_unique(selectionDestinations()))->toBe([selectionDestination('b')])
        ->and(OtlpWire::namesByDestination())->toBe([selectionOtlpDestination('b') => ['b-trace']]);

    Langfuse::flush();

    expect(OtlpWire::namesByDestination()[selectionOtlpDestination('default')] ?? [])->toBe(['default-trace'])
        ->and(selectionDestinations('/api/public/scores'))->toBe([selectionDestination('b'), selectionDestination('default')]);
});

it('shuts down only its own project\'s open handles', function () {
    $default = Langfuse::trace(new TraceBody(name: 'default-trace'));
    $b = Langfuse::project('b')->trace(new TraceBody(name: 'b-trace'));
    $bSpan = $b->span(new SpanBody(name: 'b-span'));

    Langfuse::project('b')->shutdown();

    expect($b->hasEnded())->toBeTrue()
        ->and($bSpan->hasEnded())->toBeTrue()
        ->and($default->hasEnded())->toBeFalse()
        ->and(OtlpWire::namesByDestination())->toBe([selectionOtlpDestination('b') => ['b-span', 'b-trace']])
        ->and(app(LangfuseTracing::class)->isInUse(app()))->toBeTrue();
});

it('buffers a project\'s queued scores apart from the default\'s', function () {
    selectionConfigure(SELECTION_PROJECTS, ['langfuse.queue' => 'langfuse']);
    Queue::fake();

    Langfuse::score(new ScoreBody(name: 'default-quality', traceId: 'trace-1', value: 1.0));
    Langfuse::project('b')->score(new ScoreBody(name: 'b-quality', traceId: 'trace-2', value: 1.0));
    Langfuse::project('b')->flush();

    $names = fn(): array => Queue::pushed(SendScoresBatchJob::class)->map(
        fn(SendScoresBatchJob $job): array => array_map(fn(string $score): string => json_decode($score, true)['name'], $job->scores),
    )->values()->all();

    expect($names())->toBe([['b-quality']]);

    Langfuse::flush();

    expect($names())->toBe([['b-quality'], ['default-quality']]);
});

it('ends a named project\'s open work when the request terminates', function () {
    $trace = Langfuse::project('b')->trace(new TraceBody(name: 'b-trace'));

    app()->terminate();

    expect($trace->hasEnded())->toBeTrue()
        ->and(OtlpWire::namesByDestination())->toBe([selectionOtlpDestination('b') => ['b-trace']]);
});

it('gives each project its own fake while faked', function () {
    $fake = Langfuse::fake();
    $b = Langfuse::project('b');

    expect($b)->toBeInstanceOf(LangfuseFake::class)
        ->and($b)->not->toBe($fake)
        ->and(Langfuse::project('b'))->toBe($b)
        ->and($fake->project('b'))->toBe($b)
        ->and(Langfuse::project('default'))->toBe($fake)
        ->and(Langfuse::getFacadeRoot())->toBe($fake)
        ->and(Langfuse::project('unconfigured'))->toBeInstanceOf(LangfuseFake::class);
});

it('keeps each fake project\'s recordings to itself', function () {
    $fake = Langfuse::fake();

    Langfuse::project('b')->trace(new TraceBody(name: 'b-trace'))->end();
    Langfuse::project('b')->score(new ScoreBody(name: 'b-quality', traceId: 'trace-1', value: 1.0));

    $fake->assertNothingSent();
    Langfuse::project('b')->assertTraceCreated('b-trace')->assertScoreCreated('b-quality');

    Langfuse::trace(new TraceBody(name: 'default-trace'))->end();

    $fake->assertTraceCreated('default-trace');
    Langfuse::project('c')->assertNothingSent();
    expect(array_map(fn($trace) => $trace->getBody()->name, Langfuse::project('b')->traces()))->toBe(['b-trace']);
});

it('fails the credentials check of one fake project alone', function () {
    $fake = Langfuse::fake();

    Langfuse::project('b')->failAuthCheck();

    expect(Langfuse::project('b')->authCheck())->toBeFalse()
        ->and($fake->authCheck())->toBeTrue()
        ->and(Langfuse::project('c')->authCheck())->toBeTrue();
});

it('refuses a malformed project name while faked', function () {
    Langfuse::fake();

    Langfuse::project('a b');
})->throws(InvalidArgumentException::class, 'a b');
