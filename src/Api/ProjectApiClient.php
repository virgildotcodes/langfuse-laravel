<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Api;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Contracts\ProjectApiClientInterface;

class ProjectApiClient implements ProjectApiClientInterface
{
    public function __construct(
        private readonly LangfuseConfig $config,
    ) {}

    /**
     * One request, never retried or cached. Redirects are not followed: a
     * login page or a proxy answering in Langfuse's place says nothing about
     * the keys.
     */
    public function authCheck(string $project): bool
    {
        if (! $this->canAsk($project)) {
            return false;
        }

        try {
            $response = Http::withHeaders(['Authorization' => $this->config->authHeader()])
                ->withoutRedirecting()
                ->timeout($this->config->requestTimeout)
                ->get($this->config->projectsUrl());
        } catch (Throwable $throwable) {
            return $this->fail($project, ['failure' => self::failureOf($throwable)]);
        }

        return $this->namesAProject($project, $response);
    }

    /**
     * Disabled, it asks nothing and says nothing; without a key, it says so.
     */
    private function canAsk(string $project): bool
    {
        if (! $this->config->enabled) {
            return false;
        }

        if ($this->config->publicKey === '' || $this->config->secretKey === '') {
            return $this->fail($project, ['failure' => 'missing_credentials']);
        }

        return true;
    }

    /**
     * The body is read only now, so a connection that breaks off after the
     * headers fails here rather than in the request above.
     */
    private function namesAProject(string $project, Response $response): bool
    {
        if (! $response->successful()) {
            return $this->fail($project, ['status' => $response->status()]);
        }

        try {
            $body = $response->body();
        } catch (Throwable) {
            return $this->fail($project, ['failure' => 'connection']);
        }

        if (self::firstProjectId($body) === '') {
            return $this->fail($project, ['failure' => 'invalid_response']);
        }

        return true;
    }

    /**
     * The id of the first project in the body's `data` list, or '' when there is none.
     * Decoded here, with flags of its own rather than the application's
     * Response::$defaultJsonDecodingFlags, so a body that is not JSON cannot
     * throw, and into objects, so a JSON object keyed 0, 1… is not a list.
     */
    private static function firstProjectId(string $body): string
    {
        $data = self::property(json_decode($body, false), 'data');
        $id = is_array($data) ? self::property($data[0] ?? null, 'id') : null;

        return is_string($id) ? $id : '';
    }

    private static function property(mixed $object, string $name): mixed
    {
        return $object instanceof \stdClass ? ($object->{$name} ?? null) : null;
    }

    /**
     * cURL error 28 is a timeout; anything else that kept the request from an
     * answer is a connection failure.
     */
    private static function failureOf(Throwable $throwable): string
    {
        if (! $throwable instanceof ConnectionException) {
            return 'error';
        }

        return str_contains($throwable->getMessage(), 'cURL error 28') ? 'timeout' : 'connection';
    }

    /**
     * @param array<string, int|string> $reason
     */
    private function fail(string $project, array $reason): bool
    {
        Log::warning('Langfuse auth check failed', ['project' => $project, ...$reason]);

        return false;
    }
}
