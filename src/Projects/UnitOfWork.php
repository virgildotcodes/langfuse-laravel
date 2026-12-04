<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Projects;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use Throwable;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Contracts\UnitOfWorkClientInterface;
use VirgilDotCodes\Langfuse\Objects\OpenObservationRegistry;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;
use VirgilDotCodes\Langfuse\Tracing\ScopeStack;

/**
 * The end of one unit of work - a request, an Octane request's sandbox, or a
 * job attempt - for every Langfuse project it used, at once: every open
 * observation is ended once, most recently opened first across projects - as
 * an ERROR when the unit failed - each project's scores are sent, the span
 * processor is flushed once for every project, and the unit's state is
 * cleared. One step failing does not stop the next.
 *
 * A unit that used no project builds nothing: spans other libraries traced
 * through an already built span processor are flushed, and that is all.
 */
final class UnitOfWork
{
    public function __construct(
        private readonly Container $container,
    ) {}

    public function end(bool $failed = false): void
    {
        /** @var LangfuseTracing $tracing */
        $tracing = $this->container->make(LangfuseTracing::class);

        if (! $tracing->isInUse($this->container)) {
            $tracing->forceFlush();

            return;
        }

        $clients = $this->clientsInUse($tracing);
        /** @var OpenObservationRegistry $registry */
        $registry = $this->container->make(OpenObservationRegistry::class);

        try {
            $registry->endAll($failed);

            foreach ($clients as $client) {
                self::attempt('scores', fn() => self::flushScores($client, $failed));
            }

            self::attempt('spans', fn(): bool => $tracing->forceFlush());
        } finally {
            $this->forget($tracing, $registry, $clients);
        }
    }

    /**
     * @return list<LangfuseClientInterface>
     */
    private function clientsInUse(LangfuseTracing $tracing): array
    {
        /** @var LangfuseProjects $projects */
        $projects = $this->container->make(LangfuseProjects::class);

        return array_map($projects->project(...), $tracing->projectsInUse($this->container));
    }

    /**
     * A client that cannot take part - one an application bound itself - is
     * shut down on its own instead.
     */
    private static function flushScores(LangfuseClientInterface $client, bool $failed): void
    {
        if ($client instanceof UnitOfWorkClientInterface) {
            $client->flushScores();

            return;
        }

        $client->shutdown($failed);
    }

    /**
     * Drops what the unit of work left behind, so the next one starts without
     * it: the contexts still attached, the observations, each client's current
     * trace and pending prompt, and the marks of the projects it used.
     *
     * @param list<LangfuseClientInterface> $clients
     */
    private function forget(LangfuseTracing $tracing, OpenObservationRegistry $registry, array $clients): void
    {
        /** @var ScopeStack $scopes */
        $scopes = $this->container->make(ScopeStack::class);

        self::attempt('context', $scopes->detachAll(...), 'restore');
        $registry->reset();

        foreach ($clients as $client) {
            if ($client instanceof UnitOfWorkClientInterface) {
                $client->forgetUnitOfWork();
            }
        }

        foreach ($tracing->projectsInUse($this->container) as $project) {
            $tracing->clearInUse($this->container, $project);
        }
    }

    private static function attempt(string $what, Closure $step, string $verb = 'flush'): void
    {
        try {
            $step();
        } catch (Throwable $throwable) {
            Log::warning("Langfuse shutdown could not {$verb} the {$what}", ['message' => $throwable->getMessage()]);
        }
    }
}
