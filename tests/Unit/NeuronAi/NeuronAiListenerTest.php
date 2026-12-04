<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use NeuronAI\Agent\Agent;
use NeuronAI\Agent\AgentState;
use NeuronAI\Agent\Events\AgentStartEvent;
use NeuronAI\Agent\Observability\InferenceStart;
use NeuronAI\Agent\Observability\InferenceStop;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\Usage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Exceptions\AgentException;
use NeuronAI\Observability\ObservabilityEvent;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Providers\Gemini\Gemini;
use NeuronAI\Providers\OpenAI\OpenAI;
use NeuronAI\Providers\ProviderResponse;
use NeuronAI\RAG\Document;
use NeuronAI\Testing\FakeAIProvider;
use NeuronAI\Testing\FakeEmbeddingsProvider;
use NeuronAI\Testing\FakeVectorStore;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Workflow\Executor\ExecutionRequest;
use NeuronAI\Workflow\Observability\WorkflowEnd;
use NeuronAI\Workflow\Observability\WorkflowNodeStart;
use NeuronAI\Workflow\Observability\WorkflowStart;
use OpenTelemetry\Context\Context;
use Tests\Fixtures\NeuronAi\CannedHttpClient;
use Tests\Fixtures\NeuronAi\ChartTool;
use Tests\Fixtures\NeuronAi\DelegatingTool;
use Tests\Fixtures\NeuronAi\FailingAIProvider;
use Tests\Fixtures\NeuronAi\FailingTool;
use Tests\Fixtures\NeuronAi\FlakyStructuredAIProvider;
use Tests\Fixtures\NeuronAi\LookupTool;
use Tests\Fixtures\NeuronAi\ProbingAIProvider;
use Tests\Fixtures\NeuronAi\SearchTool;
use Tests\Fixtures\NeuronAi\TestAgent;
use Tests\Fixtures\NeuronAi\TestRag;
use Tests\Fixtures\NeuronAi\Verdict;
use Tests\Support\RecordedObservations;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Dto\TextPrompt;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\Enums\ObservationType;
use VirgilDotCodes\Langfuse\NeuronAi\NeuronAiListener;
use VirgilDotCodes\Langfuse\Objects\LangfuseGeneration;
use VirgilDotCodes\Langfuse\Objects\LangfuseSpan;
use VirgilDotCodes\Langfuse\Objects\LangfuseTrace;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseTrace;
use VirgilDotCodes\Langfuse\Prompt\CurrentPromptRegistry;
use VirgilDotCodes\Langfuse\Testing\LangfuseFake;
use VirgilDotCodes\Langfuse\Testing\RecordedObservation;

afterEach(function () {
    Container::setInstance(null);
});

/**
 * The listener resolves its client from the current container on every event,
 * so the client is bound there rather than handed to it.
 */
function makeNeuronListener(LangfuseClientInterface $client, ?CurrentPromptRegistry $registry = null): NeuronAiListener
{
    $container = new Container();
    $container->instance(LangfuseClientInterface::class, $client);
    Container::setInstance($container);

    return new NeuronAiListener($registry ?? new CurrentPromptRegistry());
}

function makeNeuronLangfuseClient(): LangfuseFake
{
    return new LangfuseFake(
        new CurrentPromptRegistry(),
        new LangfuseConfig(publicKey: 'pk', secretKey: 'sk'),
    );
}

/**
 * @return array<int, array<string, mixed>>
 */
function neuronTraceBodies(LangfuseFake $fake): array
{
    return array_map(fn(LangfuseTrace $trace): array => $trace->getBody()->toArray(), $fake->traces());
}

/**
 * @return array<int, array<string, mixed>>
 */
function neuronGenerationBodies(LangfuseFake $fake): array
{
    return array_map(fn(LangfuseGeneration $g): array => $g->getBody()->toArray(), $fake->generations());
}

/**
 * @return array<int, array<string, mixed>>
 */
function neuronSpanBodies(LangfuseFake $fake): array
{
    return array_map(fn(LangfuseSpan $s): array => $s->getBody()->toArray(), $fake->spans());
}

/**
 * A real agent answering from Neuron's fake provider, observed by the listener.
 */
function makeObservedNeuronAgent(NeuronAiListener $listener, Message ...$responses): Agent
{
    return TestAgent::make()
        ->setThreadId('neuron-test')
        ->setAiProvider(new FakeAIProvider(...$responses))
        ->subscribe(ObservabilityEvent::class, $listener);
}

function makeFailingNeuronAgent(NeuronAiListener $listener): Agent
{
    return TestAgent::make()
        ->setThreadId('neuron-test')
        ->setAiProvider(new FailingAIProvider())
        ->subscribe(ObservabilityEvent::class, $listener);
}

/**
 * The ERROR observations below the root, which a failed run also ends at ERROR.
 *
 * @return list<RecordedObservation>
 */
function neuronErrorObservations(LangfuseFake $fake): array
{
    return array_values(array_filter(
        $fake->observations(),
        fn(RecordedObservation $o): bool => ! $o->isRoot() && $o->level() === ObservationLevel::ERROR,
    ));
}

function neuronToolCallMessage(ToolCall ...$calls): ToolCallMessage
{
    return new ToolCallMessage(null, $calls);
}

/**
 * The usage of the one generation of a run answered by the given provider.
 *
 * @return array<string, mixed>
 */
function neuronUsageThrough(AIProviderInterface $provider): array
{
    $fake = makeNeuronLangfuseClient();

    TestAgent::make()
        ->setThreadId('neuron-test')
        ->setAiProvider($provider)
        ->subscribe(ObservabilityEvent::class, makeNeuronListener($fake))
        ->chat(new UserMessage('Hello'));

    return neuronGenerationBodies($fake)[0]['usage'];
}

/**
 * The usage Langfuse receives when it cannot tell the answering provider:
 * Neuron passes it with InferenceStop only since 4.1, so on 4.0 and 4.1.0 the
 * output is kept as reported and the reasoning left out, whatever the provider.
 *
 * @return array<string, mixed>
 */
function neuronUsageOfUnknownProvider(): array
{
    return [
        'input' => 40,
        'output' => 100,
        'total' => 150,
        'details' => ['input_cached_tokens' => 10],
    ];
}

function neuronReportsProvider(): bool
{
    return property_exists(InferenceStop::class, 'provider');
}

/**
 * OpenAI's chat completions adapter answering with the given usage block.
 *
 * @param array<string, mixed> $usage
 */
function openAiAnswering(array $usage): OpenAI
{
    return new OpenAI('sk-test', 'gpt-test', httpClient: new CannedHttpClient([
        'choices' => [['message' => ['role' => 'assistant', 'content' => 'Hi'], 'finish_reason' => 'stop']],
        'usage' => $usage,
    ]));
}

it('creates a trace named after the agent when the workflow starts', function () {
    $fake = makeNeuronLangfuseClient();

    makeObservedNeuronAgent(makeNeuronListener($fake), new AssistantMessage('Hi'))
        ->chat(new UserMessage('Hello'));

    $body = neuronTraceBodies($fake)[0];

    expect($fake->traces())->toHaveCount(1)
        ->and($body['name'])->toBe('neuron-ai-TestAgent')
        ->and($body['metadata']['source'])->toBe('neuron-ai-auto-instrumentation');
});

it('creates and ends a generation for each inference', function () {
    $fake = makeNeuronLangfuseClient();

    makeObservedNeuronAgent(makeNeuronListener($fake), new AssistantMessage('PHP is a programming language'))
        ->chat(new UserMessage('What is PHP?'));

    $body = neuronGenerationBodies($fake)[0];

    expect($fake->generations())->toHaveCount(1)
        ->and($fake->generations()[0]->hasEnded())->toBeTrue()
        ->and($body['name'])->toBe('inference')
        ->and($body['input'])->toBe('What is PHP?')
        ->and($body['output'])->toBe('PHP is a programming language');
});

it('records the model of the provider that answered', function () {
    $fake = makeNeuronLangfuseClient();

    makeObservedNeuronAgent(makeNeuronListener($fake), new AssistantMessage('Hi'))->chat(new UserMessage('Hello'));

    // Neuron's fake provider reports the model "fake". The generation opened
    // before the provider answered, so the model arrives as an update.
    expect(RecordedObservations::ofType($fake, ObservationType::Generation)[0]->attribute('langfuse.observation.model.name'))
        ->toBe('fake');
})->skip(
    ! neuronReportsProvider(),
    'Neuron passes the answering provider with InferenceStop since 4.1',
);

it('captures token usage in generation', function () {
    $fake = makeNeuronLangfuseClient();
    $response = new AssistantMessage('Hi there');
    $response->setUsage(new Usage(inputTokens: 10, outputTokens: 20));

    makeObservedNeuronAgent(makeNeuronListener($fake), $response)->chat(new UserMessage('Hello'));

    $body = neuronGenerationBodies($fake)[0];

    expect($body)->toHaveKey('usage')
        ->and($body['usage']['input'])->toBe(10)
        ->and($body['usage']['output'])->toBe(20)
        ->and($body['usage']['total'])->toBe(30);
});

it('splits cached input and reasoning out of the input and output an OpenAI-style provider reports', function () {
    $usage = neuronUsageThrough(openAiAnswering([
        'prompt_tokens' => 50,
        'completion_tokens' => 100,
        'prompt_tokens_details' => ['cached_tokens' => 10],
        'completion_tokens_details' => ['reasoning_tokens' => 20],
    ]));

    // OpenAI counts reasoning inside completion_tokens and cache hits inside
    // prompt_tokens: each token lands in exactly one bucket.
    expect($usage)->toEqual(neuronReportsProvider() ? [
        'input' => 40,
        'output' => 80,
        'total' => 150,
        'details' => ['input_cached_tokens' => 10, 'output_reasoning_tokens' => 20],
    ] : neuronUsageOfUnknownProvider());
});

it('keeps the output a Gemini-style provider reports apart from its reasoning', function () {
    $usage = neuronUsageThrough(new Gemini('key-test', 'gemini-test', httpClient: new CannedHttpClient([
        'candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'Hi']]], 'finishReason' => 'STOP']],
        'usageMetadata' => [
            'promptTokenCount' => 50,
            'candidatesTokenCount' => 100,
            'cachedContentTokenCount' => 10,
            'thoughtsTokenCount' => 20,
        ],
    ])));

    // Gemini reports thoughtsTokenCount apart from candidatesTokenCount.
    expect($usage)->toEqual(neuronReportsProvider() ? [
        'input' => 40,
        'output' => 100,
        'total' => 170,
        'details' => ['input_cached_tokens' => 10, 'output_reasoning_tokens' => 20],
    ] : neuronUsageOfUnknownProvider());
});

it('keeps the output as reported when the provider convention for reasoning is unknown', function () {
    $response = new AssistantMessage('Hi');
    $response->setUsage(new Usage(inputTokens: 50, outputTokens: 100, cachedInputTokens: 10, reasoningTokens: 20));

    expect(neuronUsageThrough(new FakeAIProvider($response)))->toEqual(neuronUsageOfUnknownProvider());
});

it('keeps the output whole when an OpenAI-style provider reports more reasoning than output', function () {
    $usage = neuronUsageThrough(openAiAnswering([
        'prompt_tokens' => 50,
        'completion_tokens' => 10,
        'prompt_tokens_details' => ['cached_tokens' => 10],
        'completion_tokens_details' => ['reasoning_tokens' => 20],
    ]));

    expect($usage)->toEqual([
        'input' => 40,
        'output' => 10,
        'total' => 60,
        'details' => ['input_cached_tokens' => 10],
    ]);
});

it('keeps the input whole when more cached input than input is reported', function () {
    $response = new AssistantMessage('Hi');
    $response->setUsage(new Usage(inputTokens: 10, outputTokens: 5, cachedInputTokens: 30));

    expect(neuronUsageThrough(new FakeAIProvider($response)))->toEqual([
        'input' => 10,
        'output' => 5,
        'total' => 15,
    ]);
});

it('creates and ends a span for each tool call', function () {
    $fake = makeNeuronLangfuseClient();

    makeObservedNeuronAgent(
        makeNeuronListener($fake),
        neuronToolCallMessage(new ToolCall('search', 'call_1', ['query' => 'PHP'])),
        new AssistantMessage('Done'),
    )->addTool(SearchTool::make())->chat(new UserMessage('Search for PHP'));

    $body = neuronSpanBodies($fake)[0];

    expect($fake->spans())->toHaveCount(1)
        ->and($fake->spans()[0]->hasEnded())->toBeTrue()
        ->and($body['name'])->toBe('tool-search')
        ->and($body['type'])->toBe('tool')
        ->and($body['output'])->toBe('Results for PHP');
});

it('records the content blocks of an image-only tool result instead of an empty output', function () {
    $fake = makeNeuronLangfuseClient();

    makeObservedNeuronAgent(
        makeNeuronListener($fake),
        neuronToolCallMessage(new ToolCall('chart', 'call_1')),
        new AssistantMessage('Here is the chart'),
    )->addTool(ChartTool::make())->chat(new UserMessage('Draw a chart'));

    $tools = RecordedObservations::ofType($fake, ObservationType::Tool);

    expect($tools)->toHaveCount(1)
        ->and(json_decode((string) $tools[0]->output(), true))
        ->toBe([['type' => 'image', 'source_type' => 'url', 'media_type' => 'image/png']]);
});

it('ends the tool span of an error result at ERROR and lets the run continue', function () {
    $fake = makeNeuronLangfuseClient();

    makeObservedNeuronAgent(
        makeNeuronListener($fake),
        neuronToolCallMessage(new ToolCall('lookup', 'call_1')),
        new AssistantMessage('I could not find it'),
    )->addTool(LookupTool::make())->chat(new UserMessage('Find my order'));

    $tools = RecordedObservations::ofType($fake, ObservationType::Tool);

    expect($tools)->toHaveCount(1)
        ->and($tools[0]->level())->toBe(ObservationLevel::ERROR)
        ->and($tools[0]->statusMessage())->toBe('The tool returned an error')
        ->and($tools[0]->output())->toBe('Nothing found for that order')
        ->and(neuronErrorObservations($fake))->toHaveCount(1);
});

it('keeps the text of a tool error result out of the status message, so a mask covers it', function () {
    $fake = makeNeuronLangfuseClient();
    $fake->mask(fn(mixed $value): string => '[redacted]');

    makeObservedNeuronAgent(
        makeNeuronListener($fake),
        neuronToolCallMessage(new ToolCall('lookup', 'call_1')),
        new AssistantMessage('I could not find it'),
    )->addTool(LookupTool::make())->chat(new UserMessage('Find my order'));

    $tools = RecordedObservations::ofType($fake, ObservationType::Tool);

    expect(json_encode($fake->exported(), JSON_THROW_ON_ERROR))->not->toContain('Nothing found for that order')
        ->and($tools[0]->level())->toBe(ObservationLevel::ERROR)
        ->and($tools[0]->statusMessage())->toBe('The tool returned an error');
});

it('creates and ends a span for RAG retrieval', function () {
    $fake = makeNeuronLangfuseClient();

    TestRag::make()
        ->setThreadId('neuron-test')
        ->setAiProvider(new FakeAIProvider(new AssistantMessage('Laravel is a framework')))
        ->setEmbeddingsProvider(new FakeEmbeddingsProvider())
        ->setVectorStore(new FakeVectorStore([new Document('doc1'), new Document('doc2')]))
        ->subscribe(ObservabilityEvent::class, makeNeuronListener($fake))
        ->chat(new UserMessage('What is Laravel?'));

    $body = neuronSpanBodies($fake)[0];

    expect($fake->spans())->toHaveCount(1)
        ->and($body['name'])->toBe('rag-retrieval')
        ->and($body['type'])->toBe('retriever')
        ->and($body['input'])->toBe('What is Laravel?')
        ->and($body['output'])->toBe([
            'question' => 'What is Laravel?',
            'documents' => 2,
        ]);
});

it('records the error on the trace and ends it', function () {
    $fake = makeNeuronLangfuseClient();

    expect(fn() => makeFailingNeuronAgent(makeNeuronListener($fake))->chat(new UserMessage('Hello')))
        ->toThrow(RuntimeException::class, 'Provider overloaded');

    $body = neuronTraceBodies($fake)[0];

    expect($fake->traces())->toHaveCount(1)
        ->and($body['metadata']['error'])->toBe('Provider overloaded')
        ->and($body['metadata'])->toHaveKey('error_trace')
        ->and($body['metadata']['source'])->toBe('neuron-ai-auto-instrumentation')
        ->and($fake->traces()[0]->hasEnded())->toBeTrue();
});

it('marks an unhandled workflow error as an error', function () {
    $fake = makeNeuronLangfuseClient();

    expect(fn() => makeFailingNeuronAgent(makeNeuronListener($fake))->chat(new UserMessage('Hello')))
        ->toThrow(RuntimeException::class);

    $generations = RecordedObservations::ofType($fake, ObservationType::Generation);

    expect($generations)->toHaveCount(1)
        ->and($generations[0]->level())->toBe(ObservationLevel::ERROR)
        ->and($generations[0]->statusMessage())->toBe('Provider overloaded')
        ->and($generations[0]->input())->toBe('Hello');
});

it('records an ERROR observation when structured output fails validation after its inference ended', function () {
    $fake = makeNeuronLangfuseClient();

    expect(fn() => makeObservedNeuronAgent(makeNeuronListener($fake), new AssistantMessage('not JSON'))
        ->structured(new UserMessage('Judge this'), Verdict::class, maxRetries: 0))
        ->toThrow(AgentException::class, 'The response does not contains a valid JSON Object.');

    $errors = neuronErrorObservations($fake);

    expect($errors)->toHaveCount(1)
        ->and($errors[0]->statusMessage())->toBe('The response does not contains a valid JSON Object.');
});

it('records an interrupted inference as the only ERROR observation', function () {
    $fake = makeNeuronLangfuseClient();

    expect(fn() => makeFailingNeuronAgent(makeNeuronListener($fake))->chat(new UserMessage('Hello')))
        ->toThrow(RuntimeException::class);

    $errors = neuronErrorObservations($fake);

    expect($errors)->toHaveCount(1)
        ->and($errors[0]->type())->toBe(ObservationType::Generation);
});

it('records a failed tool call as the only ERROR observation', function () {
    $fake = makeNeuronLangfuseClient();

    expect(fn() => makeObservedNeuronAgent(
        makeNeuronListener($fake),
        neuronToolCallMessage(new ToolCall('failing', 'call_1')),
        new AssistantMessage('Done'),
    )->addTool(FailingTool::make())->chat(new UserMessage('Fail')))->toThrow(RuntimeException::class);

    $errors = neuronErrorObservations($fake);

    expect($errors)->toHaveCount(1)
        ->and($errors[0]->type())->toBe(ObservationType::Tool);
});

it('reuses the current trace across workflow runs', function () {
    $fake = makeNeuronLangfuseClient();
    $trace = $fake->trace(new TraceBody(name: 'request'));
    $fake->setCurrentTrace($trace);

    makeObservedNeuronAgent(makeNeuronListener($fake), new AssistantMessage('One'))->chat(new UserMessage('Hello'));
    makeObservedNeuronAgent(makeNeuronListener($fake), new AssistantMessage('Two'))->chat(new UserMessage('Hello'));

    expect($fake->traces())->toHaveCount(1)
        ->and($fake->generations())->toHaveCount(2);
});

it('leaves an adopted trace open for its owner', function () {
    $fake = makeNeuronLangfuseClient();
    $trace = $fake->trace(new TraceBody(name: 'workflow'));
    $fake->setCurrentTrace($trace);

    makeObservedNeuronAgent(makeNeuronListener($fake), new AssistantMessage('Hi'))->chat(new UserMessage('Hello'));

    expect($trace->hasEnded())->toBeFalse()
        ->and($fake->currentTrace())->toBe($trace);
});

it('sets the trace output and ends the owned trace when the workflow ends', function () {
    $fake = makeNeuronLangfuseClient();

    makeObservedNeuronAgent(makeNeuronListener($fake), new AssistantMessage('Hi'))->chat(new UserMessage('Hello'));

    $body = neuronTraceBodies($fake)[0];

    expect($body['output'])->toBeArray()->not->toBeEmpty()
        ->and($fake->traces()[0]->hasEnded())->toBeTrue()
        ->and($fake->currentTrace())->toBeInstanceOf(NullLangfuseTrace::class);
});

it('starts a fresh trace for each owned workflow run', function () {
    $fake = makeNeuronLangfuseClient();
    $listener = makeNeuronListener($fake);

    makeObservedNeuronAgent($listener, new AssistantMessage('One'))->chat(new UserMessage('Hello'));
    makeObservedNeuronAgent($listener, new AssistantMessage('Two'))->chat(new UserMessage('Hello'));

    expect($fake->traces())->toHaveCount(2)
        ->and($fake->traces()[0]->hasEnded())->toBeTrue()
        ->and($fake->traces()[1]->hasEnded())->toBeTrue();
});

it('traces a full workflow with inference and tools', function () {
    $fake = makeNeuronLangfuseClient();
    $response = new AssistantMessage('Here is the info about PHP');
    $response->setUsage(new Usage(inputTokens: 50, outputTokens: 100));

    makeObservedNeuronAgent(
        makeNeuronListener($fake),
        neuronToolCallMessage(new ToolCall('search', 'call_1', ['query' => 'PHP'])),
        $response,
    )->addTool(SearchTool::make())->chat(new UserMessage('Search for PHP info'));

    $fake->assertTraceCreated()
        ->assertTraceEnded()
        ->assertGenerationEnded('inference')
        ->assertSpanEnded('tool-search')
        ->assertEventCount(4);
});

it('nests the inference generation under the root observation', function () {
    $fake = makeNeuronLangfuseClient();

    makeObservedNeuronAgent(makeNeuronListener($fake), new AssistantMessage('Hi'))->chat(new UserMessage('Hello'));

    expect(RecordedObservations::ofType($fake, ObservationType::Generation)[0]->parentSpanId())
        ->toBe($fake->traces()[0]->getRootObservationId());
});

it('links the registered managed prompt to the first inference generation only', function () {
    $fake = makeNeuronLangfuseClient();
    $registry = new CurrentPromptRegistry();
    $registry->set(new TextPrompt(name: 'movie-critic', version: 7, prompt: 'text'));

    makeObservedNeuronAgent(
        makeNeuronListener($fake, $registry),
        neuronToolCallMessage(new ToolCall('search', 'call_1', ['query' => 'PHP'])),
        new AssistantMessage('Done'),
    )->addTool(SearchTool::make())->chat(new UserMessage('Search for PHP'));

    $bodies = neuronGenerationBodies($fake);

    expect($bodies)->toHaveCount(2)
        ->and($bodies[0]['promptName'])->toBe('movie-critic')
        ->and($bodies[0]['promptVersion'])->toBe(7)
        ->and($bodies[1])->not->toHaveKey('promptName')
        ->and($registry->current())->toBeNull();
});

it('records two parallel calls to the same tool with the same call id as two completed spans with their own results', function () {
    $fake = makeNeuronLangfuseClient();

    makeObservedNeuronAgent(
        makeNeuronListener($fake),
        neuronToolCallMessage(
            new ToolCall('search', 'call_1', ['query' => 'PHP']),
            new ToolCall('search', 'call_1', ['query' => 'Laravel']),
        ),
        new AssistantMessage('Done'),
    )->addTool(SearchTool::make())->parallelToolCalls()->chat(new UserMessage('Search for PHP and Laravel'));

    $outputsByQuery = [];

    foreach (neuronSpanBodies($fake) as $body) {
        $outputsByQuery[$body['input']['query']] = $body['output'];
    }

    expect($fake->spans())->toHaveCount(2)
        ->and($fake->spans()[0]->hasEnded())->toBeTrue()
        ->and($fake->spans()[1]->hasEnded())->toBeTrue()
        ->and($outputsByQuery)->toEqual(['PHP' => 'Results for PHP', 'Laravel' => 'Results for Laravel']);
});

it('marks the tool span of a tool that throws as an error', function () {
    $fake = makeNeuronLangfuseClient();

    expect(fn() => makeObservedNeuronAgent(
        makeNeuronListener($fake),
        neuronToolCallMessage(new ToolCall('failing', 'call_1')),
        new AssistantMessage('Done'),
    )->addTool(FailingTool::make())->chat(new UserMessage('Fail')))->toThrow(RuntimeException::class, 'tool failed');

    $tools = RecordedObservations::ofType($fake, ObservationType::Tool);

    expect($tools)->toHaveCount(1)
        ->and($tools[0]->level())->toBe(ObservationLevel::ERROR)
        ->and($tools[0]->statusMessage())->toBe('tool failed');
});

it('keeps the result of a parallel sibling when another call in the batch throws', function () {
    $fake = makeNeuronLangfuseClient();

    // The forked batch sets the first call's result, then rethrows the second
    // call's failure before either ToolCalled is dispatched.
    expect(fn() => makeObservedNeuronAgent(
        makeNeuronListener($fake),
        neuronToolCallMessage(
            new ToolCall('search', 'call_1', ['query' => 'PHP']),
            new ToolCall('failing', 'call_2'),
        ),
        new AssistantMessage('Done'),
    )->addTool([SearchTool::make(), FailingTool::make()])->parallelToolCalls()->chat(new UserMessage('Search and fail')))
        ->toThrow(Exception::class, 'tool failed');

    $spans = [];

    foreach (RecordedObservations::ofType($fake, ObservationType::Tool) as $span) {
        $spans[$span->name()] = $span;
    }

    expect($spans)->toHaveKeys(['tool-search', 'tool-failing'])
        ->and($spans['tool-search']->output())->toBe('Results for PHP')
        ->and($spans['tool-search']->level())->toBeNull()
        ->and($spans['tool-failing']->level())->toBe(ObservationLevel::ERROR)
        ->and($spans['tool-failing']->statusMessage())->toBe('Tool failing failed with RuntimeException: tool failed');
});

it('keeps the tool span of an agent whose tool runs a nested agent', function () {
    $fake = makeNeuronLangfuseClient();
    $listener = makeNeuronListener($fake);
    $inner = TestAgent::make()
        ->setThreadId('neuron-inner')
        ->setAiProvider(new FakeAIProvider(new AssistantMessage('Inner answer')))
        ->subscribe(ObservabilityEvent::class, $listener);

    makeObservedNeuronAgent(
        $listener,
        neuronToolCallMessage(new ToolCall('delegate', 'call_1')),
        new AssistantMessage('Done'),
    )->addTool(new DelegatingTool($inner))->chat(new UserMessage('Delegate'));

    $tools = RecordedObservations::ofType($fake, ObservationType::Tool);
    $generationInputs = array_column(neuronGenerationBodies($fake), 'input');

    expect($tools)->toHaveCount(1)
        ->and($tools[0]->output())->toBe('completed tool')
        ->and($generationInputs)->toContain('Inner question')
        ->and($fake->traces())->toHaveCount(1)
        ->and($fake->traces()[0]->hasEnded())->toBeTrue();
});

/**
 * Another observer on the same agent that throws whenever a node starts. Neuron
 * reports what the run reports about itself through a guard: the observer's
 * failure becomes a WorkflowError and the run goes on.
 */
function subscribeThrowingNeuronObserver(Agent $agent): Agent
{
    return $agent->subscribe(WorkflowNodeStart::class, function (): void {
        throw new RuntimeException('observer failed');
    });
}

it('opens the generation when the inference starts', function () {
    $fake = makeNeuronLangfuseClient();
    $open = null;

    TestAgent::make()
        ->setThreadId('neuron-test')
        ->setAiProvider(new ProbingAIProvider(function () use ($fake, &$open): void {
            $open = array_map(fn(LangfuseGeneration $g): bool => ! $g->hasEnded(), $fake->generations());
        }, new AssistantMessage('Hi')))
        ->subscribe(ObservabilityEvent::class, makeNeuronListener($fake))
        ->chat(new UserMessage('Hello'));

    expect($open)->toBe([true])
        ->and($fake->generations()[0]->hasEnded())->toBeTrue();
});

it('ends a generation whose inference is retried as superseded and records the retry normally', function () {
    $fake = makeNeuronLangfuseClient();

    TestAgent::make()
        ->setThreadId('neuron-test')
        ->setAiProvider(new FlakyStructuredAIProvider(new AssistantMessage('{"verdict": "fine"}')))
        ->subscribe(ObservabilityEvent::class, makeNeuronListener($fake))
        ->structured(new UserMessage('Judge this'), Verdict::class, maxRetries: 1);

    $generations = RecordedObservations::ofType($fake, ObservationType::Generation);

    expect($generations)->toHaveCount(2)
        ->and($generations[0]->level())->toBe(ObservationLevel::WARNING)
        ->and($generations[0]->statusMessage())->toBe('superseded by a retried inference')
        ->and($generations[1]->level())->toBeNull()
        ->and($generations[1]->output())->toBe('{"verdict": "fine"}');
});

it('leaves the OpenTelemetry context unchanged between the chunks of a streamed answer', function () {
    $fake = makeNeuronLangfuseClient();
    $before = Context::getCurrent();
    $unchanged = [];

    $stream = makeObservedNeuronAgent(makeNeuronListener($fake), new AssistantMessage('A streamed answer'))
        ->stream(new UserMessage('Hello'));

    foreach ($stream as $chunk) {
        $unchanged[] = Context::getCurrent() === $before;
    }

    expect($unchanged)->not->toBeEmpty()->not->toContain(false)
        ->and(RecordedObservations::ofType($fake, ObservationType::Generation)[0]->output())->toBe('A streamed answer');
});

it('ends the spans of a healthy run normally when another observer throws', function () {
    $fake = makeNeuronLangfuseClient();

    subscribeThrowingNeuronObserver(makeObservedNeuronAgent(makeNeuronListener($fake), new AssistantMessage('Hi')))
        ->chat(new UserMessage('Hello'));

    $generations = RecordedObservations::ofType($fake, ObservationType::Generation);

    $levels = array_map(fn(RecordedObservation $o): ?ObservationLevel => $o->level(), $fake->observations());

    expect($levels)->toBe([null, null])
        ->and($generations)->toHaveCount(1)
        ->and($generations[0]->output())->toBe('Hi')
        ->and(neuronTraceBodies($fake)[0]['metadata'])->not->toHaveKey('error');
});

it('ends the run at ERROR with the genuine failure when an observer error came first', function () {
    $fake = makeNeuronLangfuseClient();

    expect(fn() => subscribeThrowingNeuronObserver(makeFailingNeuronAgent(makeNeuronListener($fake)))
        ->chat(new UserMessage('Hello')))->toThrow(RuntimeException::class, 'Provider overloaded');

    $generations = RecordedObservations::ofType($fake, ObservationType::Generation);

    expect($generations)->toHaveCount(1)
        ->and($generations[0]->level())->toBe(ObservationLevel::ERROR)
        ->and($generations[0]->statusMessage())->toBe('Provider overloaded')
        ->and(neuronTraceBodies($fake)[0]['metadata']['error'])->toBe('Provider overloaded');
});

it('ends the owned trace of a failed run at ERROR', function () {
    $fake = makeNeuronLangfuseClient();

    expect(fn() => makeFailingNeuronAgent(makeNeuronListener($fake))->chat(new UserMessage('Hello')))
        ->toThrow(RuntimeException::class);

    $root = array_values(array_filter($fake->observations(), fn(RecordedObservation $o): bool => $o->isRoot()))[0];

    expect($root->level())->toBe(ObservationLevel::ERROR)
        ->and($root->statusMessage())->toBe('Provider overloaded');
});

it('keeps the captured input of an inference that stops without a message', function () {
    $fake = makeNeuronLangfuseClient();
    $listener = makeNeuronListener($fake);

    $listener(new InferenceStart(new UserMessage('Hello')));
    $listener(new InferenceStop(false, new ProviderResponse(new AssistantMessage('Hi')), new FakeAIProvider()));

    $generations = RecordedObservations::ofType($fake, ObservationType::Generation);

    expect($generations)->toHaveCount(1)
        ->and($generations[0]->input())->toBe('Hello')
        ->and($generations[0]->output())->toBe('Hi');
});

it('ends the captured inference of a run that ends before the inference stops', function () {
    $fake = makeNeuronLangfuseClient();
    $listener = makeNeuronListener($fake);

    $listener(new WorkflowStart([]));
    $listener(new InferenceStart(new UserMessage('Hello')));
    $listener(new WorkflowEnd(new AgentState()));

    $generations = RecordedObservations::ofType($fake, ObservationType::Generation);

    expect($generations)->toHaveCount(1)
        ->and($generations[0]->level())->toBeNull()
        ->and($generations[0]->input())->toBe('Hello')
        ->and($fake->traces()[0]->hasEnded())->toBeTrue();
});

it('keeps the output of an adopted trace and adds no error to it', function () {
    $fake = makeNeuronLangfuseClient();
    $trace = $fake->trace(new TraceBody(name: 'workflow', output: 'owner output'));
    $fake->setCurrentTrace($trace);

    makeObservedNeuronAgent(makeNeuronListener($fake), new AssistantMessage('Hi'))->chat(new UserMessage('Hello'));

    expect(fn() => makeFailingNeuronAgent(makeNeuronListener($fake))->chat(new UserMessage('Hello')))
        ->toThrow(RuntimeException::class);

    expect($trace->getBody()->output)->toBe('owner output')
        ->and($trace->getBody()->metadata ?? [])->not->toHaveKey('error');
});

it('forgets an adopted trace once its workflow ends', function () {
    $fake = makeNeuronLangfuseClient();
    $listener = makeNeuronListener($fake);
    $first = $fake->trace(new TraceBody(name: 'first'));
    $second = $fake->trace(new TraceBody(name: 'second'));

    $fake->setCurrentTrace($first);
    makeObservedNeuronAgent($listener, new AssistantMessage('One'))->chat(new UserMessage('Hello'));

    $fake->setCurrentTrace($second);
    makeObservedNeuronAgent($listener, new AssistantMessage('Two'))->chat(new UserMessage('Hello'));

    $traceIds = array_map(
        fn(RecordedObservation $g): string => $g->traceId(),
        RecordedObservations::ofType($fake, ObservationType::Generation),
    );

    expect($traceIds)->toBe([$first->getId(), $second->getId()]);
});

it('keeps the bookkeeping of two nested workflows that share a run id apart', function () {
    $fake = makeNeuronLangfuseClient();
    $listener = makeNeuronListener($fake);
    $inner = TestAgent::make()
        ->setThreadId('neuron-inner')
        ->setAiProvider(new FakeAIProvider(new AssistantMessage('Inner answer')))
        ->subscribe(ObservabilityEvent::class, $listener);

    makeObservedNeuronAgent(
        $listener,
        neuronToolCallMessage(new ToolCall('delegate', 'call_1')),
        new AssistantMessage('Done'),
    )->addTool(new DelegatingTool($inner, 'order-42'))
        ->run(ExecutionRequest::start(new AgentStartEvent([new UserMessage('Delegate')]), 'order-42'));

    $tools = RecordedObservations::ofType($fake, ObservationType::Tool);

    expect($tools)->toHaveCount(1)
        ->and($tools[0]->output())->toBe('completed tool')
        ->and(RecordedObservations::ofType($fake, ObservationType::Generation))->toHaveCount(3)
        ->and($fake->traces()[0]->hasEnded())->toBeTrue();
});

it('links a prompt registered in the current scope after the listener was built', function () {
    $fake = makeNeuronLangfuseClient();
    makeNeuronListener($fake);
    // Built without a registry, the listener uses the one of the current scope.
    $listener = new NeuronAiListener();
    $registry = new CurrentPromptRegistry();
    $registry->set(new TextPrompt(name: 'movie-critic', version: 7, prompt: 'text'));
    Container::getInstance()->instance(CurrentPromptRegistry::class, $registry);

    makeObservedNeuronAgent($listener, new AssistantMessage('Hi'))->chat(new UserMessage('Hello'));

    expect(neuronGenerationBodies($fake)[0]['promptName'] ?? null)->toBe('movie-critic')
        ->and($registry->current())->toBeNull();
});
