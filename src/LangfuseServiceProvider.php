<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use VirgilDotCodes\Langfuse\Api\DatasetApiClient;
use VirgilDotCodes\Langfuse\Api\DatasetItemApiClient;
use VirgilDotCodes\Langfuse\Api\ExperimentApiClient;
use VirgilDotCodes\Langfuse\Api\IngestionApiClient;
use VirgilDotCodes\Langfuse\Api\MetricsApiClient;
use VirgilDotCodes\Langfuse\Api\ObservationApiClient;
use VirgilDotCodes\Langfuse\Api\OtelTraceApiClient;
use VirgilDotCodes\Langfuse\Api\PromptApiClient;
use VirgilDotCodes\Langfuse\Api\ScoreApiClient;
use VirgilDotCodes\Langfuse\Batch\EventBatcher;
use VirgilDotCodes\Langfuse\Batch\NullEventBatcher;
use VirgilDotCodes\Langfuse\Batch\QueuedEventBatcher;
use VirgilDotCodes\Langfuse\Cache\PromptCache;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Contracts\DatasetApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\DatasetItemApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\EventBatcherInterface;
use VirgilDotCodes\Langfuse\Contracts\ExperimentApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\IngestionApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Contracts\MetricsApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\ObservationApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\OtelTraceApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\PromptApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\PromptCacheInterface;
use VirgilDotCodes\Langfuse\Contracts\ScoreApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\TraceContextResolverInterface;
use VirgilDotCodes\Langfuse\Objects\OpenObservationRegistry;
use VirgilDotCodes\Langfuse\Prompt\CurrentPromptRegistry;
use VirgilDotCodes\Langfuse\Prompt\PromptManager;
use VirgilDotCodes\Langfuse\Tracing\AuthTraceContextResolver;

class LangfuseServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/langfuse.php', 'langfuse');

        $this->registerConfig();
        $this->registerIngestion();
        $this->registerPrompts();

        $this->app->singleton(TraceContextResolverInterface::class, AuthTraceContextResolver::class);
        $this->app->scoped(LangfuseClientInterface::class, LangfuseClient::class);
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../config/langfuse.php' => $this->app->configPath('langfuse.php'),
        ], 'langfuse-config');

        // v4 exports an observation only when it ends, so the terminate hook
        // ends whatever is still open before the final flush.
        // Resolved from the application being terminated, which under Octane is
        // the request's sandbox rather than the application that booted.
        $this->app->terminating(function (Application $app) {
            /** @var LangfuseClientInterface $langfuse */
            $langfuse = $app->make(LangfuseClientInterface::class);
            $langfuse->shutdown();
        });

        $this->registerPrismIntegration();
        $this->registerLaravelAiIntegration();
        $this->registerNeuronAiIntegration();
    }

    private function registerConfig(): void
    {
        $this->app->singleton(LangfuseConfig::class, function () {
            /** @var Repository $repository */
            $repository = $this->app->make(Repository::class);

            /** @var array<string, mixed> $config */
            $config = $repository->get('langfuse', []);

            return LangfuseConfig::fromArray($config);
        });
    }

    private function registerIngestion(): void
    {
        $this->app->singleton(IngestionApiClientInterface::class, IngestionApiClient::class);
        $this->app->singleton(OtelTraceApiClientInterface::class, OtelTraceApiClient::class);
        $this->app->singleton(ScoreApiClientInterface::class, ScoreApiClient::class);
        $this->app->singleton(ObservationApiClientInterface::class, ObservationApiClient::class);
        $this->app->singleton(MetricsApiClientInterface::class, MetricsApiClient::class);
        $this->app->singleton(DatasetApiClientInterface::class, DatasetApiClient::class);
        $this->app->singleton(DatasetItemApiClientInterface::class, DatasetItemApiClient::class);
        $this->app->singleton(ExperimentApiClientInterface::class, ExperimentApiClient::class);

        $this->app->scoped(OpenObservationRegistry::class);

        $this->app->scoped(EventBatcherInterface::class, function () {
            /** @var LangfuseConfig $config */
            $config = $this->app->make(LangfuseConfig::class);

            if (! $config->enabled) {
                return new NullEventBatcher();
            }

            if ($config->queue !== null) {
                return $this->app->make(QueuedEventBatcher::class);
            }

            return $this->app->make(EventBatcher::class);
        });
    }

    private function registerPrompts(): void
    {
        $this->app->singleton(PromptApiClientInterface::class, PromptApiClient::class);
        $this->app->singleton(PromptCacheInterface::class, PromptCache::class);

        $this->app->scoped(CurrentPromptRegistry::class);
        $this->app->singleton(PromptManager::class, function () {
            /** @var LangfuseConfig $config */
            $config = $this->app->make(LangfuseConfig::class);

            return new PromptManager(
                apiClient: $this->app->make(PromptApiClientInterface::class),
                cache: $this->app->make(PromptCacheInterface::class),
                cacheTtl: $config->promptCacheTtl,
            );
        });
    }

    private function registerLaravelAiIntegration(): void
    {
        if (! class_exists(\Laravel\Ai\Events\PromptingAgent::class)) {
            return;
        }

        /** @var LangfuseConfig $config */
        $config = $this->app->make(LangfuseConfig::class);

        if (! $config->laravelAiEnabled) {
            return;
        }

        $this->app->scoped(LaravelAi\LaravelAiSubscriber::class);

        Event::subscribe(LaravelAi\LaravelAiSubscriber::class);
    }

    private function registerNeuronAiIntegration(): void
    {
        if (! interface_exists(\NeuronAI\Observability\ObserverInterface::class)) {
            return;
        }

        /** @var LangfuseConfig $config */
        $config = $this->app->make(LangfuseConfig::class);

        if (! $config->neuronAiEnabled) {
            return;
        }

        $this->app->scoped(NeuronAi\NeuronAiObserver::class);
    }

    private function registerPrismIntegration(): void
    {
        if (! class_exists(\Prism\Prism\PrismManager::class)) {
            return;
        }

        /** @var LangfuseConfig $config */
        $config = $this->app->make(LangfuseConfig::class);

        if (! $config->prismEnabled) {
            return;
        }

        $this->app->extend(\Prism\Prism\PrismManager::class, function (\Prism\Prism\PrismManager $manager) {
            return new Prism\TracingPrismManager(app: $this->app, inner: $manager);
        });
    }
}
