<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Projects;

use Illuminate\Contracts\Container\Container;
use VirgilDotCodes\Langfuse\Api\OtelTraceApiClient;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Config\ProjectsConfig;
use VirgilDotCodes\Langfuse\Contracts\OtelTraceApiClientInterface;

/**
 * What each Langfuse project sends with, for the lifetime of the worker: built
 * the first time a project needs it, so a project nothing uses builds nothing.
 * The default project's are the container's own bindings.
 */
final class ProjectServices
{
    /** @var array<string, LangfuseConfig> */
    private array $configs = [];

    /** @var array<string, OtelTraceApiClientInterface> */
    private array $otelTraceClients = [];

    public function __construct(
        private readonly Container $container,
        private readonly ProjectsConfig $projects,
        private readonly LangfuseConfig $base,
    ) {}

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
        if ($project === ProjectsConfig::DEFAULT) {
            /** @var OtelTraceApiClientInterface */
            return $this->container->make(OtelTraceApiClientInterface::class);
        }

        return $this->otelTraceClients[$project] ??= new OtelTraceApiClient($this->config($project));
    }
}
