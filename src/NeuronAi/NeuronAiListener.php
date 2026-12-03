<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\NeuronAi;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Container\Container;
use NeuronAI\Agent\Observability\InferenceStart;
use NeuronAI\Agent\Observability\InferenceStop;
use NeuronAI\Agent\Observability\ToolCalled;
use NeuronAI\Agent\Observability\ToolCalling;
use NeuronAI\Chat\Messages\Usage as NeuronUsage;
use NeuronAI\Observability\ObservabilityEvent;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\RAG\Observability\Retrieved;
use NeuronAI\RAG\Observability\Retrieving;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Workflow\Observability\WorkflowEnd;
use NeuronAI\Workflow\Observability\WorkflowError;
use NeuronAI\Workflow\Observability\WorkflowStart;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Dto\EventBody;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Dto\Usage;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\Enums\ObservationType;
use VirgilDotCodes\Langfuse\Objects\LangfuseGeneration;
use VirgilDotCodes\Langfuse\Objects\LangfuseSpan;
use VirgilDotCodes\Langfuse\Objects\LangfuseTrace;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseTrace;
use VirgilDotCodes\Langfuse\Prompt\CurrentPromptRegistry;

/**
 * Traces Neuron AI 4 workflows and agents from their PSR-14 observability events:
 *
 *     $agent->subscribe(ObservabilityEvent::class, NeuronAiListener::make());
 */
class NeuronAiListener
{
    /** @var array<class-string<ObservabilityEvent>, Closure> */
    private array $handlers;

    private ?LangfuseTrace $trace = null;

    /** Whether this listener created the trace itself, and may therefore end it. */
    private bool $ownsTrace = false;

    /**
     * The runs that started and have not ended, outermost first. A tool can run
     * another traced agent, whose workflow then runs inside the calling one.
     *
     * @var list<string>
     */
    private array $runs = [];

    /**
     * Inferences that started and have not stopped, by run and workflow branch.
     *
     * @var array<string, array{run: string, startTime: float, input: ?string}>
     */
    private array $inferences = [];

    /** @var array<int, array{run: string, call: ToolCall, span: LangfuseSpan}> */
    private array $toolSpans = [];

    /** @var array<string, array{run: string, span: LangfuseSpan}> */
    private array $retrievals = [];

    public function __construct(
        private readonly CurrentPromptRegistry $prompts = new CurrentPromptRegistry(),
    ) {
        $this->handlers = [
            WorkflowStart::class => $this->workflowStart(...),
            WorkflowEnd::class => $this->workflowEnd(...),
            WorkflowError::class => $this->workflowError(...),
            InferenceStart::class => $this->inferenceStart(...),
            InferenceStop::class => $this->inferenceStop(...),
            ToolCalling::class => $this->toolCalling(...),
            ToolCalled::class => $this->toolCalled(...),
            Retrieving::class => $this->retrieving(...),
            Retrieved::class => $this->retrieved(...),
        ];
    }

    public static function make(): self
    {
        return app(self::class);
    }

    public function __invoke(ObservabilityEvent $event): void
    {
        $handler = $this->handlers[$event::class] ?? null;

        if ($handler !== null) {
            $handler($event);
        }
    }

    private function workflowStart(WorkflowStart $event): void
    {
        $this->getOrCreateTrace($event);

        $this->runs[] = $this->runOf($event);
    }

    /**
     * A nested run ends only what it opened; the trace ends with the outermost run.
     */
    private function workflowEnd(WorkflowEnd $event): void
    {
        $run = $this->runOf($event);

        $this->endOpenSpans($run);

        if (! $this->leaveRun($run)) {
            return;
        }

        $trace = $this->getOrCreateTrace($event);

        $trace->update(new TraceBody(output: $event->state->all()));

        $this->endOwnedTrace($trace);

        $this->langfuse()->flush();
    }

    private function inferenceStart(InferenceStart $event): void
    {
        $this->inferences[$this->keyOf($event)] = [
            'run' => $this->runOf($event),
            'startTime' => microtime(true),
            'input' => $event->message->getContent(),
        ];
    }

    private function inferenceStop(InferenceStop $event): void
    {
        $key = $this->keyOf($event);
        $response = $event->response->message();

        $this->startGeneration(
            $event,
            $this->inferences[$key]['startTime'] ?? microtime(true),
            $event->message === false ? null : $event->message->getContent(),
            $this->modelOf($event),
        )->end(
            endTime: $this->formatTime(microtime(true)),
            output: $response->getContent(),
            usage: $this->mapUsage($response->getUsage()),
        );

        unset($this->inferences[$key]);
    }

    private function toolCalling(ToolCalling $event): void
    {
        $this->toolSpans[] = [
            'run' => $this->runOf($event),
            'call' => $event->tool,
            'span' => $this->getOrCreateTrace($event)->span(new SpanBody(
                name: "tool-{$event->tool->getName()}",
                startTime: $this->formatTime(microtime(true)),
                input: $event->tool->getInputs(),
                type: ObservationType::Tool,
            )),
        ];
    }

    private function toolCalled(ToolCalled $event): void
    {
        $index = $this->openToolSpanIndex($event->tool);

        // A call that threw has no result: its span stays open for the
        // WorkflowError that follows to end it at ERROR.
        if ($index === null || ! $event->tool->hasResult()) {
            return;
        }

        $this->toolSpans[$index]['span']->end(
            endTime: $this->formatTime(microtime(true)),
            output: (string) $event->tool->getResult(),
        );

        unset($this->toolSpans[$index]);
    }

    /**
     * Parallel calls may share a call id, so a completion is matched to the
     * very ToolCall that started it. A call that is no longer the same object
     * (restored from a checkpoint) takes the earliest open span of its call,
     * which is its position within the batch.
     */
    private function openToolSpanIndex(ToolCall $call): ?int
    {
        return $this->findToolSpan(fn(ToolCall $open): bool => $open === $call)
            ?? $this->findToolSpan(fn(ToolCall $open): bool => $open->getName() === $call->getName()
                && $open->getCallId() === $call->getCallId());
    }

    /**
     * @param Closure(ToolCall): bool $matches
     */
    private function findToolSpan(Closure $matches): ?int
    {
        foreach ($this->toolSpans as $index => $open) {
            if ($matches($open['call'])) {
                return $index;
            }
        }

        return null;
    }

    private function retrieving(Retrieving $event): void
    {
        $this->retrievals[$this->keyOf($event)] = [
            'run' => $this->runOf($event),
            'span' => $this->getOrCreateTrace($event)->span(new SpanBody(
                name: 'rag-retrieval',
                startTime: $this->formatTime(microtime(true)),
                input: $event->question->getContent(),
                type: ObservationType::Retriever,
            )),
        ];
    }

    private function retrieved(Retrieved $event): void
    {
        $key = $this->keyOf($event);

        ($this->retrievals[$key]['span'] ?? null)?->end(
            endTime: $this->formatTime(microtime(true)),
            output: [
                'question' => $event->question->getContent(),
                'documents' => count($event->documents),
            ],
        );

        unset($this->retrievals[$key]);
    }

    /**
     * Whatever the error interrupted in its run ends at ERROR. An error that
     * interrupted nothing, such as structured output failing validation after
     * its inference ended, is recorded as an ERROR event of its own. The root
     * observation cannot carry a level yet, so the trace also records the error
     * as metadata; the WorkflowEnd that follows ends it.
     */
    private function workflowError(WorkflowError $event): void
    {
        $run = $this->runOf($event);
        $message = $event->exception->getMessage();
        $endTime = $this->formatTime(microtime(true));
        $inferences = $this->takeOpen($this->inferences, $run);

        foreach ($inferences as $inference) {
            $this->startGeneration($event, $inference['startTime'], $inference['input'], null)
                ->end(endTime: $endTime, statusMessage: $message, level: ObservationLevel::ERROR);
        }

        $interrupted = count($inferences) + $this->endOpenSpans($run, $message, ObservationLevel::ERROR);
        $trace = $this->getOrCreateTrace($event);

        if ($interrupted === 0) {
            $trace->event(new EventBody(
                name: 'workflow-error',
                startTime: $endTime,
                level: ObservationLevel::ERROR,
                statusMessage: $message,
            ));
        }

        $trace->update(new TraceBody(metadata: [
            'error' => $message,
            'error_trace' => $event->exception->getTraceAsString(),
        ]));
    }

    /**
     * Ends the tool and retrieval spans a run left open: at ERROR when a
     * workflow error interrupted them, otherwise when the run ends. A tool call
     * that already has its result ends with it either way.
     *
     * @return int How many spans it ended without a result.
     */
    private function endOpenSpans(string $run, ?string $statusMessage = null, ?ObservationLevel $level = null): int
    {
        $endTime = $this->formatTime(microtime(true));
        $interrupted = 0;

        // A parallel call can finish before a sibling's failure stops the batch:
        // it keeps its own result rather than the sibling's error.
        foreach ($this->takeOpen($this->toolSpans, $run) as $open) {
            if ($open['call']->hasResult()) {
                $open['span']->end(endTime: $endTime, output: (string) $open['call']->getResult());

                continue;
            }

            $open['span']->end(endTime: $endTime, statusMessage: $statusMessage, level: $level);
            $interrupted++;
        }

        foreach ($this->takeOpen($this->retrievals, $run) as $open) {
            $open['span']->end(endTime: $endTime, statusMessage: $statusMessage, level: $level);
            $interrupted++;
        }

        return $interrupted;
    }

    /**
     * Removes the entries a run opened from the given list and returns them.
     *
     * @template T of array{run: string}
     *
     * @param  array<array-key, T>  $open
     * @return array<array-key, T>
     */
    private function takeOpen(array &$open, string $run): array
    {
        $taken = array_filter($open, fn(array $entry): bool => $entry['run'] === $run);

        $open = array_diff_key($open, $taken);

        return $taken;
    }

    /**
     * Whether the run that ended was the outermost one. A run that failed before
     * it started is not on the stack, and is outermost only when nothing else runs.
     */
    private function leaveRun(string $run): bool
    {
        $index = array_search($run, $this->runs, true);

        if ($index !== false) {
            array_splice($this->runs, $index, 1);
        }

        return $this->runs === [];
    }

    private function startGeneration(
        ObservabilityEvent $event,
        float $startTime,
        ?string $input,
        ?string $model,
    ): LangfuseGeneration {
        $body = new GenerationBody(
            name: 'inference',
            input: $input,
            startTime: $this->formatTime($startTime),
            model: $model,
        );

        return $this->getOrCreateTrace($event)->generation($body->withPrompt($this->prompts->consume()));
    }

    /**
     * Neuron passes the answering provider with InferenceStop since 4.1.
     */
    private function modelOf(InferenceStop $event): ?string
    {
        $provider = get_object_vars($event)['provider'] ?? null;

        return $provider instanceof AIProviderInterface ? $provider->getModel() : null;
    }

    private function runOf(ObservabilityEvent $event): string
    {
        return $event->execution->runId ?? '';
    }

    /** Inferences and retrievals run one at a time within a branch of a run. */
    private function keyOf(ObservabilityEvent $event): string
    {
        return $this->runOf($event) . '/' . ($event->branchId ?? '');
    }

    /**
     * The root observation is exported by `end()`. A trace adopted from the
     * middleware or from manual tracing belongs to its own owner and is left open.
     */
    private function endOwnedTrace(LangfuseTrace $trace): void
    {
        if (! $this->ownsTrace) {
            return;
        }

        $trace->end();

        $this->langfuse()->setCurrentTrace(new NullLangfuseTrace());

        $this->trace = null;
        $this->ownsTrace = false;
    }

    private function mapUsage(?NeuronUsage $usage): ?Usage
    {
        if ($usage === null) {
            return null;
        }

        return new Usage(
            input: $usage->inputTokens,
            output: $usage->outputTokens,
            total: $usage->getTotal(),
        );
    }

    private function getOrCreateTrace(ObservabilityEvent $event): LangfuseTrace
    {
        if ($this->trace !== null) {
            return $this->trace;
        }

        $existing = $this->langfuse()->currentTrace();

        if (! $existing instanceof NullLangfuseTrace) {
            $this->trace = $existing;

            return $existing;
        }

        $trace = $this->langfuse()->trace(new TraceBody(
            name: 'neuron-ai-' . class_basename($event->source ?? $event),
            metadata: [
                'source' => 'neuron-ai-auto-instrumentation',
            ],
        ));

        $this->langfuse()->setCurrentTrace($trace);
        $this->trace = $trace;
        $this->ownsTrace = true;

        return $trace;
    }

    private function formatTime(float $microtime): string
    {
        $dt = DateTimeImmutable::createFromFormat('U.u', sprintf('%.6f', $microtime));

        if ($dt === false) {
            return now()->toIso8601ZuluString();
        }

        return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    /**
     * The client of the current request or job, resolved for each operation,
     * so building the listener constructs no client and an agent that outlives
     * its unit of work reports to the current one.
     */
    private function langfuse(): LangfuseClientInterface
    {
        /** @var LangfuseClientInterface $langfuse */
        $langfuse = Container::getInstance()->make(LangfuseClientInterface::class);

        return $langfuse;
    }
}
