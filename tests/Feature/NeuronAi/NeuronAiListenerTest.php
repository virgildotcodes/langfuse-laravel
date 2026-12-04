<?php

declare(strict_types=1);

use NeuronAI\Agent\Agent;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\Usage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Observability\ObservabilityEvent;
use NeuronAI\Testing\FakeAIProvider;
use NeuronAI\Tools\ToolCall;
use Tests\Fixtures\NeuronAi\SearchTool;
use Tests\Fixtures\NeuronAi\TestAgent;
use Tests\Support\LangfuseTestState;
use Tests\Support\RecordedObservations;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Enums\ObservationType;
use VirgilDotCodes\Langfuse\LangfuseServiceProvider;
use VirgilDotCodes\Langfuse\NeuronAi\NeuronAiListener;
use VirgilDotCodes\Langfuse\Testing\LangfuseFake;
use VirgilDotCodes\Langfuse\Testing\RecordedObservation;

/**
 * Re-bootstraps the package with Neuron AI tracing enabled and returns the
 * fake client that records every ended observation.
 */
function bootNeuronAiTracing(Illuminate\Foundation\Application $app): LangfuseFake
{
    config([
        'langfuse.neuron_ai_enabled' => true,
        'langfuse.public_key' => 'pk-test',
        'langfuse.secret_key' => 'sk-test',
    ]);

    LangfuseTestState::freshConfig($app);

    $provider = new LangfuseServiceProvider($app);
    $provider->register();

    // Bound after register() so it overrides the scoped binding
    $fake = new LangfuseFake();
    $app->instance(LangfuseClientInterface::class, $fake);

    $provider->boot();

    return $fake;
}

function makeTracedNeuronAgent(Message ...$responses): Agent
{
    return TestAgent::make()
        ->setThreadId('neuron-test')
        ->setAiProvider(new FakeAIProvider(...$responses))
        ->subscribe(ObservabilityEvent::class, NeuronAiListener::make());
}

it('does not register the listener when disabled', function () {
    config(['langfuse.neuron_ai_enabled' => false]);

    expect($this->app->bound(NeuronAiListener::class))->toBeFalse();
});

it('registers the listener when enabled', function () {
    bootNeuronAiTracing($this->app);

    expect($this->app->bound(NeuronAiListener::class))->toBeTrue();
});

it('exports the generation and the root observation of a workflow run', function () {
    $fake = bootNeuronAiTracing($this->app);

    $response = new AssistantMessage('Hello human');
    $response->setUsage(new Usage(inputTokens: 10, outputTokens: 20));

    makeTracedNeuronAgent($response)->chat(new UserMessage('Hello AI'));

    $names = array_map(
        fn(RecordedObservation $o): string => $o->name(),
        $fake->observations(),
    );

    expect($names)->toBe(['inference', 'neuron-ai-TestAgent'])
        ->and(RecordedObservations::ofType($fake, ObservationType::Generation))->toHaveCount(1);
});

it('exports a tool span with its result', function () {
    $fake = bootNeuronAiTracing($this->app);

    makeTracedNeuronAgent(
        new ToolCallMessage(null, [new ToolCall('search', 'call_1', ['query' => 'PHP'])]),
        new AssistantMessage('Done'),
    )->addTool(SearchTool::make())->chat(new UserMessage('Search for PHP'));

    $spans = RecordedObservations::ofType($fake, ObservationType::Tool);

    expect($spans)->toHaveCount(1)
        ->and($spans[0]->name())->toBe('tool-search')
        ->and($spans[0]->output())->toBe('Results for PHP');
});
