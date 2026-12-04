<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\Job as QueueJobContract;
use Illuminate\Support\Facades\Log;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Config\ProjectsConfig;
use VirgilDotCodes\Langfuse\Contracts\OtelTraceApiClientInterface;
use VirgilDotCodes\Langfuse\Dto\OtelExportResult;
use VirgilDotCodes\Langfuse\Exceptions\LangfuseExportRetryException;
use VirgilDotCodes\Langfuse\Jobs\SendOtelBatchJob;
use VirgilDotCodes\Langfuse\Projects\ProjectServices;

function otelPayload(): array
{
    return ['resourceSpans' => [['scopeSpans' => [['spans' => [['name' => 'work']]]]]]];
}

/**
 * Project services whose default project sends through the given client.
 */
function otelJobProjects(OtelTraceApiClientInterface $apiClient): ProjectServices
{
    $container = new Container();
    $container->instance(OtelTraceApiClientInterface::class, $apiClient);

    return new ProjectServices($container, ProjectsConfig::fromArray([]), new LangfuseConfig(publicKey: 'pk', secretKey: 'sk'));
}

it('sends an array payload through the otlp client as json', function () {
    $apiClient = Mockery::mock(OtelTraceApiClientInterface::class);
    $apiClient->shouldReceive('send')
        ->once()
        ->with('{"resourceSpans":[{"scopeSpans":[{"spans":[{"name":"work"}]}]}]}', 1)
        ->andReturn(OtelExportResult::success());

    (new SendOtelBatchJob(otelPayload(), 1, 'default'))->handle(otelJobProjects($apiClient));
});

it('sends an encoded json payload byte for byte', function () {
    $json = '{"resourceSpans":[{"scopeSpans":[{"spans":[{"name":"caf\u00e9 \\"q\\" \\/","traceId":"0192f1b42c7e7a1b8d3e9f0a1b2c3d4e"}]}]}]}';

    $apiClient = Mockery::mock(OtelTraceApiClientInterface::class);
    $apiClient->shouldReceive('send')
        ->once()
        ->with($json, 3)
        ->andReturn(OtelExportResult::success());

    (new SendOtelBatchJob($json, 3, 'default'))->handle(otelJobProjects($apiClient));
});

it('sends a job queued by 0.5.0 with its original payload, span count and queue', function () {
    $job = unserialize(file_get_contents(__DIR__ . '/../../Fixtures/Queue/send-otel-batch-job-0.5.0.txt'));

    expect($job)->toBeInstanceOf(SendOtelBatchJob::class)
        ->and($job->spanCount)->toBe(2)
        ->and($job->queue)->toBe('langfuse-traces')
        ->and($job->project)->toBeNull();

    $apiClient = Mockery::mock(OtelTraceApiClientInterface::class);
    $apiClient->shouldReceive('send')
        ->once()
        ->with(
            '{"resourceSpans":[{"resource":{"attributes":[{"key":"service.name","value":{"stringValue":"my-app"}}]},'
            . '"scopeSpans":[{"scope":{"name":"langfuse-laravel","version":"0.5.0"},"spans":['
            . '{"traceId":"0192f1b42c7e7a1b8d3e9f0a1b2c3d4e","spanId":"0192f1b42c7e7a1b","name":"queued-work","kind":1,'
            . '"startTimeUnixNano":"1704067200000000000","endTimeUnixNano":"1704067201000000000",'
            . '"attributes":[{"key":"langfuse.observation.input","value":{"stringValue":"café \\"quoted\\" / path"}}]},'
            . '{"traceId":"0192f1b42c7e7a1b8d3e9f0a1b2c3d4e","spanId":"0192f1b42c7e7a1c","parentSpanId":"0192f1b42c7e7a1b",'
            . '"name":"child","kind":1,"startTimeUnixNano":"1704067200100000000","endTimeUnixNano":"1704067200900000000"}]}]}]}',
            2,
        )
        ->andReturn(OtelExportResult::success());

    $job->handle(otelJobProjects($apiClient));
});

it('does not retry a partial success, which the otlp spec forbids', function () {
    $apiClient = Mockery::mock(OtelTraceApiClientInterface::class);
    $apiClient->shouldReceive('send')->once()->andReturn(OtelExportResult::partial(1, 'one span rejected'));

    (new SendOtelBatchJob(otelPayload(), 1, 'default'))->handle(otelJobProjects($apiClient));

    expect(true)->toBeTrue();
});

it('drops a non-retryable batch and logs it', function () {
    Log::shouldReceive('warning')
        ->once()
        ->with('Langfuse OTLP batch dropped', Mockery::on(function (array $context) {
            return $context['status'] === 400 && $context['message'] === 'bad payload';
        }));

    $apiClient = Mockery::mock(OtelTraceApiClientInterface::class);
    $apiClient->shouldReceive('send')
        ->once()
        ->andReturn(OtelExportResult::failed(status: 400, retryable: false, errorMessage: 'bad payload'));

    (new SendOtelBatchJob(otelPayload(), 1, 'default'))->handle(otelJobProjects($apiClient));
});

it('throws so the worker retries a retryable status', function () {
    $apiClient = Mockery::mock(OtelTraceApiClientInterface::class);
    $apiClient->shouldReceive('send')
        ->once()
        ->andReturn(OtelExportResult::failed(status: 503, retryable: true, errorMessage: 'unavailable'));

    (new SendOtelBatchJob(otelPayload(), 1, 'default'))->handle(otelJobProjects($apiClient));
})->throws(LangfuseExportRetryException::class);

it('throws so the worker retries a transport error', function () {
    $apiClient = Mockery::mock(OtelTraceApiClientInterface::class);
    $apiClient->shouldReceive('send')->once()->andReturn(OtelExportResult::transportError('connection reset'));

    (new SendOtelBatchJob(otelPayload(), 1, 'default'))->handle(otelJobProjects($apiClient));
})->throws(LangfuseExportRetryException::class);

it('releases the job for the given Retry-After instead of throwing', function () {
    $apiClient = Mockery::mock(OtelTraceApiClientInterface::class);
    $apiClient->shouldReceive('send')
        ->once()
        ->andReturn(OtelExportResult::failed(status: 429, retryable: true, retryAfterSeconds: 30));

    $queueJob = Mockery::mock(QueueJobContract::class);
    $queueJob->shouldReceive('release')->once()->with(30);
    $queueJob->shouldReceive('isReleased')->andReturn(true);

    $job = new SendOtelBatchJob(otelPayload(), 1, 'default');
    $job->setJob($queueJob);

    $job->handle(otelJobProjects($apiClient));
});

it('retries with an increasing backoff', function () {
    $job = new SendOtelBatchJob(otelPayload(), 1, 'default');

    expect($job->tries)->toBe(3)
        ->and($job->backoff())->toBe([10, 60, 300]);
});

it('logs the dropped span count when it fails permanently', function () {
    Log::shouldReceive('warning')
        ->once()
        ->with('Langfuse OTLP batch failed permanently', Mockery::on(function (array $context) {
            return $context['spans'] === 7 && $context['message'] === 'gone';
        }));

    (new SendOtelBatchJob(otelPayload(), 7, 'default'))->failed(new RuntimeException('gone'));

    expect(true)->toBeTrue();
});

it('sets the queue via onQueue', function () {
    expect((new SendOtelBatchJob(otelPayload(), 1, 'default'))->queue)->toBeNull()
        ->and((new SendOtelBatchJob(otelPayload(), 1, 'default'))->onQueue('langfuse')->queue)->toBe('langfuse');
});
