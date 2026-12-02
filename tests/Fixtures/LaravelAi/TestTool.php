<?php

declare(strict_types=1);

namespace Tests\Fixtures\LaravelAi;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

class TestTool implements Tool
{
    public function description(): string
    {
        return 'Searches for something.';
    }

    public function handle(Request $request): string
    {
        return 'Search results here';
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
