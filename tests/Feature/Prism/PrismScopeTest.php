<?php

declare(strict_types=1);

use Generator as PhpGenerator;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\PrismManager;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Testing\TextResponseFake;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\ValueObjects\Usage;
use Tests\Support\LangfuseTestState;
use Tests\Support\OtlpWire;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Dto\PromptFactory;
use VirgilDotCodes\Langfuse\Dto\TextPrompt;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Exceptions\PromptNotFoundException;
use VirgilDotCodes\Langfuse\LangfuseFacade;
use VirgilDotCodes\Langfuse\Objects\LangfuseGeneration;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseTrace;
use VirgilDotCodes\Langfuse\Objects\OpenObservationRegistry;

const PRISM_SCOPE_OTEL_URL = 'https://prism-scope.langfuse.com/api/public/otel/v1/traces';

beforeEach(function () {
    $this->app->register(\Prism\Prism\PrismServiceProvider::class);

    config([
        'langfuse.public_key' => 'pk-prism-scope',
        'langfuse.secret_key' => 'sk-prism-scope',
        'langfuse.base_url' => 'https://prism-scope.langfuse.com',
        'langfuse.enabled' => true,
        'langfuse.flush_at' => 100,
        'langfuse.prism_enabled' => true,
    ]);

    LangfuseTestState::freshConfig($this->app);

    $provider = new \VirgilDotCodes\Langfuse\LangfuseServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    Http::fake([
        'prism-scope.langfuse.com/api/public/v2/prompts/first-prompt*' => Http::response([
            'name' => 'first-prompt', 'version' => 1, 'type' => 'text', 'prompt' => 'First',
        ]),
        'prism-scope.langfuse.com/api/public/v2/prompts/second-prompt*' => Http::response([
            'name' => 'second-prompt', 'version' => 1, 'type' => 'text', 'prompt' => 'Second',
        ]),
        'prism-scope.langfuse.com/api/public/v2/prompts/missing-prompt*' => Http::response(['message' => 'Not found'], 404),
        'prism-scope.langfuse.com/*' => Http::response([]),
    ]);

    $this->app->make(PrismManager::class)->extend('scoped', fn() => scopedPrismProvider());
});

function scopedPrismProvider(): Provider
{
    return new class () extends Provider {
        public function text(TextRequest $request): TextResponse
        {
            return TextResponseFake::make()->withText('Hello back');
        }

        public function stream(TextRequest $request): PhpGenerator
        {
            yield new TextDeltaEvent(id: '1', timestamp: time(), delta: 'Hello ', messageId: 'msg-1');
            yield new TextDeltaEvent(id: '2', timestamp: time(), delta: 'back', messageId: 'msg-1');
            yield new StreamEndEvent(
                id: '3',
                timestamp: time(),
                finishReason: FinishReason::Stop,
                usage: new Usage(promptTokens: 1, completionTokens: 2),
            );
        }
    };
}

function scopedTextRequest(string $model): TextRequest
{
    return Prism::text()->using('scoped', $model)->withPrompt('Hello')->toRequest();
}

/**
 * What an Octane request or a queue worker does between units of work.
 */
function resetLangfuseScope(): void
{
    app()->forgetScopedInstances();
    Facade::clearResolvedInstances();
}

/**
 * Exported spans keyed by name, with their attributes flattened, from the
 * OTLP requests sent since the given number of recorded requests.
 *
 * @return array<string, array<string, mixed>>
 */
function prismScopeExportsSince(int $offset): array
{
    $spans = [];

    foreach (Http::recorded()->slice($offset) as [$request]) {
        if ($request->url() !== PRISM_SCOPE_OTEL_URL) {
            continue;
        }

        foreach (OtlpWire::spansOf(json_decode($request->body(), true)) as $span) {
            $spans[$span['name']] = OtlpWire::attributes($span);
        }
    }

    return $spans;
}

/**
 * The models of the generations a scope's client recorded. Every scope exports
 * through the worker's one span processor, so which client owns a call shows
 * in the observation registry of its scope, not on the wire.
 *
 * @return list<string|null>
 */
function prismScopeModels(OpenObservationRegistry $registry): array
{
    return array_values(array_map(
        fn(LangfuseGeneration $generation): ?string => $generation->getBody()->model,
        array_filter($registry->all(), fn(object $observation): bool => $observation instanceof LangfuseGeneration),
    ));
}

it('records Prism calls on the client of the current scope after a scope reset', function () {
    $provider = $this->app->make(PrismManager::class)->resolve('scoped');
    $staleRegistry = $this->app->make(OpenObservationRegistry::class);

    $provider->text(scopedTextRequest('before-reset-model'));

    resetLangfuseScope();

    $provider->text(scopedTextRequest('after-reset-model'));

    $this->app->make(LangfuseClientInterface::class)->flush();

    expect(prismScopeModels($this->app->make(OpenObservationRegistry::class)))->toBe(['after-reset-model'])
        ->and(prismScopeModels($staleRegistry))->toBe(['before-reset-model'])
        ->and(prismScopeExportsSince(0))->toHaveKeys(['before-reset-model', 'after-reset-model']);
});

it('each terminated application exports its own Prism generation', function () {
    LangfuseFacade::prompt('first-prompt');
    Prism::text()->using('scoped', 'first-model')->withPrompt('Hello')->asText();

    $this->app->terminate();
    $firstExport = prismScopeExportsSince(0);

    resetLangfuseScope();

    $sent = count(Http::recorded());
    LangfuseFacade::prompt('second-prompt');
    Prism::text()->using('scoped', 'second-model')->withPrompt('Hello')->asText();

    $this->app->terminate();
    $secondExport = prismScopeExportsSince($sent);

    expect($firstExport)->toHaveKey('first-model')
        ->and($firstExport['first-model']['langfuse.observation.prompt.name'])->toBe('first-prompt')
        ->and($secondExport)->toHaveKey('second-model')
        ->and($secondExport['second-model']['langfuse.observation.prompt.name'])->toBe('second-prompt');
});

it('a stream keeps the client it started with', function () {
    $startingRegistry = $this->app->make(OpenObservationRegistry::class);

    foreach (Prism::text()->using('scoped', 'stream-model')->withPrompt('Hello')->asStream() as $event) {
        if ($event instanceof TextDeltaEvent && $event->id === '1') {
            resetLangfuseScope();
        }
    }

    $this->app->make(LangfuseClientInterface::class)->flush();

    expect(prismScopeModels($startingRegistry))->toBe(['stream-model'])
        ->and(prismScopeModels($this->app->make(OpenObservationRegistry::class)))->toBe([])
        ->and(prismScopeExportsSince(0))->toHaveKey('stream-model');
});

it('a stream records on the client of the scope it was created in, even when first iterated in another', function () {
    $creatingRegistry = $this->app->make(OpenObservationRegistry::class);
    $stream = $this->app->make(PrismManager::class)->resolve('scoped')->stream(scopedTextRequest('created-stream-model'));

    LangfuseTestState::newUnitOfWork($this->app);
    $iteratingRegistry = $this->app->make(OpenObservationRegistry::class);

    iterator_to_array($stream, false);

    expect(prismScopeModels($creatingRegistry))->toBe(['created-stream-model'])
        ->and(prismScopeModels($iteratingRegistry))->toBe([]);
});

it('a fallback prompt clears the pending prompt link', function () {
    LangfuseFacade::prompt('first-prompt');
    LangfuseFacade::prompt('missing-prompt', fallback: 'Fallback text');
    Prism::text()->using('scoped', 'fallback-model')->withPrompt('Hello')->asText();

    LangfuseFacade::flush();
    $export = prismScopeExportsSince(0);

    expect($export)->toHaveKey('fallback-model')
        ->and($export['fallback-model'])->not->toHaveKey('langfuse.observation.prompt.name');
});

it('a fallback prompt clears the pending prompt link on the fake', function () {
    $fake = LangfuseFacade::fake();
    $fake->withPrompt(new TextPrompt(name: 'first-prompt', version: 1, prompt: 'First'));

    LangfuseFacade::prompt('first-prompt');
    LangfuseFacade::prompt('missing-prompt', fallback: 'Fallback text');
    Prism::text()->using('scoped', 'fallback-model')->withPrompt('Hello')->asText();

    $generations = array_values(array_filter(
        $fake->generations(),
        fn(LangfuseGeneration $generation): bool => $generation->getBody()->name === 'fallback-model',
    ));

    expect($generations)->toHaveCount(1)
        ->and($generations[0]->getBody()->promptName)->toBeNull();
});

it('a seeded fallback prompt clears the pending prompt link on the fake', function () {
    $fake = LangfuseFacade::fake();
    $fake->withPrompt(new TextPrompt(name: 'first-prompt', version: 1, prompt: 'First'));
    $fake->withPrompt(PromptFactory::fallbackText('seeded-fallback', 'Fallback text'));

    LangfuseFacade::prompt('first-prompt');
    LangfuseFacade::prompt('seeded-fallback');
    Prism::text()->using('scoped', 'seeded-fallback-model')->withPrompt('Hello')->asText();

    $generations = array_values(array_filter(
        $fake->generations(),
        fn(LangfuseGeneration $generation): bool => $generation->getBody()->name === 'seeded-fallback-model',
    ));

    expect($generations)->toHaveCount(1)
        ->and($generations[0]->getBody()->promptName)->toBeNull();
});

it('a prompt that cannot be found clears the pending prompt link', function () {
    LangfuseFacade::prompt('first-prompt');
    Prism::text()->using('scoped', 'linked-model')->withPrompt('Hello')->asText();

    LangfuseFacade::prompt('first-prompt');
    expect(fn() => LangfuseFacade::prompt('missing-prompt'))->toThrow(PromptNotFoundException::class);
    Prism::text()->using('scoped', 'unlinked-model')->withPrompt('Hello')->asText();

    LangfuseFacade::flush();
    $export = prismScopeExportsSince(0);

    expect($export)->toHaveKeys(['linked-model', 'unlinked-model'])
        ->and($export['linked-model']['langfuse.observation.prompt.name'])->toBe('first-prompt')
        ->and($export['linked-model']['langfuse.observation.prompt.version'])->toBe(1)
        ->and($export['unlinked-model'])->not->toHaveKey('langfuse.observation.prompt.name')
        ->and($export['unlinked-model'])->not->toHaveKey('langfuse.observation.prompt.version');
});

it('a prompt that cannot be found clears the pending prompt link on the fake', function () {
    $fake = LangfuseFacade::fake();
    $fake->withPrompt(new TextPrompt(name: 'first-prompt', version: 1, prompt: 'First'));

    LangfuseFacade::prompt('first-prompt');
    Prism::text()->using('scoped', 'linked-model')->withPrompt('Hello')->asText();

    LangfuseFacade::prompt('first-prompt');
    expect(fn() => LangfuseFacade::prompt('missing-prompt'))->toThrow(PromptNotFoundException::class);
    Prism::text()->using('scoped', 'unlinked-model')->withPrompt('Hello')->asText();

    $byName = [];
    foreach ($fake->observations() as $observation) {
        $byName[$observation->name()] = $observation;
    }

    expect($byName)->toHaveKeys(['linked-model', 'unlinked-model'])
        ->and($byName['linked-model']->attribute('langfuse.observation.prompt.name'))->toBe('first-prompt')
        ->and($byName['linked-model']->attribute('langfuse.observation.prompt.version'))->toBe(1)
        ->and($byName['unlinked-model']->attributes())->not->toHaveKey('langfuse.observation.prompt.name')
        ->and($byName['unlinked-model']->attributes())->not->toHaveKey('langfuse.observation.prompt.version');
});

it('shutdown resets the current trace and pending prompt', function () {
    LangfuseFacade::setCurrentTrace(LangfuseFacade::trace(new TraceBody(name: 'finished-unit')));
    LangfuseFacade::prompt('first-prompt');

    LangfuseFacade::shutdown();
    $sent = count(Http::recorded());

    $currentTrace = LangfuseFacade::currentTrace();
    Prism::text()->using('scoped', 'next-unit-model')->withPrompt('Hello')->asText();
    LangfuseFacade::flush();
    $export = prismScopeExportsSince($sent);

    expect($currentTrace)->toBeInstanceOf(NullLangfuseTrace::class)
        ->and($export)->toHaveKey('next-unit-model')
        ->and($export['next-unit-model'])->not->toHaveKey('langfuse.observation.prompt.name');
});

it('shutdown resets the current trace and pending prompt on the fake', function () {
    $fake = LangfuseFacade::fake();
    $fake->withPrompt(new TextPrompt(name: 'first-prompt', version: 1, prompt: 'First'));

    LangfuseFacade::setCurrentTrace(LangfuseFacade::trace(new TraceBody(name: 'finished-unit')));
    LangfuseFacade::prompt('first-prompt');

    LangfuseFacade::shutdown();

    $currentTrace = LangfuseFacade::currentTrace();
    Prism::text()->using('scoped', 'next-unit-model')->withPrompt('Hello')->asText();

    $generations = array_values(array_filter(
        $fake->generations(),
        fn(LangfuseGeneration $generation): bool => $generation->getBody()->name === 'next-unit-model',
    ));

    expect($currentTrace)->toBeInstanceOf(NullLangfuseTrace::class)
        ->and($fake->traces())->toHaveCount(2)
        ->and($generations)->toHaveCount(1)
        ->and($generations[0]->getBody()->promptName)->toBeNull();
});
