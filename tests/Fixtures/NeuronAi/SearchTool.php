<?php

declare(strict_types=1);

namespace Tests\Fixtures\NeuronAi;

use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;

class SearchTool extends Tool
{
    protected string $name = 'search';

    protected ?string $description = 'Searches for something.';

    protected function properties(): array
    {
        return [
            ToolProperty::make(
                name: 'query',
                type: PropertyType::STRING,
                description: 'What to search for',
                required: true,
            ),
        ];
    }

    public function __invoke(string $query): string
    {
        return "Results for {$query}";
    }
}
