<?php

declare(strict_types=1);

use OpenTelemetry\API\Baggage\Baggage;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\API\Trace\TraceState;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOffSampler;
use OpenTelemetry\SDK\Trace\SamplerInterface;
use OpenTelemetry\SDK\Trace\SamplingResult;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProviderBuilder;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;
use Tests\Support\LangfuseTestState;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\Tracing\LangfuseSampler;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;

/*
 * Golden trace ids for TraceIdRatioBasedSampler(0.5), computed once against
 * open-telemetry/sdk 1.18: the PHP sampler keeps a trace when the last 14 hex
 * digits of its id are at least its threshold "8" (80000000000000), so the
 * first id sits exactly on the threshold and is kept, the second sits one below
 * it and is dropped.
 */
const PROCESSOR_KEPT_TRACE_ID = '0af7651916cd43dd0080000000000000';
const PROCESSOR_DROPPED_TRACE_ID = '0af7651916cd43dd007fffffffffffff';

const PROCESSOR_PARENT_SPAN_ID = 'b7ad6b7169203331';
const PROCESSOR_APP_ROOT = 'langfuse.internal.is_app_root';

beforeEach(function () {
    config(['langfuse.enabled' => true, 'langfuse.flush_at' => 100]);

    // What reaches Langfuse; the real exporter's wire format is covered by the exporter tests.
    $this->langfuse = new InMemoryExporter();
    $this->app->instance(LangfuseTracing::SPAN_EXPORTER, $this->langfuse);

    $this->apm = new InMemoryExporter();
});

/**
 * The tracing owner rebuilt from the current config; its shutdown is not
 * registered for the end of the test process.
 */
function spanProcessorTracing(): LangfuseTracing
{
    LangfuseTestState::freshConfig(app());

    $tracing = new LangfuseTracing(
        container: app(),
        config: app(LangfuseConfig::class),
        registerShutdown: static function (callable $shutdown): void {},
    );

    app()->instance(LangfuseTracing::class, $tracing);

    return $tracing;
}

/**
 * App-provider mode: the host's provider feeds its APM and Langfuse.
 */
function spanProcessorHostMode(InMemoryExporter $apm): TracerProviderInterface
{
    $host = (new TracerProviderBuilder())
        ->addSpanProcessor(new SimpleSpanProcessor($apm))
        ->addSpanProcessor(Langfuse::spanProcessor())
        ->build();

    Langfuse::useTracerProvider($host);

    return $host;
}

/**
 * @return list<string>
 */
function spanProcessorNames(InMemoryExporter $exporter): array
{
    return array_map(fn(SpanDataInterface $span) => $span->getName(), array_values($exporter->getSpans()));
}

function spanProcessorExported(InMemoryExporter $exporter, string $name): SpanDataInterface
{
    foreach ($exporter->getSpans() as $span) {
        if ($span->getName() === $name) {
            return $span;
        }
    }

    throw new RuntimeException("No exported span named {$name}.");
}

function spanProcessorPackageSpan(string $name, ContextInterface $parent): SpanInterface
{
    return app(LangfuseTracing::class)->tracer()->spanBuilder($name)->setParent($parent)->startSpan();
}

function spanProcessorRemoteParent(string $traceId, int $flags, ?TraceState $traceState = null): ContextInterface
{
    return Span::wrap(SpanContext::createFromRemoteParent($traceId, PROCESSOR_PARENT_SPAN_ID, $flags, $traceState))
        ->storeInContext(Context::getRoot());
}

/**
 * A parent of the given kind on the given trace, as the next package span sees it.
 */
function spanProcessorParent(string $kind, string $traceId): ContextInterface
{
    $remoteSampled = spanProcessorRemoteParent($traceId, TraceFlags::SAMPLED);

    return match ($kind) {
        'remote sampled' => $remoteSampled,
        'remote unsampled' => spanProcessorRemoteParent($traceId, TraceFlags::DEFAULT),
        'local sampled host span' => (new TracerProviderBuilder())->build()
            ->getTracer('host')->spanBuilder('host')->setParent($remoteSampled)->startSpan()
            ->storeInContext(Context::getRoot()),
        'valid non-recording host span' => (new TracerProviderBuilder())->setSampler(new AlwaysOffSampler())->build()
            ->getTracer('host')->spanBuilder('host')->setParent($remoteSampled)->startSpan()
            ->storeInContext(Context::getRoot()),
    };
}

dataset('parents', ['remote sampled', 'remote unsampled', 'local sampled host span', 'valid non-recording host span']);

describe('app-provider mode', function () {
    it('keeps a plain host span out of Langfuse while the APM receives it', function () {
        $tracing = spanProcessorTracing();
        $host = spanProcessorHostMode($this->apm);

        $host->getTracer('host')->spanBuilder('GET /orders')->startSpan()->end();
        $tracing->forceFlush();

        expect(spanProcessorNames($this->apm))->toBe(['GET /orders'])
            ->and(spanProcessorNames($this->langfuse))->toBe([]);
    });

    it('exports package spans, gen_ai spans and spans of a configured scope', function () {
        config(['langfuse.tracing.export_scope_prefixes' => 'acme.llm']);
        $tracing = spanProcessorTracing();
        $host = spanProcessorHostMode($this->apm);

        $tracing->tracer()->spanBuilder('package')->startSpan()->end();

        $late = $host->getTracer('host')->spanBuilder('chat')->startSpan();
        $late->setAttribute('gen_ai.request.model', 'gpt-5');
        $late->end();

        $host->getTracer('acme.llm')->spanBuilder('exact-scope')->startSpan()->end();
        $host->getTracer('acme.llm.openai')->spanBuilder('nested-scope')->startSpan()->end();
        $tracing->forceFlush();

        expect(spanProcessorNames($this->langfuse))->toBe(['package', 'chat', 'exact-scope', 'nested-scope']);
    });

    it('does not export a near-miss scope or a known LLM library scope without gen_ai attributes', function () {
        config(['langfuse.tracing.export_scope_prefixes' => 'acme.llm']);
        $tracing = spanProcessorTracing();
        $host = spanProcessorHostMode($this->apm);

        $host->getTracer('acme.llmx')->spanBuilder('near-miss')->startSpan()->end();
        $host->getTracer('openinference.instrumentation.openai')->spanBuilder('library')->startSpan()->end();
        $tracing->forceFlush();

        expect(spanProcessorNames($this->langfuse))->toBe([])
            ->and(spanProcessorNames($this->apm))->toBe(['near-miss', 'library']);
    });

    it('marks a package span under a filtered host span as the app root', function () {
        $tracing = spanProcessorTracing();
        $host = spanProcessorHostMode($this->apm);

        $request = $host->getTracer('host')->spanBuilder('GET /chat')->startSpan();
        $outer = spanProcessorPackageSpan('outer', $request->storeInContext(Context::getRoot()));
        spanProcessorPackageSpan('inner', $outer->storeInContext(Context::getRoot()))->end();
        $outer->end();
        $request->end();
        $tracing->forceFlush();

        expect(spanProcessorExported($this->langfuse, 'outer')->getAttributes()->get(PROCESSOR_APP_ROOT))->toBeTrue()
            ->and(spanProcessorExported($this->langfuse, 'inner')->getAttributes()->has(PROCESSOR_APP_ROOT))->toBeFalse();
    });

    it('leaves the marker off when the baggage already claims this trace', function () {
        $tracing = spanProcessorTracing();
        $host = spanProcessorHostMode($this->apm);

        $request = $host->getTracer('host')->spanBuilder('GET /chat')->startSpan();
        $parent = Baggage::getBuilder()
            ->set('langfuse_trace_id', strtoupper($request->getContext()->getTraceId()))
            ->build()
            ->storeInContext($request->storeInContext(Context::getRoot()));

        spanProcessorPackageSpan('claimed', $parent)->end();
        $request->end();
        $tracing->forceFlush();

        expect(spanProcessorExported($this->langfuse, 'claimed')->getAttributes()->has(PROCESSOR_APP_ROOT))->toBeFalse();
    });

    it('marks the app root when the baggage claims a different trace', function () {
        $tracing = spanProcessorTracing();
        $host = spanProcessorHostMode($this->apm);

        $request = $host->getTracer('host')->spanBuilder('GET /chat')->startSpan();
        $parent = Baggage::getBuilder()
            ->set('langfuse_trace_id', PROCESSOR_KEPT_TRACE_ID)
            ->build()
            ->storeInContext($request->storeInContext(Context::getRoot()));

        spanProcessorPackageSpan('stale-claim', $parent)->end();
        $request->end();
        $tracing->forceFlush();

        expect(spanProcessorExported($this->langfuse, 'stale-claim')->getAttributes()->get(PROCESSOR_APP_ROOT))->toBeTrue();
    });

    it('marks the app root under a parent the host recorded but did not sample, which is never exported', function () {
        $tracing = spanProcessorTracing();
        $host = (new TracerProviderBuilder())
            ->addSpanProcessor(new SimpleSpanProcessor($this->apm))
            ->addSpanProcessor(Langfuse::spanProcessor())
            ->setSampler(new class () implements SamplerInterface {
                public function shouldSample(
                    ContextInterface $parentContext,
                    string $traceId,
                    string $spanName,
                    int $spanKind,
                    AttributesInterface $attributes,
                    array $links,
                ): SamplingResult {
                    return new SamplingResult($spanName === 'record-only' ? SamplingResult::RECORD_ONLY : SamplingResult::RECORD_AND_SAMPLE);
                }

                public function getDescription(): string
                {
                    return 'record-only by name';
                }
            })
            ->build();
        Langfuse::useTracerProvider($host);

        $recordOnly = spanProcessorPackageSpan('record-only', Context::getRoot());
        spanProcessorPackageSpan('sampled child', $recordOnly->storeInContext(Context::getRoot()))->end();
        $recordOnly->end();
        $tracing->forceFlush();

        expect(spanProcessorNames($this->langfuse))->toBe(['sampled child'])
            ->and(spanProcessorExported($this->langfuse, 'sampled child')->getAttributes()->get(PROCESSOR_APP_ROOT))->toBeTrue();
    });
});

describe('package-owned provider', function () {
    it('decides a root span by its trace id', function (string $traceId, int $decision) {
        $result = (new LangfuseSampler(0.5))->shouldSample(Context::getRoot(), $traceId, 'root', 0, Attributes::create([]), []);

        expect($result->getDecision())->toBe($decision);
    })->with([
        'kept id' => [PROCESSOR_KEPT_TRACE_ID, SamplingResult::RECORD_AND_SAMPLE],
        'dropped id' => [PROCESSOR_DROPPED_TRACE_ID, SamplingResult::DROP],
    ]);

    it('decides by trace id whatever the parent says', function (string $parent, string $traceId, bool $kept) {
        config(['langfuse.tracing.sample_rate' => 0.5]);
        spanProcessorTracing();

        $span = spanProcessorPackageSpan('child', spanProcessorParent($parent, $traceId));

        expect($span->getContext()->getTraceId())->toBe($traceId)
            ->and($span->getContext()->isSampled())->toBe($kept)
            ->and($span->isRecording())->toBe($kept);
    })->with('parents')->with([
        'kept id' => [PROCESSOR_KEPT_TRACE_ID, true],
        'dropped id' => [PROCESSOR_DROPPED_TRACE_ID, false],
    ]);

    it('keeps every trace at rate 1 and none at rate 0', function (string $parent, float $rate, bool $kept) {
        config(['langfuse.tracing.sample_rate' => $rate]);
        spanProcessorTracing();

        foreach ([PROCESSOR_KEPT_TRACE_ID, PROCESSOR_DROPPED_TRACE_ID] as $traceId) {
            expect(spanProcessorPackageSpan('child', spanProcessorParent($parent, $traceId))->getContext()->isSampled())
                ->toBe($kept);
        }
    })->with('parents')->with([
        'rate 1' => [1.0, true],
        'rate 0' => [0.0, false],
    ]);

    it('keeps the incoming tracestate on a sampled span', function () {
        config(['langfuse.tracing.sample_rate' => 0.5]);
        spanProcessorTracing();

        $parent = spanProcessorRemoteParent(PROCESSOR_KEPT_TRACE_ID, TraceFlags::SAMPLED, new TraceState('vendor=abc,other=1'));
        $span = spanProcessorPackageSpan('child', $parent);

        expect($span->getContext()->isSampled())->toBeTrue()
            ->and((string) $span->getContext()->getTraceState())->toBe('vendor=abc,other=1');
    });

    it('marks a package span as the app root under a gen_ai span of another provider, which Langfuse never receives', function () {
        $tracing = spanProcessorTracing();
        $host = (new TracerProviderBuilder())->addSpanProcessor(new SimpleSpanProcessor($this->apm))->build();

        $chat = $host->getTracer('acme.llm')->spanBuilder('chat model')->startSpan();
        $chat->setAttribute('gen_ai.request.model', 'model-a');
        spanProcessorPackageSpan('package', $chat->storeInContext(Context::getRoot()))->end();
        $chat->end();
        $tracing->forceFlush();

        expect(spanProcessorNames($this->langfuse))->toBe(['package'])
            ->and(spanProcessorExported($this->langfuse, 'package')->getAttributes()->get(PROCESSOR_APP_ROOT))->toBeTrue();
    });

    it('keeps the child of a kept package span', function () {
        config(['langfuse.tracing.sample_rate' => 0.5]);
        $tracing = spanProcessorTracing();

        $parent = spanProcessorPackageSpan('parent', spanProcessorRemoteParent(PROCESSOR_KEPT_TRACE_ID, TraceFlags::SAMPLED));
        spanProcessorPackageSpan('child', $parent->storeInContext(Context::getRoot()))->end();
        $parent->end();
        $tracing->forceFlush();

        expect(spanProcessorNames($this->langfuse))->toBe(['child', 'parent']);
    });
});
