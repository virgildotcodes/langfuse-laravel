<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use OpenTelemetry\SDK\Trace\ReadWriteSpanInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\SpanProcessorInterface;
use Tests\Fixtures\Queue\RunsCallbackJob;
use Tests\Support\LangfuseTestState;
use Tests\Support\OtlpWire;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Http\Middleware\LangfuseMiddleware;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\Projects\LangfuseProjects;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;

/**
 * Each project on its own host.
 *
 * @var array<string, array{base_url: string, public_key: string, secret_key: string}>
 */
const LIFECYCLE_PROJECTS = [
    'default' => ['base_url' => 'https://default.langfuse.test', 'public_key' => 'pk-default', 'secret_key' => 'sk-default'],
    'a' => ['base_url' => 'https://a.langfuse.test', 'public_key' => 'pk-a', 'secret_key' => 'sk-a'],
    'b' => ['base_url' => 'https://b.langfuse.test', 'public_key' => 'pk-b', 'secret_key' => 'sk-b'],
];

beforeEach(function () {
    $this->scoreStatus = [];
    Http::fake(function (ClientRequest $request) {
        if (str_ends_with($request->url(), '/api/public/scores')) {
            return Http::response([], $this->scoreStatus[parse_url($request->url(), PHP_URL_HOST)] ?? 200);
        }

        return Http::response('', 200);
    });

    $this->flushes = [];
    lifecycleConfigure($this);
});

afterEach(function () {
    RunsCallbackJob::$callbacks = [];
});

/**
 * Configures the three projects and a tracing owner whose pipelines count how
 * often each project's is flushed.
 */
function lifecycleConfigure(object $test): void
{
    $projects = LIFECYCLE_PROJECTS;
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
    ]);

    LangfuseTestState::freshConfig(app());

    app()->instance(LangfuseTracing::class, new LangfuseTracing(
        container: app(),
        config: app(LangfuseConfig::class),
        registerShutdown: static function (callable $shutdown): void {},
        exportProcessor: static fn(SpanExporterInterface $exporter, string $project): SpanProcessorInterface => new class (new SimpleSpanProcessor($exporter), $test, $project) implements SpanProcessorInterface {
            public function __construct(
                private readonly SpanProcessorInterface $inner,
                private readonly object $test,
                private readonly string $project,
            ) {}

            public function onStart(ReadWriteSpanInterface $span, ContextInterface $parentContext): void
            {
                $this->inner->onStart($span, $parentContext);
            }

            public function onEnd(ReadableSpanInterface $span): void
            {
                $this->inner->onEnd($span);
            }

            public function forceFlush(?CancellationInterface $cancellation = null): bool
            {
                $this->test->flushes[$this->project] = ($this->test->flushes[$this->project] ?? 0) + 1;

                return $this->inner->forceFlush($cancellation);
            }

            public function shutdown(?CancellationInterface $cancellation = null): bool
            {
                return $this->inner->shutdown($cancellation);
            }
        },
    ));
}

function lifecycleOtlpDestination(string $project): string
{
    $settings = LIFECYCLE_PROJECTS[$project];

    return OtlpWire::destination(
        $settings['base_url'] . '/api/public/otel/v1/traces',
        'Basic ' . base64_encode($settings['public_key'] . ':' . $settings['secret_key']),
    );
}

/**
 * The names of the scores each project received, by project.
 *
 * @return array<string, list<string>>
 */
function lifecycleScoresByProject(): array
{
    $scores = [];

    foreach (Http::recorded() as [$request]) {
        /** @var ClientRequest $request */
        if (! str_ends_with($request->url(), '/api/public/scores')) {
            continue;
        }

        foreach (LIFECYCLE_PROJECTS as $project => $settings) {
            if (str_starts_with($request->url(), $settings['base_url'])) {
                foreach (json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR) as $score) {
                    $scores[$project][] = $score['name'];
                }
            }
        }
    }

    return $scores;
}

function lifecycleScore(string $name): ScoreBody
{
    return new ScoreBody(name: $name, traceId: 'trace-' . $name, value: 1.0);
}

/**
 * What Octane does for each request: a clone of the booted application with
 * its own scoped instances.
 */
function lifecycleSandbox(Application $app): Application
{
    $sandbox = clone $app;
    $sandbox->instance('app', $sandbox);
    $sandbox->instance(Container::class, $sandbox);
    $sandbox->forgetScopedInstances();

    return $sandbox;
}

it('unwinds active observations of two projects ended out of order back to the root context', function () {
    $a1 = Langfuse::project('a')->startActiveObservation('a-first');
    $b = Langfuse::project('b')->startActiveObservation('b-middle');
    $a2 = Langfuse::project('a')->startActiveObservation('a-last');

    $a1->end();
    $b->end();
    $a2->end();

    expect(Context::getCurrent())->toBe(Context::getRoot());
});

it('ends every project\'s open work once at request termination, flushes every project\'s scores and the span processor once', function () {
    // A project used in an earlier request keeps its pipeline, which the processor's one flush reaches too.
    Langfuse::project('a')->trace(new TraceBody(name: 'a-earlier'))->end();
    app()->terminate();
    LangfuseTestState::newUnitOfWork(app());
    $this->flushes = [];

    $default = Langfuse::trace(new TraceBody(name: 'default-open'));
    $b = Langfuse::project('b')->trace(new TraceBody(name: 'b-open'));
    $bSpan = $b->span(new SpanBody(name: 'b-span-open'));
    Langfuse::score(lifecycleScore('default-score'));
    Langfuse::project('b')->score(lifecycleScore('b-score'));

    app()->terminate();

    $names = OtlpWire::namesByDestination();
    ksort($names);
    $scores = lifecycleScoresByProject();
    ksort($scores);

    expect($default->hasEnded())->toBeTrue()
        ->and($b->hasEnded())->toBeTrue()
        ->and($bSpan->hasEnded())->toBeTrue()
        ->and($names)->toBe([
            lifecycleOtlpDestination('a') => ['a-earlier'],
            lifecycleOtlpDestination('b') => ['b-span-open', 'b-open'],
            lifecycleOtlpDestination('default') => ['default-open'],
        ])
        ->and($scores)->toBe(['b' => ['b-score'], 'default' => ['default-score']])
        ->and($this->flushes)->toEqualCanonicalizing(['a' => 1, 'b' => 1, 'default' => 1]);
});

it('still flushes B\'s scores when A\'s cannot be sent', function () {
    $this->scoreStatus = ['default.langfuse.test' => 400];

    Langfuse::score(lifecycleScore('default-score'));
    Langfuse::project('b')->score(lifecycleScore('b-score'));

    app()->terminate();

    $scores = lifecycleScoresByProject();
    ksort($scores);

    expect($scores)->toBe(['b' => ['b-score'], 'default' => ['default-score']]);
});

it('leaves A\'s handles and scopes open when B shuts down, and termination ends A without ending B twice', function () {
    $a = Langfuse::startActiveObservation('a-active');
    $aTrace = Langfuse::trace(new TraceBody(name: 'a-trace'));
    $b = Langfuse::project('b')->startActiveObservation('b-active');

    Langfuse::project('b')->shutdown();

    expect($b->hasEnded())->toBeTrue()
        ->and($a->hasEnded())->toBeFalse()
        ->and($aTrace->hasEnded())->toBeFalse()
        ->and(Langfuse::currentObservation())->toBe($a);

    app()->terminate();

    expect($a->hasEnded())->toBeTrue()
        ->and($aTrace->hasEnded())->toBeTrue()
        ->and(OtlpWire::namesByDestination())->toEqualCanonicalizing([
            lifecycleOtlpDestination('b') => ['b-active', 'b-active'],
            lifecycleOtlpDestination('default') => ['a-active', 'a-active', 'a-trace'],
        ]);
});

it('starts a default fake installed inside a real observation empty, and its shutdown leaves the real observation open', function () {
    $real = app(LangfuseClientInterface::class);
    $observation = $real->startActiveObservation('real-open');

    $fake = Langfuse::fake();

    expect($fake->currentObservation())->toBeNull();
    $fake->assertNothingSent();

    $fake->propagateAttributes(['userId' => 'fake-user'], fn() => $fake->startActiveObservation('fake-open'));
    $fake->shutdown();

    expect($observation->hasEnded())->toBeFalse()
        ->and($real->currentObservation())->toBe($observation);

    $fake->assertSpanEnded('fake-open');

    $observation->end();
    $real->flush();

    foreach (OtlpWire::spans() as $span) {
        expect(OtlpWire::attributes($span))->not->toHaveKey('user.id');
    }
});

it('keeps the fake\'s assertion history after the request terminates', function () {
    $fake = Langfuse::fake();
    Langfuse::trace(new TraceBody(name: 'default-fake-trace'));
    Langfuse::project('b')->trace(new TraceBody(name: 'b-fake-trace'));

    app()->terminate();

    $fake->assertTraceCreated('default-fake-trace')->assertTraceEnded('default-fake-trace');
    $fake->project('b')->assertTraceCreated('b-fake-trace')->assertTraceEnded('b-fake-trace');
});

it('leaves an outer observation\'s scope attached after a middleware inside it handles a request', function () {
    $outer = Langfuse::startActiveObservation('outer');
    $entering = Context::getCurrent();

    app(LangfuseMiddleware::class)->handle(Request::create('/inner', 'GET'), fn(): Response => new Response('OK'));

    expect(Context::getCurrent())->toBe($entering)
        ->and(Langfuse::currentObservation())->toBe($outer);

    app()->terminate();

    expect($outer->hasEnded())->toBeTrue();
});

it('ends B\'s work of each Octane request once, at that request\'s end, and never in the next', function () {
    $first = lifecycleSandbox($this->app);
    $second = lifecycleSandbox($this->app);

    try {
        Container::setInstance($first);
        $firstB = $first->make(LangfuseProjects::class)->project('b');
        $firstB->trace(new TraceBody(name: 'b-request-one'));
        $first->terminate();

        Container::setInstance($second);
        $secondB = $second->make(LangfuseProjects::class)->project('b');
        $secondB->trace(new TraceBody(name: 'b-request-two'));
        $second->terminate();
    } finally {
        Container::setInstance($this->app);
    }

    expect($secondB)->not->toBe($firstB)
        ->and(OtlpWire::namesByDestination())->toBe([
            lifecycleOtlpDestination('b') => ['b-request-one', 'b-request-two'],
        ])
        ->and($this->flushes)->toBe(['b' => 2]);
});

it('ends A\'s and B\'s work at the end of a queued job attempt', function () {
    $this->loadLaravelMigrations();

    RunsCallbackJob::$callbacks['two-projects'] = function (): void {
        Langfuse::trace(new TraceBody(name: 'a-job'));
        Langfuse::project('b')->trace(new TraceBody(name: 'b-job'));
        Langfuse::score(lifecycleScore('a-job-score'));
        Langfuse::project('b')->score(lifecycleScore('b-job-score'));
    };
    Queue::connection('database')->push(new RunsCallbackJob('two-projects'));

    app('queue.worker')->runNextJob('database', 'default', new WorkerOptions());

    expect(OtlpWire::namesByDestination())->toEqualCanonicalizing([
        lifecycleOtlpDestination('b') => ['b-job'],
        lifecycleOtlpDestination('default') => ['a-job'],
    ])
        ->and(lifecycleScoresByProject())->toEqualCanonicalizing(['default' => ['a-job-score'], 'b' => ['b-job-score']]);
});

it('ends and exports at terminate a child a named project\'s retained handle opens after its shutdown', function () {
    $b = Langfuse::project('b');
    $trace = $b->trace(new TraceBody(name: 'retained'));
    $b->shutdown();

    $late = $trace->span(new SpanBody(name: 'late-child'));

    app()->terminate();

    expect($late->hasEnded())->toBeTrue()
        ->and(OtlpWire::namesByDestination())->toBe([lifecycleOtlpDestination('b') => ['retained', 'late-child']]);
});

it('ends at terminate a child a fake\'s retained handle opens after the fake shut down (#47)', function (?string $project) {
    $fake = Langfuse::fake();
    $client = $project === null ? $fake : $fake->project($project);
    $trace = $client->trace(new TraceBody(name: 'retained'));
    $client->shutdown();

    $late = $trace->span(new SpanBody(name: 'late-child'));

    app()->terminate();

    expect($late->hasEnded())->toBeTrue();
    $client->assertSpanEnded('late-child');
})->with([
    'default fake' => [null],
    'B\'s fake' => ['b'],
]);

/**
 * Runs the callback with OpenTelemetry disabled in a freshly started process.
 */
function lifecycleWithOtelDisabled(object $test, Closure $callback): void
{
    putenv('OTEL_SDK_DISABLED=true');

    try {
        lifecycleConfigure($test);
        $callback();
    } finally {
        putenv('OTEL_SDK_DISABLED');
    }
}

it('keeps B in use until the last of its nested active observations ends, the outer one ended first, with OpenTelemetry disabled', function () {
    lifecycleWithOtelDisabled($this, function (): void {
        $outer = Langfuse::project('b')->startActiveObservation('outer');
        $inner = Langfuse::project('b')->startActiveObservation('inner');

        $outer->end();
        Langfuse::score(lifecycleScore('while-inner-open'));
        $inner->end();
        Langfuse::score(lifecycleScore('after'));

        app()->terminate();
    });

    $scores = lifecycleScoresByProject();

    expect($scores['b'] ?? [])->toBe(['while-inner-open'])
        ->and($scores['default'] ?? [])->toBe(['after']);
});

it('keeps B in use for an active observation opened inside B\'s observe() that outlives it, with OpenTelemetry disabled', function () {
    lifecycleWithOtelDisabled($this, function (): void {
        $open = Langfuse::project('b')->observe('b-work', fn() => Langfuse::startActiveObservation('outliving'));

        Langfuse::score(lifecycleScore('while-open'));
        $open->end();
        Langfuse::score(lifecycleScore('after'));

        app()->terminate();
    });

    $scores = lifecycleScoresByProject();

    expect($scores['b'] ?? [])->toBe(['while-open'])
        ->and($scores['default'] ?? [])->toBe(['after']);
});
