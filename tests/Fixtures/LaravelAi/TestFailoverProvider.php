<?php

declare(strict_types=1);

namespace Tests\Fixtures\LaravelAi;

use Laravel\Ai\Providers\Provider;

/**
 * The provider an AgentFailedOver event names: the subscriber under test only
 * reads the event, so the provider is never asked to reach a gateway.
 */
class TestFailoverProvider extends Provider
{
    public function __construct(string $name = 'primary')
    {
        $this->config = ['name' => $name, 'driver' => 'test', 'key' => ''];
    }
}
