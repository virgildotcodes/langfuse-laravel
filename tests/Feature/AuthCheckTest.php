<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\LangfuseTestState;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\Testing\LangfuseFake;

/**
 * Langfuse answers the projects endpoint with $response: by default, the
 * project the configured keys belong to.
 *
 * @param array<string, mixed> $overrides
 */
function configureAuthCheck(array $overrides = [], mixed $response = null): void
{
    Http::fake([
        'check.langfuse.com/api/public/projects' => $response ?? Http::response(['data' => [['id' => 'p1', 'name' => 'x']]], 200),
    ]);

    config([
        'langfuse.public_key' => 'pk-check',
        'langfuse.secret_key' => 'sk-check',
        'langfuse.base_url' => 'https://check.langfuse.com',
        'langfuse.enabled' => true,
        ...$overrides,
    ]);

    LangfuseTestState::freshConfig(app());
}

it('checks the configured keys against Langfuse', function () {
    configureAuthCheck();

    expect(Langfuse::authCheck())->toBeTrue();

    Http::assertSentCount(1);
});

it('asks Langfuse again on every call', function () {
    configureAuthCheck();

    Langfuse::authCheck();
    Langfuse::authCheck();

    Http::assertSentCount(2);
});

it('reports a rejected key as false without throwing', function () {
    configureAuthCheck(response: Http::response(['message' => 'Invalid credentials'], 401));
    Log::spy();

    expect(Langfuse::authCheck())->toBeFalse();

    Log::shouldHaveReceived('warning')
        ->with('Langfuse auth check failed', ['project' => 'default', 'status' => 401])
        ->once();
});

it('sends nothing when Langfuse is disabled', function () {
    configureAuthCheck(['langfuse.enabled' => false]);
    Log::spy();

    expect(Langfuse::authCheck())->toBeFalse();

    Http::assertNothingSent();
    Log::shouldNotHaveReceived('warning');
});

it('sends nothing without keys', function () {
    configureAuthCheck(['langfuse.public_key' => '', 'langfuse.secret_key' => '']);
    Log::spy();

    expect(Langfuse::authCheck())->toBeFalse();

    Http::assertNothingSent();
    Log::shouldHaveReceived('warning')
        ->with('Langfuse auth check failed', ['project' => 'default', 'failure' => 'missing_credentials'])
        ->once();
});

it('still checks the keys when OpenTelemetry is disabled', function () {
    putenv('OTEL_SDK_DISABLED=true');

    try {
        configureAuthCheck();

        expect(Langfuse::authCheck())->toBeTrue();
    } finally {
        putenv('OTEL_SDK_DISABLED');
    }

    Http::assertSentCount(1);
});

it('passes the check on the fake by default, as the real client does with valid keys', function () {
    configureAuthCheck();
    $real = Langfuse::authCheck();

    Langfuse::fake();

    expect(Langfuse::authCheck())->toBe($real)->toBeTrue();
    Http::assertSentCount(1);
});

it('fails the check on the fake after failAuthCheck(), as the real client does with rejected keys', function () {
    configureAuthCheck(response: Http::response('', 401));
    Log::spy();
    $real = Langfuse::authCheck();

    $fake = Langfuse::fake();

    expect($fake->failAuthCheck())->toBe($fake)
        ->and(Langfuse::authCheck())->toBe($real)->toBeFalse();
    Http::assertSentCount(1);
});

it('passes the check on a standalone fake', function () {
    expect((new LangfuseFake())->authCheck())->toBeTrue()
        ->and((new LangfuseFake())->failAuthCheck()->authCheck())->toBeFalse();
});
