<?php

declare(strict_types=1);

use Tests\Fixtures\MetricFixtures;
use VirgilDotCodes\Langfuse\Dto\MetricsResponse;

it('creates a response from array', function () {
    $response = MetricsResponse::fromArray(MetricFixtures::rootObservationsByTraceName());

    expect($response->data)->toHaveCount(2)
        ->and($response->data[0])->toBe(['traceName' => 'chat', 'count_count' => 42])
        ->and($response->data[1]['traceName'])->toBe('summarize');
});

it('handles empty data', function () {
    $response = MetricsResponse::fromArray(['data' => []]);

    expect($response->data)->toBeEmpty();
});

it('handles missing keys gracefully', function () {
    $response = MetricsResponse::fromArray([]);

    expect($response->data)->toBeEmpty();
});
