<?php

declare(strict_types=1);

namespace Tests\Fixtures\LaravelAi;

use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Promptable;

/**
 * An agent that keeps its conversation through laravel/ai's own
 * RemembersConversations trait.
 */
class RememberingTestAgent implements Agent, Conversational
{
    use Promptable;
    use RemembersConversations;

    public function instructions(): string
    {
        return 'You are a test agent that remembers conversations.';
    }
}
