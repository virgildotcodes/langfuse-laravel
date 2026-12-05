<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Api;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use VirgilDotCodes\Langfuse\Api\Concerns\ReadsFailedResponses;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Contracts\ScoreApiClientInterface;
use VirgilDotCodes\Langfuse\Dto\ScoreListResponse;
use VirgilDotCodes\Langfuse\Dto\ScoreQuery;
use VirgilDotCodes\Langfuse\Dto\ScoreResponse;
use VirgilDotCodes\Langfuse\Dto\ScoreWriteResult;
use VirgilDotCodes\Langfuse\Tracing\ProjectFrame;

/**
 * Owns every score call. Reads use v3; writes POST arrays of encoded scores
 * to /api/public/scores, for both the synchronous batcher and the queued job.
 */
class ScoreApiClient implements ScoreApiClientInterface
{
    use ReadsFailedResponses;

    /** Everything the get-by-id lookup can return about a single score. */
    private const ALL_FIELDS = 'details,subject,annotation';

    /** Statuses worth retrying, the same set the OTLP export retries. */
    private const RETRYABLE_STATUSES = [429, 502, 503, 504];

    public function __construct(
        private readonly LangfuseConfig $config,
    ) {}

    /**
     * @param list<string> $scores
     */
    public function send(array $scores): ScoreWriteResult
    {
        return ProjectFrame::delivering(function () use ($scores): ScoreWriteResult {
            try {
                return $this->doSend($scores);
            } catch (\Throwable $throwable) {
                Log::warning('Langfuse score write error', ['message' => $throwable->getMessage()]);

                return ScoreWriteResult::transportError($throwable->getMessage());
            }
        });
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
     * Redirects are not followed: a redirected POST comes back as a GET, which
     * lists scores with a 200 instead of writing them. Only 202 and 207 mean
     * the array was written; any other status is a failed write.
     *
     * @param list<string> $scores
     */
    private function doSend(array $scores): ScoreWriteResult
    {
        $response = Http::withHeaders([
            'Authorization' => $this->config->authHeader(),
        ])
            ->withoutRedirecting()
            ->timeout($this->config->requestTimeout)
            ->withBody('[' . implode(',', $scores) . ']', 'application/json')
            ->post($this->config->scoresUrl());

        if ($response->status() === 207) {
            return $this->reportRejections($response);
        }

        if ($response->status() !== 202) {
            return $this->readFailure($response, count($scores));
        }

        return ScoreWriteResult::accepted($response->status(), count($scores));
    }

    private function readFailure(Response $response, int $scores): ScoreWriteResult
    {
        $status = $response->status();
        $retryable = in_array($status, self::RETRYABLE_STATUSES, true);
        $body = $this->truncatedBody($response);

        Log::warning('Langfuse score write failed', [
            'status' => $status,
            'retryable' => $retryable,
            'scores' => $scores,
            'body' => $body,
        ]);

        return ScoreWriteResult::failed(
            status: $status,
            retryable: $retryable,
            retryAfterSeconds: $this->retryAfter($response),
            errorMessage: $body,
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
