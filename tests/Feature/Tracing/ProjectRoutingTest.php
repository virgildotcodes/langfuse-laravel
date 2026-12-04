<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use OpenTelemetry\SDK\Trace\ReadWriteSpanInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\SpanProcessorInterface;
use OpenTelemetry\SDK\Trace\TracerProviderBuilder;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;
use Tests\Support\LangfuseTestState;
use Tests\Support\OtlpWire;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;
use VirgilDotCodes\Langfuse\Tracing\ProjectFrame;

const ROUTING_OTLP_PATH = '/api/public/otel/v1/traces';
const ROUTING_APP_ROOT = 'langfuse.internal.is_app_root';

/**
 * Each project on its own host.
 *
 * @var array<string, array{base_url: string, public_key: string, secret_key: string}>
 */
const ROUTING_PROJECTS = [
    'default' => ['base_url' => 'https://default.langfuse.test', 'public_key' => 'pk-default', 'secret_key' => 'sk-default'],
    'a' => ['base_url' => 'https://a.langfuse.test', 'public_key' => 'pk-a', 'secret_key' => 'sk-a'],
    'b' => ['base_url' => 'https://b.langfuse.test', 'public_key' => 'pk-b', 'secret_key' => 'sk-b'],
];

/**
 * Every project on one host, told apart by its keys alone.
 *
 * @var array<string, array{base_url: string, public_key: string, secret_key: string}>
 */
const ROUTING_SHARED_HOST_PROJECTS = [
    'default' => ['base_url' => 'https://shared.langfuse.test', 'public_key' => 'pk-default', 'secret_key' => 'sk-default'],
    'a' => ['base_url' => 'https://shared.langfuse.test', 'public_key' => 'pk-a', 'secret_key' => 'sk-a'],
    'b' => ['base_url' => 'https://shared.langfuse.test', 'public_key' => 'pk-b', 'secret_key' => 'sk-b'],
];

beforeEach(function () {
    routingConfigure(ROUTING_PROJECTS);

    // The status each Langfuse host answers with, 200 unless a test says otherwise.
    $this->statuses = [];
    Http::fake(fn(Request $request) => Http::response('', $this->statuses[parse_url($request->url(), PHP_URL_HOST)] ?? 200));

    $this->apm = new InMemoryExporter();
    $this->registrations = 0;
});

/**
 * Configures the default project from the top-level keys and the named ones
 * under `projects`.
 *
 * @param array<string, array{base_url: string, public_key: string, secret_key: string}> $projects
 */
function routingConfigure(array $projects): void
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
    ]);
}

/**
 * The tracing owner rebuilt from the current config, exporting through the
 * real exporter bindings; its shutdown registrations are only counted.
 */
function routingTracing(?Closure $exportProcessor = null): LangfuseTracing
{
    $test = test();

    LangfuseTestState::freshConfig(app());

    $tracing = new LangfuseTracing(
        container: app(),
        config: app(LangfuseConfig::class),
        registerShutdown: function (callable $shutdown) use ($test): void {
            $test->registrations++;
        },
        exportProcessor: $exportProcessor,
    );

    app()->instance(LangfuseTracing::class, $tracing);

    return $tracing;
}

/**
 * App-provider mode: the host's provider feeds its APM and Langfuse, and is
 * returned. Package-owned mode has no host provider.
 */
function routingMode(string $mode, InMemoryExporter $apm): ?TracerProviderInterface
{
    if ($mode === 'package-owned') {
        return null;
    }

    return routingHost($apm);
}

function routingHost(InMemoryExporter $apm): TracerProviderInterface
{
    $host = (new TracerProviderBuilder())
        ->addSpanProcessor(new SimpleSpanProcessor($apm))
        ->addSpanProcessor(Langfuse::spanProcessor())
        ->build();

    Langfuse::useTracerProvider($host);

    return $host;
}

/**
 * The destination namesByDestination() reports a project's spans under.
 *
 * @param array<string, array{base_url: string, public_key: string, secret_key: string}> $projects
 */
function routingDestination(string $project, array $projects = ROUTING_PROJECTS): string
{
    $settings = $projects[$project];

    return OtlpWire::destination(
        $settings['base_url'] . ROUTING_OTLP_PATH,
        'Basic ' . base64_encode($settings['public_key'] . ':' . $settings['secret_key']),
    );
}

/**
 * Runs the callback with the span active, then ends the span.
 */
function routingWithin(SpanInterface $span, ?Closure $callback = null): void
{
    $scope = $span->activate();

    try {
        $callback?->__invoke();
    } finally {
        $scope->detach();
        $span->end();
    }
}

/**
 * A model call the host's own instrumentation traces: meant for Langfuse by its
 * `gen_ai.*` attribute, started under the given context or the current one.
 *
 * @param iterable<string, string> $scopeAttributes
 */
function routingModelCall(
    TracerProviderInterface $host,
    string $name,
    ?ContextInterface $parent = null,
    iterable $scopeAttributes = [],
): SpanInterface {
    $builder = $host->getTracer('acme.llm', null, null, $scopeAttributes)->spanBuilder($name)
        ->setAttribute('gen_ai.request.model', 'gpt-test');

    return ($parent === null ? $builder : $builder->setParent($parent))->startSpan();
}

/**
 * The projects whose exporter is built from now on, in the order they are built.
 */
function routingExporterConstructions(): ArrayObject
{
    $built = new ArrayObject();

    app()->beforeResolving(LangfuseTracing::PROJECT_SPAN_EXPORTER, function (string $abstract, array $parameters) use ($built): void {
        $built[] = $parameters['project'];
    });

    return $built;
}

/**
 * The span the destination received with the given name.
 *
 * @return array<string, mixed>
 */
function routingPosted(string $name): array
{
    return OtlpWire::named($name);
}

/**
 * A pipeline that holds the spans that end until it is flushed, then hands
 * them to the exporter - or fails its flush and shutdown as told - and records
 * the cancellation each was given.
 */
function routingPipeline(SpanExporterInterface $exporter, ?string $failure = null): SpanProcessorInterface
{
    return new class ($exporter, $failure) implements SpanProcessorInterface {
        /** @var list<SpanDataInterface> */
        private array $spans = [];

        /** @var list<?CancellationInterface> */
        public array $cancellations = [];

        public function __construct(
            private readonly SpanExporterInterface $exporter,
            private readonly ?string $failure,
        ) {}

        public function onStart(ReadWriteSpanInterface $span, ContextInterface $parentContext): void {}

        public function onEnd(ReadableSpanInterface $span): void
        {
            $this->spans[] = $span->toSpanData();
        }

        public function forceFlush(?CancellationInterface $cancellation = null): bool
        {
            $this->cancellations[] = $cancellation;

            return match ($this->failure) {
                'returns false' => false,
                'throws' => throw new RuntimeException('Pipeline flush failed.'),
                default => $this->export(),
            };
        }

        public function shutdown(?CancellationInterface $cancellation = null): bool
        {
            return $this->forceFlush($cancellation);
        }

        private function export(): bool
        {
            $spans = $this->spans;
            $this->spans = [];

            return $this->exporter->export($spans)->await();
        }
    };
}

/**
 * A cancellation nothing ever cancels, to see that it is handed on.
 */
function routingCancellation(): CancellationInterface
{
    return new class () implements CancellationInterface {
        public function subscribe(Closure $callback): string
        {
            return 'never';
        }

        public function unsubscribe(string $id): void {}
    };
}

/**
 * The warnings logged for a pipeline that threw: one per throw, naming the
 * project and the message.
 */
function routingAssertPipelineWarnings(int $times): void
{
    if ($times === 0) {
        Log::shouldNotHaveReceived('warning');

        return;
    }

    Log::shouldHaveReceived('warning')->times($times)->with('Langfuse span pipeline error', [
        'project' => 'a',
        'message' => 'Pipeline flush failed.',
    ]);
}

dataset('provider modes', ['package-owned', 'app-provider']);

dataset('project layouts', [
    'separate hosts' => [ROUTING_PROJECTS],
    'one host' => [ROUTING_SHARED_HOST_PROJECTS],
]);

it('sends each project tracer\'s spans to that project alone', function (string $mode, array $projects) {
    routingConfigure($projects);
    $tracing = routingTracing();
    routingMode($mode, $this->apm);

    $tracing->tracer('a')->spanBuilder('a-work')->startSpan()->end();
    $tracing->tracer('b')->spanBuilder('b-work')->startSpan()->end();
    $tracing->forceFlush();

    expect(OtlpWire::namesByDestination())->toEqual([
        routingDestination('a', $projects) => ['a-work'],
        routingDestination('b', $projects) => ['b-work'],
    ]);
})->with('provider modes')->with('project layouts');

it('traces every project through one package-owned provider', function () {
    $tracing = routingTracing();

    $tracing->tracer('a')->spanBuilder('a-work')->startSpan()->end();
    $tracing->tracer('b')->spanBuilder('b-work')->startSpan()->end();
    $tracing->tracer()->spanBuilder('default-work')->startSpan()->end();

    expect($this->registrations)->toBe(1);
});

describe('app-provider mode', function () {
    it('sends a model call under a B span to B alone, once', function () {
        $tracing = routingTracing();
        $host = routingHost($this->apm);

        routingWithin($tracing->tracer('b')->spanBuilder('b-work')->startSpan(), function () use ($host): void {
            routingModelCall($host, 'llm-call')->end();
        });
        $tracing->forceFlush();

        expect(OtlpWire::namesByDestination())->toEqual([routingDestination('b') => ['llm-call', 'b-work']]);
    });

    it('sends a model call under a filtered host span to the project above it', function () {
        $tracing = routingTracing();
        $host = routingHost($this->apm);

        routingWithin($tracing->tracer('b')->spanBuilder('b-work')->startSpan(), function () use ($host): void {
            routingWithin($host->getTracer('acme.db')->spanBuilder('query')->startSpan(), function () use ($host): void {
                routingModelCall($host, 'llm-call')->end();
            });
        });
        $tracing->forceFlush();

        expect(OtlpWire::namesByDestination())->toEqual([routingDestination('b') => ['llm-call', 'b-work']]);
    });

    it('sends a child that ends after its B parent to B', function () {
        $tracing = routingTracing();
        $host = routingHost($this->apm);

        $parent = $tracing->tracer('b')->spanBuilder('b-work')->startSpan();
        $child = routingModelCall($host, 'llm-call', $parent->storeInContext(Context::getRoot()));
        $parent->end();
        $child->end();
        $tracing->forceFlush();

        expect(OtlpWire::namesByDestination())->toEqual([routingDestination('b') => ['b-work', 'llm-call']]);
    });

    it('sends a child started from a saved B parent to B while an A span is active', function () {
        $tracing = routingTracing();
        $host = routingHost($this->apm);

        $parent = $tracing->tracer('b')->spanBuilder('b-work')->startSpan();
        $saved = $parent->storeInContext(Context::getRoot());

        routingWithin($tracing->tracer('a')->spanBuilder('a-work')->startSpan(), function () use ($host, $saved): void {
            routingModelCall($host, 'llm-call', $saved)->end();
        });
        $parent->end();
        $tracing->forceFlush();

        expect(OtlpWire::namesByDestination())->toEqual([
            routingDestination('a') => ['a-work'],
            routingDestination('b') => ['llm-call', 'b-work'],
        ]);
    });

    it('sends a host span that turns into a model call before it ends to its project', function () {
        $tracing = routingTracing();
        $host = routingHost($this->apm);

        routingWithin($tracing->tracer('a')->spanBuilder('a-work')->startSpan(), function () use ($host): void {
            $call = $host->getTracer('acme.http')->spanBuilder('POST /v1/chat')->startSpan();
            $call->setAttribute('gen_ai.request.model', 'gpt-test');
            $call->end();
        });
        $tracing->forceFlush();

        expect(OtlpWire::namesByDestination())->toEqual([routingDestination('a') => ['POST /v1/chat', 'a-work']]);
    });

    it('sends a model call with no Langfuse ancestor and no project frame to the default project', function () {
        $tracing = routingTracing();
        $host = routingHost($this->apm);

        routingWithin($host->getTracer('acme.http')->spanBuilder('GET /chat')->startSpan(), function () use ($host): void {
            routingModelCall($host, 'llm-call')->end();
        });
        $tracing->forceFlush();

        expect(OtlpWire::namesByDestination())->toEqual([routingDestination('default') => ['llm-call']])
            ->and(OtlpWire::attributes(routingPosted('llm-call')))->toHaveKey(ROUTING_APP_ROOT, true);
    });

    it('sends every span to the only project when none is named, as before projects', function () {
        routingConfigure(['default' => ROUTING_PROJECTS['default']]);
        $tracing = routingTracing();
        $host = routingHost($this->apm);

        routingWithin($tracing->tracer()->spanBuilder('work')->startSpan(), function () use ($host): void {
            routingModelCall($host, 'llm-call')->end();
        });
        routingModelCall($host, 'unparented-call')->end();
        $tracing->forceFlush();

        expect(OtlpWire::namesByDestination())->toEqualCanonicalizing([routingDestination('default') => ['llm-call', 'work', 'unparented-call']]);
    });

    it('sends a model call in a project frame to that project, and in a suppressed frame nowhere', function () {
        $tracing = routingTracing();
        $host = routingHost($this->apm);

        routingModelCall($host, 'framed-call', ProjectFrame::with(Context::getRoot(), 'b'))->end();
        routingModelCall($host, 'suppressed-call', ProjectFrame::with(Context::getRoot(), ProjectFrame::SUPPRESSED))->end();
        $tracing->forceFlush();

        expect(OtlpWire::namesByDestination())->toEqual([routingDestination('b') => ['framed-call']])
            ->and(array_map(fn(SpanDataInterface $span) => $span->getName(), $this->apm->getSpans()))
            ->toBe(['framed-call', 'suppressed-call']);
    });

    it('sends nothing traced for a project that is not configured, nor anything under it', function () {
        $tracing = routingTracing();
        $host = routingHost($this->apm);

        routingWithin($tracing->tracer('missing')->spanBuilder('lost-work')->startSpan(), function () use ($host): void {
            routingModelCall($host, 'llm-call')->end();
        });
        $tracing->forceFlush();

        expect(OtlpWire::requestCount())->toBe(0)
            ->and(count($this->apm->getSpans()))->toBe(2);
    });

    it('routes a library span by its ancestry whatever project its scope names', function () {
        $tracing = routingTracing();
        $host = routingHost($this->apm);

        routingWithin($tracing->tracer('a')->spanBuilder('a-work')->startSpan(), function () use ($host): void {
            routingModelCall($host, 'claims-b', scopeAttributes: ['langfuse.project' => 'b'])->end();
        });
        routingModelCall($host, 'unparented-claims-b', Context::getRoot(), ['langfuse.project' => 'b'])->end();
        $tracing->forceFlush();

        expect(OtlpWire::namesByDestination())->toEqual([
            routingDestination('a') => ['claims-b', 'a-work'],
            routingDestination('default') => ['unparented-claims-b'],
        ]);
    });

    it('gives the APM every span and adds nothing to library spans or their scopes', function () {
        $tracing = routingTracing();
        $host = routingHost($this->apm);

        routingWithin($tracing->tracer('b')->spanBuilder('b-work')->startSpan(), function () use ($host): void {
            routingWithin($host->getTracer('acme.db')->spanBuilder('query')->startSpan(), function () use ($host): void {
                routingModelCall($host, 'llm-call')->end();
            });
        });
        $tracing->forceFlush();

        $library = array_values(array_filter(
            $this->apm->getSpans(),
            fn(SpanDataInterface $span) => $span->getName() !== 'b-work',
        ));

        expect(array_map(fn(SpanDataInterface $span) => $span->getName(), $this->apm->getSpans()))
            ->toBe(['llm-call', 'query', 'b-work'])
            ->and(array_map(fn(SpanDataInterface $span) => $span->getAttributes()->has('langfuse.project'), $library))
            ->toBe([false, false])
            ->and(array_map(fn(SpanDataInterface $span) => $span->getInstrumentationScope()->getAttributes()->toArray(), $library))
            ->toBe([[], []]);
    });
});

it('marks the first B span under an A span as B\'s root, building B\'s pipeline only when it ends', function (string $mode) {
    $tracing = routingTracing();
    routingMode($mode, $this->apm);
    $built = routingExporterConstructions();

    routingWithin($tracing->tracer('a')->spanBuilder('a-work')->startSpan(), function () use ($tracing, $built): void {
        $nested = $tracing->tracer('b')->spanBuilder('b-work')->startSpan();

        expect($built->getArrayCopy())->toBe([]);

        $nested->end();
    });
    $tracing->forceFlush();

    expect($built->getArrayCopy())->toBe(['b', 'a'])
        ->and(OtlpWire::namesByDestination())->toEqual([
            routingDestination('a') => ['a-work'],
            routingDestination('b') => ['b-work'],
        ])
        ->and(OtlpWire::attributes(routingPosted('b-work')))->toHaveKey(ROUTING_APP_ROOT, true)
        ->and(OtlpWire::attributes(routingPosted('a-work')))->not->toHaveKey(ROUTING_APP_ROOT);
})->with('provider modes');

it('sends nothing for a B span explicitly parented to a span that goes nowhere', function (string $mode) {
    $tracing = routingTracing();
    routingMode($mode, $this->apm);

    $lost = $tracing->tracer('missing')->spanBuilder('lost-work')->startSpan();
    $tracing->tracer('b')->spanBuilder('b-work')->setParent($lost->storeInContext(Context::getRoot()))->startSpan()->end();
    $lost->end();
    $tracing->forceFlush();

    expect(OtlpWire::requestCount())->toBe(0);
})->with('provider modes');

it('keeps delivering B\'s spans when A\'s host fails', function (string $mode) {
    $this->statuses = ['a.langfuse.test' => 503];
    $tracing = routingTracing();
    routingMode($mode, $this->apm);

    $tracing->tracer('a')->spanBuilder('a-work')->startSpan()->end();
    $tracing->tracer('b')->spanBuilder('b-work')->startSpan()->end();
    $tracing->forceFlush();

    expect(OtlpWire::namesByDestination())->toEqual([
        routingDestination('a') => ['a-work'],
        routingDestination('b') => ['b-work'],
    ]);
})->with('provider modes');

it('still flushes B when flushing A fails or throws, and returns false', function (string $failure) {
    $pipelines = [];
    $tracing = routingTracing(function (SpanExporterInterface $exporter, string $project) use (&$pipelines, $failure): SpanProcessorInterface {
        return $pipelines[$project] = routingPipeline($exporter, $project === 'a' ? $failure : null);
    });
    $cancellation = routingCancellation();

    $tracing->tracer('a')->spanBuilder('a-work')->startSpan()->end();
    $tracing->tracer('b')->spanBuilder('b-work')->startSpan()->end();

    Log::spy();
    $flush = fn(): bool => $tracing->spanProcessor()->forceFlush($cancellation);

    expect($flush())->toBeFalse()
        ->and(OtlpWire::namesByDestination())->toEqual([routingDestination('b') => ['b-work']])
        ->and($pipelines['b']->cancellations)->toBe([$cancellation]);

    routingAssertPipelineWarnings($failure === 'throws' ? 1 : 0);
})->with(['returns false', 'throws']);

it('reports false when flushing one project whose pipeline fails or throws', function (string $failure) {
    $tracing = routingTracing(
        fn(SpanExporterInterface $exporter, string $project): SpanProcessorInterface => routingPipeline($exporter, $project === 'a' ? $failure : null),
    );

    $tracing->tracer('a')->spanBuilder('a-work')->startSpan()->end();

    Log::spy();

    expect($tracing->forceFlush('a'))->toBeFalse();

    routingAssertPipelineWarnings($failure === 'throws' ? 1 : 0);
})->with(['returns false', 'throws']);

it('still shuts B down when shutting A down fails or throws, and returns false', function (string $failure) {
    $pipelines = [];
    $tracing = routingTracing(function (SpanExporterInterface $exporter, string $project) use (&$pipelines, $failure): SpanProcessorInterface {
        return $pipelines[$project] = routingPipeline($exporter, $project === 'a' ? $failure : null);
    });
    $cancellation = routingCancellation();

    $tracing->tracer('a')->spanBuilder('a-work')->startSpan()->end();
    $tracing->tracer('b')->spanBuilder('b-work')->startSpan()->end();

    Log::spy();
    $shutdown = fn(): bool => $tracing->spanProcessor()->shutdown($cancellation);

    expect($shutdown())->toBeFalse()
        ->and(OtlpWire::namesByDestination())->toEqual([routingDestination('b') => ['b-work']])
        ->and($pipelines['b']->cancellations)->toBe([$cancellation]);

    routingAssertPipelineWarnings($failure === 'throws' ? 1 : 0);
})->with(['returns false', 'throws']);

it('flushes one project\'s spans and leaves the others buffered', function () {
    $tracing = routingTracing();

    $tracing->tracer('a')->spanBuilder('a-work')->startSpan()->end();
    $tracing->tracer('b')->spanBuilder('b-work')->startSpan()->end();

    expect($tracing->forceFlush('b'))->toBeTrue()
        ->and(OtlpWire::namesByDestination())->toEqual([routingDestination('b') => ['b-work']]);

    $tracing->forceFlush();

    expect(OtlpWire::namesByDestination())->toEqual([
        routingDestination('a') => ['a-work'],
        routingDestination('b') => ['b-work'],
    ]);
});

it('builds no exporter for a project nothing is sent to', function () {
    $tracing = routingTracing();
    $built = routingExporterConstructions();

    $tracing->tracer('a')->spanBuilder('a-work')->startSpan()->end();
    $tracing->forceFlush();

    expect($built->getArrayCopy())->toBe(['a']);
});

it('builds no pipeline once the span processor is shut down', function () {
    $tracing = routingTracing();
    $built = routingExporterConstructions();

    $tracing->spanProcessor()->shutdown();
    $tracing->tracer('b')->spanBuilder('b-work')->startSpan()->end();
    $tracing->forceFlush();

    expect($built->getArrayCopy())->toBe([])
        ->and(OtlpWire::requestCount())->toBe(0);
});

describe('the exporter binding', function () {
    it('gives every project the exporter bound as an instance', function () {
        $exporter = new InMemoryExporter();
        app()->instance(LangfuseTracing::SPAN_EXPORTER, $exporter);
        $tracing = routingTracing();

        $tracing->tracer('a')->spanBuilder('a-work')->startSpan()->end();
        $tracing->tracer('b')->spanBuilder('b-work')->startSpan()->end();
        $tracing->forceFlush();

        expect(array_map(fn(SpanDataInterface $span) => $span->getName(), $exporter->getSpans()))->toBe(['a-work', 'b-work'])
            ->and(OtlpWire::requestCount())->toBe(0);
    });

    it('keeps a singleton exporter binding to the default project', function () {
        app()->singleton(
            LangfuseTracing::SPAN_EXPORTER,
            fn($app) => $app->make(LangfuseTracing::PROJECT_SPAN_EXPORTER, ['project' => 'default']),
        );
        $tracing = routingTracing();

        $tracing->tracer()->spanBuilder('default-work')->startSpan()->end();
        $tracing->tracer('b')->spanBuilder('b-work')->startSpan()->end();
        $tracing->forceFlush();

        expect(OtlpWire::namesByDestination())->toEqual([
            routingDestination('default') => ['default-work'],
            routingDestination('b') => ['b-work'],
        ]);
    });

    it('records the default project\'s spans without a Laravel application', function () {
        $exporter = new InMemoryExporter();
        $tracing = LangfuseTracing::recordingTo($exporter, new LangfuseConfig(publicKey: 'pk', secretKey: 'sk'));

        $tracing->tracer()->spanBuilder('work')->startSpan()->end();

        expect(array_map(fn(SpanDataInterface $span) => $span->getName(), $exporter->getSpans()))->toBe(['work'])
            ->and($exporter->getSpans()[0]->getInstrumentationScope()->getAttributes()->toArray())
            ->toBe(['langfuse.project' => 'default']);
    });

    it('resolves the default project\'s exporter when resolved without parameters', function () {
        routingTracing();
        $recorded = new InMemoryExporter();
        $provider = (new TracerProviderBuilder())->addSpanProcessor(new SimpleSpanProcessor($recorded))->build();
        $provider->getTracer('acme.llm')->spanBuilder('llm-call')->startSpan()->end();

        app(LangfuseTracing::SPAN_EXPORTER)->export($recorded->getSpans())->await();

        expect(OtlpWire::namesByDestination())->toEqual([routingDestination('default') => ['llm-call']]);
    });
});
