<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse;

use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueueing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
use OpenTelemetry\Context\Context;
use Psr\Http\Message\RequestInterface;
use VirgilDotCodes\Langfuse\Api\DatasetApiClient;
use VirgilDotCodes\Langfuse\Api\DatasetItemApiClient;
use VirgilDotCodes\Langfuse\Api\ExperimentApiClient;
use VirgilDotCodes\Langfuse\Api\MetricsApiClient;
use VirgilDotCodes\Langfuse\Api\ObservationApiClient;
use VirgilDotCodes\Langfuse\Api\OtelTraceApiClient;
use VirgilDotCodes\Langfuse\Api\ProjectApiClient;
use VirgilDotCodes\Langfuse\Api\PromptApiClient;
use VirgilDotCodes\Langfuse\Api\ScoreApiClient;
use VirgilDotCodes\Langfuse\Batch\NullScoreBatcher;
use VirgilDotCodes\Langfuse\Batch\QueuedScoreBatcher;
use VirgilDotCodes\Langfuse\Batch\ScoreBatcher;
use VirgilDotCodes\Langfuse\Cache\PromptCache;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Config\ProjectsConfig;
use VirgilDotCodes\Langfuse\Contracts\DatasetApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\DatasetItemApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\ExperimentApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Contracts\MetricsApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\ObservationApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\OtelTraceApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\ProjectApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\PromptApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\PromptCacheInterface;
use VirgilDotCodes\Langfuse\Contracts\ScoreApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\ScoreBatcherInterface;
use VirgilDotCodes\Langfuse\Contracts\TraceContextResolverInterface;
use VirgilDotCodes\Langfuse\Jobs\SendOtelBatchJob;
use VirgilDotCodes\Langfuse\Jobs\SendScoresBatchJob;
use VirgilDotCodes\Langfuse\Objects\OpenObservationRegistry;
use VirgilDotCodes\Langfuse\Projects\LangfuseProjects;
use VirgilDotCodes\Langfuse\Projects\ProjectServices;
use VirgilDotCodes\Langfuse\Projects\UnitOfWork;
use VirgilDotCodes\Langfuse\Prompt\CurrentPromptRegistry;
use VirgilDotCodes\Langfuse\Prompt\PromptManager;
use VirgilDotCodes\Langfuse\Tracing\AuthTraceContextResolver;
use VirgilDotCodes\Langfuse\Tracing\LangfuseSpanExporter;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;
use VirgilDotCodes\Langfuse\Tracing\OtlpJsonEncoder;
use VirgilDotCodes\Langfuse\Tracing\ProjectFrame;
use VirgilDotCodes\Langfuse\Tracing\QueueTraceContext;
use VirgilDotCodes\Langfuse\Tracing\ScopeStack;
use VirgilDotCodes\Langfuse\Tracing\W3cTraceContext;

class LangfuseServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/langfuse.php', 'langfuse');

        $this->registerConfig();
        $this->registerTracing();
        $this->registerApiClients();
        $this->registerPrompts();

        $this->app->singleton(TraceContextResolverInterface::class, AuthTraceContextResolver::class);
        $this->app->scoped(LangfuseClientInterface::class, LangfuseClient::class);
        $this->app->scoped(LangfuseProjects::class, fn(Application $app) => new LangfuseProjects($app));
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../config/langfuse.php' => $this->app->configPath('langfuse.php'),
        ], 'langfuse-config');

        // Resolved on the booted application so Octane's per-request clones
        // share one tracing owner, and with it one span processor, and one
        // set of per-project services.
        $this->app->make(LangfuseTracing::class);
        $this->app->make(ProjectServices::class);

        // A span is exported only when it ends, so the terminate hook ends
        // whatever is still open before the final flush.
        // The application being terminated is, under Octane, the request's
        // sandbox rather than the application that booted.
        $this->app->terminating(function (Application $app) {
            $this->endUnitOfWork($app);
        });

        $this->registerQueueLifecycle();
        $this->registerOutgoingRequestTracing();

        $this->registerPrismIntegration();
        $this->registerLaravelAiIntegration();
        $this->registerNeuronAiIntegration();
    }

    /**
     * Every attempt of a queued job - completed, failed or released - is a unit
     * of work, and a worker never terminates between them. It runs under the
     * trace context the job carries from where it was queued. A SyncJob runs
     * inside its caller (dispatchSync, a sync-driver connection of any name),
     * whose trace must stay open. What a failed attempt left open ends as an ERROR.
     *
     * Registered once per application, however often it boots, together with
     * the queue budget warning. Payload hooks
     * are process-wide and Laravel's test teardown clears them all, so each new
     * application registers its own; the hook resolves the container current
     * when a job is queued rather than this application.
     */
    private function registerQueueLifecycle(): void
    {
        if ($this->app->bound(QueueTraceContext::class)) {
            return;
        }

        $traceContext = new QueueTraceContext();
        $this->app->instance(QueueTraceContext::class, $traceContext);

        Queue::createPayloadUsing($traceContext->payload(...));

        Event::listen(JobProcessing::class, static function (JobProcessing $event) use ($traceContext) {
            $traceContext->attach($event->job);
        });

        Event::listen(JobAttempted::class, function (JobAttempted $event) use ($traceContext) {
            if ($event->job instanceof SyncJob) {
                return;
            }

            try {
                $this->endUnitOfWork(IlluminateContainer::getInstance(), failed: ! $event->successful());
            } finally {
                $traceContext->detach($event->job);
            }
        });

        $this->registerQueueBudgetWarning();
    }

    /**
     * `Http::withLangfuseTracing()` sends the W3C trace context of the code
     * building the request - traceparent, tracestate and baggage, claiming the
     * trace when its span is sent to the Langfuse project in use, never naming
     * that project - so the service it calls continues the trace. They replace any trace context headers the request
     * already had, which would name another parent. An application macro of
     * the same name is left in place.
     */
    private function registerOutgoingRequestTracing(): void
    {
        if (PendingRequest::hasMacro('withLangfuseTracing')) {
            return;
        }

        PendingRequest::macro('withLangfuseTracing', function (): PendingRequest {
            /** @var LangfuseTracing $tracing */
            $tracing = IlluminateContainer::getInstance()->make(LangfuseTracing::class);
            $current = Context::getCurrent();
            $headers = W3cTraceContext::inject($tracing->claimed($current, ProjectFrame::from($current) ?? ProjectsConfig::DEFAULT));

            /** @var PendingRequest $this */
            if ($headers === []) {
                return $this;
            }

            return $this->withRequestMiddleware(
                static fn(RequestInterface $request): RequestInterface => W3cTraceContext::replaceHeaders($request, $headers),
            );
        });
    }

    /**
     * Package jobs are sized before dispatch, but the final payload also holds
     * what other payload hooks add (a large Laravel Context, say). Where the
     * queue exposes that payload, one over the budget is logged.
     */
    private function registerQueueBudgetWarning(): void
    {
        Event::listen(JobQueueing::class, function (JobQueueing $event) {
            if (! $event->job instanceof SendOtelBatchJob && ! $event->job instanceof SendScoresBatchJob) {
                return;
            }

            /** @var LangfuseConfig $config */
            $config = $this->app->make(LangfuseConfig::class);
            $bytes = strlen((string) $event->payload);

            if ($bytes > $config->queueMaxPayloadBytes) {
                Log::warning('Langfuse queued job payload is over the queue budget', [
                    'job' => $event->job::class,
                    'bytes' => $bytes,
                    'budget' => $config->queueMaxPayloadBytes,
                ]);
            }
        });
    }

    /**
     * Ends the work of every project the container's unit of work used, at
     * once (see UnitOfWork).
     */
    private function endUnitOfWork(Container $container, bool $failed = false): void
    {
        (new UnitOfWork($container))->end($failed);
    }

    private function registerConfig(): void
    {
        $this->app->singleton(LangfuseConfig::class, fn() => LangfuseConfig::fromArray($this->langfuseConfigArray()));
        $this->app->singleton(ProjectsConfig::class, fn() => ProjectsConfig::fromArray($this->langfuseConfigArray()));
    }

    /**
     * @return array<string, mixed>
     */
    private function langfuseConfigArray(): array
    {
        /** @var Repository $repository */
        $repository = $this->app->make(Repository::class);

        /** @var array<string, mixed> $config */
        $config = $repository->get('langfuse', []);

        return $config;
    }

    private function registerTracing(): void
    {
        $this->app->singleton(LangfuseTracing::class, function (Application $app) {
            /** @var LangfuseConfig $config */
            $config = $app->make(LangfuseConfig::class);

            return new LangfuseTracing($app, $config);
        });

        $this->app->singleton(ProjectServices::class, function (Application $app) {
            /** @var ProjectsConfig $projects */
            $projects = $app->make(ProjectsConfig::class);
            /** @var LangfuseConfig $config */
            $config = $app->make(LangfuseConfig::class);

            return new ProjectServices($app, $projects, $config);
        });

        $this->registerSpanExporters();
    }

    private function registerSpanExporters(): void
    {
        $this->app->bind(
            LangfuseTracing::SPAN_EXPORTER,
            fn(Application $app) => $app->make(LangfuseTracing::PROJECT_SPAN_EXPORTER, ['project' => ProjectsConfig::DEFAULT]),
        );

        // Built each time the tracing owner builds a project's pipeline, so it
        // carries the mask of that owner and the project's API client and name;
        // the queue and byte budgets are every project's.
        $this->app->bind(LangfuseTracing::PROJECT_SPAN_EXPORTER, function (Application $app, array $parameters) {
            $project = is_string($parameters['project'] ?? null) ? $parameters['project'] : ProjectsConfig::DEFAULT;
            /** @var LangfuseConfig $config */
            $config = $app->make(LangfuseConfig::class);
            /** @var ProjectServices $services */
            $services = $app->make(ProjectServices::class);

            return new LangfuseSpanExporter(
                encoder: new OtlpJsonEncoder(
                    mask: $app->make(LangfuseTracing::class)->currentMask(...),
                    environment: $config->environment,
                    release: $config->release,
                ),
                client: $services->otelTraceClient($project),
                config: $config,
                project: $project,
            );
        });
    }

    private function registerApiClients(): void
    {
        $this->app->singleton(OtelTraceApiClientInterface::class, OtelTraceApiClient::class);
        $this->app->singleton(ScoreApiClientInterface::class, ScoreApiClient::class);
        $this->app->singleton(ObservationApiClientInterface::class, ObservationApiClient::class);
        $this->app->singleton(MetricsApiClientInterface::class, MetricsApiClient::class);
        $this->app->singleton(DatasetApiClientInterface::class, DatasetApiClient::class);
        $this->app->singleton(DatasetItemApiClientInterface::class, DatasetItemApiClient::class);
        $this->app->singleton(ExperimentApiClientInterface::class, ExperimentApiClient::class);
        $this->app->singleton(ProjectApiClientInterface::class, ProjectApiClient::class);

        $this->app->scoped(OpenObservationRegistry::class);
        $this->app->scoped(ScopeStack::class);

        $this->app->scoped(ScoreBatcherInterface::class, function () {
            /** @var LangfuseConfig $config */
            $config = $this->app->make(LangfuseConfig::class);

            if (! $config->enabled) {
                return new NullScoreBatcher();
            }

            if ($config->queue !== null) {
                return $this->app->make(QueuedScoreBatcher::class);
            }

            return $this->app->make(ScoreBatcher::class);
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

        // Built without a prompt registry, so each invocation links the pending
        // prompt of the project it starts in.
        $this->app->scoped(LaravelAi\LaravelAiSubscriber::class, fn(Application $app): LaravelAi\LaravelAiSubscriber => new LaravelAi\LaravelAiSubscriber(
            $app->make(LangfuseConfig::class),
        ));

        Event::subscribe(LaravelAi\LaravelAiSubscriber::class);
    }

    private function registerNeuronAiIntegration(): void
    {
        if (! class_exists(\NeuronAI\Observability\ObservabilityEvent::class)) {
            return;
        }

        /** @var LangfuseConfig $config */
        $config = $this->app->make(LangfuseConfig::class);

        if (! $config->neuronAiEnabled) {
            return;
        }

        // Built without a prompt registry, so each run links the pending prompt
        // of the project it starts in, in the unit of work it runs in.
        $this->app->scoped(NeuronAi\NeuronAiListener::class, fn(): NeuronAi\NeuronAiListener => new NeuronAi\NeuronAiListener());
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
