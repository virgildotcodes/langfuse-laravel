<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Projects;

use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use OpenTelemetry\Context\Context;
use VirgilDotCodes\Langfuse\Batch\NullScoreBatcher;
use VirgilDotCodes\Langfuse\Batch\QueuedScoreBatcher;
use VirgilDotCodes\Langfuse\Batch\ScoreBatcher;
use VirgilDotCodes\Langfuse\Config\ProjectsConfig;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Contracts\ScoreBatcherInterface;
use VirgilDotCodes\Langfuse\Contracts\TraceContextResolverInterface;
use VirgilDotCodes\Langfuse\LangfuseClient;
use VirgilDotCodes\Langfuse\Objects\OpenObservationRegistry;
use VirgilDotCodes\Langfuse\Prompt\CurrentPromptRegistry;
use VirgilDotCodes\Langfuse\Testing\LangfuseFake;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;
use VirgilDotCodes\Langfuse\Tracing\ProjectFrame;
use VirgilDotCodes\Langfuse\Tracing\ScopeStack;

/**
 * The client of each Langfuse project used in one unit of work - a request or
 * a job attempt. The default project's is the container's own client, so a
 * client injected by constructor and the facade's root are the same one;
 * another project's is built here the first time it is asked for, with its
 * own score buffer and pending prompt, and lives as long as the unit. Every
 * client registers its observations in the unit's one registry and attaches
 * its active observations to the unit's one scope stack, seeing only its own.
 *
 * While Langfuse is faked, every project is the fake's project of that name.
 */
final class LangfuseProjects
{
    /** @var array<string, LangfuseClientInterface> */
    private array $clients = [];

    /** @var array<string, CurrentPromptRegistry> The pending prompt of each other project's client. */
    private array $prompts = [];

    public function __construct(
        private readonly Container $container,
        private readonly ?LangfuseFake $fake = null,
    ) {}

    /**
     * The client that sends to the named project.
     *
     * @throws InvalidArgumentException for a project that is not configured
     */
    public function project(string $name): LangfuseClientInterface
    {
        if ($this->fake !== null) {
            return $this->fake->project($name);
        }

        if ($name === ProjectsConfig::DEFAULT) {
            /** @var LangfuseClientInterface */
            return $this->container->make(LangfuseClientInterface::class);
        }

        return $this->clients[$name] ??= $this->build($name);
    }

    /**
     * The client of the project in use: the project whose frame the current
     * context is in - inside its observe(), say - otherwise the default
     * project. What calls that name no project use.
     */
    public function current(): LangfuseClientInterface
    {
        return $this->project($this->currentName());
    }

    /**
     * The pending prompt of the project in use: the prompt its client last
     * resolved, which an integration links to the next generation it records
     * for that project.
     */
    public function currentPrompts(): CurrentPromptRegistry
    {
        return $this->prompts($this->currentName());
    }

    /**
     * The pending prompt of the named project's client.
     *
     * @throws InvalidArgumentException for a project that is not configured
     */
    public function prompts(string $name): CurrentPromptRegistry
    {
        if ($name === ProjectsConfig::DEFAULT) {
            /** @var CurrentPromptRegistry */
            return $this->container->make(CurrentPromptRegistry::class);
        }

        if ($this->fake !== null) {
            return $this->fake->project($name)->pendingPrompts();
        }

        $this->project($name);

        return $this->prompts[$name];
    }

    private function currentName(): string
    {
        $frame = ProjectFrame::from(Context::getCurrent());

        // A suppressed frame records into no project; until its own client exists it falls back to the default.
        return is_string($frame) ? $frame : ProjectsConfig::DEFAULT;
    }

    private function build(string $name): LangfuseClientInterface
    {
        $services = $this->make(ProjectServices::class);

        return new LangfuseClient(
            batcher: $this->scoreBatcher($services, $name),
            tracing: $this->make(LangfuseTracing::class),
            config: $services->config($name),
            promptManager: $services->promptManager($name),
            scoreApiClient: $services->scoreApiClient($name),
            promptApiClient: $services->promptApiClient($name),
            observationApiClient: $services->observationApiClient($name),
            metricsApiClient: $services->metricsApiClient($name),
            datasetApiClient: $services->datasetApiClient($name),
            datasetItemApiClient: $services->datasetItemApiClient($name),
            experimentApiClient: $services->experimentApiClient($name),
            registry: $this->make(OpenObservationRegistry::class),
            contextResolver: $this->make(TraceContextResolverInterface::class),
            promptRegistry: $this->prompts[$name] = new CurrentPromptRegistry(),
            projectApiClient: $services->projectApiClient($name),
            project: $name,
            scopes: $this->make(ScopeStack::class),
        );
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $abstract
     * @return T
     */
    private function make(string $abstract): object
    {
        /** @var T */
        return $this->container->make($abstract);
    }

    /**
     * The pending prompt of the project whose client this is, or null for a
     * client that is none of the unit's projects'.
     */
    public function promptsOf(LangfuseClientInterface $client): ?CurrentPromptRegistry
    {
        if ($client === $this->container->make(LangfuseClientInterface::class)) {
            return $this->prompts(ProjectsConfig::DEFAULT);
        }

        // A name like `0` is an integer key here, so any key found is the project's.
        $name = array_search($client, $this->clients, true);

        return $name === false ? null : $this->prompts[$name];
    }

    /**
     * Buffers the project's scores as the default project's are buffered:
     * nowhere while Langfuse is disabled, on the queue when one is set.
     */
    private function scoreBatcher(ProjectServices $services, string $name): ScoreBatcherInterface
    {
        $config = $services->config($name);

        if (! $config->enabled) {
            return new NullScoreBatcher();
        }

        if ($config->queue !== null) {
            return new QueuedScoreBatcher($config, $name);
        }

        return new ScoreBatcher($services->scoreApiClient($name), $config);
    }
}
