<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\NeuronAi;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use NeuronAI\Agent\Observability\InferenceStart;
use NeuronAI\Agent\Observability\InferenceStop;
use NeuronAI\Agent\Observability\ToolCalled;
use NeuronAI\Agent\Observability\ToolCalling;
use NeuronAI\Observability\ObservabilityEvent;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\RAG\Observability\Retrieved;
use NeuronAI\RAG\Observability\Retrieving;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Workflow\Observability\WorkflowEnd;
use NeuronAI\Workflow\Observability\WorkflowError;
use NeuronAI\Workflow\Observability\WorkflowStart;
use Throwable;
use VirgilDotCodes\Langfuse\Dto\EventBody;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\Enums\ObservationType;
use VirgilDotCodes\Langfuse\Objects\LangfuseGeneration;
use VirgilDotCodes\Langfuse\Objects\LangfuseSpan;
use VirgilDotCodes\Langfuse\Objects\LangfuseTrace;
use VirgilDotCodes\Langfuse\Projects\ProjectInUse;
use VirgilDotCodes\Langfuse\Prompt\CurrentPromptRegistry;

/**
 * Traces Neuron AI 4 workflows and agents from their PSR-14 observability events:
 *
 *     $agent->subscribe(ObservabilityEvent::class, NeuronAiListener::make());
 *
 * Generations and spans are parented on the trace explicitly and never activated.
 * A run records into the Langfuse project in use when it starts - inside
 * `Langfuse::project('b')->observe()`, project `b` - until it ends.
 */
class NeuronAiListener
{
    /** @var array<class-string<ObservabilityEvent>, Closure> */
    private array $handlers;

    /**
     * The runs of each project in use, by its client.
     *
     * @var array<int, NeuronProjectRuns>
     */
    private array $projects = [];

    /**
     * The project each run records into.
     *
     * @var array<string, NeuronProjectRuns>
     */
    private array $runProjects = [];

    /**
     * The generations of inferences that started and have not stopped, by run
     * and workflow branch.
     *
     * @var array<string, array{run: string, generation: LangfuseGeneration}>
     */
    private array $generations = [];

    /** @var array<int, array{run: string, call: ToolCall, span: LangfuseSpan}> */
    private array $toolSpans = [];

    /** @var array<string, array{run: string, span: LangfuseSpan}> */
    private array $retrievals = [];

    /**
     * @param ?CurrentPromptRegistry $prompts When null, the pending prompt of the
     *                                        project each run records into.
     */
    public function __construct(
        private readonly ?CurrentPromptRegistry $prompts = null,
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

        $this->projectOf($event)->runs->start(NeuronRuns::runOf($event));
    }

    /**
     * A nested run ends only what it opened; the trace ends with the outermost
     * run of its project.
     */
    private function workflowEnd(WorkflowEnd $event): void
    {
        $run = NeuronRuns::runOf($event);
        $project = $this->projectOf($event);
        $failure = $project->runs->failureOf($run, $event->state);

        $this->endRun($event, $run, $failure);

        if (! $project->runs->leave($run)) {
            unset($this->runProjects[$run]);

            return;
        }

        $this->endTrace($event, $failure);
        $this->forget($project);

        $project->project->client->flush();
    }

    /**
     * Whether the error failed the run is only known when the run ends.
     */
    private function workflowError(WorkflowError $event): void
    {
        $this->projectOf($event)->runs->recordError(NeuronRuns::runOf($event), $event->exception);
    }

    /**
     * Ends what the run left open: at ERROR when it failed, otherwise normally.
     * A failure that interrupted nothing, such as structured output failing
     * validation after its inference ended, is recorded as an ERROR event.
     */
    private function endRun(WorkflowEnd $event, string $run, ?Throwable $failure): void
    {
        $message = $failure?->getMessage();
        $level = $failure === null ? null : ObservationLevel::ERROR;
        $interrupted = $this->endOpenGenerations($run, $message, $level) + $this->endOpenSpans($run, $message, $level);

        if ($failure === null || $interrupted > 0) {
            return;
        }

        $this->getOrCreateTrace($event)->event(new EventBody(
            name: 'workflow-error',
            startTime: $this->formatTime(microtime(true)),
            level: ObservationLevel::ERROR,
            statusMessage: $message,
        ));
    }

    /**
     * Opens the inference's generation as it starts, so its timing covers the
     * whole provider call. A retried structured inference starts again before
     * the failed attempt stopped: that attempt ends as superseded.
     */
    private function inferenceStart(InferenceStart $event): void
    {
        $key = NeuronRuns::branchOf($event);

        ($this->generations[$key]['generation'] ?? null)?->end(
            statusMessage: 'superseded by a retried inference',
            level: ObservationLevel::WARNING,
        );

        $this->generations[$key] = [
            'run' => NeuronRuns::runOf($event),
            'generation' => $this->startGeneration($event, $event->message->getContent()),
        ];
    }

    /**
     * Finishes the inference's generation with what only the answer tells: the
     * model, the output and the usage. Its input was captured at the start.
     */
    private function inferenceStop(InferenceStop $event): void
    {
        $key = NeuronRuns::branchOf($event);
        $response = $event->response->message();
        $provider = $this->providerOf($event);

        $generation = $this->generations[$key]['generation']
            ?? $this->startGeneration($event, $event->message === false ? null : $event->message->getContent());

        unset($this->generations[$key]);

        if ($provider !== null) {
            $generation->update(new GenerationBody(model: $provider->getModel()));
        }

        $generation->end(
            output: $response->getContent(),
            usage: NeuronTokenUsage::fromAnswer($response, $provider),
        );
    }

    private function toolCalling(ToolCalling $event): void
    {
        $this->toolSpans[] = [
            'run' => NeuronRuns::runOf($event),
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

        // A call that threw has no result: its span stays open until the run
        // ends, at ERROR when the error failed the run.
        if ($index === null || ! $event->tool->hasResult()) {
            return;
        }

        $this->endToolSpan($this->toolSpans[$index]['span'], $event->tool->getResult(), $this->formatTime(microtime(true)));

        unset($this->toolSpans[$index]);
    }

    /**
     * Ends a tool span with its result, at ERROR when the result is an error
     * the model is told about (`ToolOutput::error()`).
     */
    private function endToolSpan(LangfuseSpan $span, string|ToolOutput $result, string $endTime): void
    {
        $error = NeuronToolResult::errorStatus($result);

        $span->end(
            endTime: $endTime,
            output: NeuronToolResult::output($result),
            statusMessage: $error,
            level: $error === null ? null : ObservationLevel::ERROR,
        );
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
        $this->retrievals[NeuronRuns::branchOf($event)] = [
            'run' => NeuronRuns::runOf($event),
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
        $key = NeuronRuns::branchOf($event);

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
     * Ends the generations a run left open: their inference never stopped.
     *
     * @return int How many it ended.
     */
    private function endOpenGenerations(string $run, ?string $statusMessage, ?ObservationLevel $level): int
    {
        $open = NeuronRuns::takeOpen($this->generations, $run);

        foreach ($open as $entry) {
            $entry['generation']->end(statusMessage: $statusMessage, level: $level);
        }

        return count($open);
    }

    /**
     * Ends the tool and retrieval spans a run left open: at ERROR when the run
     * failed, otherwise normally. A tool call that already has its result ends
     * with it either way.
     *
     * @return int How many spans it ended without a result.
     */
    private function endOpenSpans(string $run, ?string $statusMessage, ?ObservationLevel $level): int
    {
        $endTime = $this->formatTime(microtime(true));
        $interrupted = 0;

        // A parallel call can finish before a sibling's failure stops the batch:
        // it keeps its own result rather than the sibling's error.
        foreach (NeuronRuns::takeOpen($this->toolSpans, $run) as $open) {
            if ($open['call']->hasResult()) {
                $this->endToolSpan($open['span'], $open['call']->getResult(), $endTime);

                continue;
            }

            $open['span']->end(endTime: $endTime, statusMessage: $statusMessage, level: $level);
            $interrupted++;
        }

        foreach (NeuronRuns::takeOpen($this->retrievals, $run) as $open) {
            $open['span']->end(endTime: $endTime, statusMessage: $statusMessage, level: $level);
            $interrupted++;
        }

        return $interrupted;
    }

    private function startGeneration(ObservabilityEvent $event, ?string $input): LangfuseGeneration
    {
        $body = new GenerationBody(name: 'inference', input: $input);

        $prompt = $this->projectOf($event)->project->prompts->consume();

        return $this->getOrCreateTrace($event)->generation($body->withPrompt($prompt));
    }

    /**
     * Neuron passes the answering provider with InferenceStop since 4.1.
     */
    private function providerOf(InferenceStop $event): ?AIProviderInterface
    {
        $provider = get_object_vars($event)['provider'] ?? null;

        return $provider instanceof AIProviderInterface ? $provider : null;
    }

    /**
     * Forgets the trace when the outermost run ends. A trace this listener
     * created gets the run's state as output, the failure as metadata and level,
     * and is ended: the root observation is exported by `end()`. A trace adopted
     * from the middleware or from manual tracing belongs to its own owner, who
     * keeps its output and decides how it ends.
     */
    private function endTrace(WorkflowEnd $event, ?Throwable $failure): void
    {
        $trace = $this->getOrCreateTrace($event);
        $project = $this->projectOf($event);

        if (! $project->releaseTrace()) {
            return;
        }

        $trace->update(new TraceBody(
            output: $event->state->all(),
            metadata: $failure === null ? null : [
                'error' => $failure->getMessage(),
                'error_trace' => $failure->getTraceAsString(),
            ],
        ));

        $trace->end(
            statusMessage: $failure?->getMessage(),
            level: $failure === null ? null : ObservationLevel::ERROR,
        );

        $project->clearCurrentTrace();
    }

    private function getOrCreateTrace(ObservabilityEvent $event): LangfuseTrace
    {
        return $this->projectOf($event)->trace(fn(): TraceBody => new TraceBody(
            name: 'neuron-ai-' . class_basename($event->source ?? $event),
            metadata: [
                'source' => 'neuron-ai-auto-instrumentation',
            ],
        ));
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
     * The project the event's run records into: the project in use when the
     * run's first event arrived. Resolved per run, so building the listener
     * constructs no client and an agent that outlives its unit of work reports
     * to the current one.
     */
    private function projectOf(ObservabilityEvent $event): NeuronProjectRuns
    {
        return $this->runProjects[NeuronRuns::runOf($event)] ??= $this->projectInUse();
    }

    /**
     * The runs of the project in use, which a run started in that project
     * joins - so a nested run of the same project shares its caller's trace.
     */
    private function projectInUse(): NeuronProjectRuns
    {
        $project = ProjectInUse::resolve(prompts: $this->prompts);

        return $this->projects[spl_object_id($project->client)] ??= new NeuronProjectRuns($project);
    }

    /**
     * Forgets a project whose outermost run ended, with every run recorded
     * into it, so the next run starts a trace of its own.
     */
    private function forget(NeuronProjectRuns $project): void
    {
        $this->projects = array_filter($this->projects, fn(NeuronProjectRuns $open): bool => $open !== $project);
        $this->runProjects = array_filter($this->runProjects, fn(NeuronProjectRuns $open): bool => $open !== $project);
    }
}
