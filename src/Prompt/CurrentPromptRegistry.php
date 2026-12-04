<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Prompt;

use VirgilDotCodes\Langfuse\Contracts\PromptInterface;

/**
 * Holds the most recently resolved managed prompt so auto-instrumentation can
 * link it to the generation it produced (promptName/promptVersion).
 *
 * The client clears the registry before every lookup and registers every
 * non-fallback prompt it resolves, so neither a lookup that throws nor a
 * fallback leaves an earlier prompt pending; integrations consume() it when
 * they start recording a generation.
 * Consuming clears the registry so a prompt is linked to at most one generation.
 */
class CurrentPromptRegistry
{
    private ?PromptInterface $prompt = null;

    public function set(PromptInterface $prompt): void
    {
        if ($prompt->isFallback()) {
            return;
        }

        $this->prompt = $prompt;
    }

    public function current(): ?PromptInterface
    {
        return $this->prompt;
    }

    public function clear(): void
    {
        $this->prompt = null;
    }

    public function consume(): ?PromptInterface
    {
        $prompt = $this->prompt;
        $this->prompt = null;

        return $prompt;
    }
}
