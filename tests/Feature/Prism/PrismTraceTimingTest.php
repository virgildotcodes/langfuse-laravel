<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\PrismManager;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Testing\TextResponseFake;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response as TextResponse;
use VirgilDotCodes\Langfuse\LangfuseFacade;

beforeEach(function () {
    $this->app->register(\Prism\Prism\PrismServiceProvider::class);

    config([
        'langfuse.public_key' => 'pk-prism-timing',
        'langfuse.secret_key' => 'sk-prism-timing',
        'langfuse.base_url' => 'https://prism-timing.langfuse.com',
        'langfuse.enabled' => true,
        'langfuse.flush_at' => 100,
        'langfuse.prism_enabled' => true,
    ]);

    $this->app->forgetInstance(\VirgilDotCodes\Langfuse\Config\LangfuseConfig::class);
    $this->app->forgetInstance(\VirgilDotCodes\Langfuse\Contracts\EventBatcherInterface::class);
    $this->app->forgetInstance(\VirgilDotCodes\Langfuse\Contracts\OtelTraceApiClientInterface::class);
    $this->app->forgetInstance(\VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface::class);
    $this->app->forgetInstance(\VirgilDotCodes\Langfuse\Objects\OpenObservationRegistry::class);
    $this->app->forgetInstance(PrismManager::class);

    $provider = new \VirgilDotCodes\Langfuse\LangfuseServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    Http::fake(['prism-timing.langfuse.com/*' => Http::response([])]);
});

function delayedPrismProvider(?Throwable $failure = null): Provider
{
    return new class ($failure) extends Provider {
        public function __construct(private readonly ?Throwable $failure) {}

        public function text(TextRequest $request): TextResponse
        {
            usleep(2000);

            if ($this->failure !== null) {
                throw $this->failure;
            }

            return TextResponseFake::make()->withText('Hello back');
        }
    };
}

/**
 * @return array{root: array<string, mixed>, generation: array<string, mixed>}
 */
function exportedPrismSpans(): array
{
    LangfuseFacade::flush();

    $spans = [];

    Http::assertSent(function (Request $request) use (&$spans) {
        /** @var array<string, mixed> $body */
        $body = json_decode($request->body(), true);
        $spans = $body['resourceSpans'][0]['scopeSpans'][0]['spans'];

        return true;
    });

    $byName = array_column($spans, null, 'name');

    return ['root' => $byName['prism-delayed-model'], 'generation' => $byName['delayed-model']];
}

function expectRootEnclosesGeneration(array $root, array $generation): void
{
    expect((int) $root['startTimeUnixNano'])->toBeLessThanOrEqual((int) $generation['startTimeUnixNano'])
        ->and((int) $root['endTimeUnixNano'])->toBeGreaterThanOrEqual((int) $generation['endTimeUnixNano']);
}

it('a Prism-owned trace encloses its generation', function () {
    $this->app->make(PrismManager::class)->extend('delayed', fn() => delayedPrismProvider());

    Prism::text()->using('delayed', 'delayed-model')->withPrompt('Hello')->asText();

    ['root' => $root, 'generation' => $generation] = exportedPrismSpans();

    expectRootEnclosesGeneration($root, $generation);
});

it("a failed Prism call's owned trace encloses its generation", function () {
    $this->app->make(PrismManager::class)
        ->extend('delayed', fn() => delayedPrismProvider(new RuntimeException('provider down')));

    expect(fn() => Prism::text()->using('delayed', 'delayed-model')->withPrompt('Hello')->asText())
        ->toThrow(RuntimeException::class, 'provider down');

    ['root' => $root, 'generation' => $generation] = exportedPrismSpans();

    expectRootEnclosesGeneration($root, $generation);
});
