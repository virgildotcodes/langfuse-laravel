<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Projects;

use Illuminate\Container\Container;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Prompt\CurrentPromptRegistry;
use VirgilDotCodes\Langfuse\Testing\LangfuseFake;

/**
 * The client of the Langfuse project in use and that project's pending
 * prompt, which an integration resolves as a call starts and keeps until the
 * call ends - through its completion, a failover, a stream's last chunk and
 * the flush - so the whole call records into the project it started in, even
 * when it ends after that project's observation returned.
 *
 * @internal for the integrations
 */
final readonly class ProjectInUse
{
    public function __construct(
        public LangfuseClientInterface $client,
        public CurrentPromptRegistry $prompts,
    ) {}

    /**
     * The project in use in the current request or job, except for what the
     * integration was given explicitly: a client given records with the
     * pending prompt of its own project, never the project in use's. Without
     * the package's projects - a container that binds only a client - the
     * container's own client and pending prompt.
     */
    public static function resolve(?LangfuseClientInterface $client = null, ?CurrentPromptRegistry $prompts = null): self
    {
        $container = Container::getInstance();

        if ($client !== null) {
            return new self($client, $prompts ?? self::promptsOf($client, $container));
        }

        if (! $container->bound(LangfuseProjects::class)) {
            /** @var LangfuseClientInterface $default */
            $default = $container->make(LangfuseClientInterface::class);
            /** @var CurrentPromptRegistry $pending */
            $pending = $prompts ?? $container->make(CurrentPromptRegistry::class);

            return new self($default, $pending);
        }

        /** @var LangfuseProjects $projects */
        $projects = $container->make(LangfuseProjects::class);

        return new self($projects->current(), $prompts ?? $projects->currentPrompts());
    }

    /**
     * The pending prompt of the client's own project: the prompt it last
     * resolved. A client that is none of the unit's projects' - an
     * application's own, say - links none, since which project it sends to
     * is unknown.
     */
    private static function promptsOf(LangfuseClientInterface $client, Container $container): CurrentPromptRegistry
    {
        if ($client instanceof LangfuseFake) {
            return $client->pendingPrompts();
        }

        if (! $container->bound(LangfuseProjects::class)) {
            return new CurrentPromptRegistry();
        }

        /** @var LangfuseProjects $projects */
        $projects = $container->make(LangfuseProjects::class);

        return $projects->promptsOf($client) ?? new CurrentPromptRegistry();
    }
}
