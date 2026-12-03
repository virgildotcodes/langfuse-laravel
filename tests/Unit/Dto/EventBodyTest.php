<?php

declare(strict_types=1);

use VirgilDotCodes\Langfuse\Dto\EventBody;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;

it('carries no ids, which OpenTelemetry assigns when the event is recorded', function () {
    $event = new EventBody(name: 'clicked', startTime: '2024-01-01T00:00:00Z');

    expect(property_exists($event, 'id'))->toBeFalse()
        ->and(property_exists($event, 'traceId'))->toBeFalse()
        ->and(property_exists($event, 'parentObservationId'))->toBeFalse()
        ->and($event->toArray())->toBe(['name' => 'clicked', 'startTime' => '2024-01-01T00:00:00Z']);
});

it('auto-generates startTime when not provided', function () {
    expect((new EventBody())->startTime)->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/');
});

it('uses provided startTime when given', function () {
    expect((new EventBody(startTime: '2024-01-01T00:00:00Z'))->startTime)->toBe('2024-01-01T00:00:00Z');
});

it('can be constructed with all fields', function () {
    $event = new EventBody(
        name: 'test-event',
        startTime: '2024-01-01T00:00:00Z',
        input: ['key' => 'value'],
        output: 'result',
        metadata: ['env' => 'test'],
        level: ObservationLevel::WARNING,
        statusMessage: 'All good',
        version: '1',
        environment: 'production',
    );

    expect($event->name)->toBe('test-event')
        ->and($event->level)->toBe(ObservationLevel::WARNING)
        ->and($event->statusMessage)->toBe('All good')
        ->and($event->environment)->toBe('production');
});

it('serializes to array with camelCase keys excluding nulls', function () {
    $event = new EventBody(
        name: 'test',
        startTime: '2024-01-01T00:00:00Z',
        level: ObservationLevel::ERROR,
        statusMessage: 'failed',
    );

    expect($event->toArray())->toBe([
        'name' => 'test',
        'startTime' => '2024-01-01T00:00:00Z',
        'level' => 'ERROR',
        'statusMessage' => 'failed',
    ]);
});

it('includes environment in serialization', function () {
    $event = new EventBody(environment: 'production');

    expect($event->toArray()['environment'])->toBe('production');
});

it('implements SerializableInterface', function () {
    expect(new EventBody())->toBeInstanceOf(\VirgilDotCodes\Langfuse\Contracts\SerializableInterface::class);
});

it('stamps an environment only when none is set', function () {
    $body = new EventBody(name: 'clicked', startTime: '2024-01-01T00:00:00Z', metadata: ['button' => 'buy']);

    $stamped = $body->withEnvironment('production');

    expect($stamped->environment)->toBe('production')
        ->and($stamped->name)->toBe('clicked')
        ->and($stamped->startTime)->toBe('2024-01-01T00:00:00Z')
        ->and($stamped->metadata)->toBe(['button' => 'buy'])
        ->and($body->withEnvironment(null))->toBe($body)
        ->and($stamped->withEnvironment('staging'))->toBe($stamped);
});
