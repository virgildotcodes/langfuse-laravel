<?php

declare(strict_types=1);

namespace Tests\Fixtures\NeuronAi;

use NeuronAI\Agent\Agent;
use NeuronAI\Agent\Events\AgentStartEvent;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Tools\Tool;
use NeuronAI\Workflow\Executor\ExecutionRequest;

/**
 * A tool that runs another agent, so the agent calling it runs a nested
 * workflow, under the given run id when there is one.
 */
class DelegatingTool extends Tool
{
    protected string $name = 'delegate';

    protected ?string $description = 'Asks another agent.';

    public function __construct(private readonly Agent $inner, private readonly ?string $runId = null) {}

    public function __invoke(): string
    {
        $this->inner->run(ExecutionRequest::start(new AgentStartEvent([new UserMessage('Inner question')]), $this->runId));

        return 'completed tool';
    }
}
