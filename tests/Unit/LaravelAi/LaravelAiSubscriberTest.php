<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Collection;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Events\AgentFailed;
use Laravel\Ai\Events\AgentFailedOver;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\AgentStreamed;
use Laravel\Ai\Events\InvokingTool;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Events\StreamingAgent;
use Laravel\Ai\Events\ToolFailed;
use Laravel\Ai\Events\ToolInvoked;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\TextDelta;
use Tests\Fixtures\LaravelAi\ConversationContractTestAgent;
use Tests\Fixtures\LaravelAi\PrivateConversationTestAgent;
use Tests\Fixtures\LaravelAi\RememberingTestAgent;
use Tests\Fixtures\LaravelAi\TestAgent;
use Tests\Fixtures\LaravelAi\TestFailoverProvider;
use Tests\Fixtures\LaravelAi\TestTextProvider;
use Tests\Fixtures\LaravelAi\TestTool;
use Tests\Support\RecordedObservations;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Dto\TextPrompt;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\Enums\ObservationType;
use VirgilDotCodes\Langfuse\LaravelAi\LaravelAiSubscriber;
use VirgilDotCodes\Langfuse\Objects\LangfuseGeneration;
use VirgilDotCodes\Langfuse\Objects\LangfuseSpan;
use VirgilDotCodes\Langfuse\Objects\LangfuseTrace;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseTrace;
use VirgilDotCodes\Langfuse\Prompt\CurrentPromptRegistry;
use VirgilDotCodes\Langfuse\Testing\LangfuseFake;
use VirgilDotCodes\Langfuse\Testing\RecordedObservation;

function makeLangfuseClient(): LangfuseFake
{
    return new LangfuseFake(
        new CurrentPromptRegistry(),
        new LangfuseConfig(publicKey: 'pk', secretKey: 'sk'),
    );
}

afterEach(function () {
    Container::setInstance(null);
});

/**
 * The subscriber resolves its client from the current container on every
 * event, so the client is bound there rather than handed to it.
 */
function makeSubscriber(
    LangfuseClientInterface $client,
    ?LangfuseConfig $config = null,
    ?CurrentPromptRegistry $registry = null,
): LaravelAiSubscriber {
    $container = new Container();
    $container->instance(LangfuseClientInterface::class, $client);
    Container::setInstance($container);

    return new LaravelAiSubscriber(
        $config ?? new LangfuseConfig(publicKey: 'pk', secretKey: 'sk'),
        $registry ?? new CurrentPromptRegistry(),
    );
}

/**
 * @return array<int, array<string, mixed>>
 */
function traceBodies(LangfuseFake $fake): array
{
    return array_map(fn(LangfuseTrace $trace): array => $trace->getBody()->toArray(), $fake->traces());
}

/**
 * @return array<int, array<string, mixed>>
 */
function generationBodies(LangfuseFake $fake): array
{
    return array_map(fn(LangfuseGeneration $g): array => $g->getBody()->toArray(), $fake->generations());
}

/**
 * @return array<int, array<string, mixed>>
 */
function spanBodies(LangfuseFake $fake): array
{
    return array_map(fn(LangfuseSpan $s): array => $s->getBody()->toArray(), $fake->spans());
}

function makeAgentPrompt(string $model = 'gpt-4', ?Agent $agent = null): AgentPrompt
{
    return new AgentPrompt(
        agent: $agent ?? new TestAgent(),
        prompt: 'Tell me a joke',
        attachments: [],
        provider: new TestTextProvider(),
        model: $model,
    );
}

function makeAgentResponse(
    string $invocationId = 'inv-1',
    string $text = 'Hello world',
    ?TextUsage $usage = null,
    ?string $model = 'gpt-4',
    ?string $provider = 'openai',
): AgentResponse {
    return new AgentResponse(
        invocationId: $invocationId,
        text: $text,
        usage: $usage ?? new TextUsage(inputTokens: 10, outputTokens: 20),
        meta: new Meta(provider: $provider, model: $model),
    );
}

function runAgentInvocation(LaravelAiSubscriber $subscriber, string $invocationId): void
{
    $prompt = makeAgentPrompt();
    $subscriber->handlePromptingAgent(new PromptingAgent(invocationId: $invocationId, prompt: $prompt));
    $subscriber->handleAgentPrompted(new AgentPrompted(
        invocationId: $invocationId,
        prompt: $prompt,
        response: makeAgentResponse(invocationId: $invocationId),
    ));
}

it('creates a trace and a generation, and ends both, on agent prompt', function () {
    $fake = makeLangfuseClient();
    $subscriber = makeSubscriber($fake);
    $prompt = makeAgentPrompt();

    $subscriber->handlePromptingAgent(new PromptingAgent(invocationId: 'inv-1', prompt: $prompt));
    $subscriber->handleAgentPrompted(new AgentPrompted(
        invocationId: 'inv-1',
        prompt: $prompt,
        response: makeAgentResponse(),
    ));

    $fake->assertTraceCreated()
        ->assertTraceEnded()
        ->assertGenerationCreated()
        ->assertGenerationEnded()
        ->assertEventCount(2);
});

it('nests the generation under the root observation of the trace', function () {
    $fake = makeLangfuseClient();
    $subscriber = makeSubscriber($fake);

    runAgentInvocation($subscriber, 'inv-1');

    $trace = $fake->traces()[0];

    expect(RecordedObservations::ofType($fake, ObservationType::Generation)[0]->parentSpanId())->toBe($trace->getRootObservationId())
        ->and($fake->generations()[0]->getTraceId())->toBe($trace->getId());
});

/**
 * The usage keys the generation exports as `langfuse.observation.usage_details`.
 *
 * @return array<string, int|float>
 */
function recordedUsageDetails(LaravelAiSubscriber $subscriber, LangfuseFake $fake, TextUsage $usage): array
{
    $prompt = makeAgentPrompt();

    $subscriber->handlePromptingAgent(new PromptingAgent(invocationId: 'inv-1', prompt: $prompt));
    $subscriber->handleAgentPrompted(new AgentPrompted(
        invocationId: 'inv-1',
        prompt: $prompt,
        response: makeAgentResponse(usage: $usage),
    ));

    return $fake->generations()[0]->getBody()->usage?->usageDetails() ?? [];
}

it('captures usage data in generation', function () {
    $fake = makeLangfuseClient();

    $details = recordedUsageDetails(makeSubscriber($fake), $fake, new TextUsage(
        inputTokens: 1000,
        outputTokens: 300,
        cacheReadInputTokens: 600,
        cacheWriteInputTokens: 100,
        reasoningTokens: 120,
    ));

    expect($details)->toEqual([
        'input' => 300,
        'input_cached_tokens' => 600,
        'input_cache_creation' => 100,
        'output' => 180,
        'output_reasoning_tokens' => 120,
        'total' => 1300,
    ])->and(array_sum(array_diff_key($details, ['total' => true])))->toBe(1300);
});

it('records plain input and output when no cache or reasoning tokens are reported', function () {
    $fake = makeLangfuseClient();

    $details = recordedUsageDetails(makeSubscriber($fake), $fake, new TextUsage(12, 85));

    expect($details)->toEqual([
        'input' => 12,
        'output' => 85,
        'total' => 97,
    ])->and(array_sum(array_diff_key($details, ['total' => true])))->toBe(97);
});

it('falls back to the reported input total when cache subsets exceed it', function () {
    $fake = makeLangfuseClient();

    $details = recordedUsageDetails(makeSubscriber($fake), $fake, new TextUsage(10, 5, 8, 7));

    expect($details)->toEqual([
        'input' => 10,
        'output' => 5,
        'total' => 15,
    ])->and(array_sum(array_diff_key($details, ['total' => true])))->toBe(15);
});

it('captures model name from response meta', function () {
    $fake = makeLangfuseClient();
    $subscriber = makeSubscriber($fake);
    $prompt = makeAgentPrompt('gpt-4');

    $subscriber->handlePromptingAgent(new PromptingAgent(invocationId: 'inv-1', prompt: $prompt));
    $subscriber->handleAgentPrompted(new AgentPrompted(
        invocationId: 'inv-1',
        prompt: $prompt,
        response: makeAgentResponse(model: 'gpt-4-turbo'),
    ));

    // The generation opened with the prompt's model; the response's model updates it.
    expect(exportedGenerations($fake)[0]->attribute('langfuse.observation.model.name'))->toBe('gpt-4-turbo');
});

it('creates trace with agent class name', function () {
    $fake = makeLangfuseClient();
    $subscriber = makeSubscriber($fake);

    $subscriber->handlePromptingAgent(new PromptingAgent(invocationId: 'inv-1', prompt: makeAgentPrompt()));

    expect(traceBodies($fake)[0]['name'])->toStartWith('laravel-ai-');
});

it('creates trace with correct metadata', function () {
    $fake = makeLangfuseClient();
    $subscriber = makeSubscriber($fake);

    $subscriber->handlePromptingAgent(new PromptingAgent(
        invocationId: 'inv-1',
        prompt: makeAgentPrompt('claude-3-opus'),
    ));

    $body = traceBodies($fake)[0];

    expect($body['metadata']['model'])->toBe('claude-3-opus')
        ->and($body['metadata']['source'])->toBe('laravel-ai-auto-instrumentation');
});

it('creates and ends a span for a tool invocation', function () {
    $fake = makeLangfuseClient();
    $subscriber = makeSubscriber($fake);

    $subscriber->handlePromptingAgent(new PromptingAgent(invocationId: 'inv-1', prompt: makeAgentPrompt()));

    $agent = new TestAgent();
    $tool = new TestTool();

    $subscriber->handleInvokingTool(new InvokingTool(
        invocationId: 'inv-1',
        toolInvocationId: 'tool-inv-1',
        agent: $agent,
        tool: $tool,
        arguments: ['query' => 'test'],
    ));

    $subscriber->handleToolInvoked(new ToolInvoked(
        invocationId: 'inv-1',
        toolInvocationId: 'tool-inv-1',
        agent: $agent,
        tool: $tool,
        arguments: ['query' => 'test'],
        result: 'Tool result',
        time: 12.5,
    ));

    expect($fake->spans())->toHaveCount(1);

    $body = spanBodies($fake)[0];

    expect($body['name'])->toStartWith('tool-')
        ->and($body['input'])->toBe(['query' => 'test'])
        ->and($body['output'])->toBe('Tool result')
        ->and($body['type'])->toBe('tool')
        ->and($fake->spans()[0]->hasEnded())->toBeTrue();
});

it('ends the owned trace, so the next invocation starts a new one', function () {
    $fake = makeLangfuseClient();
    $subscriber = makeSubscriber($fake);

    runAgentInvocation($subscriber, 'inv-1');
    runAgentInvocation($subscriber, 'inv-2');

    expect($fake->traces())->toHaveCount(2)
        ->and($fake->generations())->toHaveCount(2)
        ->and($fake->traces()[0]->hasEnded())->toBeTrue()
        ->and($fake->traces()[1]->hasEnded())->toBeTrue()
        ->and($fake->generations()[0]->getTraceId())->toBe($fake->traces()[0]->getId())
        ->and($fake->generations()[1]->getTraceId())->toBe($fake->traces()[1]->getId());
});

it('resets the current trace once the owned invocation is done', function () {
    $fake = makeLangfuseClient();
    $subscriber = makeSubscriber($fake);

    $subscriber->handlePromptingAgent(new PromptingAgent(invocationId: 'inv-1', prompt: makeAgentPrompt()));

    expect($fake->currentTrace())->not->toBeInstanceOf(NullLangfuseTrace::class);

    runAgentInvocation($subscriber, 'inv-1');

    expect($fake->currentTrace())->toBeInstanceOf(NullLangfuseTrace::class);
});

it('sets current trace on langfuse client', function () {
    $fake = makeLangfuseClient();
    $subscriber = makeSubscriber($fake);

    $subscriber->handlePromptingAgent(new PromptingAgent(invocationId: 'inv-1', prompt: makeAgentPrompt()));

    expect($fake->currentTrace())->not->toBeInstanceOf(NullLangfuseTrace::class);
});

it('handles streaming events same as non-streaming', function () {
    $fake = makeLangfuseClient();
    $subscriber = makeSubscriber($fake);
    $prompt = makeAgentPrompt();

    $subscriber->handlePromptingAgent(new StreamingAgent(invocationId: 'inv-1', prompt: $prompt));
    $subscriber->handleAgentPrompted(new AgentStreamed(
        invocationId: 'inv-1',
        prompt: $prompt,
        response: new StreamedAgentResponse(
            invocationId: 'inv-1',
            events: new Collection([
                new TextDelta(id: 'delta-1', messageId: 'message-1', delta: 'Streamed response', timestamp: 1),
                new StreamEnd(id: 'end-1', reason: 'stop', usage: new TextUsage(inputTokens: 5, outputTokens: 10), timestamp: 2),
            ]),
            meta: new Meta(provider: 'openai', model: 'gpt-4'),
        ),
    ));

    $fake->assertEventCount(2);

    $body = generationBodies($fake)[0];

    expect($body['output'])->toBe('Streamed response')
        ->and($body['usage']['input'])->toBe(5)
        ->and($body['usage']['output'])->toBe(10)
        ->and($body['usage']['total'])->toBe(15);
});

it('handles tool invoked without prior invoking tool gracefully', function () {
    $fake = makeLangfuseClient();
    $subscriber = makeSubscriber($fake);

    $subscriber->handleToolInvoked(new ToolInvoked(
        invocationId: 'inv-1',
        toolInvocationId: 'tool-inv-1',
        agent: new TestAgent(),
        tool: new TestTool(),
        arguments: [],
        result: 'result',
        time: 1.0,
    ));

    expect($fake->spans())->toBeEmpty();
});

it('falls back to prompt model when response meta model is null', function () {
    $fake = makeLangfuseClient();
    $subscriber = makeSubscriber($fake);
    $prompt = makeAgentPrompt('claude-3-sonnet');

    $subscriber->handlePromptingAgent(new PromptingAgent(invocationId: 'inv-1', prompt: $prompt));
    $subscriber->handleAgentPrompted(new AgentPrompted(
        invocationId: 'inv-1',
        prompt: $prompt,
        response: makeAgentResponse(model: null),
    ));

    expect(generationBodies($fake)[0]['model'])->toBe('claude-3-sonnet');
});

it('captures prompt text as generation input', function () {
    $fake = makeLangfuseClient();
    $subscriber = makeSubscriber($fake);

    runAgentInvocation($subscriber, 'inv-1');

    expect(generationBodies($fake)[0]['input'])->toBe('Tell me a joke');
});

it('captures response text as generation output', function () {
    $fake = makeLangfuseClient();
    $subscriber = makeSubscriber($fake);
    $prompt = makeAgentPrompt();

    $subscriber->handlePromptingAgent(new PromptingAgent(invocationId: 'inv-1', prompt: $prompt));
    $subscriber->handleAgentPrompted(new AgentPrompted(
        invocationId: 'inv-1',
        prompt: $prompt,
        response: makeAgentResponse(text: 'Why did the chicken cross the road?'),
    ));

    expect(generationBodies($fake)[0]['output'])->toBe('Why did the chicken cross the road?');
});

it('links the registered managed prompt to the generation and consumes it', function () {
    $fake = makeLangfuseClient();
    $registry = new CurrentPromptRegistry();
    $subscriber = makeSubscriber($fake, registry: $registry);

    $registry->set(new TextPrompt(name: 'movie-critic', version: 7, prompt: 'text'));

    runAgentInvocation($subscriber, 'inv-1');
    runAgentInvocation($subscriber, 'inv-2');

    [$first, $second] = generationBodies($fake);

    expect($first['promptName'])->toBe('movie-critic')
        ->and($first['promptVersion'])->toBe(7)
        ->and($registry->current())->toBeNull()
        ->and($second)->not->toHaveKey('promptName');
});

it('keeps the prompt captured at invocation start when a nested prompt is resolved during the run', function () {
    $fake = makeLangfuseClient();
    $registry = new CurrentPromptRegistry();
    $subscriber = makeSubscriber($fake, registry: $registry);
    $prompt = makeAgentPrompt();

    $registry->set(new TextPrompt(name: 'movie-critic', version: 7, prompt: 'text'));
    $subscriber->handlePromptingAgent(new PromptingAgent(invocationId: 'outer', prompt: $prompt));

    // A tool resolves another prompt and runs a nested agent while the outer agent is in flight.
    $registry->set(new TextPrompt(name: 'summarizer', version: 2, prompt: 'text'));
    runAgentInvocation($subscriber, 'nested');

    $subscriber->handleAgentPrompted(new AgentPrompted(
        invocationId: 'outer',
        prompt: $prompt,
        response: makeAgentResponse(invocationId: 'outer'),
    ));

    // Generations are exported as they end: the nested one first.
    [$nested, $outer] = exportedGenerations($fake);

    expect($nested->attribute('langfuse.observation.prompt.name'))->toBe('summarizer')
        ->and($nested->attribute('langfuse.observation.prompt.version'))->toBe(2)
        ->and($outer->attribute('langfuse.observation.prompt.name'))->toBe('movie-critic')
        ->and($outer->attribute('langfuse.observation.prompt.version'))->toBe(7);
});

it('does not leak a prompt from a failed invocation into the next generation', function () {
    $fake = makeLangfuseClient();
    $registry = new CurrentPromptRegistry();
    $subscriber = makeSubscriber($fake, registry: $registry);

    $registry->set(new TextPrompt(name: 'movie-critic', version: 7, prompt: 'text'));
    // The provider throws after PromptingAgent, so AgentPrompted never fires for inv-1.
    $subscriber->handlePromptingAgent(new PromptingAgent(invocationId: 'inv-1', prompt: makeAgentPrompt()));

    runAgentInvocation($subscriber, 'inv-2');

    // inv-1's generation is still open; the only one exported is inv-2's.
    [$next] = exportedGenerations($fake);

    expect($next->attribute('langfuse.observation.prompt.name'))->toBeNull()
        ->and($registry->current())->toBeNull();
});

it('sets the trace output to the agent response text', function () {
    $fake = makeLangfuseClient();
    $subscriber = makeSubscriber($fake);
    $prompt = makeAgentPrompt();

    $subscriber->handlePromptingAgent(new PromptingAgent(invocationId: 'inv-1', prompt: $prompt));
    $timestamp = $fake->traces()[0]->getBody()->timestamp;

    $subscriber->handleAgentPrompted(new AgentPrompted(
        invocationId: 'inv-1',
        prompt: $prompt,
        response: makeAgentResponse(text: 'Final answer'),
    ));

    $body = traceBodies($fake)[0];

    expect($body['output'])->toBe('Final answer')
        ->and($body['timestamp'])->toBe($timestamp)
        ->and($fake->traces()[0]->hasEnded())->toBeTrue();
});

it('does not overwrite the output of a trace it did not create', function () {
    $fake = makeLangfuseClient();
    $subscriber = makeSubscriber($fake);

    $fake->setCurrentTrace($fake->trace(new TraceBody(id: 'workflow', output: ['status' => 'ok'])));

    runAgentInvocation($subscriber, 'inv-1');

    $bodies = traceBodies($fake);

    expect($bodies)->toHaveCount(1)
        ->and($bodies[0]['output'])->toBe(['status' => 'ok']);
});

it('leaves an adopted trace open for its owner', function () {
    $fake = makeLangfuseClient();
    $subscriber = makeSubscriber($fake);

    $trace = $fake->trace(new TraceBody(id: 'workflow', name: 'GET /chat'));
    $fake->setCurrentTrace($trace);

    runAgentInvocation($subscriber, 'inv-1');

    expect($trace->hasEnded())->toBeFalse()
        ->and($fake->currentTrace())->toBe($trace);
});

it('lets only the invocation that created the trace set its output', function () {
    $fake = makeLangfuseClient();
    $subscriber = makeSubscriber($fake);
    $prompt = makeAgentPrompt();

    $subscriber->handlePromptingAgent(new PromptingAgent(invocationId: 'outer', prompt: $prompt));

    // A tool runs a nested agent, which adopts the outer trace.
    $subscriber->handlePromptingAgent(new PromptingAgent(invocationId: 'nested', prompt: $prompt));
    $subscriber->handleAgentPrompted(new AgentPrompted(
        invocationId: 'nested',
        prompt: $prompt,
        response: makeAgentResponse(invocationId: 'nested', text: 'nested answer'),
    ));

    $subscriber->handleAgentPrompted(new AgentPrompted(
        invocationId: 'outer',
        prompt: $prompt,
        response: makeAgentResponse(invocationId: 'outer', text: 'outer answer'),
    ));

    $bodies = traceBodies($fake);

    expect($bodies)->toHaveCount(1)
        ->and($bodies[0]['output'])->toBe('outer answer');
});

it('sets sessionId and userId from an agent using the RemembersConversations trait', function () {
    $fake = makeLangfuseClient();
    $subscriber = makeSubscriber($fake);

    $agent = (new RememberingTestAgent())->continue('conversation-42', new GenericUser(['id' => 7]));

    $subscriber->handlePromptingAgent(new PromptingAgent(
        invocationId: 'inv-1',
        prompt: makeAgentPrompt(agent: $agent),
    ));

    $body = traceBodies($fake)[0];

    expect($body['sessionId'])->toBe('conversation-42')
        ->and($body['userId'])->toBe('7');
});

it('sets sessionId from an agent implementing the RemembersConversations contract', function () {
    $fake = makeLangfuseClient();
    $subscriber = makeSubscriber($fake);

    $subscriber->handlePromptingAgent(new PromptingAgent(
        invocationId: 'inv-1',
        prompt: makeAgentPrompt(agent: new ConversationContractTestAgent('conversation-42')),
    ));

    $body = traceBodies($fake)[0];

    expect($body['sessionId'])->toBe('conversation-42')
        ->and($body)->not->toHaveKey('userId');
});

it('tags the first turn of a new conversation from the response', function () {
    $fake = makeLangfuseClient();
    $subscriber = makeSubscriber($fake);

    $agent = (new RememberingTestAgent());
    $prompt = makeAgentPrompt(agent: $agent);

    $subscriber->handlePromptingAgent(new PromptingAgent(invocationId: 'inv-1', prompt: $prompt));

    expect(traceBodies($fake)[0])->not->toHaveKey('sessionId');

    // Laravel AI creates the conversation after generation and stamps it on the response.
    $user = new GenericUser(['id' => 7]);
    $agent->continue('conversation-new', $user);
    $response = makeAgentResponse(text: 'Hi')->withinConversation('conversation-new', $user);

    $subscriber->handleAgentPrompted(new AgentPrompted(invocationId: 'inv-1', prompt: $prompt, response: $response));

    $body = traceBodies($fake)[0];

    expect($body['sessionId'])->toBe('conversation-new')
        ->and($body['userId'])->toBe('7')
        ->and($body['output'])->toBe('Hi');
});

it('adds session and user to an adopted trace without touching its output', function () {
    $fake = makeLangfuseClient();
    $subscriber = makeSubscriber($fake);

    $fake->setCurrentTrace($fake->trace(new TraceBody(id: 'request', name: 'GET /chat')));

    $agent = (new RememberingTestAgent())->continue('conversation-42', new GenericUser(['id' => 7]));
    $prompt = makeAgentPrompt(agent: $agent);

    $subscriber->handlePromptingAgent(new PromptingAgent(invocationId: 'inv-1', prompt: $prompt));
    $subscriber->handleAgentPrompted(new AgentPrompted(invocationId: 'inv-1', prompt: $prompt, response: makeAgentResponse()));

    $body = traceBodies($fake)[0];

    expect($body['name'])->toBe('GET /chat')
        ->and($body['sessionId'])->toBe('conversation-42')
        ->and($body['userId'])->toBe('7')
        ->and($body)->not->toHaveKey('output');
});

it('leaves sessionId and userId unset for an agent without conversation state', function () {
    $fake = makeLangfuseClient();
    $subscriber = makeSubscriber($fake);

    runAgentInvocation($subscriber, 'inv-1');

    foreach (traceBodies($fake) as $body) {
        expect($body)->not->toHaveKey('sessionId')
            ->and($body)->not->toHaveKey('userId');
    }
});

it('does not send sessionId when session tracing is disabled', function () {
    $fake = makeLangfuseClient();
    $subscriber = makeSubscriber($fake, new LangfuseConfig(publicKey: 'pk', secretKey: 'sk', sessionTracingEnabled: false));

    $agent = (new RememberingTestAgent())->continue('conversation-42', new GenericUser(['id' => 7]));
    $prompt = makeAgentPrompt(agent: $agent);

    $subscriber->handlePromptingAgent(new PromptingAgent(invocationId: 'inv-1', prompt: $prompt));
    $subscriber->handleAgentPrompted(new AgentPrompted(invocationId: 'inv-1', prompt: $prompt, response: makeAgentResponse()));

    foreach (traceBodies($fake) as $body) {
        expect($body)->not->toHaveKey('sessionId')
            ->and($body['userId'])->toBe('7');
    }
});

it('does not send userId when user tracing is disabled', function () {
    $fake = makeLangfuseClient();
    $subscriber = makeSubscriber($fake, new LangfuseConfig(publicKey: 'pk', secretKey: 'sk', userTracingEnabled: false));

    $agent = (new RememberingTestAgent())->continue('conversation-42', new GenericUser(['id' => 7]));
    $prompt = makeAgentPrompt(agent: $agent);

    $subscriber->handlePromptingAgent(new PromptingAgent(invocationId: 'inv-1', prompt: $prompt));
    $subscriber->handleAgentPrompted(new AgentPrompted(invocationId: 'inv-1', prompt: $prompt, response: makeAgentResponse()));

    foreach (traceBodies($fake) as $body) {
        expect($body)->not->toHaveKey('userId')
            ->and($body['sessionId'])->toBe('conversation-42');
    }
});

it('derives the userId from Eloquent-style and plain participants', function (object $participant, string $expected) {
    $fake = makeLangfuseClient();
    $subscriber = makeSubscriber($fake);

    $subscriber->handlePromptingAgent(new PromptingAgent(
        invocationId: 'inv-1',
        prompt: makeAgentPrompt(agent: new ConversationContractTestAgent('conversation-42', $participant)),
    ));

    expect(traceBodies($fake)[0]['userId'])->toBe($expected);
})->with([
    'getKey()' => [new class () {
        public function getKey(): int
        {
            return 42;
        }
    }, '42'],
    'id property' => [(object) ['id' => 'usr_9'], 'usr_9'],
]);

it('exports the user and session on every span of the trace', function () {
    $fake = makeLangfuseClient();
    $subscriber = makeSubscriber($fake);

    $agent = (new RememberingTestAgent())->continue('conversation-42', new GenericUser(['id' => 7]));
    $prompt = makeAgentPrompt(agent: $agent);

    $subscriber->handlePromptingAgent(new PromptingAgent(invocationId: 'inv-1', prompt: $prompt));
    $subscriber->handleAgentPrompted(new AgentPrompted(invocationId: 'inv-1', prompt: $prompt, response: makeAgentResponse()));

    $generation = RecordedObservations::ofType($fake, ObservationType::Generation)[0];

    expect($generation->attribute('user.id'))->toBe('7')
        ->and($generation->attribute('session.id'))->toBe('conversation-42');
});

/**
 * An event dispatcher with the subscriber registered the way Laravel registers
 * it: the container hands back this subscriber instance for every listener.
 */
function eventsFor(LaravelAiSubscriber $subscriber): Dispatcher
{
    $container = new Container();
    $container->instance(LaravelAiSubscriber::class, $subscriber);

    $events = new Dispatcher($container);
    $events->subscribe($subscriber);

    return $events;
}

/**
 * @return array<int, RecordedObservation>
 */
function exportedGenerations(LangfuseFake $fake): array
{
    return RecordedObservations::ofType($fake, ObservationType::Generation);
}

function agentFailure(string $invocationId, AgentPrompt $prompt, string $message = 'Provider overloaded'): AgentFailed
{
    return new AgentFailed(invocationId: $invocationId, prompt: $prompt, exception: new RuntimeException($message));
}

function dispatchSuccessfulRun(Dispatcher $events, string $invocationId): void
{
    dispatchSuccessfulRunOn($events, $invocationId, makeAgentPrompt());
}

function dispatchSuccessfulRunOn(Dispatcher $events, string $invocationId, AgentPrompt $prompt): void
{
    $events->dispatch(new PromptingAgent(invocationId: $invocationId, prompt: $prompt));
    $events->dispatch(new AgentPrompted(
        invocationId: $invocationId,
        prompt: $prompt,
        response: makeAgentResponse(invocationId: $invocationId),
    ));
}

it('records an errored generation when an agent fails', function () {
    $fake = makeLangfuseClient();
    $events = eventsFor(makeSubscriber($fake));
    $prompt = makeAgentPrompt('claude-3-opus');

    $events->dispatch(new PromptingAgent(invocationId: 'inv-1', prompt: $prompt));
    $events->dispatch(agentFailure('inv-1', $prompt));

    $generations = exportedGenerations($fake);

    expect($generations)->toHaveCount(1)
        ->and($generations[0]->level())->toBe(ObservationLevel::ERROR)
        ->and($generations[0]->statusMessage())->toBe('Provider overloaded')
        ->and($generations[0]->attribute('langfuse.observation.model.name'))->toBe('claude-3-opus')
        ->and($generations[0]->input())->toBe('Tell me a joke');
});

it('records the prompt the agent started with when the run fails after middleware revised it', function () {
    $fake = makeLangfuseClient();
    $events = eventsFor(makeSubscriber($fake));

    // laravel/ai dispatches PromptingAgent with the prompt agent middleware revised,
    // but AgentFailed with the prompt the caller passed in.
    $original = makeAgentPrompt();
    $revised = $original->revise('redacted');

    $events->dispatch(new PromptingAgent(invocationId: 'inv-1', prompt: $revised));
    $events->dispatch(agentFailure('inv-1', $original));

    $generations = exportedGenerations($fake);

    expect($generations)->toHaveCount(1)
        ->and($generations[0]->level())->toBe(ObservationLevel::ERROR)
        ->and($generations[0]->input())->toBe('redacted');
});

it('records a failure raised by agent middleware before the agent started', function (bool $applicationTrace) {
    $fake = makeLangfuseClient();
    $events = eventsFor(makeSubscriber($fake));

    $trace = $applicationTrace ? $fake->trace(new TraceBody(id: 'request', name: 'GET /chat')) : null;

    if ($trace !== null) {
        $fake->setCurrentTrace($trace);
    }

    $events->dispatch(agentFailure('inv-1', makeAgentPrompt(), 'Rate limited by middleware'));

    $generations = exportedGenerations($fake);

    expect($generations)->toHaveCount(1)
        ->and($generations[0]->level())->toBe(ObservationLevel::ERROR)
        ->and($generations[0]->statusMessage())->toBe('Rate limited by middleware')
        ->and($generations[0]->attribute('langfuse.observation.model.name'))->toBe('gpt-4');

    if ($trace !== null) {
        expect($generations[0]->traceId())->toBe($trace->getId())
            ->and($trace->hasEnded())->toBeFalse()
            ->and($fake->currentTrace())->toBe($trace);
    } else {
        expect($fake->currentTrace())->toBeInstanceOf(NullLangfuseTrace::class);
    }
})->with([
    'without an application-owned trace' => [false],
    'with an application-owned trace' => [true],
]);

it('starts the owned trace no later than the generation of a failure raised before the agent started', function () {
    $fake = makeLangfuseClient();
    $events = eventsFor(makeSubscriber($fake));

    $events->dispatch(agentFailure('inv-1', makeAgentPrompt(), 'Rate limited by middleware'));

    $spans = $fake->exported()[0]['resourceSpans'][0]['scopeSpans'][0]['spans'];
    [$roots, $children] = collect($spans)->partition(fn(array $span): bool => ! isset($span['parentSpanId']));
    $root = $roots->sole();
    $generation = $children->sole();

    expect((int) $root['startTimeUnixNano'])->toBeLessThanOrEqual((int) $generation['startTimeUnixNano'])
        ->and((int) $root['endTimeUnixNano'])->toBeGreaterThanOrEqual((int) $generation['endTimeUnixNano']);
});

it('starts a fresh trace for the next agent after a failure', function () {
    $fake = makeLangfuseClient();
    $events = eventsFor(makeSubscriber($fake));
    $prompt = makeAgentPrompt();

    $events->dispatch(new PromptingAgent(invocationId: 'inv-1', prompt: $prompt));
    $events->dispatch(agentFailure('inv-1', $prompt));

    dispatchSuccessfulRun($events, 'inv-2');

    [$failed, $succeeded] = exportedGenerations($fake);

    expect($failed->level())->toBe(ObservationLevel::ERROR)
        ->and($succeeded->level())->not->toBe(ObservationLevel::ERROR)
        ->and($succeeded->traceId())->not->toBe($failed->traceId());
});

it('marks a failed tool invocation as an error', function () {
    $fake = makeLangfuseClient();
    $events = eventsFor(makeSubscriber($fake));
    $agent = new TestAgent();
    $tool = new TestTool();

    $events->dispatch(new PromptingAgent(invocationId: 'inv-1', prompt: makeAgentPrompt(agent: $agent)));
    $events->dispatch(new InvokingTool(
        invocationId: 'inv-1',
        toolInvocationId: 'tool-1',
        agent: $agent,
        tool: $tool,
        arguments: ['query' => 'test'],
    ));
    $events->dispatch(new ToolFailed(
        invocationId: 'inv-1',
        toolInvocationId: 'tool-1',
        agent: $agent,
        tool: $tool,
        arguments: ['query' => 'test'],
        exception: new RuntimeException('Search index offline'),
        time: 3.2,
    ));

    $tools = RecordedObservations::ofType($fake, ObservationType::Tool);

    expect($tools)->toHaveCount(1)
        ->and($tools[0]->level())->toBe(ObservationLevel::ERROR)
        ->and($tools[0]->statusMessage())->toBe('Search index offline');
});

test('a failed tool followed by a failed agent records each observation once', function () {
    $fake = makeLangfuseClient();
    $events = eventsFor(makeSubscriber($fake));
    $agent = new TestAgent();
    $tool = new TestTool();
    $prompt = makeAgentPrompt(agent: $agent);

    $events->dispatch(new PromptingAgent(invocationId: 'inv-1', prompt: $prompt));
    $events->dispatch(new InvokingTool(
        invocationId: 'inv-1',
        toolInvocationId: 'tool-1',
        agent: $agent,
        tool: $tool,
        arguments: [],
    ));
    $events->dispatch(new ToolFailed(
        invocationId: 'inv-1',
        toolInvocationId: 'tool-1',
        agent: $agent,
        tool: $tool,
        arguments: [],
        exception: new RuntimeException('Search index offline'),
        time: 3.2,
    ));
    $events->dispatch(agentFailure('inv-1', $prompt, 'Search index offline'));

    $observations = $fake->observations();

    expect($observations)->toHaveCount(3)
        ->and(RecordedObservations::ofType($fake, ObservationType::Tool))->toHaveCount(1)
        ->and(exportedGenerations($fake))->toHaveCount(1)
        ->and(array_values(array_filter($observations, fn(RecordedObservation $o): bool => $o->isRoot())))->toHaveCount(1);
});

it('leaves an adopted trace open when its agent fails', function () {
    $fake = makeLangfuseClient();
    $events = eventsFor(makeSubscriber($fake));
    $prompt = makeAgentPrompt();

    $trace = $fake->trace(new TraceBody(id: 'workflow', name: 'GET /chat'));
    $fake->setCurrentTrace($trace);

    $events->dispatch(new PromptingAgent(invocationId: 'inv-1', prompt: $prompt));
    $events->dispatch(agentFailure('inv-1', $prompt));

    $generations = exportedGenerations($fake);

    expect($generations)->toHaveCount(1)
        ->and($generations[0]->level())->toBe(ObservationLevel::ERROR)
        ->and($generations[0]->traceId())->toBe($trace->getId())
        ->and($trace->hasEnded())->toBeFalse()
        ->and($fake->currentTrace())->toBe($trace);
});

test('a failure before the agent starts consumes the pending prompt', function () {
    $fake = makeLangfuseClient();
    $registry = new CurrentPromptRegistry();
    $events = eventsFor(makeSubscriber($fake, registry: $registry));

    $registry->set(new TextPrompt(name: 'movie-critic', version: 7, prompt: 'text'));

    $events->dispatch(agentFailure('inv-1', makeAgentPrompt(), 'Rate limited by middleware'));
    dispatchSuccessfulRun($events, 'inv-2');

    [$failed, $next] = exportedGenerations($fake);

    expect($failed->level())->toBe(ObservationLevel::ERROR)
        ->and($failed->attribute('langfuse.observation.prompt.name'))->toBe('movie-critic')
        ->and($failed->attribute('langfuse.observation.prompt.version'))->toBe(7)
        ->and($next->attribute('langfuse.observation.prompt.name'))->toBeNull()
        ->and($registry->current())->toBeNull();
});

function failedOver(string $invocationId, Agent $agent, string $model, string $message = 'Primary rate limited'): AgentFailedOver
{
    return new AgentFailedOver(
        invocationId: $invocationId,
        agent: $agent,
        provider: new TestFailoverProvider('primary'),
        model: $model,
        exception: new RateLimitedException($message),
    );
}

test('a failover to a successful backup records the failed attempt and the backup separately', function () {
    $fake = makeLangfuseClient();
    $events = eventsFor(makeSubscriber($fake));
    $agent = new TestAgent();
    $primary = makeAgentPrompt('primary-model', $agent)->revise('primary prompt');
    $backup = makeAgentPrompt('backup-model', $agent)->revise('backup prompt');

    // laravel/ai retries the next provider under the same invocation id.
    $events->dispatch(new PromptingAgent(invocationId: 'inv-1', prompt: $primary));
    $events->dispatch(failedOver('inv-1', $agent, 'primary-model'));
    $events->dispatch(new PromptingAgent(invocationId: 'inv-1', prompt: $backup));
    $events->dispatch(new AgentPrompted(
        invocationId: 'inv-1',
        prompt: $backup,
        response: makeAgentResponse(text: 'Backup answer', model: 'backup-model'),
    ));

    $generations = exportedGenerations($fake);

    expect($generations)->toHaveCount(2);

    [$failed, $succeeded] = $generations;

    expect($failed->level())->toBe(ObservationLevel::ERROR)
        ->and($failed->statusMessage())->toBe('Primary rate limited')
        ->and($failed->attribute('langfuse.observation.model.name'))->toBe('primary-model')
        ->and($failed->input())->toBe('primary prompt')
        ->and($succeeded->level())->not->toBe(ObservationLevel::ERROR)
        ->and($succeeded->attribute('langfuse.observation.model.name'))->toBe('backup-model')
        ->and($succeeded->input())->toBe('backup prompt')
        ->and($succeeded->output())->toBe('Backup answer')
        ->and($succeeded->traceId())->toBe($failed->traceId());
});

test('a backup that fails before it starts is recorded with its own model and prompt', function () {
    $fake = makeLangfuseClient();
    $events = eventsFor(makeSubscriber($fake));
    $agent = new TestAgent();
    $primary = makeAgentPrompt('primary-model', $agent)->revise('primary prompt');
    $backup = makeAgentPrompt('backup-model', $agent)->revise('backup prompt');

    // The primary stream starts and fails; the backup's middleware throws before
    // its StreamingAgent, so its AgentFailed is the first event of that attempt.
    $events->dispatch(new StreamingAgent(invocationId: 'inv-1', prompt: $primary));
    $events->dispatch(failedOver('inv-1', $agent, 'primary-model'));
    $events->dispatch(agentFailure('inv-1', $backup, 'Conversation history unavailable'));

    $generations = exportedGenerations($fake);

    expect($generations)->toHaveCount(2);

    [$first, $second] = $generations;

    expect($first->level())->toBe(ObservationLevel::ERROR)
        ->and($first->statusMessage())->toBe('Primary rate limited')
        ->and($first->attribute('langfuse.observation.model.name'))->toBe('primary-model')
        ->and($first->input())->toBe('primary prompt')
        ->and($second->level())->toBe(ObservationLevel::ERROR)
        ->and($second->statusMessage())->toBe('Conversation history unavailable')
        ->and($second->attribute('langfuse.observation.model.name'))->toBe('backup-model')
        ->and($second->input())->toBe('backup prompt')
        ->and($fake->currentTrace())->toBeInstanceOf(NullLangfuseTrace::class);
});

test('a failover attempt that failed before it started is still recorded', function () {
    $fake = makeLangfuseClient();
    $events = eventsFor(makeSubscriber($fake));
    $agent = new TestAgent();

    // Middleware throws a failoverable exception before the primary's PromptingAgent.
    $events->dispatch(failedOver('inv-1', $agent, 'primary-model'));
    dispatchSuccessfulRunOn($events, 'inv-1', makeAgentPrompt('backup-model', $agent));

    $generations = exportedGenerations($fake);

    expect($generations)->toHaveCount(2)
        ->and($generations[0]->level())->toBe(ObservationLevel::ERROR)
        ->and($generations[0]->attribute('langfuse.observation.model.name'))->toBe('primary-model')
        ->and($generations[1]->level())->not->toBe(ObservationLevel::ERROR)
        ->and($generations[1]->traceId())->toBe($generations[0]->traceId());
});

test('an agent failing mid-tool ends the open tool span at ERROR', function () {
    $fake = makeLangfuseClient();
    $events = eventsFor(makeSubscriber($fake));
    $agent = new TestAgent();
    $tool = new TestTool();
    $prompt = makeAgentPrompt(agent: $agent);

    $events->dispatch(new PromptingAgent(invocationId: 'inv-1', prompt: $prompt));
    $events->dispatch(new InvokingTool(
        invocationId: 'inv-1',
        toolInvocationId: 'tool-1',
        agent: $agent,
        tool: $tool,
        arguments: ['query' => 'test'],
    ));
    $events->dispatch(agentFailure('inv-1', $prompt, 'Request timed out'));

    $tools = RecordedObservations::ofType($fake, ObservationType::Tool);

    expect($tools)->toHaveCount(1)
        ->and($tools[0]->level())->toBe(ObservationLevel::ERROR)
        ->and($tools[0]->statusMessage())->toBe('Request timed out')
        ->and($fake->spans()[0]->hasEnded())->toBeTrue();
});

test('a failover ends the failed attempt\'s open tool spans at ERROR before the retry', function () {
    $fake = makeLangfuseClient();
    $events = eventsFor(makeSubscriber($fake));
    $agent = new TestAgent();
    $tool = new TestTool();

    $events->dispatch(new PromptingAgent(invocationId: 'inv-1', prompt: makeAgentPrompt('primary-model', $agent)));
    $events->dispatch(new InvokingTool(
        invocationId: 'inv-1',
        toolInvocationId: 'tool-1',
        agent: $agent,
        tool: $tool,
        arguments: ['query' => 'test'],
    ));
    $events->dispatch(failedOver('inv-1', $agent, 'primary-model', 'Provider overloaded mid-tool'));

    $tools = RecordedObservations::ofType($fake, ObservationType::Tool);

    expect($tools)->toHaveCount(1)
        ->and($tools[0]->level())->toBe(ObservationLevel::ERROR)
        ->and($tools[0]->statusMessage())->toBe('Provider overloaded mid-tool')
        ->and(exportedGenerations($fake))->toHaveCount(1);
});

test('the generation opens when the agent starts, not when it answers', function () {
    $fake = makeLangfuseClient();
    $events = eventsFor(makeSubscriber($fake));
    $prompt = makeAgentPrompt();

    $events->dispatch(new PromptingAgent(invocationId: 'inv-1', prompt: $prompt));

    $openGenerations = array_filter($fake->generations(), fn(LangfuseGeneration $g): bool => ! $g->hasEnded());
    $whileRunning = (int) (microtime(true) * 1_000_000_000);

    $events->dispatch(new AgentPrompted(invocationId: 'inv-1', prompt: $prompt, response: makeAgentResponse()));

    $generation = exportedGenerations($fake)[0]->span();

    expect($openGenerations)->toHaveCount(1)
        ->and($generation->getStartEpochNanos())->toBeLessThanOrEqual($whileRunning)
        ->and($generation->getEndEpochNanos())->toBeGreaterThanOrEqual($whileRunning);
});

test('a conversation id learned when the agent answers is set on the root and the open generation', function () {
    $fake = makeLangfuseClient();
    $events = eventsFor(makeSubscriber($fake));
    $agent = new RememberingTestAgent();
    $prompt = makeAgentPrompt(agent: $agent);

    $events->dispatch(new PromptingAgent(invocationId: 'inv-1', prompt: $prompt));

    // Laravel AI creates the conversation after generation and stamps it on the response.
    $user = new GenericUser(['id' => 7]);
    $agent->continue('conversation-new', $user);
    $response = makeAgentResponse(text: 'Hi')->withinConversation('conversation-new', $user);

    $events->dispatch(new AgentPrompted(invocationId: 'inv-1', prompt: $prompt, response: $response));

    $root = array_values(array_filter($fake->observations(), fn(RecordedObservation $o): bool => $o->isRoot()))[0];
    $generation = exportedGenerations($fake)[0];

    expect($root->attribute('session.id'))->toBe('conversation-new')
        ->and($root->attribute('user.id'))->toBe('7')
        ->and($generation->attribute('session.id'))->toBe('conversation-new')
        ->and($generation->attribute('user.id'))->toBe('7');
});

test('an agent\'s non-public conversation helpers are never called and its failure reaches the application unchanged', function (string $failurePoint) {
    $fake = makeLangfuseClient();
    $events = eventsFor(makeSubscriber($fake));
    $agent = new PrivateConversationTestAgent();
    $prompt = makeAgentPrompt(agent: $agent);
    $applicationException = new DomainException('Blocked by middleware');

    if ($failurePoint === 'after the agent started') {
        $events->dispatch(new PromptingAgent(invocationId: 'inv-1', prompt: $prompt));
    }

    // laravel/ai dispatches AgentFailed from its catch block, then rethrows.
    $thrown = null;

    try {
        try {
            throw $applicationException;
        } catch (Throwable $exception) {
            $events->dispatch(new AgentFailed(invocationId: 'inv-1', prompt: $prompt, exception: $exception));

            throw $exception;
        }
    } catch (Throwable $caught) {
        $thrown = $caught;
    }

    $root = array_values(array_filter($fake->observations(), fn(RecordedObservation $o): bool => $o->isRoot()))[0];

    expect($thrown)->toBe($applicationException)
        ->and($agent->calls)->toBe([])
        ->and($root->attribute('session.id'))->toBeNull()
        ->and(exportedGenerations($fake)[0]->level())->toBe(ObservationLevel::ERROR);
})->with([
    'before the agent started' => ['before the agent started'],
    'after the agent started' => ['after the agent started'],
]);

test('an agent\'s non-public conversation helpers are not called when it answers', function () {
    $fake = makeLangfuseClient();
    $events = eventsFor(makeSubscriber($fake));
    $agent = new PrivateConversationTestAgent();

    dispatchSuccessfulRunOn($events, 'inv-1', makeAgentPrompt(agent: $agent));

    expect($agent->calls)->toBe([])
        ->and(exportedGenerations($fake))->toHaveCount(1);
});
