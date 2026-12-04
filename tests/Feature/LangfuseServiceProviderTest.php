<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Support\Facades\Http;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use Tests\Support\LangfuseTestState;
use Tests\Support\OtlpWire;
use VirgilDotCodes\Langfuse\Batch\NullScoreBatcher;
use VirgilDotCodes\Langfuse\Batch\QueuedScoreBatcher;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Config\ProjectsConfig;
use VirgilDotCodes\Langfuse\Contracts\ExperimentApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Contracts\MetricsApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\ObservationApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\OtelTraceApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\PromptApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\PromptCacheInterface;
use VirgilDotCodes\Langfuse\Contracts\ScoreApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\ScoreBatcherInterface;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\LangfuseClient;
use VirgilDotCodes\Langfuse\LangfuseServiceProvider;
use VirgilDotCodes\Langfuse\Objects\OpenObservationRegistry;
use VirgilDotCodes\Langfuse\Prompt\CurrentPromptRegistry;
use VirgilDotCodes\Langfuse\Prompt\PromptManager;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;

it('registers the service provider', function () {
    expect($this->app->getProviders(LangfuseServiceProvider::class))->not->toBeEmpty();
});

it('merges config', function () {
    expect(config('langfuse'))->toBeArray()
        ->and(config('langfuse.base_url'))->toBe('https://cloud.langfuse.com')
        ->and(config('langfuse.flush_at'))->toBe(10);
});

it('binds LangfuseConfig as singleton', function () {
    $config1 = $this->app->make(LangfuseConfig::class);
    $config2 = $this->app->make(LangfuseConfig::class);

    expect($config1)->toBeInstanceOf(LangfuseConfig::class)
        ->and($config1)->toBe($config2);
});

it('binds ProjectsConfig as a singleton read from the langfuse config', function () {
    expect($this->app->make(ProjectsConfig::class)->names())->toBe(['default']);

    config(['langfuse.projects' => ['b' => ['public_key' => 'pk-b', 'secret_key' => 'sk-b', 'base_url' => 'https://b.test']]]);

    LangfuseTestState::freshConfig($this->app);

    $projects = $this->app->make(ProjectsConfig::class);

    expect($projects->names())->toBe(['default', 'b'])
        ->and($projects)->toBe($this->app->make(ProjectsConfig::class));
});

it('binds ScoreBatcherInterface as scoped', function () {
    $batcher1 = $this->app->make(ScoreBatcherInterface::class);
    $batcher2 = $this->app->make(ScoreBatcherInterface::class);

    expect($batcher1)->toBe($batcher2);
});

it('binds LangfuseClientInterface as scoped', function () {
    $client1 = $this->app->make(LangfuseClientInterface::class);
    $client2 = $this->app->make(LangfuseClientInterface::class);

    expect($client1)->toBeInstanceOf(LangfuseClient::class)
        ->and($client1)->toBe($client2);
});

it('uses NullScoreBatcher when disabled', function () {
    config(['langfuse.enabled' => false]);

    LangfuseTestState::freshConfig($this->app);

    $batcher = $this->app->make(ScoreBatcherInterface::class);

    expect($batcher)->toBeInstanceOf(NullScoreBatcher::class);
});

it('uses QueuedScoreBatcher when queue is configured', function () {
    config(['langfuse.queue' => 'langfuse']);

    LangfuseTestState::freshConfig($this->app);

    $batcher = $this->app->make(ScoreBatcherInterface::class);

    expect($batcher)->toBeInstanceOf(QueuedScoreBatcher::class);
});

it('binds ScoreApiClientInterface as singleton', function () {
    $client1 = $this->app->make(ScoreApiClientInterface::class);
    $client2 = $this->app->make(ScoreApiClientInterface::class);

    expect($client1)->toBe($client2);
});

it('binds PromptApiClientInterface as singleton', function () {
    $client1 = $this->app->make(PromptApiClientInterface::class);
    $client2 = $this->app->make(PromptApiClientInterface::class);

    expect($client1)->toBe($client2);
});

it('binds PromptCacheInterface as singleton', function () {
    $cache1 = $this->app->make(PromptCacheInterface::class);
    $cache2 = $this->app->make(PromptCacheInterface::class);

    expect($cache1)->toBe($cache2);
});

it('binds PromptManager as singleton', function () {
    $manager1 = $this->app->make(PromptManager::class);
    $manager2 = $this->app->make(PromptManager::class);

    expect($manager1)->toBe($manager2);
});

it('reads config from environment', function () {
    config([
        'langfuse.public_key' => 'pk-test-env',
        'langfuse.secret_key' => 'sk-test-env',
    ]);

    LangfuseTestState::freshConfig($this->app);
    $config = $this->app->make(LangfuseConfig::class);

    expect($config->publicKey)->toBe('pk-test-env')
        ->and($config->secretKey)->toBe('sk-test-env');
});

it('binds CurrentPromptRegistry as scoped and forgets it between scopes', function () {
    $registry1 = $this->app->make(CurrentPromptRegistry::class);
    $registry2 = $this->app->make(CurrentPromptRegistry::class);

    expect($registry1)->toBe($registry2);

    $this->app->forgetScopedInstances();

    expect($this->app->make(CurrentPromptRegistry::class))->not->toBe($registry1);
});

it('binds the read api clients as singletons', function (string $interface) {
    expect($this->app->make($interface))->toBe($this->app->make($interface));
})->with([
    OtelTraceApiClientInterface::class,
    ObservationApiClientInterface::class,
    MetricsApiClientInterface::class,
    ExperimentApiClientInterface::class,
]);

it('binds the observation registry as scoped', function () {
    $registry = $this->app->make(OpenObservationRegistry::class);

    expect($registry)->toBeInstanceOf(OpenObservationRegistry::class)
        ->and($this->app->make(OpenObservationRegistry::class))->toBe($registry);

    $this->app->forgetScopedInstances();

    expect($this->app->make(OpenObservationRegistry::class))->not->toBe($registry);
});

it('no longer binds the removed dataset run client', function () {
    expect(interface_exists('VirgilDotCodes\\Langfuse\\Contracts\\DatasetRunApiClientInterface'))->toBeFalse();
});

it('ends the open observations and flushes when the application terminates', function () {
    config([
        'langfuse.public_key' => 'pk-test',
        'langfuse.secret_key' => 'sk-test',
        'langfuse.flush_at' => 100,
    ]);

    $exporter = new InMemoryExporter();
    LangfuseTestState::freshConfig($this->app);
    $this->app->instance(LangfuseTracing::SPAN_EXPORTER, $exporter);

    /** @var LangfuseClientInterface $langfuse */
    $langfuse = $this->app->make(LangfuseClientInterface::class);

    $trace = $langfuse->trace(new TraceBody(name: 'request'));
    $trace->span(new SpanBody(name: 'work'));

    expect($exporter->getSpans())->toBeEmpty();

    $this->app->terminate();

    expect(array_map(fn(SpanDataInterface $span): string => $span->getName(), $exporter->getSpans()))->toBe(['work', 'request'])
        ->and($trace->hasEnded())->toBeTrue();
});

it('a terminated sandbox application flushes its own Langfuse client', function () {
    config([
        'langfuse.public_key' => 'pk-test',
        'langfuse.secret_key' => 'sk-test',
        'langfuse.base_url' => 'https://sandbox.langfuse.com',
        'langfuse.flush_at' => 100,
    ]);

    LangfuseTestState::freshConfig($this->app);

    Http::fake(['sandbox.langfuse.com/*' => Http::response([])]);

    $this->app->make(LangfuseClientInterface::class)->trace(new TraceBody(name: 'boot-request'));

    // What Octane does for each request: a clone of the booted application
    // that resolves itself and starts with fresh scoped instances.
    $sandbox = clone $this->app;
    $sandbox->instance('app', $sandbox);
    $sandbox->instance(Container::class, $sandbox);
    $sandbox->forgetScopedInstances();
    Container::setInstance($sandbox);

    try {
        $sandbox->make(LangfuseClientInterface::class)->trace(new TraceBody(name: 'sandbox-request'));

        $sandbox->terminate();
    } finally {
        Container::setInstance($this->app);
    }

    $exported = Http::recorded()
        ->flatMap(fn(array $pair) => OtlpWire::spansOf(json_decode($pair[0]->body(), true)))
        ->pluck('name')
        ->all();

    expect($exported)->toContain('sandbox-request')
        ->and($exported)->not->toContain('boot-request');
});

it('a sandbox that inherits the client resolved at worker boot ends and exports its open trace', function () {
    config([
        'langfuse.public_key' => 'pk-test',
        'langfuse.secret_key' => 'sk-test',
        'langfuse.base_url' => 'https://sandbox.langfuse.com',
        'langfuse.flush_at' => 100,
    ]);

    LangfuseTestState::freshConfig($this->app);

    Http::fake(['sandbox.langfuse.com/*' => Http::response([])]);

    // A service provider asking `Langfuse::isEnabled()` while the worker boots.
    $this->app->make(LangfuseClientInterface::class)->isEnabled();

    // Octane's first request: a clone of the booted application, which still
    // holds the scoped instances resolved at boot.
    $sandbox = clone $this->app;
    $sandbox->instance('app', $sandbox);
    $sandbox->instance(Container::class, $sandbox);
    Container::setInstance($sandbox);

    try {
        $trace = $sandbox->make(LangfuseClientInterface::class)->trace(new TraceBody(name: 'first-request'));

        $sandbox->terminate();
    } finally {
        Container::setInstance($this->app);
    }

    $exported = Http::recorded()
        ->flatMap(fn(array $pair) => OtlpWire::spansOf(json_decode($pair[0]->body(), true)))
        ->pluck('name')
        ->all();

    expect($trace->hasEnded())->toBeTrue()
        ->and($exported)->toBe(['first-request']);
});
