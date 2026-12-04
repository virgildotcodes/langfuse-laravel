<?php

declare(strict_types=1);

namespace Tests\Fixtures\NeuronAi;

use Closure;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Providers\ProviderResponse;
use NeuronAI\Testing\FakeAIProvider;

/**
 * Neuron's fake provider, running a probe while each inference is in flight,
 * so a test can look at what was recorded between its start and its stop.
 */
class ProbingAIProvider extends FakeAIProvider
{
    public function __construct(private readonly Closure $probe, Message ...$responses)
    {
        parent::__construct(...$responses);
    }

    public function chat(Message ...$messages): ProviderResponse
    {
        ($this->probe)();

        return parent::chat(...$messages);
    }
}
