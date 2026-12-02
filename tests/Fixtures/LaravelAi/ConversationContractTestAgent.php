<?php

declare(strict_types=1);

namespace Tests\Fixtures\LaravelAi;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\RemembersConversations;
use Laravel\Ai\Promptable;

/**
 * An agent that implements the RemembersConversations contract itself instead
 * of using laravel/ai's trait, with a fixed conversation and participant.
 */
class ConversationContractTestAgent implements Agent, RemembersConversations
{
    use Promptable;

    public function __construct(
        private ?string $conversationId = null,
        private ?object $participant = null,
    ) {}

    public function instructions(): string
    {
        return 'You are a test agent with its own conversation store.';
    }

    public function forParticipant(object $participant): static
    {
        return $this;
    }

    public function forUser(object $user): static
    {
        return $this;
    }

    public function continue(string $conversationId, ?object $as = null): static
    {
        return $this;
    }

    public function continueOrStart(?string $conversationId, object $as): static
    {
        return $this;
    }

    public function continueLastConversation(object $as): static
    {
        return $this;
    }

    public function messages(): iterable
    {
        return [];
    }

    public function currentConversation(): ?string
    {
        return $this->conversationId;
    }

    public function hasConversationParticipant(): bool
    {
        return $this->participant !== null;
    }

    public function conversationParticipant(): ?object
    {
        return $this->participant;
    }
}
