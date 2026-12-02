<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use VirgilDotCodes\Langfuse\Api\ScoreApiClient;
use VirgilDotCodes\Langfuse\Batch\EventBatcher;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Contracts\OtelTraceApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\ScoreApiClientInterface;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\LangfuseFacade;
use VirgilDotCodes\Langfuse\Otlp\OtlpRequestFactory;
use VirgilDotCodes\Langfuse\Tracing\CompletedObservation;
use VirgilDotCodes\Langfuse\Tracing\TraceContext;

beforeEach(function () {
    config([
        'langfuse.public_key' => 'pk-test',
        'langfuse.secret_key' => 'sk-test',
        'langfuse.enabled' => true,
        'langfuse.flush_at' => 100,
    ]);

    $this->app->forgetInstance(\VirgilDotCodes\Langfuse\Config\LangfuseConfig::class);
    $this->app->forgetInstance(\VirgilDotCodes\Langfuse\Contracts\EventBatcherInterface::class);
    $this->app->forgetInstance(\VirgilDotCodes\Langfuse\Contracts\OtelTraceApiClientInterface::class);
    $this->app->forgetInstance(\VirgilDotCodes\Langfuse\Contracts\ScoreApiClientInterface::class);
    $this->app->forgetInstance(\VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface::class);
    $this->app->forgetInstance(\VirgilDotCodes\Langfuse\Objects\OpenObservationRegistry::class);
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

it('resets batcher queue after failed flush', function () {
    $config = new LangfuseConfig(publicKey: 'pk', secretKey: 'sk', flushAt: 100);

    $otelClient = Mockery::mock(OtelTraceApiClientInterface::class);
    $otelClient->shouldReceive('export')->once()->andThrow(new RuntimeException('Network error'));

    Log::shouldReceive('warning')->atLeast()->once();

    $batcher = new EventBatcher(
        otelClient: $otelClient,
        scoreApiClient: Mockery::mock(ScoreApiClientInterface::class),
        config: $config,
        requestFactory: new OtlpRequestFactory($config),
    );

    $context = new TraceContext(new TraceBody(id: 'trace-1'));
    $body = (new SpanBody(name: 'work'))->withContext($context->traceId(), $context->rootObservationId());

    $batcher->enqueue(CompletedObservation::span($body->completed('2024-01-01T00:00:01Z'), $context));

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

    $client = new ScoreApiClient(
        new LangfuseConfig(publicKey: 'pk', secretKey: 'sk'),
        Mockery::mock(\VirgilDotCodes\Langfuse\Contracts\IngestionApiClientInterface::class),
    );
    $scores = [['id' => 'score-1', 'name' => 'accuracy', 'timestamp' => '2024-01-01T00:00:00Z', 'value' => 1.0]];

    expect($client->send($scores)->accepted)->toBeFalse()
        ->and($client->send($scores)->accepted)->toBeTrue();
});
