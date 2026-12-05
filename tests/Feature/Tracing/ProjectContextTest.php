<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProviderBuilder;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;
use Tests\Support\LangfuseTestState;
use Tests\Support\OtlpWire;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Dto\ExperimentContext;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Http\Middleware\LangfuseMiddleware;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\Objects\LangfuseTrace;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseTrace;
use VirgilDotCodes\Langfuse\Tracing\LangfuseSpanProcessor;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;

const CONTEXT_OTLP_PATH = '/api/public/otel/v1/traces';

/**
 * Each project on its own host.
 *
 * @var array<string, array{base_url: string, public_key: string, secret_key: string}>
 */
const CONTEXT_PROJECTS = [
    'default' => ['base_url' => 'https://default.langfuse.test', 'public_key' => 'pk-default', 'secret_key' => 'sk-default'],
    'a' => ['base_url' => 'https://a.langfuse.test', 'public_key' => 'pk-a', 'secret_key' => 'sk-a'],
    'b' => ['base_url' => 'https://b.langfuse.test', 'public_key' => 'pk-b', 'secret_key' => 'sk-b'],
];

/** What A's propagateAttributes() carries in the tests that open B inside A. */
const CONTEXT_A_ATTRIBUTE_KEYS = [
    'user.id',
    'session.id',
    'langfuse.trace.tags',
    'langfuse.trace.metadata.plan',
    'langfuse.experiment.id',
    'langfuse.experiment.name',
];

beforeEach(function () {
    contextConfigure();
    Http::fake(fn() => Http::response('', 200));
});

/**
 * Configures the three projects and a tracing owner built from that config.
 */
function contextConfigure(): void
{
    $projects = CONTEXT_PROJECTS;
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
    ));
}

/**
 * The application's own provider, feeding its APM and Langfuse.
 */
function contextHost(InMemoryExporter $apm): TracerProviderInterface
{
    $host = (new TracerProviderBuilder())
        ->addSpanProcessor(new SimpleSpanProcessor($apm))
        ->addSpanProcessor(Langfuse::spanProcessor())
        ->build();

    Langfuse::useTracerProvider($host);

    return $host;
}

/**
 * A model call the host's own instrumentation traces, meant for Langfuse by its
 * `gen_ai.*` attribute, started under the current context.
 */
function contextModelCall(TracerProviderInterface $host, string $name): void
{
    $host->getTracer('acme.llm')->spanBuilder($name)
        ->setAttribute('gen_ai.request.model', 'model-a')
        ->startSpan()
        ->end();
}

/**
 * Ends the unit of work as the application does once the response is sent,
 * which shuts down and flushes every project it used.
 */
function contextTerminate(): void
{
    app()->terminate();
}

function contextOtlpDestination(string $project): string
{
    $settings = CONTEXT_PROJECTS[$project];

    return OtlpWire::destination(
        $settings['base_url'] . CONTEXT_OTLP_PATH,
        'Basic ' . base64_encode($settings['public_key'] . ':' . $settings['secret_key']),
    );
}

/**
 * The spans one project received, keyed by span id.
 *
 * @return array<string, array<string, mixed>>
 */
function contextSpansOf(string $project): array
{
    $spans = [];

    foreach (Http::recorded() as [$request]) {
        /** @var ClientRequest $request */
        if (OtlpWire::destination($request->url(), $request->header('Authorization')[0] ?? '') !== contextOtlpDestination($project)) {
            continue;
        }

        foreach (OtlpWire::spansOf(json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR)) as $span) {
            $spans[$span['spanId']] = $span;
        }
    }

    return $spans;
}

/**
 * The names of the scores each project received, by project.
 *
 * @return array<string, list<string>>
 */
function contextScoresByProject(): array
{
    $scores = [];

    foreach (Http::recorded() as [$request]) {
        /** @var ClientRequest $request */
        if (! str_ends_with($request->url(), '/api/public/scores')) {
            continue;
        }

        foreach (CONTEXT_PROJECTS as $project => $settings) {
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

function contextScore(string $name): ScoreBody
{
    return new ScoreBody(name: $name, traceId: 'trace-' . $name, value: 1.0);
}

it('sends unqualified trace(), score() and observe() inside a project\'s observe() to that project, and currentObservation() returns its observation', function () {
    $current = Langfuse::project('b')->observe('b-work', function ($observation): bool {
        Langfuse::trace(new TraceBody(name: 'unqualified-trace'))->end();
        Langfuse::score(contextScore('unqualified-score'));
        Langfuse::observe('unqualified-observe', fn() => null);

        return Langfuse::currentObservation() === $observation;
    });

    contextTerminate();

    expect($current)->toBeTrue()
        ->and(OtlpWire::namesByDestination())->toEqualCanonicalizing([
            contextOtlpDestination('b') => ['unqualified-trace', 'unqualified-observe', 'b-work', 'b-work'],
        ])
        ->and(contextScoresByProject())->toBe(['b' => ['unqualified-score']]);
});

it('goes back to the default project after a project\'s observe() returns or throws', function () {
    Langfuse::project('b')->observe('b-returns', fn() => null);
    Langfuse::score(contextScore('after-return'));

    try {
        Langfuse::project('b')->observe('b-throws', function (): never {
            throw new RuntimeException('failed');
        });
    } catch (RuntimeException) {
    }

    Langfuse::score(contextScore('after-throw'));
    Langfuse::observe('default-work', fn() => null);

    contextTerminate();

    expect(contextScoresByProject())->toBe(['default' => ['after-return', 'after-throw']])
        ->and(OtlpWire::namesByDestination()[contextOtlpDestination('default')])->toEqualCanonicalizing(['default-work', 'default-work']);
});

it('follows each interleaved generator\'s project on every resume, and the default project between them', function () {
    $host = contextHost(new InMemoryExporter());

    $stream = fn(string $project): Generator => Langfuse::project($project)->observe("{$project}-stream", function () use ($host, $project): Generator {
        for ($step = 1; $step <= 2; $step++) {
            contextModelCall($host, "{$project}-call-{$step}");
            Langfuse::score(contextScore("{$project}-score-{$step}"));

            yield $step;
        }
    });

    $a = $stream('a');
    $b = $stream('b');
    $outside = [];

    foreach ([$a, $b, $a, $b] as $generator) {
        $generator->current();
        $outside[] = Langfuse::currentObservation();
        Langfuse::score(contextScore('between'));
        $generator->next();
    }

    contextTerminate();

    $names = OtlpWire::namesByDestination();

    expect($outside)->toBe([null, null, null, null])
        ->and($names[contextOtlpDestination('a')])->toEqualCanonicalizing(['a-call-1', 'a-call-2', 'a-stream', 'a-stream'])
        ->and($names[contextOtlpDestination('b')])->toEqualCanonicalizing(['b-call-1', 'b-call-2', 'b-stream', 'b-stream'])
        ->and($names)->not->toHaveKey(contextOtlpDestination('default'))
        ->and(contextScoresByProject())->toEqualCanonicalizing([
            'a' => ['a-score-1', 'a-score-2'],
            'b' => ['b-score-1', 'b-score-2'],
            'default' => ['between', 'between', 'between', 'between'],
        ]);
});

it('sends an unqualified score inside a project\'s observe() to that project with OpenTelemetry disabled, leaving the host span current', function () {
    putenv('OTEL_SDK_DISABLED=true');

    try {
        contextConfigure();

        $apm = new InMemoryExporter();
        $host = (new TracerProviderBuilder())->addSpanProcessor(new SimpleSpanProcessor($apm))->build();
        $active = $host->getTracer('host')->spanBuilder('GET /orders')->startSpan();
        $scope = $active->activate();

        try {
            $current = Langfuse::project('b')->observe('b-work', function () use ($active): bool {
                Langfuse::score(contextScore('b-score'));

                return Span::getCurrent() === $active;
            });
        } finally {
            $scope->detach();
            $active->end();
        }

        contextTerminate();
    } finally {
        putenv('OTEL_SDK_DISABLED');
    }

    expect($current)->toBeTrue()
        ->and(contextScoresByProject())->toBe(['b' => ['b-score']]);
});

/**
 * Runs the callback with OpenTelemetry disabled and the tracing owner rebuilt
 * for it, then ends the unit of work.
 */
function contextWithOtelDisabled(Closure $callback): void
{
    putenv('OTEL_SDK_DISABLED=true');

    try {
        contextConfigure();
        $callback();
        contextTerminate();
    } finally {
        putenv('OTEL_SDK_DISABLED');
    }
}

/**
 * A generator that scores, without naming a project, each time it resumes.
 */
function contextScoringGenerator(string $name): Generator
{
    for ($step = 1; $step <= 2; $step++) {
        Langfuse::score(contextScore("{$name}-{$step}"));

        yield $step;
    }
}

it('keeps a generator observed inside B\'s observe() in B when it is iterated after B returned, with OpenTelemetry disabled', function () {
    contextWithOtelDisabled(function (): void {
        $stream = null;

        Langfuse::project('b')->observe('b-work', function () use (&$stream): void {
            $stream = Langfuse::observe('b-stream', fn() => contextScoringGenerator('b-stream'));
        });

        iterator_to_array($stream, false);
    });

    expect(contextScoresByProject())->toBe(['b' => ['b-stream-1', 'b-stream-2']]);
});

it('keeps a default generator in the default project when it is resumed inside B\'s observe(), with OpenTelemetry disabled', function () {
    contextWithOtelDisabled(function (): void {
        $stream = Langfuse::observe('default-stream', fn() => contextScoringGenerator('default-stream'));

        Langfuse::project('b')->observe('b-work', fn() => iterator_to_array($stream, false));
    });

    expect(contextScoresByProject())->toBe(['default' => ['default-stream-1', 'default-stream-2']]);
});

it('keeps a Prism stream created in B in B when it is iterated outside, with OpenTelemetry disabled', function () {
    $this->app->register(\Prism\Prism\PrismServiceProvider::class);
    config(['langfuse.prism_enabled' => true]);

    contextWithOtelDisabled(function (): void {
        $provider = new \VirgilDotCodes\Langfuse\LangfuseServiceProvider(app());
        $provider->register();
        $provider->boot();

        app(\Prism\Prism\PrismManager::class)->extend('scoring', fn() => new class () extends \Prism\Prism\Providers\Provider {
            public function stream(\Prism\Prism\Text\Request $request): Generator
            {
                Langfuse::score(contextScore('prism-chunk'));

                yield new \Prism\Prism\Streaming\Events\TextDeltaEvent(id: '1', timestamp: time(), delta: 'Hello', messageId: 'msg-1');
            }
        });

        $stream = null;

        Langfuse::project('b')->observe('b-work', function () use (&$stream): void {
            $stream = app(\Prism\Prism\PrismManager::class)->resolve('scoring')->stream(
                \Prism\Prism\Facades\Prism::text()->using('scoring', 'stream-model')->withPrompt('Hello')->toRequest(),
            );
        });

        iterator_to_array($stream, false);
    });

    expect(contextScoresByProject())->toBe(['b' => ['prism-chunk']]);
});

it('chains B\'s wrapper and observation under A\'s observation in one trace, marking only B\'s wrapper as B\'s root and keeping A\'s attributes out of B', function () {
    Langfuse::project('a')->observe('a-work', fn() => Langfuse::project('a')->propagateAttributes([
        'userId' => 'user-a',
        'sessionId' => 'session-a',
        'tags' => ['a-tag'],
        'metadata' => ['plan' => 'a-plan'],
        'experiment' => new ExperimentContext(id: 'exp-a', name: 'A experiment'),
    ], function (): void {
        // A's claim on the trace, as A's work carries it on to other services and jobs.
        $scope = app(LangfuseTracing::class)->claimed(Context::getCurrent(), 'a')->activate();

        try {
            Langfuse::project('b')->observe('b-work', fn() => null);
        } finally {
            $scope->detach();
        }
    }));

    contextTerminate();

    $a = contextSpansOf('a');
    $b = contextSpansOf('b');
    $aObservation = array_values(array_filter($a, fn(array $span): bool => isset($a[$span['parentSpanId'] ?? ''])))[0];
    $bObservation = array_values(array_filter($b, fn(array $span): bool => isset($b[$span['parentSpanId'] ?? ''])))[0];
    $bWrapper = $b[$bObservation['parentSpanId']];

    expect($b)->toHaveCount(2)
        ->and($bWrapper['parentSpanId'])->toBe($aObservation['spanId'])
        ->and(array_unique(array_column([...array_values($a), ...array_values($b)], 'traceId')))->toHaveCount(1)
        ->and(OtlpWire::attributes($bWrapper))->toHaveKey(LangfuseSpanProcessor::APP_ROOT_ATTRIBUTE)
        ->and(OtlpWire::attributes($bObservation))->not->toHaveKey(LangfuseSpanProcessor::APP_ROOT_ATTRIBUTE)
        ->and(OtlpWire::attributes($bWrapper))->not->toHaveKeys(CONTEXT_A_ATTRIBUTE_KEYS)
        ->and(OtlpWire::attributes($bObservation))->not->toHaveKeys(CONTEXT_A_ATTRIBUTE_KEYS)
        ->and(OtlpWire::attributes($aObservation))->toMatchArray(['user.id' => 'user-a', 'session.id' => 'session-a']);
});

it('keeps a retained A handle\'s fields when it is updated and ended while B\'s attributes are propagated', function () {
    [$trace, $span] = Langfuse::project('a')->observe('a-work', fn() => Langfuse::propagateAttributes(
        ['userId' => 'user-a', 'sessionId' => 'session-a'],
        function (): array {
            $trace = Langfuse::project('a')->trace(new TraceBody(name: 'a-trace'));

            return [$trace, $trace->span(new SpanBody(name: 'a-span'))];
        },
    ));

    Langfuse::project('b')->observe('b-work', fn() => Langfuse::propagateAttributes(
        ['userId' => 'user-b', 'sessionId' => 'session-b'],
        function () use ($trace, $span): void {
            $trace->update(new TraceBody(metadata: ['step' => 'updated']));
            $span->update(new SpanBody(metadata: ['step' => 'updated']));
            $span->end();
            $trace->end();
        },
    ));

    contextTerminate();

    $a = contextSpansOf('a');
    $byName = array_column($a, null, 'name');

    expect(OtlpWire::attributes($byName['a-trace']))->toMatchArray([
        'user.id' => 'user-a',
        'session.id' => 'session-a',
        'langfuse.trace.metadata.step' => 'updated',
    ])
        ->and(OtlpWire::attributes($byName['a-span']))->toMatchArray(['user.id' => 'user-a', 'session.id' => 'session-a']);
});

it('does not write B\'s propagated attributes to A\'s active span', function () {
    Langfuse::project('a')->observe('a-work', fn() => Langfuse::project('b')->propagateAttributes(
        ['userId' => 'user-b', 'sessionId' => 'session-b'],
        fn() => null,
    ));

    contextTerminate();

    foreach (contextSpansOf('a') as $span) {
        expect(OtlpWire::attributes($span))->not->toHaveKeys(['user.id', 'session.id']);
    }
});

it('gives B no current observation inside A\'s observation', function () {
    $current = Langfuse::project('a')->observe('a-work', fn() => [
        Langfuse::project('b')->currentObservation(),
        Langfuse::project('a')->currentObservation(),
    ]);

    expect($current[0])->toBeNull()
        ->and($current[1])->not->toBeNull();
});

it('starts a fake\'s observation in a trace of its own inside a real observation (#34)', function () {
    $real = app(LangfuseClientInterface::class);
    $fake = null;

    $real->observe('real-work', function () use (&$fake): void {
        $fake = Langfuse::fake();

        Langfuse::observe('fake-only', fn() => null);
    });

    $real->flush();

    $recorded = array_map(fn($observation): string => $observation->name(), $fake->observations());

    expect($recorded)->toEqualCanonicalizing(['fake-only', 'fake-only'])
        ->and(OtlpWire::names())->toEqualCanonicalizing(['real-work', 'real-work']);
});

it('follows the project in use with the fake, to that project\'s fake', function () {
    $fake = Langfuse::fake();

    Langfuse::project('b')->observe('b-work', function (): void {
        Langfuse::score(contextScore('b-score'));
        Langfuse::observe('b-inner', fn() => null);
    });

    Langfuse::score(contextScore('default-score'));

    expect(array_map(fn(ScoreBody $score): ?string => $score->name, $fake->project('b')->scores()))->toBe(['b-score'])
        ->and(array_map(fn(ScoreBody $score): ?string => $score->name, $fake->scores()))->toBe(['default-score'])
        ->and($fake->observations())->toBe([]);

    $fake->project('b')->assertSpanEnded('b-inner');
});

it('refuses another project\'s trace as the current trace, and always allows the reset', function (bool $faked) {
    if ($faked) {
        Langfuse::fake();
    }

    $b = Langfuse::project('b');
    $own = $b->trace(new TraceBody(name: 'b-trace'));
    $b->setCurrentTrace($own);

    expect(fn() => $b->setCurrentTrace(Langfuse::project('a')->trace(new TraceBody(name: 'a-trace'))))
        ->toThrow(InvalidArgumentException::class)
        ->and($b->currentTrace())->toBe($own);

    $b->setCurrentTrace(new NullLangfuseTrace());

    expect($b->currentTrace())->toBeInstanceOf(NullLangfuseTrace::class);
})->with(['real' => [false], 'fake' => [true]]);

it('traces a request handled inside B\'s observe() into B and restores the entering context', function () {
    $restored = Langfuse::project('b')->observe('b-work', function (): bool {
        $entering = Context::getCurrent();
        $routeTrace = null;

        app(LangfuseMiddleware::class)->handle(Request::create('/api/chat', 'POST'), function () use (&$routeTrace): Response {
            Langfuse::score(contextScore('route-score'));
            $routeTrace = Langfuse::currentTrace();

            return new Response('OK');
        });

        expect($routeTrace)->toBeInstanceOf(LangfuseTrace::class)
            ->and($routeTrace)->not->toBeInstanceOf(NullLangfuseTrace::class)
            ->and($routeTrace->project())->toBe('b');

        return Context::getCurrent() === $entering;
    });

    contextTerminate();

    expect($restored)->toBeTrue()
        ->and(OtlpWire::namesByDestination())->toEqualCanonicalizing([
            contextOtlpDestination('b') => ['POST api/chat', 'b-work', 'b-work'],
        ])
        ->and(contextScoresByProject())->toBe(['b' => ['route-score']]);
});

it('runs the route of a request entered with no frame in the default project\'s frame, and restores the entering context', function () {
    $entering = Context::getCurrent();
    $frame = null;

    app(LangfuseMiddleware::class)->handle(Request::create('/api/chat', 'POST'), function () use (&$frame): Response {
        $frame = \VirgilDotCodes\Langfuse\Tracing\ProjectFrame::from(Context::getCurrent());

        return new Response('OK');
    });

    expect($frame)->toBe('default')
        ->and(Context::getCurrent())->toBe($entering);
});

it('chooses no project from inbound baggage', function () {
    $request = Request::create('/api/chat', 'POST');
    $request->headers->add(['baggage' => 'langfuse.project=b,langfuse_project=b,project=b']);

    app(LangfuseMiddleware::class)->handle($request, function (): Response {
        Langfuse::score(contextScore('route-score'));

        return new Response('OK');
    });

    contextTerminate();

    expect(OtlpWire::namesByDestination())->toBe([contextOtlpDestination('default') => ['POST api/chat']])
        ->and(contextScoresByProject())->toBe(['default' => ['route-score']]);
});
