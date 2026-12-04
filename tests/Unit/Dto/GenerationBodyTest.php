<?php

declare(strict_types=1);

use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\PromptFactory;
use VirgilDotCodes\Langfuse\Dto\TextPrompt;
use VirgilDotCodes\Langfuse\Dto\Usage;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;

it('carries no ids, which OpenTelemetry assigns when the span starts', function () {
    $gen = new GenerationBody(model: 'gpt-4');

    expect(property_exists($gen, 'id'))->toBeFalse()
        ->and(property_exists($gen, 'traceId'))->toBeFalse()
        ->and(property_exists($gen, 'parentObservationId'))->toBeFalse()
        ->and($gen->toArray())->toBe(['model' => 'gpt-4']);
});

it('can be constructed with all fields', function () {
    $usage = new Usage(input: 100, output: 200, total: 300);
    $gen = new GenerationBody(
        name: 'chat-completion',
        startTime: '2024-01-01T00:00:00Z',
        endTime: '2024-01-01T00:00:01Z',
        completionStartTime: '2024-01-01T00:00:00.500Z',
        input: [['role' => 'user', 'content' => 'Hello']],
        output: ['role' => 'assistant', 'content' => 'Hi!'],
        metadata: ['provider' => 'openai'],
        level: ObservationLevel::DEFAULT,
        statusMessage: 'Success',
        version: '1',
        model: 'gpt-4',
        modelParameters: ['temperature' => 0.7],
        usage: $usage,
        promptName: 'my-prompt',
        promptVersion: 2,
        environment: 'production',
    );

    expect($gen->model)->toBe('gpt-4')
        ->and($gen->completionStartTime)->toBe('2024-01-01T00:00:00.500Z')
        ->and($gen->modelParameters)->toBe(['temperature' => 0.7])
        ->and($gen->usage)->toBe($usage)
        ->and($gen->promptName)->toBe('my-prompt')
        ->and($gen->promptVersion)->toBe(2)
        ->and($gen->environment)->toBe('production');
});

it('stamps a start time only when none is set', function () {
    $gen = new GenerationBody();

    $started = $gen->startedAt('2024-01-01T00:00:00Z');

    expect($started->startTime)->toBe('2024-01-01T00:00:00Z')
        ->and($started->startedAt('2024-06-01T00:00:00Z'))->toBe($started);
});

it('builds the finished observation with completed', function () {
    $usage = new Usage(input: 10, output: 20, total: 30);
    $gen = new GenerationBody(name: 'chat', model: 'gpt-4', startTime: '2024-01-01T00:00:00Z');

    $done = $gen->completed(
        endTime: '2024-01-01T00:00:02Z',
        output: 'answer',
        usage: $usage,
        statusMessage: 'stop',
    );

    expect($done->model)->toBe('gpt-4')
        ->and($done->startTime)->toBe('2024-01-01T00:00:00Z')
        ->and($done->endTime)->toBe('2024-01-01T00:00:02Z')
        ->and($done->output)->toBe('answer')
        ->and($done->usage)->toBe($usage)
        ->and($done->statusMessage)->toBe('stop');
});

it('serializes to array with nested usage', function () {
    $gen = new GenerationBody(
        model: 'gpt-4',
        usage: new Usage(input: 100, output: 200),
    );

    $array = $gen->toArray();

    expect($array['usage'])->toBe(['input' => 100, 'output' => 200])
        ->and($array['model'])->toBe('gpt-4');
});

it('excludes null values from serialization', function () {
    $gen = new GenerationBody(model: 'gpt-4');

    $array = $gen->toArray();

    expect($array)->toBe(['model' => 'gpt-4'])
        ->and($array)->not->toHaveKey('usage')
        ->and($array)->not->toHaveKey('completionStartTime')
        ->and($array)->not->toHaveKey('promptName')
        ->and($array)->not->toHaveKey('environment');
});

it('serializes level enum as string', function () {
    $gen = new GenerationBody(level: ObservationLevel::ERROR);

    expect($gen->toArray()['level'])->toBe('ERROR');
});

it('includes new fields in serialization', function () {
    $gen = new GenerationBody(
        promptName: 'my-prompt',
        promptVersion: 2,
        environment: 'production',
    );

    $array = $gen->toArray();

    expect($array['promptName'])->toBe('my-prompt')
        ->and($array['promptVersion'])->toBe(2)
        ->and($array['environment'])->toBe('production');
});

it('implements SerializableInterface', function () {
    expect(new GenerationBody())
        ->toBeInstanceOf(\VirgilDotCodes\Langfuse\Contracts\SerializableInterface::class);
});

it('includes empty usage in serialization when explicitly set', function () {
    $gen = new GenerationBody(usage: new Usage());

    expect($gen->toArray())->toHaveKey('usage')
        ->and($gen->toArray()['usage'])->toBe([]);
});

it('stamps an environment only when none is set', function () {
    $body = new GenerationBody(promptName: 'p', promptVersion: 1);

    $stamped = $body->withEnvironment('production');

    expect($stamped->environment)->toBe('production')
        ->and($stamped->promptName)->toBe('p')
        ->and($body->withEnvironment(null))->toBe($body)
        ->and($stamped->withEnvironment('staging'))->toBe($stamped);
});

it('links a managed prompt only when not already linked', function () {
    $body = new GenerationBody(environment: 'production');
    $prompt = new TextPrompt(name: 'movie-critic', version: 7, prompt: 'text');

    $linked = $body->withPrompt($prompt);

    expect($linked->promptName)->toBe('movie-critic')
        ->and($linked->promptVersion)->toBe(7)
        ->and($linked->environment)->toBe('production')
        ->and($body->withPrompt(null))->toBe($body)
        ->and($linked->withPrompt(new TextPrompt(name: 'other', version: 1, prompt: 'x')))->toBe($linked);
});

it('never links fallback prompts', function () {
    $body = new GenerationBody();

    expect($body->withPrompt(PromptFactory::fallbackText('movie-critic', 'text')))->toBe($body);
});
