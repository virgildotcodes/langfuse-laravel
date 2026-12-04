<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\NeuronAi;

use NeuronAI\Chat\Enums\SourceType;
use NeuronAI\Chat\Messages\ContentBlocks\ContentBlockInterface;
use NeuronAI\Tools\ToolOutput;

/**
 * What a Neuron tool call's result records on its span: a plain string, or a
 * `ToolOutput` of content blocks that may carry an error flag.
 */
final class NeuronToolResult
{
    /**
     * The result as span output: its text when it has any, otherwise what its
     * content blocks are (type, source and media type, not the content itself),
     * so an image or file result is not recorded as empty.
     *
     * @return string|list<array<string, string>>
     */
    public static function output(string|ToolOutput $result): string|array
    {
        if (! $result instanceof ToolOutput || $result->getText() !== '') {
            return (string) $result;
        }

        return array_map(self::describe(...), array_values($result->getBlocks()));
    }

    /**
     * The status message of a `ToolOutput::error()` result: a failure the
     * model is told about and the run continues past. Null for any other
     * result. The error text itself is tool output, so it stays in the
     * (masked) output and this message is fixed and content-free.
     */
    public static function errorStatus(string|ToolOutput $result): ?string
    {
        return $result instanceof ToolOutput && $result->isError() ? 'The tool returned an error' : null;
    }

    /**
     * @return array<string, string>
     */
    private static function describe(ContentBlockInterface $block): array
    {
        $fields = $block->toArray();
        $source = $fields['source_type'] ?? null;
        $mediaType = $fields['media_type'] ?? null;

        return array_filter([
            'type' => $block->getType()->value,
            'source_type' => $source instanceof SourceType ? $source->value : null,
            'media_type' => is_string($mediaType) ? $mediaType : null,
        ], fn(?string $value): bool => $value !== null);
    }
}
