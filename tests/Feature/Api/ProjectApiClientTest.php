<?php

declare(strict_types=1);

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use VirgilDotCodes\Langfuse\Api\ProjectApiClient;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;

const PROJECTS_URL = 'https://auth.langfuse.com/api/public/projects';

function projectApiClient(string $publicKey = 'pk-auth', string $secretKey = 'sk-auth'): ProjectApiClient
{
    return new ProjectApiClient(new LangfuseConfig(
        publicKey: $publicKey,
        secretKey: $secretKey,
        baseUrl: 'https://auth.langfuse.com/',
    ));
}

/**
 * Exactly one warning was logged, it names the project and the given reason,
 * and it says nothing of the keys or the Authorization header.
 *
 * @param array<string, int|string> $reason
 */
function expectOneAuthWarning(array $reason): void
{
    Log::shouldHaveReceived('warning')->once();
    Log::shouldHaveReceived('warning')
        ->with('Langfuse auth check failed', ['project' => 'default', ...$reason])
        ->once();
}

it('passes when the keys name a project', function () {
    Log::spy();
    Http::fake([PROJECTS_URL => Http::response(['data' => [['id' => 'p1', 'name' => 'x']]], 200)]);

    expect(projectApiClient()->authCheck('default'))->toBeTrue();

    Http::assertSent(fn(Request $request): bool => $request->url() === PROJECTS_URL
        && $request->method() === 'GET'
        && $request->header('Authorization') === ['Basic ' . base64_encode('pk-auth:sk-auth')]);
    Http::assertSentCount(1);
    Log::shouldNotHaveReceived('warning');
});

it('fails with one warning when the response names no project', function (mixed $body) {
    Log::spy();
    Http::fake([PROJECTS_URL => Http::response($body, 200)]);

    expect(projectApiClient()->authCheck('default'))->toBeFalse();

    expectOneAuthWarning(['failure' => 'invalid_response']);
})->with([
    'empty data' => [['data' => []]],
    'not JSON' => ['<html>login</html>'],
    'data not a list' => [['data' => ['id' => 'p1']]],
    'no data' => [['projects' => [['id' => 'p1']]]],
    'first item without an id' => [['data' => [['name' => 'x']]]],
    'first item with an empty id' => [['data' => [['id' => '', 'name' => 'x']]]],
    'first item with a numeric id' => [['data' => [['id' => 1]]]],
    'first item not an object' => [['data' => ['p1']]],
    'data an object keyed like a list' => ['{"data":{"0":{"id":"p1","name":"x"}}}'],
]);

it('fails with one warning, without throwing, on a body that is not JSON when the app decodes JSON strictly', function () {
    Log::spy();
    Http::fake([PROJECTS_URL => Http::response('<html>login</html>', 200)]);
    Response::$defaultJsonDecodingFlags = JSON_THROW_ON_ERROR;

    try {
        $passed = projectApiClient()->authCheck('default');
    } finally {
        Response::$defaultJsonDecodingFlags = 0;
    }

    expect($passed)->toBeFalse();
    expectOneAuthWarning(['failure' => 'invalid_response']);
});

it('passes when the app decodes JSON strictly', function () {
    Http::fake([PROJECTS_URL => Http::response(['data' => [['id' => 'p1', 'name' => 'x']]], 200)]);
    Response::$defaultJsonDecodingFlags = JSON_THROW_ON_ERROR;

    try {
        expect(projectApiClient()->authCheck('default'))->toBeTrue();
    } finally {
        Response::$defaultJsonDecodingFlags = 0;
    }
});

it('fails with one warning naming the status, after one request', function (int $status) {
    Log::spy();
    Http::fake([PROJECTS_URL => Http::response(['message' => 'pk-auth sk-auth'], $status, ['Location' => 'https://elsewhere.test/'])]);

    expect(projectApiClient()->authCheck('default'))->toBeFalse();

    Http::assertSentCount(1);
    expectOneAuthWarning(['status' => $status]);
})->with([401, 403, 404, 429, 500, 302]);

it('fails with one warning when it cannot reach Langfuse', function (string $error, string $class) {
    Log::spy();
    Http::fake([PROJECTS_URL => Http::failedConnection($error)]);

    expect(projectApiClient()->authCheck('default'))->toBeFalse();

    expectOneAuthWarning(['failure' => $class]);
})->with([
    'connection refused' => ['cURL error 7: Failed to connect to auth.langfuse.com port 443', 'connection'],
    'timed out' => ['cURL error 28: Operation timed out after 5001 milliseconds with 0 bytes received', 'timeout'],
]);

it('fails with one warning, without throwing, when the body breaks off after a 200', function () {
    Log::spy();
    $breaksOff = static fn(): never => throw new RuntimeException('Unable to read from stream');
    Http::fake([PROJECTS_URL => Create::promiseFor(new Psr7Response(200, ['Content-Type' => 'application/json'], new FnStream([
        '__toString' => $breaksOff,
        'getContents' => $breaksOff,
        'read' => $breaksOff,
        'eof' => static fn(): bool => false,
        'isSeekable' => static fn(): bool => false,
        'isReadable' => static fn(): bool => true,
        'getSize' => static fn(): ?int => null,
        'close' => static fn(): null => null,
    ])))]);

    expect(projectApiClient()->authCheck('default'))->toBeFalse();

    expectOneAuthWarning(['failure' => 'connection']);
});

it('sends no request without both keys', function (string $publicKey, string $secretKey) {
    Log::spy();
    Http::fake();

    expect(projectApiClient($publicKey, $secretKey)->authCheck('default'))->toBeFalse();

    Http::assertNothingSent();
    expectOneAuthWarning(['failure' => 'missing_credentials']);
})->with([
    'no public key' => ['', 'sk-auth'],
    'no secret key' => ['pk-auth', ''],
]);

it('never logs the keys or the Authorization header', function (Closure $response) {
    Log::spy();
    Http::fake([PROJECTS_URL => $response()]);

    projectApiClient()->authCheck('default');

    Log::shouldHaveReceived('warning')
        ->withArgs(function (string $message, array $context): bool {
            $logged = $message . json_encode($context, JSON_THROW_ON_ERROR);

            return ! str_contains($logged, 'pk-auth')
                && ! str_contains($logged, 'sk-auth')
                && ! str_contains($logged, 'Basic')
                && ! str_contains($logged, base64_encode('pk-auth:sk-auth'));
        })
        ->once();
})->with([
    'a rejection echoing the keys' => [fn() => Http::response(['message' => 'pk-auth sk-auth Basic'], 401)],
    'a body echoing the keys' => [fn() => Http::response('pk-auth sk-auth Basic', 200)],
    'a connection error echoing the keys' => [fn() => Http::failedConnection('cURL error 6: pk-auth sk-auth Basic')],
]);
