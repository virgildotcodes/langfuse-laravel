<?php

declare(strict_types=1);

use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\Enums\ObservationType;

it('carries no ids, which OpenTelemetry assigns when the span starts', function () {
    $span = new SpanBody(name: 'work');

    expect(property_exists($span, 'id'))->toBeFalse()
        ->and(property_exists($span, 'traceId'))->toBeFalse()
        ->and(property_exists($span, 'parentObservationId'))->toBeFalse()
        ->and($span->toArray())->toBe(['name' => 'work']);
});

it('can be constructed with all fields', function () {
    $span = new SpanBody(
        name: 'test-span',
        startTime: '2024-01-01T00:00:00Z',
        endTime: '2024-01-01T00:00:01Z',
        input: 'input data',
        output: 'output data',
        metadata: ['key' => 'value'],
        level: ObservationLevel::DEBUG,
        statusMessage: 'OK',
        version: '2',
        environment: 'staging',
        type: ObservationType::Tool,
    );

    expect($span->endTime)->toBe('2024-01-01T00:00:01Z')
        ->and($span->level)->toBe(ObservationLevel::DEBUG)
        ->and($span->environment)->toBe('staging')
        ->and($span->type)->toBe(ObservationType::Tool);
});

it('stamps a start time only when none is set', function () {
    $span = new SpanBody();

    $started = $span->startedAt('2024-01-01T00:00:00Z');

    expect($started->startTime)->toBe('2024-01-01T00:00:00Z')
        ->and($started->startedAt('2024-06-01T00:00:00Z'))->toBe($started);
});

it('builds the finished observation with completed', function () {
    $span = new SpanBody(name: 'work', input: 'in', startTime: '2024-01-01T00:00:00Z', type: ObservationType::Retriever);

    $done = $span->completed(
        endTime: '2024-01-01T00:00:05Z',
        output: 'out',
        statusMessage: 'failed',
        level: ObservationLevel::ERROR,
    );

    expect($done->name)->toBe('work')
        ->and($done->input)->toBe('in')
        ->and($done->type)->toBe(ObservationType::Retriever)
        ->and($done->startTime)->toBe('2024-01-01T00:00:00Z')
        ->and($done->endTime)->toBe('2024-01-01T00:00:05Z')
        ->and($done->output)->toBe('out')
        ->and($done->statusMessage)->toBe('failed')
        ->and($done->level)->toBe(ObservationLevel::ERROR);
});

it('keeps the values it already had when completed passes nulls', function () {
    $span = new SpanBody(output: 'kept', level: ObservationLevel::WARNING);

    $done = $span->completed(endTime: '2024-01-01T00:00:05Z');

    expect($done->output)->toBe('kept')
        ->and($done->level)->toBe(ObservationLevel::WARNING);
});

it('serializes to array with camelCase keys excluding nulls', function () {
    $span = new SpanBody(
        startTime: '2024-01-01T00:00:00Z',
        endTime: '2024-01-01T00:00:01Z',
        statusMessage: 'OK',
    );

    expect($span->toArray())->toBe([
        'startTime' => '2024-01-01T00:00:00Z',
        'endTime' => '2024-01-01T00:00:01Z',
        'statusMessage' => 'OK',
    ]);
});

it('includes environment and type in serialization', function () {
    $span = new SpanBody(environment: 'production', type: ObservationType::Agent);

    expect($span->toArray()['environment'])->toBe('production')
        ->and($span->toArray()['type'])->toBe('agent');
});

it('implements SerializableInterface', function () {
    expect(new SpanBody())->toBeInstanceOf(\VirgilDotCodes\Langfuse\Contracts\SerializableInterface::class);
});

it('stamps an environment only when none is set', function () {
    $body = new SpanBody(name: 'work', type: ObservationType::Tool);

    $stamped = $body->withEnvironment('production');

    expect($stamped->environment)->toBe('production')
        ->and($stamped->name)->toBe('work')
        ->and($stamped->type)->toBe(ObservationType::Tool)
        ->and($body->withEnvironment(null))->toBe($body)
        ->and($stamped->withEnvironment('staging'))->toBe($stamped);
});
