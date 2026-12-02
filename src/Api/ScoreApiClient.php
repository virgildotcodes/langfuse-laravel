<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Api;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Contracts\IngestionApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\ScoreApiClientInterface;
use VirgilDotCodes\Langfuse\Dto\IngestionBatch;
use VirgilDotCodes\Langfuse\Dto\IngestionResponse;
use VirgilDotCodes\Langfuse\Dto\ScoreListResponse;
use VirgilDotCodes\Langfuse\Dto\ScoreQuery;
use VirgilDotCodes\Langfuse\Dto\ScoreResponse;
use VirgilDotCodes\Langfuse\Dto\ScoreWriteResult;

/**
 * Owns every score call. Reads use v3; writes POST arrays of serialized scores
 * to /api/public/scores, for both the synchronous batcher and the queued job.
 */
class ScoreApiClient implements ScoreApiClientInterface
{
    /** Everything the get-by-id lookup can return about a single score. */
    private const ALL_FIELDS = 'details,subject,annotation';

    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /** Statuses worth retrying, the same set the OTLP export retries. */
    private const RETRYABLE_STATUSES = [429, 502, 503, 504];

    public function __construct(
        private readonly LangfuseConfig $config,
        private readonly IngestionApiClientInterface $ingestionApiClient,
    ) {}

    public function ingest(IngestionBatch $batch): ?IngestionResponse
    {
        return $this->ingestionApiClient->send($batch);
    }

    /**
     * @param list<array<string, mixed>> $scores
     */
    public function send(array $scores): ScoreWriteResult
    {
        try {
            return $this->doSend($scores);
        } catch (\Throwable $throwable) {
            Log::warning('Langfuse score write error', ['message' => $throwable->getMessage()]);

            return ScoreWriteResult::transportError($throwable->getMessage());
        }
    }

    public function get(string $scoreId): ?ScoreResponse
    {
        try {
            return $this->doGet($scoreId);
        } catch (\Throwable $throwable) {
            Log::warning('Langfuse score fetch error', ['message' => $throwable->getMessage()]);

            return null;
        }
    }

    public function getMany(?ScoreQuery $query = null): ?ScoreListResponse
    {
        try {
            return $this->doGetMany($query);
        } catch (\Throwable $throwable) {
            Log::warning('Langfuse score list error', ['message' => $throwable->getMessage()]);

            return null;
        }
    }

    public function delete(string $scoreId): bool
    {
        try {
            return $this->doDelete($scoreId);
        } catch (\Throwable $throwable) {
            Log::warning('Langfuse score delete error', ['message' => $throwable->getMessage()]);

            return false;
        }
    }

    /**
     * @param list<array<string, mixed>> $scores
     */
    private function doSend(array $scores): ScoreWriteResult
    {
        $response = Http::withHeaders([
            'Authorization' => $this->config->authHeader(),
        ])
            ->timeout($this->config->requestTimeout)
            ->withBody(json_encode($scores, self::JSON_FLAGS), 'application/json')
            ->post($this->config->scoresUrl());

        if (! $response->successful()) {
            return $this->readFailure($response, count($scores));
        }

        if ($response->status() === 207) {
            return $this->reportRejections($response);
        }

        return ScoreWriteResult::accepted($response->status(), count($scores));
    }

    private function readFailure(Response $response, int $scores): ScoreWriteResult
    {
        $status = $response->status();
        $retryable = in_array($status, self::RETRYABLE_STATUSES, true);

        Log::warning('Langfuse score write failed', [
            'status' => $status,
            'retryable' => $retryable,
            'scores' => $scores,
            'body' => $response->body(),
        ]);

        $retryAfter = $response->header('Retry-After');

        return ScoreWriteResult::failed(
            status: $status,
            retryable: $retryable,
            retryAfterSeconds: ctype_digit($retryAfter) ? (int) $retryAfter : null,
            errorMessage: $response->body(),
        );
    }

    /**
     * A 207 carries `{accepted, rejected, errors: [{message}]}`; it is logged
     * here, once, and never retried.
     */
    private function reportRejections(Response $response): ScoreWriteResult
    {
        $accepted = $response->json('accepted');
        $rejected = $response->json('rejected');
        $errors = $this->errorMessages($response->json('errors'));

        $result = ScoreWriteResult::partial(
            acceptedScores: is_int($accepted) ? $accepted : 0,
            rejectedScores: is_int($rejected) ? $rejected : 0,
            errors: $errors,
        );

        Log::warning('Langfuse rejected scores', [
            'accepted' => $result->acceptedScores,
            'rejected' => $result->rejectedScores,
            'errors' => $result->errors,
        ]);

        return $result;
    }

    /**
     * @return list<string>
     */
    private function errorMessages(mixed $errors): array
    {
        $messages = array_map(
            fn(mixed $error): mixed => is_array($error) ? ($error['message'] ?? null) : null,
            is_array($errors) ? array_values($errors) : [],
        );

        return array_values(array_filter($messages, is_string(...)));
    }

    /**
     * v3 has no get-by-id route: a single score is an `id` filter on the list.
     */
    private function doGet(string $scoreId): ?ScoreResponse
    {
        $response = $this->request([
            'id' => $scoreId,
            'fields' => self::ALL_FIELDS,
            'limit' => 1,
        ]);

        if ($response === null) {
            Log::warning('Langfuse score fetch failed', ['scoreId' => $scoreId]);

            return null;
        }

        return $response->data[0] ?? null;
    }

    private function doGetMany(?ScoreQuery $query): ?ScoreListResponse
    {
        $response = $this->request($query?->toQuery() ?? []);

        if ($response === null) {
            Log::warning('Langfuse score list failed');
        }

        return $response;
    }

    /**
     * @param  array<string, string|int|float>  $parameters
     */
    private function request(array $parameters): ?ScoreListResponse
    {
        $response = Http::withHeaders([
            'Authorization' => $this->config->authHeader(),
            'Content-Type' => 'application/json',
        ])
            ->timeout($this->config->requestTimeout)
            ->get($this->config->scoresV3Url(), $parameters);

        if (! $response->successful()) {
            Log::warning('Langfuse score request failed', ['status' => $response->status()]);

            return null;
        }

        /** @var array<string, mixed> $data */
        $data = $response->json() ?? [];

        return ScoreListResponse::fromArray($data);
    }

    private function doDelete(string $scoreId): bool
    {
        // Intentional: reads use the v3 scores endpoint, but the spec only
        // exposes DELETE on the unversioned endpoint (scoresUrl, not
        // scoresV3Url). Do not "consolidate" this - there is no v3 DELETE.
        $response = Http::withHeaders([
            'Authorization' => $this->config->authHeader(),
        ])
            ->timeout($this->config->requestTimeout)
            ->delete($this->config->scoresUrl($scoreId));

        if (! $response->successful()) {
            Log::warning('Langfuse score delete failed', [
                'status' => $response->status(),
                'scoreId' => $scoreId,
            ]);

            return false;
        }

        return true;
    }
}
