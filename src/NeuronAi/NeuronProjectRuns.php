<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\NeuronAi;

use Closure;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Objects\LangfuseTrace;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseTrace;
use VirgilDotCodes\Langfuse\Projects\ProjectInUse;

/**
 * The Neuron runs a listener is tracing in one Langfuse project, and the trace
 * they share: a run nested in another of the same project - an agent a tool
 * runs, say - records into its caller's trace, which ends with the outermost
 * of them. Runs started in different projects each have their own, however
 * they overlap.
 *
 * @internal
 */
final class NeuronProjectRuns
{
    public readonly NeuronRuns $runs;

    private ?LangfuseTrace $trace = null;

    /** Whether the listener created the trace itself, and may therefore end it. */
    private bool $ownsTrace = false;

    public function __construct(
        public readonly ProjectInUse $project,
    ) {
        $this->runs = new NeuronRuns();
    }

    /**
     * The trace the runs record into: the project's current trace - the
     * middleware's or a manual one - adopted, otherwise one started now from
     * the body and made the current trace, which the listener owns.
     *
     * @param Closure(): TraceBody $body
     */
    public function trace(Closure $body): LangfuseTrace
    {
        if ($this->trace !== null) {
            return $this->trace;
        }

        $langfuse = $this->project->client;
        $existing = $langfuse->currentTrace();

        if (! $existing instanceof NullLangfuseTrace) {
            return $this->trace = $existing;
        }

        $this->trace = $langfuse->trace($body());
        $this->ownsTrace = true;
        $langfuse->setCurrentTrace($this->trace);

        return $this->trace;
    }

    /**
     * Forgets the trace, so the next run starts its own.
     *
     * @return bool whether the listener owned it, and must end it
     */
    public function releaseTrace(): bool
    {
        $owned = $this->ownsTrace;

        $this->trace = null;
        $this->ownsTrace = false;

        return $owned;
    }

    /**
     * Leaves the project with no current trace, once the trace the listener
     * owned has ended.
     */
    public function clearCurrentTrace(): void
    {
        $this->project->client->setCurrentTrace(new NullLangfuseTrace());
    }
}
