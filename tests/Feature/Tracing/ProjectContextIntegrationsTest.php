<?php

declare(strict_types=1);

use Generator as PhpGenerator;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Events\AgentFailedOver;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use NeuronAI\Agent\Agent;
use NeuronAI\Agent\AgentState;
use NeuronAI\Agent\Events\AgentStartEvent;
use NeuronAI\Agent\Observability\InferenceStart;
use NeuronAI\Agent\Observability\InferenceStop;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Observability\ObservabilityEvent;
use NeuronAI\Providers\ProviderResponse;
use NeuronAI\Testing\FakeAIProvider;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Workflow\ExecutionContext;
use NeuronAI\Workflow\Executor\Ignition;
use NeuronAI\Workflow\Observability\WorkflowEnd;
use NeuronAI\Workflow\Observability\WorkflowStart;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\PrismManager;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Testing\TextResponseFake;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\ValueObjects\Usage;
use Tests\Fixtures\LaravelAi\RememberingTestAgent;
use Tests\Fixtures\LaravelAi\TestAgent as LaravelAiTestAgent;
use Tests\Fixtures\LaravelAi\TestFailoverProvider;
use Tests\Fixtures\LaravelAi\TestTextProvider;
use Tests\Fixtures\NeuronAi\SearchTool;
use Tests\Fixtures\NeuronAi\TestAgent as NeuronTestAgent;
use Tests\Support\LangfuseTestState;
use Tests\Support\OtlpWire;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Dto\TextPrompt;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\LangfuseServiceProvider;
use VirgilDotCodes\Langfuse\NeuronAi\NeuronAiListener;
use VirgilDotCodes\Langfuse\Objects\LangfuseGeneration;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseTrace;
use VirgilDotCodes\Langfuse\Prism\TracingProvider;
use VirgilDotCodes\Langfuse\Testing\LangfuseFake;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;

/**
 * The default project and projects `b` and `0`, each on its own host.
 *
 * @var array<string, array{base_url: string, public_key: string, secret_key: string}>
 */
const INTEGRATION_PROJECTS = [
    'default' => ['base_url' => 'https://default.langfuse.test', 'public_key' => 'pk-default', 'secret_key' => 'sk-default'],
    'b' => ['base_url' => 'https://b.langfuse.test', 'public_key' => 'pk-b', 'secret_key' => 'sk-b'],
    '0' => ['base_url' => 'https://zero.langfuse.test', 'public_key' => 'pk-zero', 'secret_key' => 'sk-zero'],
];

beforeEach(function () {
    $this->app->register(\Prism\Prism\PrismServiceProvider::class);

    $projects = INTEGRATION_PROJECTS;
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
        'langfuse.prism_enabled' => true,
        'langfuse.laravel_ai_enabled' => true,
        'langfuse.neuron_ai_enabled' => true,
    ]);

    LangfuseTestState::freshConfig($this->app);

    $provider = new LangfuseServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    $this->app->instance(LangfuseTracing::class, new LangfuseTracing(
        container: $this->app,
        config: $this->app->make(LangfuseConfig::class),
        registerShutdown: static function (callable $shutdown): void {},
    ));

    Http::fake([
        'b.langfuse.test/api/public/v2/prompts/b-prompt*' => Http::response([
            'name' => 'b-prompt', 'version' => 3, 'type' => 'text', 'prompt' => 'Hello from B',
        ]),
        'default.langfuse.test/api/public/v2/prompts/default-prompt*' => Http::response([
            'name' => 'default-prompt', 'version' => 5, 'type' => 'text', 'prompt' => 'Hello from default',
        ]),
        'zero.langfuse.test/api/public/v2/prompts/welcome*' => Http::response([
            'name' => 'welcome', 'version' => 2, 'type' => 'text', 'prompt' => 'Hello from 0',
        ]),
        '*' => Http::response('', 200),
    ]);

    $this->app->make(PrismManager::class)->extend('projects', fn() => integrationPrismProvider());
});

function integrationPrismProvider(): Provider
{
    return new class () extends Provider {
        public function text(TextRequest $request): TextResponse
        {
            return TextResponseFake::make()->withText('Hello back');
        }

        public function stream(TextRequest $request): PhpGenerator
        {
            yield new TextDeltaEvent(id: '1', timestamp: time(), delta: 'Hello ', messageId: 'msg-1');
            yield new TextDeltaEvent(id: '2', timestamp: time(), delta: 'back', messageId: 'msg-1');
            yield new StreamEndEvent(
                id: '3',
                timestamp: time(),
                finishReason: FinishReason::Stop,
                usage: new Usage(promptTokens: 1, completionTokens: 2),
            );
        }
    };
}

function integrationPrismText(string $model): void
{
    Prism::text()->using('projects', $model)->withPrompt('Hello')->asText();
}

/**
 * The spans one project received - those posted to its URL with its own
 * credentials - in the order they were posted.
 *
 * @return list<array<string, mixed>>
 */
function integrationSpansOf(string $project): array
{
    $settings = INTEGRATION_PROJECTS[$project];
    $destination = OtlpWire::destination(
        $settings['base_url'] . '/api/public/otel/v1/traces',
        'Basic ' . base64_encode($settings['public_key'] . ':' . $settings['secret_key']),
    );
    $spans = [];

    foreach (Http::recorded() as [$request]) {
        /** @var ClientRequest $request */
        if (OtlpWire::destination($request->url(), $request->header('Authorization')[0] ?? '') !== $destination) {
            continue;
        }

        foreach (OtlpWire::spansOf(json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR)) as $span) {
            $spans[] = $span;
        }
    }

    return $spans;
}

/**
 * @return list<string>
 */
function integrationNamesOf(string $project): array
{
    return array_map(fn(array $span): string => $span['name'], integrationSpansOf($project));
}

/**
 * The one span with the given name a project received.
 *
 * @return array<string, mixed>
 */
function integrationSpanOf(string $project, string $name): array
{
    $matching = array_values(array_filter(integrationSpansOf($project), fn(array $span): bool => $span['name'] === $name));

    expect($matching)->toHaveCount(1, "{$project} received one span named {$name}.");

    return $matching[0];
}

function integrationAgentPrompt(string $model, ?object $agent = null): AgentPrompt
{
    return new AgentPrompt(
        agent: $agent ?? new LaravelAiTestAgent(),
        prompt: "Prompt for {$model}",
        attachments: [],
        provider: new TestTextProvider(),
        model: $model,
    );
}

function integrationAgentResponse(string $invocationId, string $model): AgentResponse
{
    return new AgentResponse(
        invocationId: $invocationId,
        text: 'Agent answer',
        usage: new TextUsage(inputTokens: 1, outputTokens: 2),
        meta: new Meta(provider: 'openai', model: $model),
    );
}

function integrationNeuronAgent(Message ...$responses): Agent
{
    return NeuronTestAgent::make()
        ->setThreadId('neuron-projects')
        ->setAiProvider(new FakeAIProvider(...$responses))
        ->subscribe(ObservabilityEvent::class, NeuronAiListener::make());
}

/**
 * A Neuron observability event of the given run, as Neuron stamps it when
 * it dispatches the event.
 *
 * @template T of ObservabilityEvent
 *
 * @param T $event
 * @return T
 */
function integrationNeuronEvent(ObservabilityEvent $event, ExecutionContext $run): ObservabilityEvent
{
    $event->execution = $run;

    return $event;
}

function integrationNeuronRun(string $runId): ExecutionContext
{
    return new ExecutionContext('workflow', $runId, 1, new Ignition($runId, new AgentStartEvent([])));
}

it('records a Prism text call inside a project\'s observe() into that project, and one outside into the default project', function () {
    Langfuse::project('b')->observe('b-work', fn() => integrationPrismText('b-model'));
    integrationPrismText('default-model');

    $this->app->terminate();

    expect(integrationNamesOf('b'))->toContain('b-model', 'b-work')
        ->and(integrationNamesOf('b'))->not->toContain('default-model')
        ->and(integrationNamesOf('default'))->toContain('default-model')
        ->and(integrationNamesOf('default'))->not->toContain('b-model', 'b-work')
        ->and(array_column(integrationSpansOf('b'), 'name', 'spanId')[integrationSpanOf('b', 'b-model')['parentSpanId']] ?? null)->toBe('b-work');
});

it('records a Prism stream created inside a project\'s observe() into that project, though iterated after leaving it', function () {
    $stream = Langfuse::project('b')->observe(
        'b-work',
        fn(): PhpGenerator => $this->app->make(PrismManager::class)->resolve('projects')
            ->stream(Prism::text()->using('projects', 'b-stream-model')->withPrompt('Hello')->toRequest()),
    );

    $events = iterator_to_array($stream, false);
    integrationPrismText('default-model');

    $this->app->terminate();

    expect($events)->toHaveCount(3)
        ->and(integrationNamesOf('b'))->toContain('b-stream-model')
        ->and(integrationNamesOf('default'))->toContain('default-model')
        ->and(integrationNamesOf('default'))->not->toContain('b-stream-model')
        ->and(OtlpWire::attributes(integrationSpanOf('b', 'b-stream-model'))['langfuse.observation.output'] ?? null)->toContain('Hello back');
});

it('links a project\'s fetched prompt to that project\'s next integration generation only, once', function () {
    Langfuse::project('b')->prompt('b-prompt');

    integrationPrismText('default-model');
    Langfuse::project('b')->observe('b-work', function (): void {
        integrationPrismText('b-linked-model');
        integrationPrismText('b-unlinked-model');
    });

    $this->app->terminate();

    $prompt = fn(string $project, string $name): mixed => OtlpWire::attributes(integrationSpanOf($project, $name))['langfuse.observation.prompt.name'] ?? null;

    expect($prompt('default', 'default-model'))->toBeNull()
        ->and($prompt('b', 'b-linked-model'))->toBe('b-prompt')
        ->and(OtlpWire::attributes(integrationSpanOf('b', 'b-linked-model'))['langfuse.observation.prompt.version'] ?? null)->toBe(3)
        ->and($prompt('b', 'b-unlinked-model'))->toBeNull();
});

it('records a Laravel AI agent run inside a project\'s observe() into that project, through a failover and a conversation id learned at the end', function () {
    $agent = new RememberingTestAgent();

    Langfuse::project('b')->observe('b-work', function () use ($agent): void {
        event(new PromptingAgent(invocationId: 'inv-b', prompt: integrationAgentPrompt('primary-model', $agent)));
        event(new AgentFailedOver(
            invocationId: 'inv-b',
            agent: $agent,
            provider: new TestFailoverProvider('primary'),
            model: 'primary-model',
            exception: new RateLimitedException('Primary rate limited'),
        ));
    });

    // The retry and the answer arrive after the observation that started the invocation returned.
    $backup = integrationAgentPrompt('backup-model', $agent);
    event(new PromptingAgent(invocationId: 'inv-b', prompt: $backup));
    $agent->continue('conversation-new', new GenericUser(['id' => 7]));
    event(new AgentPrompted(
        invocationId: 'inv-b',
        prompt: $backup,
        response: integrationAgentResponse('inv-b', 'backup-model')->withinConversation('conversation-new', new GenericUser(['id' => 7])),
    ));

    $this->app->terminate();

    $root = integrationSpanOf('b', 'laravel-ai-RememberingTestAgent');

    expect(integrationNamesOf('b'))->toContain('primary-model', 'backup-model', 'laravel-ai-RememberingTestAgent')
        ->and(integrationNamesOf('default'))->toBe([])
        ->and(OtlpWire::attributes($root)['session.id'] ?? null)->toBe('conversation-new')
        ->and(OtlpWire::attributes(integrationSpanOf('b', 'backup-model'))['session.id'] ?? null)->toBe('conversation-new');
});

it('ends a Laravel AI invocation by clearing the current trace of its own project, not the default project\'s', function () {
    $defaultTrace = Langfuse::trace(new TraceBody(name: 'default-request'));
    Langfuse::setCurrentTrace($defaultTrace);
    $prompt = integrationAgentPrompt('b-agent-model');

    $bTraceAfter = Langfuse::project('b')->observe('b-work', function () use ($prompt) {
        event(new PromptingAgent(invocationId: 'inv-b', prompt: $prompt));
        event(new AgentPrompted(invocationId: 'inv-b', prompt: $prompt, response: integrationAgentResponse('inv-b', 'b-agent-model')));

        return Langfuse::project('b')->currentTrace();
    });

    expect(Langfuse::currentTrace())->toBe($defaultTrace)
        ->and($bTraceAfter)->toBeInstanceOf(NullLangfuseTrace::class);

    $defaultTrace->end();
    $this->app->terminate();

    expect(integrationNamesOf('b'))->toContain('b-agent-model', 'laravel-ai-TestAgent')
        ->and(integrationNamesOf('default'))->toBe(['default-request']);
});

it('records a Neuron run inside a project\'s observe() into that project, with its tool spans, and one outside into the default project', function () {
    Langfuse::project('b')->observe('b-work', fn() => integrationNeuronAgent(
        new ToolCallMessage(null, [new ToolCall('search', 'call_1', ['query' => 'PHP'])]),
        new AssistantMessage('Done'),
    )->addTool(SearchTool::make())->chat(new UserMessage('Search for PHP')));

    integrationNeuronAgent(new AssistantMessage('Default answer'))->chat(new UserMessage('Hello'));

    $this->app->terminate();

    expect(integrationNamesOf('b'))->toContain('tool-search', 'inference', 'b-work')
        ->and(array_count_values(integrationNamesOf('b'))['inference'])->toBe(2)
        ->and(integrationNamesOf('default'))->toEqualCanonicalizing(['inference', 'neuron-ai-TestAgent']);
});

it('keeps a Neuron run started in the default project and one nested in another project in their own traces', function () {
    $inner = integrationNeuronAgent(new AssistantMessage('Inner answer'));
    $tool = new class ($inner) extends Tool {
        protected string $name = 'delegate';

        protected ?string $description = 'Asks an agent of project b.';

        public function __construct(private readonly Agent $inner) {}

        public function __invoke(): string
        {
            Langfuse::project('b')->observe('b-work', fn() => $this->inner->chat(new UserMessage('Inner question')));

            return 'completed tool';
        }
    };

    integrationNeuronAgent(
        new ToolCallMessage(null, [new ToolCall('delegate', 'call_1')]),
        new AssistantMessage('Outer answer'),
    )->addTool($tool)->chat(new UserMessage('Delegate'));

    $this->app->terminate();

    $outerRoot = integrationSpanOf('default', 'neuron-ai-TestAgent');
    $innerGeneration = integrationSpanOf('b', 'inference');

    expect(integrationNamesOf('default'))->toEqualCanonicalizing(['inference', 'tool-delegate', 'inference', 'neuron-ai-TestAgent'])
        ->and(integrationNamesOf('b'))->toContain('inference', 'b-work')
        ->and($innerGeneration['traceId'])->not->toBe($outerRoot['traceId'])
        ->and(OtlpWire::attributes($innerGeneration)['langfuse.observation.input'] ?? null)->toContain('Inner question');
});

it('keeps overlapping Neuron runs of two projects in their own traces when the first one started ends first', function () {
    $listener = NeuronAiListener::make();
    $a = integrationNeuronRun('run-a');
    $b = integrationNeuronRun('run-b');
    $answer = fn(string $text): ProviderResponse => new ProviderResponse(new AssistantMessage($text));

    $listener(integrationNeuronEvent(new WorkflowStart([]), $a));
    Langfuse::project('b')->observe('b-work', function () use ($listener, $b): void {
        $listener(integrationNeuronEvent(new WorkflowStart([]), $b));
    });

    $listener(integrationNeuronEvent(new InferenceStart(new UserMessage('Question A')), $a));
    $listener(integrationNeuronEvent(new InferenceStart(new UserMessage('Question B')), $b));
    $listener(integrationNeuronEvent(new InferenceStop(false, $answer('Answer A'), new FakeAIProvider()), $a));
    $listener(integrationNeuronEvent(new WorkflowEnd(new AgentState()), $a));
    $listener(integrationNeuronEvent(new InferenceStop(false, $answer('Answer B'), new FakeAIProvider()), $b));
    $listener(integrationNeuronEvent(new WorkflowEnd(new AgentState()), $b));

    $this->app->terminate();

    $output = fn(string $project): mixed => OtlpWire::attributes(integrationSpanOf($project, 'inference'))['langfuse.observation.output'] ?? null;

    expect(integrationNamesOf('default'))->toEqualCanonicalizing(['inference', 'neuron-ai-WorkflowStart'])
        ->and(integrationNamesOf('b'))->toEqualCanonicalizing(['inference', 'neuron-ai-WorkflowStart', 'b-work', 'b-work'])
        ->and($output('default'))->toContain('Answer A')
        ->and($output('b'))->toContain('Answer B');
});

it('links a project\'s prompt resolved through its fake to the integration generation recorded for that project', function () {
    $fake = Langfuse::fake();
    $fake->project('b')->withPrompt(new TextPrompt(name: 'b-prompt', version: 3, prompt: 'Hello from B'));

    Langfuse::project('b')->prompt('b-prompt');
    integrationPrismText('default-model');
    Langfuse::project('b')->observe('b-work', fn() => integrationPrismText('b-model'));

    $promptOf = fn(LangfuseFake $fake, string $model): array => array_values(array_map(
        fn(LangfuseGeneration $generation): ?string => $generation->getBody()->promptName,
        array_filter($fake->generations(), fn(LangfuseGeneration $generation): bool => $generation->getBody()->model === $model),
    ));

    expect($promptOf($fake, 'default-model'))->toBe([null])
        ->and($promptOf($fake->project('b'), 'b-model'))->toBe(['b-prompt']);
});

/**
 * A Prism text call through a provider given the client to record on.
 */
function integrationExplicitPrismText(string $project, string $model): void
{
    (new TracingProvider(integrationPrismProvider(), Langfuse::project($project)))
        ->text(Prism::text()->using('projects', $model)->withPrompt('Hello')->toRequest());
}

it('links a provider given another project\'s client to that project\'s pending prompt, never the project in use\'s', function () {
    Langfuse::prompt('default-prompt');

    integrationExplicitPrismText('b', 'b-explicit-model');
    integrationPrismText('default-model');

    Langfuse::project('b')->prompt('b-prompt');
    integrationExplicitPrismText('b', 'b-linked-model');

    $this->app->terminate();

    $prompt = fn(string $project, string $name): mixed => OtlpWire::attributes(integrationSpanOf($project, $name))['langfuse.observation.prompt.name'] ?? null;

    expect($prompt('b', 'b-explicit-model'))->toBeNull()
        ->and($prompt('default', 'default-model'))->toBe('default-prompt')
        ->and($prompt('b', 'b-linked-model'))->toBe('b-prompt');
});

it('links a provider given the client of a project with an integer-like name to that project\'s pending prompt, once', function () {
    Langfuse::project('0')->prompt('welcome');

    integrationExplicitPrismText('0', 'zero-explicit-model');
    Langfuse::project('0')->observe('zero-work', fn() => integrationPrismText('zero-next-model'));

    $this->app->terminate();

    $prompt = fn(string $name): mixed => OtlpWire::attributes(integrationSpanOf('0', $name))['langfuse.observation.prompt.name'] ?? null;

    expect($prompt('zero-explicit-model'))->toBe('welcome')
        ->and($prompt('zero-next-model'))->toBeNull();
});
