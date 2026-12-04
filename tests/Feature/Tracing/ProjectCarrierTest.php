<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use OpenTelemetry\API\Baggage\Baggage;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProviderBuilder;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;
use Tests\Fixtures\Queue\RunsCallbackJob;
use Tests\Support\LangfuseTestState;
use Tests\Support\OtlpWire;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Exceptions\PromptNotFoundException;
use VirgilDotCodes\Langfuse\Http\Middleware\LangfuseMiddleware;
use VirgilDotCodes\Langfuse\Jobs\SendOtelBatchJob;
use VirgilDotCodes\Langfuse\Jobs\SendScoresBatchJob;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\Objects\LangfuseSpan;
use VirgilDotCodes\Langfuse\Tracing\LangfuseSpanProcessor;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;
use VirgilDotCodes\Langfuse\Tracing\ProjectFrame;

const CARRIER_OTLP_PATH = '/api/public/otel/v1/traces';

const CARRIER_UPSTREAM_TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
const CARRIER_UPSTREAM_SPAN_ID = '00f067aa0ba902b7';
const CARRIER_UPSTREAM_TRACEPARENT = '00-' . CARRIER_UPSTREAM_TRACE_ID . '-' . CARRIER_UPSTREAM_SPAN_ID . '-01';

/**
 * Each project on its own host.
 *
 * @var array<string, array{base_url: string, public_key: string, secret_key: string}>
 */
const CARRIER_PROJECTS = [
    'default' => ['base_url' => 'https://default.langfuse.test', 'public_key' => 'pk-default', 'secret_key' => 'sk-default'],
    'a' => ['base_url' => 'https://a.langfuse.test', 'public_key' => 'pk-a', 'secret_key' => 'sk-a'],
    'b' => ['base_url' => 'https://b.langfuse.test', 'public_key' => 'pk-b', 'secret_key' => 'sk-b'],
];

beforeEach(function () {
    carrierConfigure();
    Http::fake(fn() => Http::response('', 200));

    $this->loadLaravelMigrations();
});

afterEach(function () {
    RunsCallbackJob::$callbacks = [];
});

/**
 * Configures the default project and the named ones, and a tracing owner
 * built from that config, as in a freshly started process.
 *
 * @param list<string> $named the named projects configured besides the default one
 * @param array<string, mixed> $config
 */
function carrierConfigure(array $named = ['a', 'b'], array $config = []): void
{
    $default = CARRIER_PROJECTS['default'];

    config([
        'langfuse.public_key' => $default['public_key'],
        'langfuse.secret_key' => $default['secret_key'],
        'langfuse.base_url' => $default['base_url'],
        'langfuse.enabled' => true,
        'langfuse.flush_at' => 100,
        'langfuse.queue' => null,
        'langfuse.projects' => array_intersect_key(CARRIER_PROJECTS, array_flip($named)),
        ...$config,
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
function carrierHost(InMemoryExporter $apm): TracerProviderInterface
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
function carrierModelCall(TracerProviderInterface $host, string $name): void
{
    $host->getTracer('acme.llm')->spanBuilder($name)
        ->setAttribute('gen_ai.request.model', 'model-a')
        ->startSpan()
        ->end();
}

function carrierPush(string $name, ?Closure $callback = null): void
{
    RunsCallbackJob::$callbacks[$name] = $callback ?? static function (): void {};

    Queue::connection('database')->push(new RunsCallbackJob($name));
}

/**
 * What the one job waiting on the database queue carries, null for nothing.
 *
 * @return array<string, mixed>|null
 */
function carrierStored(): ?array
{
    $payloads = DB::table('jobs')->pluck('payload')->all();

    expect($payloads)->toHaveCount(1);

    return json_decode($payloads[0], true, flags: JSON_THROW_ON_ERROR)['langfuse'] ?? null;
}

/**
 * Ends the producer's unit of work, then runs one attempt of the next job as a
 * worker does in a new unit of work.
 */
function carrierWork(bool $endProducer = true): void
{
    if ($endProducer) {
        app()->terminate();
    }

    LangfuseTestState::newUnitOfWork(app());

    /** @var Worker $worker */
    $worker = app('queue.worker');
    $worker->runNextJob('database', 'default', new WorkerOptions());
}

/**
 * Runs one attempt with a span of the worker's own APM active around it.
 */
function carrierWorkUnder(SpanInterface $workerSpan): void
{
    $scope = $workerSpan->activate();

    try {
        carrierWork();
    } finally {
        $scope->detach();
        $workerSpan->end();
    }
}

/**
 * The spans one project received, keyed by span id.
 *
 * @return array<string, array<string, mixed>>
 */
function carrierSpansOf(string $project): array
{
    $settings = CARRIER_PROJECTS[$project];
    $destination = OtlpWire::destination(
        $settings['base_url'] . CARRIER_OTLP_PATH,
        'Basic ' . base64_encode($settings['public_key'] . ':' . $settings['secret_key']),
    );
    $spans = [];

    foreach (Http::recorded() as [$request]) {
        /** @var ClientRequest $request */
        if (OtlpWire::destination($request->url(), $request->header('Authorization')[0] ?? '') !== $destination) {
            continue;
        }

        foreach (OtlpWire::spansOf(json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR)) as $span) {
            $spans[$span['spanId']] = $span;
        }
    }

    return $spans;
}

/**
 * The one span of a project with the given name.
 *
 * @return array<string, mixed>
 */
function carrierNamed(string $project, string $name): array
{
    $matching = array_values(array_filter(carrierSpansOf($project), fn(array $span): bool => $span['name'] === $name));

    expect($matching)->toHaveCount(1);

    return $matching[0];
}

/**
 * The names of the spans each project received.
 *
 * @return array<string, list<string>>
 */
function carrierNamesByProject(): array
{
    $names = [];

    foreach (array_keys(CARRIER_PROJECTS) as $project) {
        foreach (carrierSpansOf($project) as $span) {
            $names[$project][] = $span['name'];
        }
    }

    return $names;
}

/**
 * The names of the scores each project received.
 *
 * @return array<string, list<string>>
 */
function carrierScoresByProject(): array
{
    $scores = [];

    foreach (Http::recorded() as [$request]) {
        /** @var ClientRequest $request */
        if (! str_ends_with($request->url(), '/api/public/scores')) {
            continue;
        }

        foreach (CARRIER_PROJECTS as $project => $settings) {
            if (str_starts_with($request->url(), $settings['base_url'])
                && ($request->header('Authorization')[0] ?? '') === 'Basic ' . base64_encode($settings['public_key'] . ':' . $settings['secret_key'])) {
                foreach (json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR) as $score) {
                    $scores[$project][] = $score['name'];
                }
            }
        }
    }

    return $scores;
}

function carrierScore(string $name): ScoreBody
{
    return new ScoreBody(name: $name, traceId: 'trace-' . $name, value: 1.0);
}

function carrierClaim(string $traceId): string
{
    return LangfuseSpanProcessor::TRACE_ID_BAGGAGE_KEY . '=' . $traceId;
}

/**
 * Replaces what the package carries in the job named "job", as a producer
 * running another version, or another hook, would have queued it.
 *
 * @param array<string, mixed> $carrier
 */
function carrierCarrying(array $carrier): void
{
    Queue::createPayloadUsing(static function (?string $connection, ?string $queue, array $payload) use ($carrier): array {
        $command = $payload['data']['command'] ?? null;

        return $command instanceof RunsCallbackJob && $command->callback === 'job' ? ['langfuse' => $carrier] : [];
    });
}

/**
 * Runs the callback with OpenTelemetry disabled in a freshly started process.
 */
function carrierWithOtelDisabled(Closure $callback): mixed
{
    putenv('OTEL_SDK_DISABLED=true');

    try {
        carrierConfigure();

        return $callback();
    } finally {
        putenv('OTEL_SDK_DISABLED');
    }
}

/**
 * @return list<ClientRequest>
 */
function carrierDownstream(): array
{
    return array_map(
        fn(array $pair): ClientRequest => $pair[0],
        Http::recorded(fn(ClientRequest $request) => str_starts_with($request->url(), 'https://downstream.test/'))->all(),
    );
}

it('carries B into a job queued inside B\'s observe(), whose unqualified work, score and host model call go to B in the producer\'s trace, claimed by B', function () {
    $host = carrierHost(new InMemoryExporter());

    $dispatcher = Langfuse::project('b')->observe('b-dispatch', function (LangfuseSpan $span) use ($host): LangfuseSpan {
        carrierPush('job', function () use ($host): void {
            Langfuse::observe('job-work', fn() => carrierModelCall($host, 'job-call'));
            Langfuse::score(carrierScore('job-score'));
        });

        expect(carrierStored()['project'] ?? null)->toBe('b');

        return $span;
    });

    carrierWork();

    $b = carrierSpansOf('b');
    $jobWork = array_values(array_filter($b, fn(array $span): bool => $span['name'] === 'job-work'));
    $jobRoot = array_values(array_filter($jobWork, fn(array $span): bool => ($span['parentSpanId'] ?? '') === $dispatcher->getId()));

    expect(carrierNamesByProject())->toEqualCanonicalizing(['b' => ['b-dispatch', 'b-dispatch', 'job-work', 'job-work', 'job-call']])
        ->and(array_unique(array_column(array_values($b), 'traceId')))->toBe([$dispatcher->getTraceId()])
        ->and($jobRoot)->toHaveCount(1)
        ->and(OtlpWire::attributes($jobRoot[0]))->not->toHaveKey(LangfuseSpanProcessor::APP_ROOT_ATTRIBUTE)
        ->and(carrierScoresByProject())->toBe(['b' => ['job-score']]);
});

it('carries no project into a job queued inside the default project\'s observe(), which records into the default project', function () {
    Langfuse::observe('default-dispatch', function (): void {
        carrierPush('job', function (): void {
            Langfuse::observe('job-work', fn() => null);
            Langfuse::score(carrierScore('job-score'));
        });

        expect(carrierStored())->toHaveKey('traceparent')
            ->not->toHaveKey('project');
    });

    carrierWork();

    expect(carrierNamesByProject())->toEqualCanonicalizing(['default' => ['default-dispatch', 'default-dispatch', 'job-work', 'job-work']])
        ->and(carrierScoresByProject())->toBe(['default' => ['job-score']]);
});

it('carries only B from B\'s observe() with OpenTelemetry disabled, and the job\'s score goes to B with the worker\'s span current', function () {
    [$current, $workerSpan] = carrierWithOtelDisabled(function (): array {
        $current = null;

        Langfuse::project('b')->observe('b-dispatch', function () use (&$current): void {
            carrierPush('job', function () use (&$current): void {
                Langfuse::score(carrierScore('job-score'));
                $current = Span::getCurrent();
            });
        });

        expect(carrierStored())->toBe(['project' => 'b']);

        $host = (new TracerProviderBuilder())->addSpanProcessor(new SimpleSpanProcessor(new InMemoryExporter()))->build();
        $workerSpan = $host->getTracer('worker')->spanBuilder('consume job')->startSpan();
        carrierWorkUnder($workerSpan);

        return [$current, $workerSpan];
    });

    expect($current)->toBe($workerSpan)
        ->and(carrierScoresByProject())->toBe(['b' => ['job-score']]);
});

it('restores only B, with no remote parent, on a worker with OpenTelemetry disabled for a job queued with tracing on', function () {
    $seen = null;

    Langfuse::project('b')->observe('b-dispatch', function () use (&$seen): void {
        carrierPush('job', function () use (&$seen): void {
            Langfuse::score(carrierScore('job-score'));
            $seen = Span::getCurrent();
        });
    });

    expect(carrierStored())->toHaveKey('traceparent')
        ->toHaveKey('project', 'b');

    app()->terminate();

    $workerSpan = carrierWithOtelDisabled(function (): SpanInterface {
        $host = (new TracerProviderBuilder())->addSpanProcessor(new SimpleSpanProcessor(new InMemoryExporter()))->build();
        $workerSpan = $host->getTracer('worker')->spanBuilder('consume job')->startSpan();
        $scope = $workerSpan->activate();

        try {
            carrierWork(endProducer: false);
        } finally {
            $scope->detach();
            $workerSpan->end();
        }

        return $workerSpan;
    });

    expect($seen)->toBe($workerSpan)
        ->and(carrierScoresByProject())->toBe(['b' => ['job-score']]);
});

it('sends a host model call under the worker\'s retained span, already routed to the default project, to B under a B carrier with no parent', function () {
    $host = carrierHost(new InMemoryExporter());
    carrierCarrying(['project' => 'b']);
    carrierPush('job', fn() => carrierModelCall($host, 'job-call'));

    carrierWorkUnder($host->getTracer('worker')->spanBuilder('consume job')->startSpan());

    expect(carrierNamesByProject())->toBe(['b' => ['job-call']]);
});

it('carries B and its root as the parent from B\'s current trace when no frame is entered', function () {
    $current = Langfuse::project('b')->trace(new TraceBody(name: 'b-current'));
    Langfuse::project('b')->setCurrentTrace($current);

    carrierPush('job', fn() => Langfuse::observe('job-work', fn() => null));

    $carried = carrierStored();

    expect($carried['project'] ?? null)->toBe('b')
        ->and($carried['traceparent'])->toStartWith(sprintf('00-%s-%s-', $current->getId(), $current->getRootObservationId()))
        ->and($carried['baggage'])->toBe(carrierClaim($current->getId()));

    $current->end();
    carrierWork();

    $jobRoot = array_values(array_filter(
        carrierSpansOf('b'),
        fn(array $span): bool => ($span['parentSpanId'] ?? '') === $current->getRootObservationId(),
    ));

    expect(carrierNamesByProject())->toEqualCanonicalizing(['b' => ['b-current', 'job-work', 'job-work']])
        ->and($jobRoot)->toHaveCount(1)
        ->and(OtlpWire::attributes($jobRoot[0]))->not->toHaveKey(LangfuseSpanProcessor::APP_ROOT_ATTRIBUTE);
});

it('carries no parent and no project when several projects have a current trace open and no frame is entered', function () {
    Langfuse::setCurrentTrace(Langfuse::trace(new TraceBody(name: 'default-current')));
    Langfuse::project('b')->setCurrentTrace(Langfuse::project('b')->trace(new TraceBody(name: 'b-current')));

    carrierPush('job');

    expect(carrierStored())->toBeNull();
});

it('carries the default project with the default observation it is queued in, though B has the one open current trace', function () {
    $current = Langfuse::project('b')->trace(new TraceBody(name: 'b-current'));
    Langfuse::project('b')->setCurrentTrace($current);

    $dispatcher = Langfuse::observe('default-dispatch', function (LangfuseSpan $span): LangfuseSpan {
        carrierPush('job', fn() => Langfuse::trace(new TraceBody(name: 'job'))->end());

        expect(carrierStored())->not->toHaveKey('project');

        return $span;
    });

    $current->end();
    carrierWork();

    $job = carrierNamed('default', 'job');

    expect($job['traceId'])->toBe($dispatcher->getTraceId())
        ->and($job['parentSpanId'])->toBe($dispatcher->getId())
        ->and(carrierNamesByProject()['b'])->toBe(['b-current']);
});

it('carries the default project with the host span active outside any frame, though B has the one open current trace', function () {
    $current = Langfuse::project('b')->trace(new TraceBody(name: 'b-current'));
    Langfuse::project('b')->setCurrentTrace($current);

    $apm = (new TracerProviderBuilder())->addSpanProcessor(new SimpleSpanProcessor(new InMemoryExporter()))->build();
    $request = $apm->getTracer('app')->spanBuilder('handle request')->startSpan();
    $scope = $request->activate();

    try {
        carrierPush('job', fn() => Langfuse::trace(new TraceBody(name: 'job'))->end());
    } finally {
        $scope->detach();
        $request->end();
    }

    expect(carrierStored())->not->toHaveKey('project');

    $current->end();
    carrierWork();

    $job = carrierNamed('default', 'job');

    expect($job['traceId'])->toBe($request->getContext()->getTraceId())
        ->and($job['parentSpanId'])->toBe($request->getContext()->getSpanId());
});

it('records a default project\'s job into the default project on a worker inside B\'s frame', function (bool $otelDisabled) {
    carrierCarrying(['traceparent' => CARRIER_UPSTREAM_TRACEPARENT]);
    carrierPush('job', fn() => Langfuse::score(carrierScore('job-score')));

    $work = function (): void {
        $scope = ProjectFrame::with(Context::getCurrent(), 'b')->activate();

        try {
            carrierWork();
        } finally {
            $scope->detach();
        }
    };

    $otelDisabled ? carrierWithOtelDisabled($work) : $work();

    expect(carrierScoresByProject())->toBe(['default' => ['job-score']]);
})->with([
    'tracing on' => [false],
    'OpenTelemetry disabled on the worker' => [true],
]);

it('drops the claim of a project the worker does not have, so a default trace in its job is the default project\'s app root', function () {
    carrierConfigure([]);
    carrierCarrying([
        'traceparent' => CARRIER_UPSTREAM_TRACEPARENT,
        'baggage' => carrierClaim(CARRIER_UPSTREAM_TRACE_ID),
        'project' => 'b',
    ]);
    carrierPush('job', fn() => Langfuse::project('default')->trace(new TraceBody(name: 'default-trace'))->end());

    carrierWork();

    expect(OtlpWire::attributes(carrierNamed('default', 'default-trace')))->toHaveKey(LangfuseSpanProcessor::APP_ROOT_ATTRIBUTE);
});

it('records a job with a 0.6 carrier of trace context alone into the default project, claimed by it', function () {
    carrierCarrying(['traceparent' => CARRIER_UPSTREAM_TRACEPARENT, 'baggage' => carrierClaim(CARRIER_UPSTREAM_TRACE_ID)]);
    carrierPush('job', fn() => Langfuse::trace(new TraceBody(name: 'job'))->end());

    carrierWork();

    $job = carrierNamed('default', 'job');

    expect(carrierNamesByProject())->toBe(['default' => ['job']])
        ->and($job['traceId'])->toBe(CARRIER_UPSTREAM_TRACE_ID)
        ->and($job['parentSpanId'])->toBe(CARRIER_UPSTREAM_SPAN_ID)
        ->and(OtlpWire::attributes($job))->not->toHaveKey(LangfuseSpanProcessor::APP_ROOT_ATTRIBUTE);
});

it('runs a job carrying a project that is not configured, recording nothing anywhere, and carries the suppression on', function (mixed $project) {
    $host = carrierHost(new InMemoryExporter());
    carrierCarrying(['traceparent' => CARRIER_UPSTREAM_TRACEPARENT, 'project' => $project]);
    $ran = false;

    carrierPush('job', function () use ($host, &$ran): void {
        $ran = Langfuse::observe('job-work', function () use ($host): bool {
            carrierModelCall($host, 'job-call');
            Langfuse::trace(new TraceBody(name: 'job-trace'))->end();
            Langfuse::score(carrierScore('job-score'));
            carrierPush('nested');

            return true;
        });
    });

    carrierWork();

    expect($ran)->toBeTrue()
        ->and(Http::recorded())->toHaveCount(0)
        ->and(carrierStored())->toHaveKey('project', false)
        ->not->toHaveKey('baggage');
})->with([
    'unknown' => ['c'],
    'malformed' => ['b c'],
    'not a string' => [7],
]);

it('records a project named explicitly in a job whose project is suppressed, while the project in use and host spans there record nothing', function () {
    $host = carrierHost(new InMemoryExporter());
    carrierCarrying(['traceparent' => CARRIER_UPSTREAM_TRACEPARENT, 'project' => 'not configured']);

    carrierPush('job', function () use ($host): void {
        Langfuse::observe('unqualified-work', fn() => carrierModelCall($host, 'unqualified-call'));
        Langfuse::score(carrierScore('unqualified-score'));
        carrierModelCall($host, 'host-call');

        Langfuse::project('a')->observe('a-work', fn() => carrierModelCall($host, 'a-call'));
        Langfuse::project('a')->trace(new TraceBody(name: 'a-trace'))->end();
        Langfuse::project('a')->score(carrierScore('a-score'));
        app(LangfuseClientInterface::class)->observe('default-work', fn() => null);
    });

    carrierWork();

    expect(carrierNamesByProject())->toEqualCanonicalizing([
        'a' => ['a-work', 'a-work', 'a-call', 'a-trace'],
        'default' => ['default-work', 'default-work'],
    ])->and(carrierScoresByProject())->toBe(['a' => ['a-score']]);
});

it('records a project named explicitly under a host span active in a job whose project is suppressed, while the host span\'s own children record nothing', function () {
    $host = carrierHost(new InMemoryExporter());
    carrierCarrying(['traceparent' => CARRIER_UPSTREAM_TRACEPARENT, 'project' => 'not configured']);

    carrierPush('job', function () use ($host): void {
        $request = $host->getTracer('app')->spanBuilder('host work')->startSpan();
        $scope = $request->activate();

        try {
            Langfuse::project('a')->observe('a-work', fn() => carrierModelCall($host, 'a-call'));
            Langfuse::project('a')->score(carrierScore('a-score'));
            carrierModelCall($host, 'host-call');
        } finally {
            $scope->detach();
            $request->end();
        }
    });

    carrierWork();

    expect(carrierNamesByProject())->toEqualCanonicalizing(['a' => ['a-work', 'a-work', 'a-call']])
        ->and(carrierScoresByProject())->toBe(['a' => ['a-score']]);
});

it('keeps each step of a generator observed in a job whose project is suppressed out of the project it is resumed in', function () {
    carrierCarrying(['project' => 'not configured']);

    carrierPush('job', function (): void {
        $stream = Langfuse::observe('suppressed-stream', function (): Generator {
            Langfuse::score(carrierScore('stream-score-1'));

            yield 1;

            Langfuse::score(carrierScore('stream-score-2'));

            yield 2;
        });

        Langfuse::project('b')->observe('b-work', function () use ($stream): void {
            foreach ($stream as $step) {
                Langfuse::score(carrierScore("b-score-{$step}"));
            }
        });
    });

    carrierWork();

    expect(carrierScoresByProject())->toBe(['b' => ['b-score-1', 'b-score-2']])
        ->and(carrierNamesByProject())->toEqualCanonicalizing(['b' => ['b-work', 'b-work']]);
});

it('carries the default project from a default observe() with OpenTelemetry disabled, though B has the one open current trace', function () {
    carrierWithOtelDisabled(function (): void {
        $current = Langfuse::project('b')->trace(new TraceBody(name: 'b-current'));
        Langfuse::project('b')->setCurrentTrace($current);

        Langfuse::observe('default-dispatch', function (): void {
            carrierPush('job', fn() => Langfuse::score(carrierScore('job-score')));

            expect(carrierStored())->toBeNull();
        });

        carrierWork();
    });

    expect(carrierScoresByProject())->toBe(['default' => ['job-score']]);
});

it('reads nothing, sends nothing and checks no credentials in a job whose project is suppressed', function () {
    carrierCarrying(['project' => 'not configured']);
    $seen = [];

    carrierPush('job', function () use (&$seen): void {
        $seen['auth'] = Langfuse::authCheck();
        $seen['fallback'] = Langfuse::prompt('greeting', fallback: 'Hello')->compile();
        $seen['score'] = Langfuse::getScore('score-1');
        $seen['observe'] = Langfuse::observe('work', fn() => 'returned');

        try {
            Langfuse::prompt('greeting');
        } catch (PromptNotFoundException) {
            $seen['missing'] = true;
        }

        try {
            Langfuse::observe('throws', function (): never {
                throw new RuntimeException('thrown through');
            });
        } catch (RuntimeException $exception) {
            $seen['thrown'] = $exception->getMessage();
        }
    });

    carrierWork();

    expect($seen)->toBe([
        'auth' => false,
        'fallback' => 'Hello',
        'score' => null,
        'observe' => 'returned',
        'missing' => true,
        'thrown' => 'thrown through',
    ])->and(Http::recorded())->toHaveCount(0);
});

it('does not let A\'s claim on the trace keep B\'s root in a job from being B\'s app root', function () {
    carrierCarrying([
        'traceparent' => CARRIER_UPSTREAM_TRACEPARENT,
        'baggage' => carrierClaim(CARRIER_UPSTREAM_TRACE_ID),
        'project' => 'a',
    ]);
    carrierPush('job', function (): void {
        Langfuse::trace(new TraceBody(name: 'a-trace'))->end();
        Langfuse::project('b')->trace(new TraceBody(name: 'b-trace'))->end();
    });

    carrierWork();

    expect(OtlpWire::attributes(carrierNamed('a', 'a-trace')))->not->toHaveKey(LangfuseSpanProcessor::APP_ROOT_ATTRIBUTE)
        ->and(OtlpWire::attributes(carrierNamed('b', 'b-trace')))->toHaveKey(LangfuseSpanProcessor::APP_ROOT_ATTRIBUTE);
});

it('carries nothing in the package\'s own export jobs queued inside B\'s observe()', function (object $job) {
    Langfuse::project('b')->observe('b-dispatch', fn() => Queue::connection('database')->push($job));

    expect(carrierStored())->toBeNull();
})->with([
    'spans' => fn() => new SendOtelBatchJob('{"resourceSpans":[]}', 0, 'b'),
    'scores' => fn() => new SendScoresBatchJob([], 'b'),
]);

it('detaches the carried project once the attempt is over, whether it completes or throws', function (bool $throws) {
    Langfuse::project('b')->observe('b-dispatch', fn() => carrierPush('job', function () use ($throws): void {
        if ($throws) {
            throw new RuntimeException('The attempt failed.');
        }
    }));

    $entering = Baggage::getBuilder()->set('entering', 'worker')->build()->storeInContext(Context::getRoot());
    $scope = $entering->activate();

    try {
        carrierWork();

        expect(Context::getCurrent())->toBe($entering)
            ->and(ProjectFrame::from(Context::getCurrent()))->toBeNull();
    } finally {
        $scope->detach();
    }
})->with([
    'completed' => false,
    'failed' => true,
]);

it('lets an inbound claim keep the request root from being an app root only while one project is configured', function (array $named, bool $appRoot) {
    carrierConfigure($named);

    app(LangfuseMiddleware::class)->handle(tap(Request::create('/api/chat', 'POST'), fn(Request $request) => $request->headers->add([
        'traceparent' => CARRIER_UPSTREAM_TRACEPARENT,
        'baggage' => carrierClaim(CARRIER_UPSTREAM_TRACE_ID),
    ])), fn() => new Response('OK'));
    app()->terminate();

    expect(array_key_exists(LangfuseSpanProcessor::APP_ROOT_ATTRIBUTE, OtlpWire::attributes(carrierNamed('default', 'POST api/chat'))))
        ->toBe($appRoot);
})->with([
    'one project' => [[], false],
    'two projects' => [['b'], true],
]);

it('carries the default project from a request the middleware traces into it with OpenTelemetry disabled, though B has the one open current trace', function () {
    carrierWithOtelDisabled(function (): void {
        $current = Langfuse::project('b')->trace(new TraceBody(name: 'b-current'));
        Langfuse::project('b')->setCurrentTrace($current);

        app(LangfuseMiddleware::class)->handle(Request::create('/api/chat', 'POST'), function (): Response {
            Langfuse::setCurrentTrace(new \VirgilDotCodes\Langfuse\Objects\NullLangfuseTrace());
            carrierPush('job', fn() => Langfuse::score(carrierScore('job-score')));

            return new Response('Queued');
        });

        expect(carrierStored())->toBeNull();

        carrierWork();
    });

    expect(carrierScoresByProject())->toBe(['default' => ['job-score']]);
});

it('claims the trace for a request\'s own exported root with two projects, and a job queued by it is not an app root', function () {
    carrierConfigure(['b']);

    app(LangfuseMiddleware::class)->handle(tap(Request::create('/api/chat', 'POST'), fn(Request $request) => $request->headers->add([
        'traceparent' => CARRIER_UPSTREAM_TRACEPARENT,
        'baggage' => carrierClaim(CARRIER_UPSTREAM_TRACE_ID),
    ])), function (): Response {
        carrierPush('job', fn() => Langfuse::trace(new TraceBody(name: 'job'))->end());

        return new Response('Queued');
    });

    expect(carrierStored()['baggage'] ?? null)->toBe(carrierClaim(CARRIER_UPSTREAM_TRACE_ID));

    carrierWork();

    $root = carrierNamed('default', 'POST api/chat');
    $job = carrierNamed('default', 'job');

    expect($job['traceId'])->toBe(CARRIER_UPSTREAM_TRACE_ID)
        ->and($job['parentSpanId'])->toBe($root['spanId'])
        ->and(OtlpWire::attributes($job))->not->toHaveKey(LangfuseSpanProcessor::APP_ROOT_ATTRIBUTE);
});

it('does not forward an inbound claim to a job with two projects when the request has no root in Langfuse', function () {
    carrierConfigure(['b'], ['langfuse.tracing.sample_rate' => 0.0]);

    app(LangfuseMiddleware::class)->handle(tap(Request::create('/api/chat', 'POST'), fn(Request $request) => $request->headers->add([
        'traceparent' => CARRIER_UPSTREAM_TRACEPARENT,
        'baggage' => carrierClaim(CARRIER_UPSTREAM_TRACE_ID),
    ])), function (): Response {
        carrierPush('job');

        return new Response('Queued');
    });

    expect(carrierStored())->toHaveKey('traceparent')
        ->not->toHaveKey('baggage');
});

it('claims B\'s trace and names no project in outgoing requests made inside B\'s observe()', function () {
    $traceId = Langfuse::project('b')->observe('b-call', function (LangfuseSpan $span): string {
        Http::withLangfuseTracing()->get('https://downstream.test/answers');

        return $span->getTraceId();
    });

    $sent = carrierDownstream();

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->header('baggage'))->toBe([carrierClaim($traceId)])
        ->and(json_encode($sent[0]->headers()))->not->toContain('project');
});

it('never sends B\'s claim from the default project\'s frame', function () {
    $trace = Langfuse::project('b')->trace(new TraceBody(name: 'b-trace'));
    $claimed = app(LangfuseTracing::class)->claimed($trace->storeInContext(Context::getCurrent()), 'b');
    $scope = $claimed->activate();

    try {
        expect(Baggage::getCurrent()->getValue(LangfuseSpanProcessor::TRACE_ID_BAGGAGE_KEY))->toBe($trace->getId());

        Http::withLangfuseTracing()->get('https://downstream.test/answers');
    } finally {
        $scope->detach();
        $trace->end();
    }

    $sent = carrierDownstream();

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->header('traceparent'))->toHaveCount(1)
        ->and(implode(',', $sent[0]->header('baggage')))->not->toContain(LangfuseSpanProcessor::TRACE_ID_BAGGAGE_KEY);
});
