<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Foundation\Application;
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
use VirgilDotCodes\Langfuse\LangfuseFacade;
use VirgilDotCodes\Langfuse\Objects\OpenObservationRegistry;
use VirgilDotCodes\Langfuse\Projects\LangfuseProjects;
use VirgilDotCodes\Langfuse\Projects\ProjectServices;
use VirgilDotCodes\Langfuse\Prompt\CurrentPromptRegistry;
use VirgilDotCodes\Langfuse\Prompt\PromptManager;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;
use VirgilDotCodes\Langfuse\Tracing\ScopeStack;

/**
 * The two ways a test moves Langfuse to a new state, mirroring what really happens:
 * a fresh process that reads changed config, or a new request or job on the same worker.
 */
final class LangfuseTestState
{
    /**
     * Everything built from config is rebuilt on its next resolution, the
     * worker-lifetime tracing owner included, as in a freshly started process.
     */
    public static function freshConfig(Application $app): void
    {
        foreach ([
            LangfuseConfig::class,
            ProjectsConfig::class,
            ProjectServices::class,
            LangfuseProjects::class,
            LangfuseTracing::class,
            LangfuseClientInterface::class,
            ScoreBatcherInterface::class,
            OtelTraceApiClientInterface::class,
            ScoreApiClientInterface::class,
            ObservationApiClientInterface::class,
            MetricsApiClientInterface::class,
            DatasetApiClientInterface::class,
            DatasetItemApiClientInterface::class,
            ExperimentApiClientInterface::class,
            ProjectApiClientInterface::class,
            PromptApiClientInterface::class,
            PromptCacheInterface::class,
            PromptManager::class,
            CurrentPromptRegistry::class,
            OpenObservationRegistry::class,
            ScopeStack::class,
            'Prism\\Prism\\PrismManager',
        ] as $abstract) {
            $app->forgetInstance($abstract);
        }

        LangfuseFacade::clearResolvedInstance(LangfuseClientInterface::class);
    }

    /**
     * A new request or job on the same worker: scoped state - the projects'
     * clients included - is dropped, as the queue worker and Octane do, while
     * the worker-lifetime tracing owner and project services stay.
     */
    public static function newUnitOfWork(Application $app): void
    {
        $app->forgetScopedInstances();

        LangfuseFacade::clearResolvedInstance(LangfuseClientInterface::class);
    }
}
