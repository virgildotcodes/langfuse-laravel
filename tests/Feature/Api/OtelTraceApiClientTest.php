<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use VirgilDotCodes\Langfuse\Api\OtelTraceApiClient;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Dto\Otlp\OtlpAttribute;
use VirgilDotCodes\Langfuse\Dto\Otlp\OtlpExportRequest;
use VirgilDotCodes\Langfuse\Dto\Otlp\OtlpSpan;

const OTEL_URL = 'cloud.langfuse.com/api/public/otel/v1/traces';

function exportRequest(): OtlpExportRequest
{
    return new OtlpExportRequest(
        spans: [new OtlpSpan(
            traceId: '0192f1b42c7e7a1b8d3e9f0a1b2c3d4e',
            spanId: '0192f1b42c7e7a1b',
            parentSpanId: null,
            name: 'work',
            startTimeUnixNano: '1704067200000000000',
            endTimeUnixNano: '1704067201000000000',
        )],
        resourceAttributes: [OtlpAttribute::string('service.name', 'my-app')],
        scopeName: 'langfuse-laravel',
        scopeVersion: '0.5.0',
    );
}

function otelConfig(bool $compression = false): LangfuseConfig
{
    return new LangfuseConfig(
        publicKey: 'pk-test',
        secretKey: 'sk-test',
        baseUrl: 'https://cloud.langfuse.com',
        compression: $compression,
    );
}

it('posts the otlp payload to the traces endpoint with the ingestion version header', function () {
    Http::fake([OTEL_URL => Http::response([])]);

    $config = otelConfig();
    $result = (new OtelTraceApiClient($config))->export(exportRequest());

    expect($result->accepted)->toBeTrue()
        ->and($result->retryable)->toBeFalse();

    Http::assertSent(function ($request) use ($config) {
        $body = json_decode($request->body(), true);

        return $request->url() === 'https://cloud.langfuse.com/api/public/otel/v1/traces'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', $config->authHeader())
            && $request->hasHeader('Content-Type', 'application/json')
            && $request->hasHeader('x-langfuse-ingestion-version', '4')
            && ! $request->hasHeader('Content-Encoding')
            && $body['resourceSpans'][0]['scopeSpans'][0]['spans'][0]['name'] === 'work';
    });
});

it('gzips the body when compression is enabled', function () {
    Http::fake([OTEL_URL => Http::response([])]);

    (new OtelTraceApiClient(otelConfig(compression: true)))->export(exportRequest());

    Http::assertSent(function ($request) {
        $decoded = gzdecode($request->body());

        return $request->hasHeader('Content-Encoding', 'gzip')
            && is_string($decoded)
            && str_contains($decoded, '"resourceSpans"');
    });
});

it('treats an empty object as success', function () {
    Http::fake([OTEL_URL => Http::response([])]);

    $result = (new OtelTraceApiClient(otelConfig()))->export(exportRequest());

    expect($result->accepted)->toBeTrue()
        ->and($result->rejectedSpans)->toBe(0)
        ->and($result->hasPartialFailure())->toBeFalse();
});

it('reports and logs a partial success without asking for a retry', function () {
    Log::shouldReceive('warning')
        ->once()
        ->with('Langfuse OTLP partial success', Mockery::on(function (array $context) {
            return $context['rejectedSpans'] === 2 && $context['errorMessage'] === 'two spans dropped';
        }));

    Http::fake([
        OTEL_URL => Http::response([
            'partialSuccess' => ['rejectedSpans' => 2, 'errorMessage' => 'two spans dropped'],
        ]),
    ]);

    $result = (new OtelTraceApiClient(otelConfig()))->export(exportRequest());

    expect($result->accepted)->toBeTrue()
        ->and($result->retryable)->toBeFalse()
        ->and($result->rejectedSpans)->toBe(2)
        ->and($result->errorMessage)->toBe('two spans dropped')
        ->and($result->hasPartialFailure())->toBeTrue();
});

it('drops a 400 without asking for a retry', function () {
    Log::shouldReceive('warning')
        ->once()
        ->with('Langfuse OTLP export failed', Mockery::on(function (array $context) {
            return $context['status'] === 400 && $context['retryable'] === false;
        }));

    Http::fake([OTEL_URL => Http::response('Bad Request', 400)]);

    $result = (new OtelTraceApiClient(otelConfig()))->export(exportRequest());

    expect($result->accepted)->toBeFalse()
        ->and($result->retryable)->toBeFalse()
        ->and($result->status)->toBe(400);
});

it('reports a 429 as retryable with the Retry-After delay', function () {
    Log::shouldReceive('warning')->once()->with('Langfuse OTLP export failed', Mockery::any());

    Http::fake([OTEL_URL => Http::response('Too Many Requests', 429, ['Retry-After' => '30'])]);

    $result = (new OtelTraceApiClient(otelConfig()))->export(exportRequest());

    expect($result->accepted)->toBeFalse()
        ->and($result->retryable)->toBeTrue()
        ->and($result->status)->toBe(429)
        ->and($result->retryAfterSeconds)->toBe(30);
});

it('reports the other retryable statuses', function (int $status) {
    Log::shouldReceive('warning')->once()->with('Langfuse OTLP export failed', Mockery::any());

    Http::fake([OTEL_URL => Http::response('', $status)]);

    $result = (new OtelTraceApiClient(otelConfig()))->export(exportRequest());

    expect($result->retryable)->toBeTrue()
        ->and($result->retryAfterSeconds)->toBeNull();
})->with([502, 503, 504]);

it('returns a retryable transport error and logs when the request throws', function () {
    Log::shouldReceive('warning')
        ->once()
        ->with('Langfuse OTLP export error', Mockery::on(function (array $context) {
            return str_contains($context['message'], 'Connection refused');
        }));

    Http::fake([OTEL_URL => fn() => throw new \Exception('Connection refused')]);

    $result = (new OtelTraceApiClient(otelConfig()))->export(exportRequest());

    expect($result->accepted)->toBeFalse()
        ->and($result->retryable)->toBeTrue()
        ->and($result->status)->toBeNull();
});

it('exports a raw payload for the queue job', function () {
    Http::fake([OTEL_URL => Http::response([])]);

    $payload = ['resourceSpans' => [['scopeSpans' => [['spans' => [['name' => 'raw']]]]]]];

    $result = (new OtelTraceApiClient(otelConfig()))->exportRaw($payload);

    expect($result->accepted)->toBeTrue();

    Http::assertSent(function ($request) {
        return json_decode($request->body(), true)['resourceSpans'][0]['scopeSpans'][0]['spans'][0]['name'] === 'raw';
    });
});

it('sends an encoded OTLP JSON body byte for byte', function () {
    Http::fake([OTEL_URL => Http::response('', 200)]);

    $json = '{"resourceSpans":[{"scopeSpans":[{"spans":[{"name":"café \"quoted\"","traceId":"0192f1b42c7e7a1b8d3e9f0a1b2c3d4e"}]}]}]}';
    $config = otelConfig();

    $result = (new OtelTraceApiClient($config))->send($json, 1);

    expect($result->accepted)->toBeTrue();

    Http::assertSent(fn($request): bool => $request->url() === 'https://cloud.langfuse.com/api/public/otel/v1/traces'
        && $request->body() === $json
        && $request->hasHeader('Authorization', $config->authHeader())
        && $request->hasHeader('Content-Type', 'application/json')
        && $request->hasHeader('x-langfuse-ingestion-version', '4'));
});

it('gzips a sent body when compression is enabled', function () {
    Http::fake([OTEL_URL => Http::response('', 200)]);

    $json = '{"resourceSpans":[]}';

    (new OtelTraceApiClient(otelConfig(compression: true)))->send($json, 0);

    Http::assertSent(fn($request): bool => $request->hasHeader('Content-Encoding', 'gzip')
        && gzdecode($request->body()) === $json);
});

it('reads a rejected span count the server writes as an int64 string', function () {
    Log::shouldReceive('warning')
        ->once()
        ->with('Langfuse OTLP partial success', Mockery::on(fn(array $context): bool => $context['rejectedSpans'] === 3
            && $context['errorMessage'] === 'three spans dropped'));

    Http::fake([OTEL_URL => Http::response(['partialSuccess' => ['rejectedSpans' => '3', 'errorMessage' => 'three spans dropped']])]);

    $result = (new OtelTraceApiClient(otelConfig()))->send('{"resourceSpans":[]}', 4);

    expect($result->accepted)->toBeTrue()
        ->and($result->rejectedSpans)->toBe(3)
        ->and($result->hasPartialFailure())->toBeTrue();
});

it('logs the span count of a failed send and reports it retryable', function () {
    Log::shouldReceive('warning')
        ->once()
        ->with('Langfuse OTLP export failed', Mockery::on(fn(array $context): bool => $context['status'] === 503
            && $context['spans'] === 4));

    Http::fake([OTEL_URL => Http::response('', 503)]);

    $result = (new OtelTraceApiClient(otelConfig()))->send('{"resourceSpans":[]}', 4);

    expect($result->accepted)->toBeFalse()
        ->and($result->retryable)->toBeTrue();
});

it('reports a transport error of a send as retryable and logs it once', function () {
    Log::shouldReceive('warning')
        ->once()
        ->with('Langfuse OTLP export error', Mockery::on(fn(array $context): bool => str_contains($context['message'], 'Connection refused')
            && $context['spans'] === 4));

    Http::fake([OTEL_URL => fn() => throw new \Exception('Connection refused')]);

    $result = (new OtelTraceApiClient(otelConfig()))->send('{"resourceSpans":[]}', 4);

    expect($result->accepted)->toBeFalse()
        ->and($result->retryable)->toBeTrue();
});

it('clamps a Retry-After delay into one second to five minutes', function (string $header, int $seconds) {
    Log::spy();
    Http::fake([OTEL_URL => Http::response('Too Many Requests', 429, ['Retry-After' => $header])]);

    $result = (new OtelTraceApiClient(otelConfig()))->send('{"resourceSpans":[]}', 1);

    expect($result->retryAfterSeconds)->toBe($seconds);
})->with([
    'a day' => ['86400', 300],
    'zero' => ['0', 1],
    'within the window' => ['30', 30],
]);

it('ignores a Retry-After that is not a number of seconds', function () {
    Log::spy();
    Http::fake([OTEL_URL => Http::response('Too Many Requests', 429, ['Retry-After' => 'Wed, 21 Oct 2026 07:28:00 GMT'])]);

    $result = (new OtelTraceApiClient(otelConfig()))->send('{"resourceSpans":[]}', 1);

    expect($result->retryAfterSeconds)->toBeNull();
});

it('logs and keeps at most 2 KiB of a failed response body', function (string $body, string $kept) {
    Log::spy();
    Http::fake([OTEL_URL => Http::response($body, 400)]);

    $result = (new OtelTraceApiClient(otelConfig()))->send('{"resourceSpans":[]}', 1);

    expect($result->errorMessage)->toBe($kept);
    expect(strlen((string) $result->errorMessage))->toBeLessThanOrEqual(2048);
    expect(mb_check_encoding((string) $result->errorMessage, 'UTF-8'))->toBeTrue();
    Log::shouldHaveReceived('warning')
        ->with('Langfuse OTLP export failed', Mockery::on(fn(array $context): bool => $context['body'] === $kept))
        ->once();
})->with([
    '10 KiB of ascii' => [str_repeat('x', 10240), str_repeat('x', 2034) . '…[truncated]'],
    'multibyte characters cut on a character boundary' => [str_repeat('€', 3414), str_repeat('€', 678) . '…[truncated]'],
    'a 4-byte character split one byte in' => ['x' . str_repeat('😀', 1000), 'x' . str_repeat('😀', 508) . '…[truncated]'],
    'a 4-byte character split two bytes in' => [str_repeat('😀', 1000), str_repeat('😀', 508) . '…[truncated]'],
    'a 4-byte character split three bytes in' => ['xxx' . str_repeat('😀', 1000), 'xxx' . str_repeat('😀', 507) . '…[truncated]'],
    'a body within the limit' => ['Bad Request', 'Bad Request'],
]);
