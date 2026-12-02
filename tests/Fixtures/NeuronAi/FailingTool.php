<?php

declare(strict_types=1);

namespace Tests\Fixtures\NeuronAi;

use NeuronAI\Tools\Tool;
use RuntimeException;

/**
 * A tool that always throws. Without a tool error handler, Neuron rethrows it
 * and the run ends with a workflow error.
 */
class FailingTool extends Tool
{
    protected string $name = 'failing';

    protected ?string $description = 'Always fails.';

    public function __invoke(): string
    {
        throw new RuntimeException('tool failed');
    }
}
