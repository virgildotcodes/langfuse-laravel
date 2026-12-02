<?php

declare(strict_types=1);

use VirgilDotCodes\Langfuse\Dto\IngestionBatch;
use VirgilDotCodes\Langfuse\Dto\IngestionEvent;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Enums\EventType;

it('can be constructed with events', function () {
    $event = new IngestionEvent(
        id: 'evt-1',
        type: EventType::ScoreCreate,
        timestamp: '2024-01-01T00:00:00Z',
        body: new ScoreBody(name: 'accuracy', id: 'score-1'),
    );

    $batch = new IngestionBatch(batch: [$event]);

    expect($batch->batch)->toHaveCount(1)
        ->and($batch->metadata)->toBe([]);
});

it('serializes to array with batch and metadata', function () {
    $event = new IngestionEvent(
        id: 'evt-1',
        type: EventType::ScoreCreate,
        timestamp: '2024-01-01T00:00:00Z',
        body: new ScoreBody(name: 'accuracy', id: 'score-1', value: 1.0, timestamp: '2024-01-01T00:00:00Z'),
    );

    $batch = new IngestionBatch(
        batch: [$event],
        metadata: ['sdk_version' => '1.0.0'],
    );

    $array = $batch->toArray();

    expect($array['batch'])->toHaveCount(1)
        ->and($array['batch'][0])->toBe([
            'id' => 'evt-1',
            'type' => 'score-create',
            'timestamp' => '2024-01-01T00:00:00Z',
            'body' => ['id' => 'score-1', 'name' => 'accuracy', 'timestamp' => '2024-01-01T00:00:00Z', 'value' => 1.0],
        ])
        ->and($array['metadata'])->toBeObject();
});

it('serializes empty metadata as empty object', function () {
    $batch = new IngestionBatch(batch: []);

    $array = $batch->toArray();

    expect($array['metadata'])->toBeObject()
        ->and($array['batch'])->toBe([]);
});
