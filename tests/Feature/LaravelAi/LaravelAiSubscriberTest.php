<?php

declare(strict_types=1);

use Tests\Support\LangfuseTestState;
use Tests\Support\RecordedObservations;
use VirgilDotCodes\Langfuse\LaravelAi\LaravelAiSubscriber;

it('does not register subscriber when disabled', function () {
    config(['langfuse.laravel_ai_enabled' => false]);

    expect($this->app->bound(LaravelAiSubscriber::class))->toBeFalse();
});

it('registers subscriber when enabled', function () {
    config(['langfuse.laravel_ai_enabled' => true]);

    // Re-bootstrap with laravel_ai enabled
    LangfuseTestState::freshConfig($this->app);

    $provider = new \VirgilDotCodes\Langfuse\LangfuseServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    expect($this->app->bound(LaravelAiSubscriber::class))->toBeTrue();
});

it('dispatches events through subscriber when enabled', function () {
    config([
        'langfuse.laravel_ai_enabled' => true,
        'langfuse.public_key' => 'pk-test',
        'langfuse.secret_key' => 'sk-test',
    ]);

    // Re-bootstrap
    LangfuseTestState::freshConfig($this->app);

    $provider = new \VirgilDotCodes\Langfuse\LangfuseServiceProvider($this->app);
    $provider->register();

    // Record through a fake client bound AFTER register(), so it overrides the scoped binding
    $fake = new \VirgilDotCodes\Langfuse\Testing\LangfuseFake();
    $this->app->instance(\VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface::class, $fake);

    $provider->boot();

    // Create test event objects
    $agent = new \Tests\Fixtures\LaravelAi\TestAgent();
    $textProvider = new \Tests\Fixtures\LaravelAi\TestTextProvider();
    $prompt = new \Laravel\Ai\Prompts\AgentPrompt(
        agent: $agent,
        prompt: 'Hello AI',
        attachments: [],
        provider: $textProvider,
        model: 'gpt-4',
    );

    // Dispatch events
    event(new \Laravel\Ai\Events\PromptingAgent(
        invocationId: 'inv-1',
        prompt: $prompt,
    ));

    event(new \Laravel\Ai\Events\AgentPrompted(
        invocationId: 'inv-1',
        prompt: $prompt,
        response: new \Laravel\Ai\Responses\AgentResponse(
            invocationId: 'inv-1',
            text: 'Hello human',
            usage: new \Laravel\Ai\Responses\Data\TextUsage(inputTokens: 10, outputTokens: 20),
            meta: new \Laravel\Ai\Responses\Data\Meta(provider: 'openai', model: 'gpt-4'),
        ),
    ));

    // The owned trace and its generation are both exported once, when they end.
    $names = array_map(
        fn(\VirgilDotCodes\Langfuse\Testing\RecordedObservation $o): string => $o->name(),
        $fake->observations(),
    );

    expect($names)->toHaveCount(2)
        ->and($names[0])->toBe('gpt-4')
        ->and($names[1])->toStartWith('laravel-ai-')
        ->and(RecordedObservations::ofType($fake, \VirgilDotCodes\Langfuse\Enums\ObservationType::Generation))->toHaveCount(1);
});

it('dispatches tool events through subscriber', function () {
    config([
        'langfuse.laravel_ai_enabled' => true,
        'langfuse.public_key' => 'pk-test',
        'langfuse.secret_key' => 'sk-test',
    ]);

    // Re-bootstrap
    LangfuseTestState::freshConfig($this->app);

    $provider = new \VirgilDotCodes\Langfuse\LangfuseServiceProvider($this->app);
    $provider->register();

    // Record through a fake client bound AFTER register(), so it overrides the scoped binding
    $fake = new \VirgilDotCodes\Langfuse\Testing\LangfuseFake();
    $this->app->instance(\VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface::class, $fake);

    $provider->boot();

    $agent = new \Tests\Fixtures\LaravelAi\TestAgent();
    $textProvider = new \Tests\Fixtures\LaravelAi\TestTextProvider();
    $tool = new \Tests\Fixtures\LaravelAi\TestTool();
    $prompt = new \Laravel\Ai\Prompts\AgentPrompt(
        agent: $agent,
        prompt: 'Search for something',
        attachments: [],
        provider: $textProvider,
        model: 'gpt-4',
    );

    // Agent prompt first (creates trace)
    event(new \Laravel\Ai\Events\PromptingAgent(invocationId: 'inv-1', prompt: $prompt));

    // Tool invocation
    event(new \Laravel\Ai\Events\InvokingTool(
        invocationId: 'inv-1',
        toolInvocationId: 'tool-1',
        agent: $agent,
        tool: $tool,
        arguments: ['query' => 'test'],
    ));

    event(new \Laravel\Ai\Events\ToolInvoked(
        invocationId: 'inv-1',
        toolInvocationId: 'tool-1',
        agent: $agent,
        tool: $tool,
        arguments: ['query' => 'test'],
        result: 'Search results here',
        time: 12.5,
    ));

    $spans = RecordedObservations::ofType($fake, \VirgilDotCodes\Langfuse\Enums\ObservationType::Tool);

    expect($spans)->toHaveCount(1)
        ->and($spans[0]->name())->toStartWith('tool-')
        ->and($spans[0]->output())->toBe('Search results here');
});

it('records each run on the client of the unit of work it ran in', function () {
    config([
        'langfuse.laravel_ai_enabled' => true,
        'langfuse.public_key' => 'pk-test',
        'langfuse.secret_key' => 'sk-test',
    ]);

    LangfuseTestState::freshConfig($this->app);

    $provider = new \VirgilDotCodes\Langfuse\LangfuseServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    $run = function (string $invocationId, string $text): void {
        $prompt = new \Laravel\Ai\Prompts\AgentPrompt(
            agent: new \Tests\Fixtures\LaravelAi\TestAgent(),
            prompt: $text,
            attachments: [],
            provider: new \Tests\Fixtures\LaravelAi\TestTextProvider(),
            model: 'gpt-4',
        );

        event(new \Laravel\Ai\Events\PromptingAgent(invocationId: $invocationId, prompt: $prompt));
        event(new \Laravel\Ai\Events\AgentPrompted(
            invocationId: $invocationId,
            prompt: $prompt,
            response: new \Laravel\Ai\Responses\AgentResponse(
                invocationId: $invocationId,
                text: 'answer',
                usage: new \Laravel\Ai\Responses\Data\TextUsage(inputTokens: 1, outputTokens: 1),
                meta: new \Laravel\Ai\Responses\Data\Meta(provider: 'openai', model: 'gpt-4'),
            ),
        ));
    };

    $first = new \VirgilDotCodes\Langfuse\Testing\LangfuseFake();
    $this->app->instance(\VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface::class, $first);
    $run('inv-1', 'first request');

    // A new request or job on the same worker gets its own client.
    LangfuseTestState::newUnitOfWork($this->app);
    $second = new \VirgilDotCodes\Langfuse\Testing\LangfuseFake();
    $this->app->instance(\VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface::class, $second);
    $run('inv-2', 'second request');

    $inputs = fn(\VirgilDotCodes\Langfuse\Testing\LangfuseFake $fake): array => array_map(
        fn(\VirgilDotCodes\Langfuse\Testing\RecordedObservation $o): mixed => $o->input(),
        RecordedObservations::ofType($fake, \VirgilDotCodes\Langfuse\Enums\ObservationType::Generation),
    );

    expect($inputs($first))->toBe(['first request'])
        ->and($inputs($second))->toBe(['second request']);
});
