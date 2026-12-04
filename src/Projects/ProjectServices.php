<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Projects;

use Closure;
use Illuminate\Contracts\Container\Container;
use UnexpectedValueException;
use VirgilDotCodes\Langfuse\Api\DatasetApiClient;
use VirgilDotCodes\Langfuse\Api\DatasetItemApiClient;
use VirgilDotCodes\Langfuse\Api\ExperimentApiClient;
use VirgilDotCodes\Langfuse\Api\MetricsApiClient;
use VirgilDotCodes\Langfuse\Api\ObservationApiClient;
use VirgilDotCodes\Langfuse\Api\OtelTraceApiClient;
use VirgilDotCodes\Langfuse\Api\ProjectApiClient;
use VirgilDotCodes\Langfuse\Api\PromptApiClient;
use VirgilDotCodes\Langfuse\Api\ScoreApiClient;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Config\ProjectsConfig;
use VirgilDotCodes\Langfuse\Contracts\DatasetApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\DatasetItemApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\ExperimentApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\MetricsApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\ObservationApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\OtelTraceApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\ProjectApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\PromptApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\PromptCacheInterface;
use VirgilDotCodes\Langfuse\Contracts\ScoreApiClientInterface;
use VirgilDotCodes\Langfuse\Prompt\PromptManager;

/**
 * What each Langfuse project sends and reads with, for the lifetime of the
 * worker: built the first time a project needs it, so a project nothing uses
 * builds nothing. The default project's are the container's own bindings.
 * Every project's prompts share the container's prompt cache, a named
 * project's under keys of its own.
 */
final class ProjectServices
{
    /** @var array<string, LangfuseConfig> */
    private array $configs = [];

    /** @var array<string, array<string, object>> */
    private array $services = [];

    public function __construct(
        private readonly Container $container,
        private readonly ProjectsConfig $projects,
        private readonly LangfuseConfig $base,
    ) {}

    /**
     * Whether the worker's config names the project.
     */
    public function has(string $project): bool
    {
        return $this->projects->has($project);
    }

    /**
     * The project's config: the base config with its keys and base URL.
     */
    public function config(string $project): LangfuseConfig
    {
        return $this->configs[$project] ??= $this->projects->configFor($project, $this->base);
    }

    /**
     * The client that posts the project's spans to its OTLP endpoint.
     */
    public function otelTraceClient(string $project): OtelTraceApiClientInterface
    {
        return $this->service($project, OtelTraceApiClientInterface::class, static fn(LangfuseConfig $config) => new OtelTraceApiClient($config));
    }

    public function scoreApiClient(string $project): ScoreApiClientInterface
    {
        return $this->service($project, ScoreApiClientInterface::class, static fn(LangfuseConfig $config) => new ScoreApiClient($config));
    }

    public function promptApiClient(string $project): PromptApiClientInterface
    {
        return $this->service($project, PromptApiClientInterface::class, static fn(LangfuseConfig $config) => new PromptApiClient($config));
    }

    public function observationApiClient(string $project): ObservationApiClientInterface
    {
        return $this->service($project, ObservationApiClientInterface::class, static fn(LangfuseConfig $config) => new ObservationApiClient($config));
    }

    public function metricsApiClient(string $project): MetricsApiClientInterface
    {
        return $this->service($project, MetricsApiClientInterface::class, static fn(LangfuseConfig $config) => new MetricsApiClient($config));
    }

    public function datasetApiClient(string $project): DatasetApiClientInterface
    {
        return $this->service($project, DatasetApiClientInterface::class, static fn(LangfuseConfig $config) => new DatasetApiClient($config));
    }

    public function datasetItemApiClient(string $project): DatasetItemApiClientInterface
    {
        return $this->service($project, DatasetItemApiClientInterface::class, static fn(LangfuseConfig $config) => new DatasetItemApiClient($config));
    }

    public function experimentApiClient(string $project): ExperimentApiClientInterface
    {
        return $this->service($project, ExperimentApiClientInterface::class, static fn(LangfuseConfig $config) => new ExperimentApiClient($config));
    }

    public function projectApiClient(string $project): ProjectApiClientInterface
    {
        return $this->service($project, ProjectApiClientInterface::class, static fn(LangfuseConfig $config) => new ProjectApiClient($config));
    }

    /**
     * The project's prompts, cached in the worker's prompt cache under keys
     * prefixed `project:<name>:` for a named project.
     */
    public function promptManager(string $project): PromptManager
    {
        return $this->service($project, PromptManager::class, fn(LangfuseConfig $config) => new PromptManager(
            apiClient: $this->promptApiClient($project),
            cache: $this->resolve(PromptCacheInterface::class),
            cacheTtl: $config->promptCacheTtl,
            keyPrefix: "project:{$project}:",
        ));
    }

    /**
     * The default project's binding, or the named project's own, built once.
     *
     * @template T of object
     *
     * @param class-string<T> $abstract
     * @param Closure(LangfuseConfig): T $build
     * @return T
     */
    private function service(string $project, string $abstract, Closure $build): object
    {
        if ($project === ProjectsConfig::DEFAULT) {
            return $this->resolve($abstract);
        }

        $service = $this->services[$project][$abstract] ??= $build($this->config($project));

        if (! $service instanceof $abstract) {
            throw new UnexpectedValueException(sprintf('Expected a %s for the Langfuse project "%s".', $abstract, $project));
        }

        return $service;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $abstract
     * @return T
     */
    private function resolve(string $abstract): object
    {
        $resolved = $this->container->make($abstract);

        if (! $resolved instanceof $abstract) {
            throw new UnexpectedValueException(sprintf('The %s binding must resolve to one.', $abstract));
        }

        return $resolved;
    }
}
