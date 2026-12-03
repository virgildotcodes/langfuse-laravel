<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\NeuronAi;

use NeuronAI\Observability\ObservabilityEvent;
use NeuronAI\Workflow\WorkflowState;
use NeuronAI\Workflow\WorkflowStatus;
use RuntimeException;
use Throwable;

/**
 * The Neuron runs a listener is tracing, and how each of them ended.
 *
 * A run is one execution of one workflow instance. A tool can run another
 * traced agent, whose workflow then runs inside the calling one, and callers
 * choose run ids, so two of them may share one.
 *
 * @internal
 */
final class NeuronRuns
{
    /**
     * The runs that started and have not ended, outermost first.
     *
     * @var list<string>
     */
    private array $active = [];

    /**
     * The last workflow error of each run that has not ended.
     *
     * @var array<string, Throwable>
     */
    private array $errors = [];

    /**
     * The run id with the execution it belongs to: every event of one execution
     * carries the same context, and two executions may share a caller's run id.
     */
    public static function runOf(ObservabilityEvent $event): string
    {
        $execution = $event->execution;

        return $execution === null ? '' : $execution->runId . '#' . spl_object_id($execution);
    }

    /**
     * Inferences and retrievals run one at a time within a branch of a run.
     */
    public static function branchOf(ObservabilityEvent $event): string
    {
        return self::runOf($event) . '/' . ($event->branchId ?? '');
    }

    /**
     * Removes the entries a run opened from the given list and returns them.
     *
     * @template T of array{run: string}
     *
     * @param  array<array-key, T>  $open
     * @return array<array-key, T>
     */
    public static function takeOpen(array &$open, string $run): array
    {
        $taken = array_filter($open, fn(array $entry): bool => $entry['run'] === $run);

        $open = array_diff_key($open, $taken);

        return $taken;
    }

    public function start(string $run): void
    {
        $this->active[] = $run;
    }

    /**
     * Neuron reports a WorkflowError both when the run fails, after marking its
     * state failed, and when another observer throws during a healthy run. Only
     * the state tells them apart, so the error is kept until the run ends.
     */
    public function recordError(string $run, Throwable $error): void
    {
        $this->errors[$run] = $error;
    }

    /**
     * The error that failed the run, which Neuron reports last before the run
     * ends, or null when the run did not fail.
     */
    public function failureOf(string $run, WorkflowState $state): ?Throwable
    {
        $error = $this->errors[$run] ?? null;

        unset($this->errors[$run]);

        if ($state->getStatus() !== WorkflowStatus::Failed) {
            return null;
        }

        return $error ?? new RuntimeException('The workflow failed.');
    }

    /**
     * Whether the run that ended was the outermost one. A run that failed before
     * it started is not on the stack, and is outermost only when nothing else runs.
     */
    public function leave(string $run): bool
    {
        $index = array_search($run, $this->active, true);

        if ($index !== false) {
            array_splice($this->active, $index, 1);
        }

        return $this->active === [];
    }
}
