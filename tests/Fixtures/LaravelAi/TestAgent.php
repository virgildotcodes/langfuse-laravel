<?php

declare(strict_types=1);

namespace Tests\Fixtures\LaravelAi;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;

/**
 * A plain laravel/ai agent with no conversation state, built the way an
 * application agent is: the Agent contract plus the Promptable trait.
 */
class TestAgent implements Agent
{
    use Promptable;

    public function instructions(): string
    {
        return 'You are a test agent.';
    }
}
