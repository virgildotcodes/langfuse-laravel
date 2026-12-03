<?php

declare(strict_types=1);

namespace Tests\Fixtures\LaravelAi;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;

/**
 * An agent whose own helpers happen to share the names of laravel/ai's
 * conversation methods without being public. They record every call, so a test
 * can tell whether anything reached past the agent's public API.
 */
class PrivateConversationTestAgent implements Agent
{
    use Promptable;

    /** @var list<string> */
    public array $calls = [];

    public function instructions(): string
    {
        return 'You are a test agent with private conversation helpers.';
    }

    private function currentConversation(): string
    {
        $this->calls[] = 'currentConversation';

        return 'private-conversation';
    }

    protected function conversationParticipant(): object
    {
        $this->calls[] = 'conversationParticipant';

        return (object) ['id' => 'private-user'];
    }
}
