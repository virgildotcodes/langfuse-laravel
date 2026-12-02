<?php

declare(strict_types=1);

namespace Tests\Fixtures\NeuronAi;

use NeuronAI\StructuredOutput\SchemaProperty;

/**
 * A structured output class for tests that drive Neuron's structured path.
 */
class Verdict
{
    #[SchemaProperty(description: 'The verdict', required: true)]
    public string $verdict;
}
