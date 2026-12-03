<?php

declare(strict_types=1);

namespace Tests\Fixtures\NeuronAi;

use NeuronAI\Chat\Messages\Message;
use NeuronAI\Exceptions\AgentException;
use NeuronAI\Providers\ProviderResponse;
use NeuronAI\Testing\FakeAIProvider;

/**
 * A provider whose first structured inference fails before it answers, so
 * Neuron retries it: the run sees two inference starts and one stop. The
 * failure has no message, so Neuron retries the same request rather than
 * adding a correction after the unanswered user message.
 */
class FlakyStructuredAIProvider extends FakeAIProvider
{
    private bool $failed = false;

    public function structured(array|Message $messages, string $class, array $response_schema): ProviderResponse
    {
        if (! $this->failed) {
            $this->failed = true;

            throw new AgentException('');
        }

        return parent::structured($messages, $class, $response_schema);
    }
}
