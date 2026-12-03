<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Api;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Contracts\OtelTraceApiClientInterface;
use VirgilDotCodes\Langfuse\Dto\OtelExportResult;
use VirgilDotCodes\Langfuse\Dto\Otlp\OtlpExportRequest;

/**
 * Posts OTLP/JSON to `/api/public/otel/v1/traces`.
 *
 * The `x-langfuse-ingestion-version: 4` header is what makes writes land in the
 * v4 model in real time; without it Langfuse can take 10-15 minutes to show the
 * data. v3 servers ignore the header.
 */
class OtelTraceApiClient implements OtelTraceApiClientInterface
{
    /** How an array payload is encoded before it is sent. */
    public const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /** Statuses the OTLP spec says a client may retry. */
    private const RETRYABLE_STATUSES = [429, 502, 503, 504];

    public function __construct(
        private readonly LangfuseConfig $config,
    ) {}

    public function export(OtlpExportRequest $request): OtelExportResult
    {
        return $this->sendArray($request->toArray(), $request->spanCount());
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function exportRaw(array $payload): OtelExportResult
    {
        return $this->sendArray($payload, 0);
    }

    /**
     * Posts an OTLP/JSON body as given, once: retrying is the caller's call.
     * Every outcome but a plain success is logged once.
     */
    public function send(string $json, int $spanCount): OtelExportResult
    {
        try {
            return $this->post($json, $spanCount);
        } catch (\Throwable $throwable) {
            return $this->transportError($throwable, $spanCount);
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function sendArray(array $payload, int $spanCount): OtelExportResult
    {
        try {
            $json = json_encode($payload, self::JSON_FLAGS);
        } catch (\Throwable $throwable) {
            return $this->transportError($throwable, $spanCount);
        }

        return $this->send($json, $spanCount);
    }

    private function transportError(\Throwable $throwable, int $spanCount): OtelExportResult
    {
        Log::warning('Langfuse OTLP export error', [
            'message' => $throwable->getMessage(),
            'spans' => $spanCount,
        ]);

        return OtelExportResult::transportError($throwable->getMessage());
    }

    private function post(string $body, int $spanCount): OtelExportResult
    {
        $headers = [
            'Authorization' => $this->config->authHeader(),
            'x-langfuse-ingestion-version' => '4',
        ];

        if ($this->config->compression) {
            $compressed = gzencode($body);

            if ($compressed !== false) {
                $body = $compressed;
                $headers['Content-Encoding'] = 'gzip';
            }
        }

        $response = Http::withHeaders($headers)
            ->timeout($this->config->requestTimeout)
            ->withBody($body, 'application/json')
            ->post($this->config->otelTracesUrl());

        return $response->successful()
            ? $this->readPartialSuccess($response, $spanCount)
            : $this->readFailure($response, $spanCount);
    }

    private function readPartialSuccess(Response $response, int $spanCount): OtelExportResult
    {
        /** @var array<string, mixed>|null $partial */
        $partial = $response->json('partialSuccess');

        if (! is_array($partial) || $partial === []) {
            return OtelExportResult::success();
        }

        return $this->reportPartialSuccess($partial, $spanCount);
    }

    /**
     * @param array<string, mixed> $partial
     */
    private function reportPartialSuccess(array $partial, int $spanCount): OtelExportResult
    {
        // OTLP/JSON writes int64 fields as strings; some servers write numbers.
        $rejected = is_numeric($partial['rejectedSpans'] ?? null) ? (int) $partial['rejectedSpans'] : 0;
        $message = is_string($partial['errorMessage'] ?? null) ? $partial['errorMessage'] : null;

        Log::warning('Langfuse OTLP partial success', [
            'rejectedSpans' => $rejected,
            'errorMessage' => $message,
            'spans' => $spanCount,
        ]);

        return OtelExportResult::partial($rejected, $message);
    }

    private function readFailure(Response $response, int $spanCount): OtelExportResult
    {
        $status = $response->status();
        $retryable = in_array($status, self::RETRYABLE_STATUSES, true);

        Log::warning('Langfuse OTLP export failed', [
            'status' => $status,
            'retryable' => $retryable,
            'body' => $response->body(),
            'spans' => $spanCount,
        ]);

        return OtelExportResult::failed(
            status: $status,
            retryable: $retryable,
            retryAfterSeconds: $this->retryAfter($response),
            errorMessage: $response->body(),
        );
    }

    private function retryAfter(Response $response): ?int
    {
        $header = $response->header('Retry-After');

        return ctype_digit($header) ? (int) $header : null;
    }
}
