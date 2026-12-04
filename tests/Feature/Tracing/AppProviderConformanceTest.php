<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProviderBuilder;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;
use Tests\Support\LangfuseTestState;
use Tests\Support\OtlpWire;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Dto\ExperimentContext;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Enums\ObservationType;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\Objects\LangfuseGeneration;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;

/*
 * The documented app-provider recipe end to end: an application with its own
 * provider and APM exporter, an HTTP server span of its own instrumentation, a
 * Langfuse generation under it and a third-party GenAI span under that.
 */

const CONFORMANCE_PROPAGATED = [
    'user.id' => 'user-42',
    'session.id' => 'session-42',
    'langfuse.experiment.id' => 'exp-7',
    'langfuse.experiment.name' => 'Prompt v3',
    'langfuse.experiment.dataset.id' => 'dataset-3',
];

const CONFORMANCE_GENERATION_SECRETS = [
    'langfuse.observation.input' => 'SECRET-PROMPT',
    'langfuse.observation.output' => 'SECRET-COMPLETION',
];

const CONFORMANCE_CHILD_SECRETS = [
    'gen_ai.input.messages' => 'SECRET-CHILD-INPUT',
    'gen_ai.output.messages' => 'SECRET-CHILD-OUTPUT',
];

beforeEach(function () {
    config([
        'langfuse.public_key' => 'pk-conformance',
        'langfuse.secret_key' => 'sk-conformance',
        'langfuse.base_url' => 'https://conformance.langfuse.com',
        'langfuse.enabled' => true,
        'langfuse.flush_at' => 100,
        'langfuse.queue' => null,
    ]);

    LangfuseTestState::freshConfig(app());

    app()->instance(LangfuseTracing::class, new LangfuseTracing(
        container: app(),
        config: app(LangfuseConfig::class),
        registerShutdown: static function (callable $shutdown): void {},
    ));

    Http::fake(['conformance.langfuse.com/*' => Http::response('', 200)]);

    $this->apm = new InMemoryExporter();

    // The recipe: the application's provider carries its APM processor and the
    // Langfuse processor, and Langfuse traces through that provider.
    $this->host = (new TracerProviderBuilder())
        ->addSpanProcessor(new SimpleSpanProcessor($this->apm))
        ->addSpanProcessor(Langfuse::spanProcessor())
        ->build();

    Langfuse::useTracerProvider($this->host);
});

/**
 * A request the application's own HTTP instrumentation traces, during which the
 * code observes a generation that calls an instrumented model client.
 */
function conformanceRequest(TracerProviderInterface $host): void
{
    $server = $host->getTracer('acme.http')->spanBuilder('GET /chat')
        ->setSpanKind(SpanKind::KIND_SERVER)
        ->setAttribute('http.request.method', 'GET')
        ->startSpan();
    $scope = $server->activate();

    try {
        Langfuse::propagateAttributes([
            'userId' => 'user-42',
            'sessionId' => 'session-42',
            'experiment' => new ExperimentContext(id: 'exp-7', name: 'Prompt v3', datasetId: 'dataset-3'),
        ], fn() => Langfuse::observe('chat', function (LangfuseGeneration $generation) use ($host): string {
            $generation->update(new GenerationBody(input: 'SECRET-PROMPT', model: 'gpt-test'));

            $host->getTracer('acme.llm')->spanBuilder('chat gpt-test')
                ->setSpanKind(SpanKind::KIND_CLIENT)
                ->setAttributes(CONFORMANCE_CHILD_SECRETS + ['gen_ai.request.model' => 'gpt-test'])
                ->startSpan()
                ->end();

            return 'SECRET-COMPLETION';
        }, ObservationType::Generation));
    } finally {
        $scope->detach();
        $server->end();
    }

    Langfuse::flush();
}

/**
 * How many times each span id was posted, across every resource and scope of
 * every request body.
 *
 * @return array<string, int>
 */
function conformancePostedCounts(): array
{
    $counts = [];

    foreach (OtlpWire::bodies() as $body) {
        foreach (OtlpWire::spansOf($body) as $span) {
            $counts[$span['spanId']] = ($counts[$span['spanId']] ?? 0) + 1;
        }
    }

    return $counts;
}

/**
 * The one span the APM received for which the predicate holds.
 *
 * @param callable(SpanDataInterface): bool $matches
 */
function conformanceApmSpan(InMemoryExporter $apm, callable $matches): SpanDataInterface
{
    $matching = array_values(array_filter($apm->getSpans(), $matches));

    if (count($matching) !== 1) {
        throw new RuntimeException(sprintf('Expected the APM to receive one matching span, found %d.', count($matching)));
    }

    return $matching[0];
}

/**
 * The server span, the generation and the third-party child, as the APM received them.
 *
 * @return array{SpanDataInterface, SpanDataInterface, SpanDataInterface}
 */
function conformanceApmSpans(InMemoryExporter $apm): array
{
    return [
        conformanceApmSpan($apm, fn(SpanDataInterface $span): bool => $span->getName() === 'GET /chat'),
        conformanceApmSpan(
            $apm,
            fn(SpanDataInterface $span): bool => $span->getAttributes()->get('langfuse.observation.type') === 'generation',
        ),
        conformanceApmSpan($apm, fn(SpanDataInterface $span): bool => $span->getName() === 'chat gpt-test'),
    ];
}

function conformanceRawBodies(): string
{
    return implode('', array_map(fn(array $body): string => json_encode($body, JSON_THROW_ON_ERROR), OtlpWire::bodies()));
}

it('sends the generation and its third-party child to Langfuse once each, masked and attributed, while the APM gets every span unmasked', function () {
    Langfuse::mask(fn(mixed $data): string => 'MASKED');

    conformanceRequest($this->host);

    [$server, $generation, $child] = conformanceApmSpans($this->apm);
    $counts = conformancePostedCounts();
    $wire = OtlpWire::spans();

    expect($counts)->not->toHaveKey($server->getSpanId())
        ->and($counts[$generation->getSpanId()] ?? 0)->toBe(1)
        ->and($counts[$child->getSpanId()] ?? 0)->toBe(1)
        ->and($child->getParentSpanId())->toBe($generation->getSpanId())
        ->and($wire[$child->getSpanId()]['parentSpanId'])->toBe($generation->getSpanId())
        ->and(conformanceRawBodies())->not->toContain('SECRET');

    foreach ([$generation, $child] as $span) {
        expect(array_intersect_key(OtlpWire::attributes($wire[$span->getSpanId()]), CONFORMANCE_PROPAGATED))
            ->toEqual(CONFORMANCE_PROPAGATED);
    }

    expect(OtlpWire::attributes($wire[$generation->getSpanId()]))
        ->toMatchArray(['langfuse.observation.input' => 'MASKED', 'langfuse.observation.output' => 'MASKED'])
        ->and(OtlpWire::attributes($wire[$child->getSpanId()]))
        ->toMatchArray(['gen_ai.input.messages' => 'MASKED', 'gen_ai.output.messages' => 'MASKED', 'gen_ai.request.model' => 'gpt-test']);

    expect($child->getAttributes()->toArray())->toMatchArray(CONFORMANCE_CHILD_SECRETS)
        ->and($generation->getAttributes()->toArray())->toMatchArray(CONFORMANCE_GENERATION_SECRETS)
        ->and($server->getAttributes()->toArray())->toMatchArray(['http.request.method' => 'GET']);
});

it('drops only the span whose mask throws from Langfuse while the APM still gets every span unmasked', function () {
    Log::spy();
    Langfuse::mask(function (mixed $data): string {
        if ($data === 'SECRET-CHILD-INPUT') {
            throw new RuntimeException('mask failed');
        }

        return 'MASKED';
    });

    conformanceRequest($this->host);

    [$server, $generation, $child] = conformanceApmSpans($this->apm);
    $counts = conformancePostedCounts();
    $wire = OtlpWire::spans();

    expect($counts)->not->toHaveKey($server->getSpanId())
        ->and($counts)->not->toHaveKey($child->getSpanId())
        ->and($counts[$generation->getSpanId()] ?? 0)->toBe(1)
        ->and(OtlpWire::attributes($wire[$generation->getSpanId()]))
        ->toMatchArray(['langfuse.observation.input' => 'MASKED', 'langfuse.observation.output' => 'MASKED'])
        ->and(conformanceRawBodies())->not->toContain('SECRET');

    expect($child->getAttributes()->toArray())->toMatchArray(CONFORMANCE_CHILD_SECRETS)
        ->and($generation->getAttributes()->toArray())->toMatchArray(CONFORMANCE_GENERATION_SECRETS)
        ->and($server->getAttributes()->toArray())->toMatchArray(['http.request.method' => 'GET'])
        ->and($this->apm->getSpans())->toHaveCount(4);

    Log::shouldHaveReceived('warning')
        ->with('Langfuse mask failed, spans dropped', Mockery::on(fn(array $context): bool => $context['dropped'] === 1));
});
