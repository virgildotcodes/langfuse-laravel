<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\LangfuseTestState;
use VirgilDotCodes\Langfuse\Api\ScoreApiClient;
use VirgilDotCodes\Langfuse\Batch\ScoreBatcher;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Contracts\ScoreApiClientInterface;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\LangfuseFacade;

beforeEach(function () {
    config([
        'langfuse.public_key' => 'pk-test',
        'langfuse.secret_key' => 'sk-test',
        'langfuse.enabled' => true,
        'langfuse.flush_at' => 100,
    ]);

    LangfuseTestState::freshConfig($this->app);
});

it('handles connection timeout without throwing', function () {
    Http::fake(function () {
        throw new \Illuminate\Http\Client\ConnectionException('Connection timed out');
    });

    Log::shouldReceive('warning')->atLeast()->once();

    LangfuseFacade::trace(new TraceBody(id: 'trace-timeout'))->end();
    LangfuseFacade::flush();

    // If we get here, no exception was thrown
    expect(true)->toBeTrue();
});

it('handles DNS resolution failure without throwing', function () {
    Http::fake(function () {
        throw new \Illuminate\Http\Client\ConnectionException('DNS resolution failed');
    });

    Log::shouldReceive('warning')->atLeast()->once();

    LangfuseFacade::trace(new TraceBody(id: 'trace-dns'))->end();
    LangfuseFacade::flush();

    expect(true)->toBeTrue();
});

it('handles 500 server error without throwing', function () {
    Http::fake(['*' => Http::response('Internal Server Error', 500)]);

    Log::shouldReceive('warning')->atLeast()->once();

    LangfuseFacade::trace(new TraceBody(id: 'trace-500'))->end();
    LangfuseFacade::flush();

    expect(true)->toBeTrue();
});

it('handles 401 unauthorized without throwing', function () {
    Http::fake(['*' => Http::response('Unauthorized', 401)]);

    Log::shouldReceive('warning')->atLeast()->once();

    LangfuseFacade::trace(new TraceBody(id: 'trace-401'))->end();
    LangfuseFacade::flush();

    expect(true)->toBeTrue();
});

it('handles invalid JSON response without throwing', function () {
    Http::fake(['*' => Http::response('not json at all', 200)]);

    LangfuseFacade::trace(new TraceBody(id: 'trace-invalid-json'))->end();
    LangfuseFacade::flush();

    expect(true)->toBeTrue();
});

it('never throws out of shutdown', function () {
    Http::fake(function () {
        throw new \Illuminate\Http\Client\ConnectionException('Connection timed out');
    });

    Log::shouldReceive('warning')->atLeast()->once();

    $trace = LangfuseFacade::trace(new TraceBody(id: 'trace-shutdown'));
    $trace->span(new SpanBody(name: 'unfinished'));

    LangfuseFacade::shutdown();

    expect(true)->toBeTrue();
});

it('resets the score batcher queue after a failed flush', function () {
    $config = new LangfuseConfig(publicKey: 'pk', secretKey: 'sk', flushAt: 100);

    $scoreClient = Mockery::mock(ScoreApiClientInterface::class);
    $scoreClient->shouldReceive('send')->once()->andThrow(new RuntimeException('Network error'));

    Log::shouldReceive('warning')->atLeast()->once();

    $batcher = new ScoreBatcher(scoreApiClient: $scoreClient, config: $config);

    $batcher->enqueueScore(new ScoreBody(traceId: 'abcdefabcdefabcdefabcdefabcdefab', name: 'accuracy', value: 1.0));

    expect($batcher->count())->toBe(1);

    $batcher->flush();

    expect($batcher->count())->toBe(0);
});

it('handles empty config gracefully', function () {
    $config = LangfuseConfig::fromArray([]);

    expect($config->publicKey)->toBe('')
        ->and($config->secretKey)->toBe('')
        ->and($config->enabled)->toBeTrue();
});

it('score client reports a failed write without affecting subsequent calls', function () {
    Http::fake([
        '*' => Http::sequence()
            ->push('Server Error', 500)
            ->push([], 202),
    ]);

    Log::shouldReceive('warning')->once();

    $client = new ScoreApiClient(new LangfuseConfig(publicKey: 'pk', secretKey: 'sk'));
    $scores = ['{"id":"score-1","traceId":"abcdefabcdefabcdefabcdefabcdefab","name":"accuracy","timestamp":"2024-01-01T00:00:00Z","value":1.0}'];

    expect($client->send($scores)->accepted)->toBeFalse()
        ->and($client->send($scores)->accepted)->toBeTrue();
});
