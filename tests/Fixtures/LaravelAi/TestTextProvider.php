<?php

declare(strict_types=1);

namespace Tests\Fixtures\LaravelAi;

use Laravel\Ai\Contracts\Gateway\StepTextGateway;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Gateway\TextGenerationLoop;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\StreamableAgentResponse;
use LogicException;

/**
 * The text provider an AgentPrompt is addressed to. The subscriber under test
 * only reads the dispatched events, so the provider is never asked to generate.
 */
class TestTextProvider implements TextProvider
{
    public function name(): string
    {
        return 'test';
    }

    public function driver(): string
    {
        return 'test';
    }

    public function providerCredentials(): array
    {
        return [];
    }

    public function additionalConfiguration(): array
    {
        return [];
    }

    public function withHeaders(array $headers): static
    {
        return $this;
    }

    public function prompt(AgentPrompt $prompt): AgentResponse
    {
        throw new LogicException('The test provider does not generate text.');
    }

    public function stream(AgentPrompt $prompt): StreamableAgentResponse
    {
        throw new LogicException('The test provider does not generate text.');
    }

    public function useTextGateway(StepTextGateway $gateway): self
    {
        return $this;
    }

    public function textGenerationLoop(): TextGenerationLoop
    {
        throw new LogicException('The test provider does not generate text.');
    }

    public function defaultTextModel(): string
    {
        return 'test-model';
    }

    public function cheapestTextModel(): string
    {
        return 'test-model';
    }

    public function smartestTextModel(): string
    {
        return 'test-model';
    }
}
