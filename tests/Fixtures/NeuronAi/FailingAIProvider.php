<?php

declare(strict_types=1);

namespace Tests\Fixtures\NeuronAi;

use NeuronAI\Chat\Messages\Message;
use NeuronAI\Providers\ProviderResponse;
use NeuronAI\Testing\FakeAIProvider;
use RuntimeException;

/**
 * A provider whose every inference fails, so a run ends with an unhandled workflow error.
 */
class FailingAIProvider extends FakeAIProvider
{
    public function __construct(private readonly string $failure = 'Provider overloaded')
    {
        parent::__construct();
    }

    public function chat(Message ...$messages): ProviderResponse
    {
        throw new RuntimeException($this->failure);
    }
}
