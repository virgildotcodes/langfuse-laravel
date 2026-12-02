<?php

declare(strict_types=1);

namespace Tests\Fixtures\NeuronAi;

use NeuronAI\Agent\Agent;

/**
 * A real Neuron agent. Tests give it Neuron's own FakeAIProvider with queued
 * responses, so a run goes through the real workflow without calling a model.
 */
class TestAgent extends Agent {}
