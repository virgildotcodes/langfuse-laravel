<?php

declare(strict_types=1);

namespace Tests\Fixtures\NeuronAi;

use NeuronAI\Agent\Agent;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Tools\Tool;

/**
 * A tool that runs another agent, so the agent calling it runs a nested workflow.
 */
class DelegatingTool extends Tool
{
    protected string $name = 'delegate';

    protected ?string $description = 'Asks another agent.';

    public function __construct(private readonly Agent $inner) {}

    public function __invoke(): string
    {
        $this->inner->chat(new UserMessage('Inner question'));

        return 'completed tool';
    }
}
