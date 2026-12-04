<?php

declare(strict_types=1);

namespace Tests\Fixtures\NeuronAi;

use NeuronAI\Chat\Enums\SourceType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolOutput;

/**
 * A tool whose result is an image and no text.
 */
class ChartTool extends Tool
{
    protected string $name = 'chart';

    protected ?string $description = 'Draws a chart.';

    public function __invoke(): ToolOutput
    {
        return ToolOutput::image('https://example.com/chart.png', SourceType::URL, 'image/png');
    }
}
