<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\Queue\PlainJob;
use Tests\Fixtures\Queue\RunsCallbackJob;
use Tests\Fixtures\Queue\SpansCurrentTraceJob;
use Tests\Fixtures\Queue\ThrowsAfterTracingJob;
use Tests\Fixtures\Queue\TracesLangfuseJob;
use Tests\Fixtures\Shutdown\ShutdownProbe;
use Tests\Support\LangfuseTestState;
use Tests\Support\OtlpWire;
use VirgilDotCodes\Langfuse\Contracts\EndsOnShutdownInterface;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Dto\TextPrompt;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Jobs\SendOtelBatchJob;
use VirgilDotCodes\Langfuse\LangfuseFacade;
use VirgilDotCodes\Langfuse\LangfuseServiceProvider;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseTrace;
use VirgilDotCodes\Langfuse\Objects\OpenObservationRegistry;
use VirgilDotCodes\Langfuse\Prompt\CurrentPromptRegistry;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;

const QUEUE_LIFECYCLE_OTEL_URL = 'https://queue-lifecycle.langfuse.com/api/public/otel/v1/traces';
const QUEUE_LIFECYCLE_SCORES_URL = 'https://queue-lifecycle.langfuse.com/api/public/scores';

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

afterEach(function () {
    RunsCallbackJob::$callbacks = [];
});

/**
 * Counts every Langfuse client the application constructs from now on.
 */
function countLangfuseClientConstructions(Application $app): object
{
    $constructions = new class () {
        public int $count = 0;
    };

    $app->resolving(LangfuseClientInterface::class, function () use ($constructions): void {
        $constructions->count++;
    });

    return $constructions;
}

/**
 * Counts every Langfuse span exporter, and so every span processor, the
 * application builds from now on.
 */
function countLangfuseSpanExporterConstructions(Application $app): object
{
    $constructions = new class () {
        public int $count = 0;
    };

    $app->resolving(LangfuseTracing::SPAN_EXPORTER, function () use ($constructions): void {
        $constructions->count++;
    });

    return $constructions;
}

/**
 * Queues a job that runs the given callback when the worker picks it up.
 */
function pushCallbackJob(string $name, Closure $callback): void
{
    RunsCallbackJob::$callbacks[$name] = $callback;

    Queue::connection('database')->push(new RunsCallbackJob($name));
}

/**
 * Span names of each OTLP request sent so far, one list per request.
 *
 * @return list<list<string>>
 */
function queueLifecycleSpanNamesPerRequest(): array
{
    $requests = [];

    foreach (Http::recorded() as [$request]) {
        if ($request->url() === QUEUE_LIFECYCLE_OTEL_URL) {
            $requests[] = array_column(OtlpWire::spansOf(json_decode($request->body(), true)), 'name');
        }
    }

    return $requests;
}

/**
 * Attributes of the one exported span with the given name.
 *
 * @return array<string, mixed>
 */
function queueLifecycleSpanAttributes(string $name): array
{
    return OtlpWire::attributes(OtlpWire::named($name));
}

function queueLifecycleScoreRequestCount(): int
{
    return Http::recorded()
        ->filter(fn(array $pair): bool => $pair[0]->url() === QUEUE_LIFECYCLE_SCORES_URL)
        ->count();
}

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

it('shuts the fake down at a later job attempt only when that attempt used it', function () {
    $fake = LangfuseFacade::fake();
    Queue::connection('database')->push(new TracesLangfuseJob('fake-worker-trace'));
    workNextDatabaseJob();

    // A pending prompt link survives until a shutdown clears it.
    app(CurrentPromptRegistry::class)->set(new TextPrompt('pending-prompt', 1, 'Hello'));
    Queue::connection('database')->push(new PlainJob());
    workNextDatabaseJob();

    expect(app(CurrentPromptRegistry::class)->current())->toBeInstanceOf(TextPrompt::class);

    Queue::connection('database')->push(new TracesLangfuseJob('fake-used-again'));
    workNextDatabaseJob();

    $fake->assertTraceEnded('fake-used-again');
    expect(app(CurrentPromptRegistry::class)->current())->toBeNull();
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
    $constructions = countLangfuseClientConstructions($this->app);

    Queue::connection('database')->push(new PlainJob());

    workNextDatabaseJob();

    expect($constructions->count)->toBe(0)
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

it('ends the other open observations and still flushes when one cannot be ended', function () {
    Log::spy();

    pushCallbackJob('throwing-child', function (): void {
        $trace = LangfuseFacade::trace(new TraceBody(name: 'resilient-root'));
        LangfuseFacade::setCurrentTrace($trace);
        $trace->span(new SpanBody(name: 'healthy-sibling'));

        app(OpenObservationRegistry::class)->register(new ShutdownProbe(function (): void {
            throw new RuntimeException('cannot end');
        }));

        LangfuseFacade::score(new ScoreBody(name: 'quality', traceId: $trace->getId(), value: 1.0));
        app(CurrentPromptRegistry::class)->set(new TextPrompt('pending-prompt', 1, 'Hello'));
    });

    workNextDatabaseJob();

    expect(queueLifecycleExportedSpanNames())->toContain('healthy-sibling', 'resilient-root')
        ->and(queueLifecycleScoreRequestCount())->toBe(1)
        ->and(app(OpenObservationRegistry::class)->all())->toBe([])
        ->and(LangfuseFacade::currentTrace())->toBeInstanceOf(NullLangfuseTrace::class)
        ->and(app(CurrentPromptRegistry::class)->consume())->toBeNull();

    Log::shouldHaveReceived('warning')->withArgs(fn(string $message): bool => str_contains($message, 'shutdown'));

    LangfuseTestState::newUnitOfWork($this->app);
    Queue::connection('database')->push(new TracesLangfuseJob('next-unit'));

    workNextDatabaseJob();

    expect(queueLifecycleExportedSpanNames())->toContain('next-unit', 'next-unit-span');
});

it('ends and exports the other open observations when one cannot say whether it has ended', function () {
    Log::spy();

    $langfuse = app(LangfuseClientInterface::class);
    $root = $langfuse->trace(new TraceBody(name: 'resilient-root'));
    $child = $root->span(new SpanBody(name: 'healthy-child'));

    app(OpenObservationRegistry::class)->register(new class () implements EndsOnShutdownInterface {
        public function endOnShutdown(bool $failed = false): void {}

        public function hasEnded(): bool
        {
            throw new RuntimeException('cannot tell');
        }
    });

    $this->app->terminate();

    expect($root->hasEnded())->toBeTrue()
        ->and($child->hasEnded())->toBeTrue()
        ->and(queueLifecycleExportedSpanNames())->toContain('healthy-child', 'resilient-root');

    Log::shouldHaveReceived('warning')->once()
        ->withArgs(fn(string $message): bool => $message === 'Langfuse observation could not be ended by shutdown');
});

it('runs a shutdown that is started again from inside it only once', function () {
    $probe = null;

    pushCallbackJob('overlapping', function () use (&$probe): void {
        LangfuseFacade::trace(new TraceBody(name: 'overlap-root'));

        $probe = new ShutdownProbe(function (ShutdownProbe $probe): void {
            if (count($probe->endings) === 1) {
                LangfuseFacade::shutdown();
            }
        });
        app(OpenObservationRegistry::class)->register($probe);
    });

    workNextDatabaseJob();

    expect($probe->endings)->toBe([false])
        ->and(array_count_values(queueLifecycleExportedSpanNames()))->toBe(['overlap-root' => 1]);
});

it('ends the open observations of a failed attempt as errors', function () {
    Queue::connection('database')->push(new ThrowsAfterTracingJob());

    workNextDatabaseJob();

    foreach (['throwing-trace', 'throwing-trace-span'] as $name) {
        expect(queueLifecycleSpanAttributes($name))->toMatchArray([
            'langfuse.observation.level' => 'ERROR',
            'langfuse.observation.status_message' => 'ended by shutdown after a failure',
        ]);
    }
});

it('ends the open observations of a successful attempt as warnings', function () {
    pushCallbackJob('open-trace', function (): void {
        LangfuseFacade::trace(new TraceBody(name: 'open-trace'));
    });

    workNextDatabaseJob();

    expect(queueLifecycleSpanAttributes('open-trace'))->toMatchArray([
        'langfuse.observation.level' => 'WARNING',
        'langfuse.observation.status_message' => 'ended by shutdown',
    ]);
});

it('ends and flushes at terminate a trace started after a manual shutdown', function () {
    $langfuse = $this->app->make(LangfuseClientInterface::class);
    $langfuse->trace(new TraceBody(name: 'before-manual-shutdown'))->end();
    $langfuse->shutdown();

    $langfuse->trace(new TraceBody(name: 'after-manual-shutdown'));

    $this->app->terminate();

    expect(queueLifecycleExportedSpanNames())->toBe(['before-manual-shutdown', 'after-manual-shutdown']);
});

it('sends at terminate a score given to a handle after a manual shutdown', function () {
    $langfuse = $this->app->make(LangfuseClientInterface::class);
    $trace = $langfuse->trace(new TraceBody(name: 'scored-late'));
    $generation = $trace->generation(new GenerationBody(name: 'llm'));
    $generation->end();
    $trace->end();
    $langfuse->shutdown();

    $generation->score(new ScoreBody(name: 'relevance', value: 0.8));

    $this->app->terminate();

    expect(queueLifecycleScoreRequestCount())->toBe(1);
});

it('ends and exports at terminate a child opened through a retained handle after a manual shutdown', function () {
    $langfuse = $this->app->make(LangfuseClientInterface::class);
    $trace = $langfuse->trace(new TraceBody(name: 'retained'));
    $langfuse->shutdown();

    $trace->span(new SpanBody(name: 'late-child'));

    $this->app->terminate();

    expect(queueLifecycleExportedSpanNames())->toBe(['retained', 'late-child'])
        ->and(queueLifecycleSpanAttributes('late-child'))->toMatchArray([
            'langfuse.observation.level' => 'WARNING',
            'langfuse.observation.status_message' => 'ended by shutdown',
        ]);
});

it('flushes the scores of a score-only client when tracing is disabled', function () {
    putenv('OTEL_SDK_DISABLED=true');

    try {
        LangfuseTestState::freshConfig($this->app);

        pushCallbackJob('score-only', function (): void {
            LangfuseFacade::score(new ScoreBody(name: 'quality', traceId: 'score-only-trace', value: 1.0));
        });

        workNextDatabaseJob();

        expect(queueLifecycleScoreRequestCount())->toBe(1)
            ->and(queueLifecycleOtlpRequestCount())->toBe(0);
    } finally {
        putenv('OTEL_SDK_DISABLED');
    }
});

it('constructs no client for later jobs that do not use it, and still flushes library spans', function () {
    Queue::connection('database')->push(new TracesLangfuseJob('traced-unit'));
    workNextDatabaseJob();
    $requestsAfterTracedUnit = count(Http::recorded());

    LangfuseTestState::newUnitOfWork($this->app);
    $constructions = countLangfuseClientConstructions($this->app);

    Queue::connection('database')->push(new PlainJob());
    workNextDatabaseJob();

    expect($constructions->count)->toBe(0)
        ->and(Http::recorded())->toHaveCount($requestsAfterTracedUnit);

    LangfuseTestState::newUnitOfWork($this->app);

    pushCallbackJob('third-party', function (): void {
        app(LangfuseTracing::class)->tracer()
            ->spanBuilder('library-call')
            ->setAttribute('gen_ai.system', 'openai')
            ->startSpan()
            ->end();
    });
    workNextDatabaseJob();

    expect($constructions->count)->toBe(0)
        ->and(queueLifecycleSpanNamesPerRequest())->toBe([['traced-unit-span', 'traced-unit'], ['library-call']]);
});

it('builds nothing when an application that never used Langfuse terminates', function () {
    $clients = countLangfuseClientConstructions($this->app);
    $exporters = countLangfuseSpanExporterConstructions($this->app);

    $this->app->terminate();

    expect($clients->count)->toBe(0)
        ->and($exporters->count)->toBe(0)
        ->and(Http::recorded())->toHaveCount(0);
});

it('exports each request\'s and each job\'s spans after its own unit of work, on one tracer provider', function () {
    LangfuseFacade::trace(new TraceBody(name: 'request-one'));
    $this->app->terminate();
    LangfuseTestState::newUnitOfWork($this->app);

    LangfuseFacade::trace(new TraceBody(name: 'request-two'));
    $this->app->terminate();
    LangfuseTestState::newUnitOfWork($this->app);

    Queue::connection('database')->push(new TracesLangfuseJob('job-one'));
    Queue::connection('database')->push(new TracesLangfuseJob('job-two'));

    workNextDatabaseJob();
    LangfuseTestState::newUnitOfWork($this->app);
    workNextDatabaseJob();

    expect(queueLifecycleSpanNamesPerRequest())->toBe([
        ['request-one'],
        ['request-two'],
        ['job-one-span', 'job-one'],
        ['job-two-span', 'job-two'],
    ]);
});

it('keeps separate in-use marks for two cloned applications', function () {
    $constructions = countLangfuseClientConstructions($this->app);

    $clone = function (): Application {
        // What Octane does for each request.
        $sandbox = clone $this->app;
        $sandbox->instance('app', $sandbox);
        $sandbox->instance(Container::class, $sandbox);
        $sandbox->forgetScopedInstances();

        return $sandbox;
    };

    $first = $clone();
    $second = $clone();

    try {
        Container::setInstance($first);
        $first->make(LangfuseClientInterface::class)->trace(new TraceBody(name: 'first-sandbox'));

        Container::setInstance($second);
        $second->terminate();

        expect($constructions->count)->toBe(1)
            ->and(Http::recorded())->toHaveCount(0);

        Container::setInstance($first);
        $first->terminate();
    } finally {
        Container::setInstance($this->app);
    }

    expect(queueLifecycleExportedSpanNames())->toBe(['first-sandbox']);
});

it('constructs no client when booting with the Laravel AI integration enabled', function () {
    config(['langfuse.laravel_ai_enabled' => true]);
    LangfuseTestState::freshConfig($this->app);
    $constructions = countLangfuseClientConstructions($this->app);

    $this->app->register(LangfuseServiceProvider::class, force: true);

    expect($constructions->count)->toBe(0);
});
