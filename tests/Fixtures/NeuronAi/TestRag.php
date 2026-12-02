<?php

declare(strict_types=1);

namespace Tests\Fixtures\NeuronAi;

use NeuronAI\RAG\RAG;

/**
 * A real Neuron RAG agent. Tests give it Neuron's fake provider, embeddings
 * provider and vector store, so retrieval runs without external services.
 */
class TestRag extends RAG {}
