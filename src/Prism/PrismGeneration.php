<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Prism;

use Closure;
use Generator;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\ValueObjects\Usage as PrismUsage;
use Throwable;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Dto\Usage;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\Objects\LangfuseGeneration;
use VirgilDotCodes\Langfuse\Objects\LangfuseTrace;
use VirgilDotCodes\Langfuse\Tracing\ActiveObservations;
use VirgilDotCodes\Langfuse\Tracing\ObservedGenerator;

/**
 * The generation of one Prism call, open from the moment the call starts. It
 * is the active span while the provider runs - around the whole call, or
 * around each resume of a stream - so spans the provider starts, its HTTP
 * client's say, nest under it. A trace it owns is the current trace only
 * then, so a stream suspended between chunks leaves the caller's current trace
 * as it was and another call started meanwhile gets a trace of its own. It
 * ends with the response or, when the call throws, as an ERROR; a trace it
 * owns ends with it.
 */
final class PrismGeneration
{
    private readonly ActiveObservations $activeObservations;

    private string $streamedText = '';

    private ?PrismUsage $streamedUsage = null;

    private ?string $streamedFinishReason = null;

    /**
     * @param bool $ownsTrace whether the trace was started for this call and ends with it
     */
    public function __construct(
        private readonly LangfuseClientInterface $langfuse,
        private readonly LangfuseTrace $trace,
        private readonly bool $ownsTrace,
        private readonly LangfuseGeneration $generation,
    ) {
        $this->activeObservations = $langfuse->activeObservations();
    }

    /**
     * Runs the provider call with the generation active. When it throws, the
     * generation ends as an ERROR and the exception is rethrown.
     *
     * @template T
     *
     * @param Closure(): T $call
     * @return T
     */
    public function run(Closure $call): mixed
    {
        try {
            return $this->asCurrentTrace(fn(): mixed => $this->activeObservations->run($this->generation, $call));
        } catch (Throwable $throwable) {
            $this->fail($throwable);

            throw $throwable;
        }
    }

    /**
     * The provider's stream, started on the first iteration and resumed with
     * the generation active each time; the caller's context is back at every
     * yield. The generation ends with the streamed text and usage when the
     * stream finishes, or as an ERROR when it throws. One abandoned is ended
     * by shutdown.
     *
     * @param Closure(): Generator<StreamEvent> $start
     * @return Generator<StreamEvent>
     */
    public function stream(Closure $start): Generator
    {
        $stream = $this->collect($start);
        $stepping = $this->activeObservations->stepping($this->generation, $stream);

        return ObservedGenerator::wrap(
            $stream,
            fn(Closure $step): mixed => $this->asCurrentTrace(static fn(): mixed => $stepping($step)),
            function (?Throwable $failure): void {
                if ($failure !== null) {
                    $this->fail($failure);

                    return;
                }

                $this->succeed($this->streamedText, $this->streamedUsage, $this->streamedFinishReason);
            },
        );
    }

    public function succeed(mixed $output, ?PrismUsage $usage, ?string $finishReason): void
    {
        $this->generation->end(output: $output, usage: $this->usage($usage), statusMessage: $finishReason);

        $this->endOwnedTrace($output);
    }

    private function fail(Throwable $throwable): void
    {
        $this->generation->end(statusMessage: $throwable->getMessage(), level: ObservationLevel::ERROR);

        if ($this->ownsTrace) {
            $this->trace->update(new TraceBody(metadata: ['error' => $throwable->getMessage()]));
        }

        $this->endOwnedTrace(null);
    }

    /**
     * @param Closure(): Generator<StreamEvent> $start
     * @return Generator<StreamEvent>
     */
    private function collect(Closure $start): Generator
    {
        foreach ($start() as $key => $event) {
            if ($event instanceof TextDeltaEvent) {
                $this->streamedText .= $event->delta;
            }

            if ($event instanceof StreamEndEvent) {
                $this->streamedUsage = $event->usage;
                $this->streamedFinishReason = $event->finishReason->name;
            }

            yield $key => $event;
        }
    }

    /**
     * Runs the call with a trace this generation owns as the current trace.
     *
     * @template T
     *
     * @param Closure(): T $call
     * @return T
     */
    private function asCurrentTrace(Closure $call): mixed
    {
        if (! $this->ownsTrace) {
            return $call();
        }

        $previous = $this->langfuse->currentTrace();
        $this->langfuse->setCurrentTrace($this->trace);

        try {
            return $call();
        } finally {
            $this->langfuse->setCurrentTrace($previous);
        }
    }

    /**
     * A trace started for this call ends with it, so a standalone Prism call is
     * a complete unit of work even when no terminate hook follows.
     */
    private function endOwnedTrace(mixed $output): void
    {
        if ($this->ownsTrace) {
            $this->trace->end(output: $output);
        }
    }

    private function usage(?PrismUsage $usage): ?Usage
    {
        if ($usage === null) {
            return null;
        }

        return new Usage(
            input: $usage->promptTokens,
            output: $usage->completionTokens,
            total: $usage->promptTokens + $usage->completionTokens,
        );
    }
}
