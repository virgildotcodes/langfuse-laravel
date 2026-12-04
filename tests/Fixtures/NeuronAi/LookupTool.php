<?php

declare(strict_types=1);

namespace Tests\Fixtures\NeuronAi;

use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolOutput;

/**
 * A tool that fails conversationally: its error output goes back to the model
 * and the run continues.
 */
class LookupTool extends Tool
{
    protected string $name = 'lookup';

    protected ?string $description = 'Looks something up.';

    public function __invoke(): ToolOutput
    {
        return ToolOutput::error('Nothing found for that order');
    }
}
