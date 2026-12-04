<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Fixtures\ScoreFixtures;
use VirgilDotCodes\Langfuse\Api\ScoreApiClient;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Dto\ScoreListResponse;
use VirgilDotCodes\Langfuse\Dto\ScoreQuery;
use VirgilDotCodes\Langfuse\Dto\ScoreResponse;

beforeEach(function () {
    $this->config = new LangfuseConfig(
        publicKey: 'pk-test',
        secretKey: 'sk-test',
        baseUrl: 'https://test.langfuse.com',
    );
    $this->client = new ScoreApiClient($this->config);
});

/**
 * @return list<array<string, mixed>>
 */
function scoreWriteItems(): array
{
    return [
        ['id' => 'score-1', 'traceId' => 'abcdefabcdefabcdefabcdefabcdefab', 'name' => 'accuracy', 'timestamp' => '2024-01-01T00:00:00.000000Z', 'value' => 0.9],
        ['id' => 'score-2', 'traceId' => 'abcdefabcdefabcdefabcdefabcdefab', 'name' => 'tone', 'timestamp' => '2024-01-01T00:00:00.000000Z', 'value' => 'friendly'],
    ];
}

/**
 * @return list<string>
 */
function encodedScoreWriteItems(): array
{
    return array_map(fn(array $item): string => json_encode($item, JSON_THROW_ON_ERROR), scoreWriteItems());
}

it('treats 202 as accepted', function () {
    Log::spy();
    Http::fake(['test.langfuse.com/api/public/scores' => Http::response(['message' => 'Scores queued'], 202)]);

    $result = $this->client->send(encodedScoreWriteItems());

    expect($result->accepted)->toBeTrue()
        ->and($result->status)->toBe(202)
        ->and($result->acceptedScores)->toBe(2)
        ->and($result->rejectedScores)->toBe(0)
        ->and($result->errors)->toBe([]);

    Log::shouldNotHaveReceived('warning');
    Http::assertSent(fn($request) => $request->method() === 'POST'
        && $request->url() === 'https://test.langfuse.com/api/public/scores'
        && $request->data() === scoreWriteItems());
});

it('reports a partially accepted score batch', function () {
    Log::spy();
    Http::fake(['test.langfuse.com/api/public/scores' => Http::response([
        'accepted' => 1,
        'rejected' => 1,
        'errors' => [['message' => 'Score config not found']],
    ], 207)]);

    $result = $this->client->send(encodedScoreWriteItems());

    Log::shouldHaveReceived('warning')
        ->with('Langfuse rejected scores', [
            'accepted' => 1,
            'rejected' => 1,
            'errors' => ['Score config not found'],
        ])
        ->once();

    expect($result->accepted)->toBeTrue()
        ->and($result->status)->toBe(207)
        ->and($result->acceptedScores)->toBe(1)
        ->and($result->rejectedScores)->toBe(1)
        ->and($result->errors)->toBe(['Score config not found']);
});

it('reports a wholly rejected score batch', function () {
    Log::spy();
    Http::fake(['test.langfuse.com/api/public/scores' => Http::response([
        'accepted' => 0,
        'rejected' => 2,
        'errors' => [['message' => 'Trace not found'], ['message' => 'Invalid value']],
    ], 207)]);

    $result = $this->client->send(encodedScoreWriteItems());

    Log::shouldHaveReceived('warning')
        ->with('Langfuse rejected scores', [
            'accepted' => 0,
            'rejected' => 2,
            'errors' => ['Trace not found', 'Invalid value'],
        ])
        ->once();

    expect($result->status)->toBe(207)
        ->and($result->acceptedScores)->toBe(0)
        ->and($result->rejectedScores)->toBe(2)
        ->and($result->errors)->toBe(['Trace not found', 'Invalid value']);
});

it('does not follow a redirect when writing scores', function () {
    Log::spy();
    Http::fake([
        'test.langfuse.com/api/public/scores' => Http::response('', 302, ['Location' => 'https://secure.langfuse.com/api/public/scores']),
        'secure.langfuse.com/*' => Http::response(['data' => [], 'meta' => []], 200),
    ]);

    $result = $this->client->send(encodedScoreWriteItems());

    expect($result->accepted)->toBeFalse()
        ->and($result->retryable)->toBeFalse()
        ->and($result->status)->toBe(302);

    Http::assertSentCount(1);
    Log::shouldHaveReceived('warning')
        ->with('Langfuse score write failed', Mockery::on(fn(array $context): bool => $context['status'] === 302))
        ->once();
});

it('treats an unexpected 200 as a failed score write', function () {
    Log::spy();
    Http::fake(['test.langfuse.com/api/public/scores' => Http::response(['data' => [], 'meta' => []], 200)]);

    $result = $this->client->send(encodedScoreWriteItems());

    expect($result->accepted)->toBeFalse()
        ->and($result->retryable)->toBeFalse()
        ->and($result->status)->toBe(200);

    Log::shouldHaveReceived('warning')
        ->with('Langfuse score write failed', Mockery::on(fn(array $context): bool => $context['status'] === 200))
        ->once();
});

it('clamps a Retry-After delay into one second to five minutes', function (string $header, int $seconds) {
    Log::spy();
    Http::fake(['test.langfuse.com/api/public/scores' => Http::response('slow down', 429, ['Retry-After' => $header])]);

    $result = $this->client->send(encodedScoreWriteItems());

    expect($result->retryable)->toBeTrue()
        ->and($result->retryAfterSeconds)->toBe($seconds);
})->with([
    'a day' => ['86400', 300],
    'zero' => ['0', 1],
    'within the window' => ['30', 30],
]);

it('ignores a Retry-After that is not a number of seconds', function () {
    Log::spy();
    Http::fake(['test.langfuse.com/api/public/scores' => Http::response('slow down', 429, ['Retry-After' => 'Wed, 21 Oct 2026 07:28:00 GMT'])]);

    $result = $this->client->send(encodedScoreWriteItems());

    expect($result->retryAfterSeconds)->toBeNull();
});

it('logs and keeps at most 2 KiB of a failed response body', function (string $body, string $kept) {
    Log::spy();
    Http::fake(['test.langfuse.com/api/public/scores' => Http::response($body, 400)]);

    $result = $this->client->send(encodedScoreWriteItems());

    expect($result->errorMessage)->toBe($kept);
    expect(strlen((string) $result->errorMessage))->toBeLessThanOrEqual(2048);
    expect(mb_check_encoding((string) $result->errorMessage, 'UTF-8'))->toBeTrue();
    Log::shouldHaveReceived('warning')
        ->with('Langfuse score write failed', Mockery::on(fn(array $context): bool => $context['body'] === $kept))
        ->once();
})->with([
    '10 KiB of ascii' => [str_repeat('x', 10240), str_repeat('x', 2034) . '…[truncated]'],
    'multibyte characters cut on a character boundary' => [str_repeat('€', 3414), str_repeat('€', 678) . '…[truncated]'],
    'a 4-byte character split one byte in' => ['x' . str_repeat('😀', 1000), 'x' . str_repeat('😀', 508) . '…[truncated]'],
    'a 4-byte character split two bytes in' => [str_repeat('😀', 1000), str_repeat('😀', 508) . '…[truncated]'],
    'a 4-byte character split three bytes in' => ['xxx' . str_repeat('😀', 1000), 'xxx' . str_repeat('😀', 507) . '…[truncated]'],
    'a body within the limit' => ['Invalid request', 'Invalid request'],
]);

it('deletes score successfully', function () {
    Http::fake([
        'test.langfuse.com/api/public/scores/*' => Http::response('', 204),
    ]);

    expect($this->client->delete('score-123'))->toBeTrue();

    Http::assertSent(function ($request) {
        return $request->method() === 'DELETE'
            && str_contains($request->url(), '/api/public/scores/score-123')
            && $request->hasHeader('Authorization', 'Basic ' . base64_encode('pk-test:sk-test'));
    });
});

it('returns false on http error', function () {
    Http::fake([
        'test.langfuse.com/api/public/scores/*' => Http::response('Not Found', 404),
    ]);

    expect($this->client->delete('nonexistent'))->toBeFalse();
});

it('returns false on network error', function () {
    Http::fake([
        'test.langfuse.com/api/public/scores/*' => fn() => throw new \Exception('Connection refused'),
    ]);

    expect($this->client->delete('score-123'))->toBeFalse();
});

it('fetches a single score with an id filter on v3', function () {
    Http::fake([
        'test.langfuse.com/api/public/v3/scores*' => Http::response([
            'data' => [ScoreFixtures::numericScore()],
            'meta' => ['limit' => 1],
        ]),
    ]);

    $result = $this->client->get('score-abc');

    expect($result)->toBeInstanceOf(ScoreResponse::class)
        ->and($result->id)->toBe('score-abc')
        ->and($result->dataType)->toBe('NUMERIC')
        ->and($result->value)->toBe(0.95);

    Http::assertSent(function ($request) {
        $url = $request->url();

        return $request->method() === 'GET'
            && str_contains($url, '/api/public/v3/scores?')
            && str_contains($url, 'id=score-abc')
            && str_contains($url, 'limit=1')
            && str_contains(urldecode($url), 'fields=details,subject,annotation')
            && $request->hasHeader('Authorization', 'Basic ' . base64_encode('pk-test:sk-test'));
    });
});

it('returns null when the id filter matches nothing', function () {
    Http::fake([
        'test.langfuse.com/api/public/v3/scores*' => Http::response(['data' => [], 'meta' => ['limit' => 1]]),
    ]);

    expect($this->client->get('missing'))->toBeNull();
});

it('returns null when a single score is not found', function () {
    Http::fake([
        'test.langfuse.com/api/public/v3/scores*' => Http::response('Not Found', 404),
    ]);

    expect($this->client->get('missing'))->toBeNull();
});

it('returns null when a single score fetch errors', function () {
    Http::fake([
        'test.langfuse.com/api/public/v3/scores*' => fn() => throw new \Exception('Connection refused'),
    ]);

    expect($this->client->get('score-abc'))->toBeNull();
});

it('fetches many scores with cursor meta', function () {
    Http::fake([
        'test.langfuse.com/api/public/v3/scores*' => Http::response(ScoreFixtures::scoreList()),
    ]);

    $result = $this->client->getMany();

    expect($result)->toBeInstanceOf(ScoreListResponse::class)
        ->and($result->data)->toHaveCount(2)
        ->and($result->data[0]->id)->toBe('score-abc')
        ->and($result->data[1]->id)->toBe('score-cat')
        ->and($result->meta->limit)->toBe(50)
        ->and($result->meta->cursor)->toBe('eyJpZCI6InNjb3JlLWNhdCJ9')
        ->and($result->meta->hasMore())->toBeTrue();
});

it('passes query filters when fetching many scores', function () {
    Http::fake([
        'test.langfuse.com/api/public/v3/scores*' => Http::response(ScoreFixtures::scoreList()),
    ]);

    $this->client->getMany(new ScoreQuery(
        limit: 25,
        cursor: 'abc',
        name: ['accuracy'],
        experimentId: ['run-789'],
        fromTimestamp: '2024-01-01T00:00:00Z',
    ));

    Http::assertSent(function ($request) {
        $url = $request->url();

        return str_contains($url, 'limit=25')
            && str_contains($url, 'cursor=abc')
            && str_contains($url, 'name=accuracy')
            && str_contains($url, 'experimentId=run-789')
            && str_contains(urldecode($url), 'fromTimestamp=2024-01-01T00:00:00Z');
    });
});

it('serialises list filters as one comma-separated value', function () {
    Http::fake([
        'test.langfuse.com/api/public/v3/scores*' => Http::response(ScoreFixtures::scoreList()),
    ]);

    $this->client->getMany(new ScoreQuery(environment: ['prod', 'staging'], id: ['a', 'b']));

    Http::assertSent(function ($request) {
        $url = urldecode($request->url());

        return str_contains($url, 'environment=prod,staging')
            && str_contains($url, 'id=a,b')
            && ! str_contains($url, 'environment[0]');
    });
});

it('returns null when fetching many scores errors', function () {
    Http::fake([
        'test.langfuse.com/api/public/v3/scores*' => fn() => throw new \Exception('Connection refused'),
    ]);

    expect($this->client->getMany())->toBeNull();
});

it('returns null when the score list request fails', function () {
    Http::fake([
        'test.langfuse.com/api/public/v3/scores*' => Http::response('Server Error', 500),
    ]);

    expect($this->client->getMany())->toBeNull();
});
