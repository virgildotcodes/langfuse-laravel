<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\NeuronAi;

use NeuronAI\Chat\Messages\Message;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Providers\Gemini\Gemini;
use NeuronAI\Providers\OpenAI\OpenAI;
use NeuronAI\Providers\OpenAI\Responses\OpenAIResponses;
use VirgilDotCodes\Langfuse\Dto\Usage;

/**
 * Maps the usage Neuron reports for an answer onto Langfuse's exclusive usage
 * buckets, under the keys Langfuse uses for cache reads, cache writes and
 * reasoning, so each token is priced once.
 *
 * Neuron's `inputTokens` include the cached input on every adapter, so cache
 * reads always come out of the input. Whether `outputTokens` include the
 * reasoning tokens depends on the provider: see reasoningInsideOutput().
 */
final class NeuronTokenUsage
{
    public static function fromAnswer(Message $answer, ?AIProviderInterface $provider): ?Usage
    {
        $usage = $answer->getUsage();

        if ($usage === null) {
            return null;
        }

        return Usage::fromBuckets([
            ...Usage::exclusiveBuckets('input', $usage->inputTokens, [
                'input_cached_tokens' => $usage->cachedInputTokens,
                'input_cache_creation' => self::cacheWriteTokens($answer),
            ]),
            ...self::outputBuckets($usage->outputTokens, $usage->reasoningTokens, $provider),
        ]);
    }

    /**
     * @return array<string, int>
     */
    private static function outputBuckets(int $output, int $reasoning, ?AIProviderInterface $provider): array
    {
        return match (self::reasoningInsideOutput($provider)) {
            true => Usage::exclusiveBuckets('output', $output, ['output_reasoning_tokens' => $reasoning]),
            false => ['output' => $output, 'output_reasoning_tokens' => $reasoning],
            null => ['output' => $output],
        };
    }

    /**
     * Whether the provider counts its reasoning tokens inside its output tokens.
     *
     * - true: OpenAI chat completions and responses (and every adapter built on
     *   them) count `reasoning_tokens` inside `completion_tokens`/`output_tokens`
     *   (Providers/OpenAI/HandleChat.php, Providers/OpenAI/Responses/HandleChat.php).
     * - false: Gemini reports `thoughtsTokenCount` apart from
     *   `candidatesTokenCount` (Providers/Gemini/HandleChat.php).
     * - null: unknown, including an InferenceStop without its provider (before
     *   Neuron 4.1). The output is kept as reported and the reasoning left out,
     *   since it may already be part of it.
     */
    private static function reasoningInsideOutput(?AIProviderInterface $provider): ?bool
    {
        return match (true) {
            $provider instanceof OpenAI, $provider instanceof OpenAIResponses => true,
            $provider instanceof Gemini => false,
            default => null,
        };
    }

    /**
     * Anthropic's adapter adds the tokens written to the prompt cache to the
     * input and reports them as message metadata; other adapters do not.
     */
    private static function cacheWriteTokens(Message $answer): ?int
    {
        $tokens = $answer->getMetadata('cacheWriteTokens');

        return is_int($tokens) ? $tokens : null;
    }
}
