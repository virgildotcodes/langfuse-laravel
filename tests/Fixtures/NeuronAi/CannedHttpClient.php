<?php

declare(strict_types=1);

namespace Tests\Fixtures\NeuronAi;

use LogicException;
use NeuronAI\HttpClient\HttpClientInterface;
use NeuronAI\HttpClient\HttpRequest;
use NeuronAI\HttpClient\HttpResponse;
use NeuronAI\HttpClient\StreamInterface;

/**
 * The HTTP boundary of a real Neuron provider adapter: answers every request
 * with the same JSON body, so the adapter parses a provider's real wire shape
 * without calling the provider.
 */
class CannedHttpClient implements HttpClientInterface
{
    /**
     * @param array<string, mixed> $body
     */
    public function __construct(private readonly array $body) {}

    public function request(HttpRequest $request): HttpResponse
    {
        return new HttpResponse(200, (string) json_encode($this->body));
    }

    public function stream(HttpRequest $request): StreamInterface
    {
        throw new LogicException('Streaming is not canned.');
    }
}
