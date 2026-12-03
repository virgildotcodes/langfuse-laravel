<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\LaravelAi;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Container\Container;
use Laravel\Ai\Events\AgentFailed;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\AgentStreamed;
use Laravel\Ai\Events\InvokingTool;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Events\StreamingAgent;
use Laravel\Ai\Events\ToolFailed;
use Laravel\Ai\Events\ToolInvoked;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\Usage as LaravelAiUsage;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Contracts\PromptInterface;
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

class LaravelAiSubscriber
{
    /** @var array<string, float> */
    private array $startTimes = [];

    /**
     * @var array<string, AgentPrompt> The prompt each run started with, as revised by agent
     *                                 middleware. AgentFailed carries the caller's unrevised prompt.
     */
    private array $startedPrompts = [];

    /** @var array<string, LangfuseTrace> */
    private array $traces = [];

    /** @var array<string, true> Invocations whose trace this subscriber created itself. */
    private array $ownedInvocations = [];

    /** @var array<string, LangfuseSpan> */
    private array $toolSpans = [];

    /** @var array<string, float> */
    private array $toolStartTimes = [];

    /** @var array<string, PromptInterface> */
    private array $managedPrompts = [];

    public function __construct(
        private readonly LangfuseConfig $config,
        private readonly CurrentPromptRegistry $prompts = new CurrentPromptRegistry(),
    ) {}

    public function handlePromptingAgent(PromptingAgent $event): void
    {
        $this->startTimes[$event->invocationId] = microtime(true);
        $this->startedPrompts[$event->invocationId] = $event->prompt;

        // Capture the prompt resolved before this invocation right away, so prompts
        // resolved by tools or nested agents during the run cannot replace it.
        $this->captureManagedPrompt($event->invocationId);

        $this->resolveTrace($event->invocationId, fn(): TraceBody => $this->traceBodyFor($event));
    }

    private function captureManagedPrompt(string $invocationId): void
    {
        $managedPrompt = $this->prompts->consume();

        if ($managedPrompt !== null) {
            $this->managedPrompts[$invocationId] = $managedPrompt;
        }
    }

    public function handleAgentPrompted(AgentPrompted $event): void
    {
        $startTime = $this->startTimes[$event->invocationId] ?? microtime(true);
        $endTime = microtime(true);

        $trace = $this->resolveTrace($event->invocationId, fn(): TraceBody => $this->traceBodyFor($event));
        $response = $event->response;

        $this->startGeneration($trace, $event->invocationId, $event->prompt, $response->meta->model, $startTime)->end(
            endTime: $this->formatTime($endTime),
            output: $response->text,
            usage: $this->mapUsage($response->usage),
        );

        $this->completeTrace($trace, $event);
    }

    /**
     * Records the failed run as an ERROR generation from the prompt the run started
     * with. When agent middleware threw before the run started, PromptingAgent
     * never fired: the generation then uses the event's prompt, starts and ends at
     * the failure, and the pending prompt link is consumed here so the next agent
     * does not inherit it.
     */
    public function handleAgentFailed(AgentFailed $event): void
    {
        $failedAt = microtime(true);

        if (! isset($this->startTimes[$event->invocationId])) {
            $this->captureManagedPrompt($event->invocationId);
        }

        $startTime = $this->startTimes[$event->invocationId] ?? $failedAt;
        $message = $event->exception->getMessage();

        // A root created here starts with the generation, so it never starts after its child.
        $trace = $this->resolveTrace($event->invocationId, fn(): TraceBody => $this->traceBodyFor($event, $startTime));

        $prompt = $this->startedPrompts[$event->invocationId] ?? $event->prompt;

        $this->startGeneration($trace, $event->invocationId, $prompt, null, $startTime)->end(
            endTime: $this->formatTime($failedAt),
            statusMessage: $message,
            level: ObservationLevel::ERROR,
        );

        // The root observation cannot carry a level yet, so an owned trace records the error as metadata.
        if (isset($this->ownedInvocations[$event->invocationId])) {
            $trace->update(new TraceBody(metadata: ['error' => $message]));
        }

        $this->endInvocation($event->invocationId, $trace);
    }

    private function startGeneration(
        LangfuseTrace $trace,
        string $invocationId,
        AgentPrompt $prompt,
        ?string $responseModel,
        float $startTime,
    ): LangfuseGeneration {
        $model = $responseModel ?? $prompt->model;

        $body = new GenerationBody(
            name: $model,
            model: $model,
            input: $prompt->prompt,
            startTime: $this->formatTime($startTime),
        );

        return $trace->generation($body->withPrompt($this->managedPrompts[$invocationId] ?? null));
    }

    public function handleInvokingTool(InvokingTool $event): void
    {
        $this->toolStartTimes[$event->toolInvocationId] = microtime(true);

        $trace = $this->resolveTrace($event->invocationId, fn(): TraceBody => new TraceBody(
            name: 'laravel-ai-' . $this->getShortClassName($event->agent),
            metadata: ['source' => 'laravel-ai-auto-instrumentation'],
        ));
        $toolName = $this->getShortClassName($event->tool);

        $span = $trace->span(new SpanBody(
            name: "tool-{$toolName}",
            startTime: $this->formatTime($this->toolStartTimes[$event->toolInvocationId]),
            input: $event->arguments,
            type: ObservationType::Tool,
        ));

        $this->toolSpans[$event->toolInvocationId] = $span;
    }

    public function handleToolInvoked(ToolInvoked $event): void
    {
        $this->endToolSpan($event->toolInvocationId, output: $event->result);
    }

    public function handleToolFailed(ToolFailed $event): void
    {
        $this->endToolSpan(
            $event->toolInvocationId,
            statusMessage: $event->exception->getMessage(),
            level: ObservationLevel::ERROR,
        );
    }

    private function endToolSpan(
        string $toolInvocationId,
        mixed $output = null,
        ?string $statusMessage = null,
        ?ObservationLevel $level = null,
    ): void {
        $span = $this->toolSpans[$toolInvocationId] ?? null;

        unset($this->toolSpans[$toolInvocationId], $this->toolStartTimes[$toolInvocationId]);

        $span?->end(
            endTime: $this->formatTime(microtime(true)),
            output: $output,
            statusMessage: $statusMessage,
            level: $level,
        );
    }

    /**
     * @return array<string, string>
     */
    public function subscribe(): array
    {
        return [
            PromptingAgent::class => 'handlePromptingAgent',
            StreamingAgent::class => 'handlePromptingAgent',
            AgentPrompted::class => 'handleAgentPrompted',
            AgentStreamed::class => 'handleAgentPrompted',
            AgentFailed::class => 'handleAgentFailed',
            InvokingTool::class => 'handleInvokingTool',
            ToolInvoked::class => 'handleToolInvoked',
            ToolFailed::class => 'handleToolFailed',
        ];
    }

    private function traceBodyFor(PromptingAgent|AgentPrompted|AgentFailed $event, ?float $startTime = null): TraceBody
    {
        $context = $this->contextFor($event->prompt->agent);

        return new TraceBody(
            name: 'laravel-ai-' . $this->getShortClassName($event->prompt->agent),
            userId: $context->userId,
            sessionId: $context->sessionId,
            input: $event->prompt->prompt,
            metadata: [
                'model' => $event->prompt->model,
                'source' => 'laravel-ai-auto-instrumentation',
            ],
            timestamp: $startTime === null ? null : $this->formatTime($startTime),
        );
    }

    /**
     * Completes the trace once the run is done. The response text becomes the
     * trace output only for traces this subscriber created, so a request trace or
     * a manual workflow trace keeps its own output. Session and user ids are sent
     * for every trace, since a new conversation only gets its id after the run.
     */
    private function completeTrace(LangfuseTrace $trace, AgentPrompted $event): void
    {
        $this->updateTrace($trace, $event, isset($this->ownedInvocations[$event->invocationId]));

        $this->endInvocation($event->invocationId, $trace);
    }

    /**
     * Forgets the invocation on every terminal path. A trace this subscriber
     * owns is also ended: in v4 the root observation is exported by `end()`.
     * Adopted traces are left open for whoever owns them.
     */
    private function endInvocation(string $invocationId, LangfuseTrace $trace): void
    {
        $owned = isset($this->ownedInvocations[$invocationId]);

        unset(
            $this->traces[$invocationId],
            $this->ownedInvocations[$invocationId],
            $this->startTimes[$invocationId],
            $this->startedPrompts[$invocationId],
            $this->managedPrompts[$invocationId],
        );

        if (! $owned) {
            return;
        }

        $trace->end();

        $this->langfuse()->setCurrentTrace(new NullLangfuseTrace());
    }

    private function updateTrace(LangfuseTrace $trace, AgentPrompted $event, bool $owned): void
    {
        $context = $this->contextFor($event->prompt->agent, $event->response);

        if (! $owned && $context->isEmpty()) {
            return;
        }

        $trace->update(new TraceBody(
            userId: $context->userId,
            sessionId: $context->sessionId,
            output: $owned ? $event->response->text : null,
        ));
    }

    private function contextFor(object $agent, ?object $response = null): ConversationContext
    {
        $context = $response === null
            ? ConversationContext::fromAgent($agent)
            : ConversationContext::fromResponse($response, $agent);

        return $context->only(
            session: $this->config->sessionTracingEnabled,
            user: $this->config->userTracingEnabled,
        );
    }

    /**
     * @param Closure(): TraceBody $body Built only when a trace actually has to be created.
     */
    private function resolveTrace(string $invocationId, Closure $body): LangfuseTrace
    {
        if (isset($this->traces[$invocationId])) {
            return $this->traces[$invocationId];
        }

        $existing = $this->langfuse()->currentTrace();

        if (! $existing instanceof NullLangfuseTrace) {
            $this->traces[$invocationId] = $existing;

            return $existing;
        }

        $trace = $this->langfuse()->trace($body());
        $this->langfuse()->setCurrentTrace($trace);
        $this->traces[$invocationId] = $trace;
        $this->ownedInvocations[$invocationId] = true;

        return $trace;
    }

    private function getShortClassName(object $object): string
    {
        $className = get_class($object);
        $parts = explode('\\', $className);

        return end($parts);
    }

    /**
     * Maps laravel/ai's inclusive token counts onto Langfuse's exclusive usage
     * buckets, under the keys Langfuse itself uses for cache reads, cache writes
     * and reasoning, so each token is priced once.
     */
    private function mapUsage(LaravelAiUsage $usage): Usage
    {
        if (! $usage instanceof TextUsage) {
            return $this->usageFromBuckets(['input' => $usage->inputTokens, 'output' => $usage->outputTokens]);
        }

        return $this->usageFromBuckets([
            ...$this->exclusiveBuckets('input', $usage->inputTokens, [
                'input_cached_tokens' => $usage->cacheReadInputTokens,
                'input_cache_creation' => $usage->cacheWriteInputTokens,
            ]),
            ...$this->exclusiveBuckets('output', $usage->outputTokens, [
                'output_reasoning_tokens' => $usage->reasoningTokens,
            ]),
        ]);
    }

    /**
     * Splits an inclusive count into the reported subsets plus the remainder
     * under `$key`. Unreported (null) subsets are left out. When the subsets add
     * up to more than the inclusive count, the count is kept whole and the
     * breakdown dropped, so the priced units never exceed what was reported.
     *
     * @param array<string, int|null> $subsets
     *
     * @return array<string, int>
     */
    private function exclusiveBuckets(string $key, int $inclusive, array $subsets): array
    {
        $reported = array_filter($subsets, fn(?int $tokens): bool => $tokens !== null);
        $remainder = $inclusive - array_sum($reported);

        if ($remainder < 0) {
            return [$key => $inclusive];
        }

        return [$key => $remainder, ...$reported];
    }

    /**
     * @param array<string, int> $buckets The `input` and `output` buckets plus any breakdown keys.
     */
    private function usageFromBuckets(array $buckets): Usage
    {
        $details = array_diff_key($buckets, ['input' => true, 'output' => true]);

        return new Usage(
            input: $buckets['input'],
            output: $buckets['output'],
            total: array_sum($buckets),
            details: $details === [] ? null : $details,
        );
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
     * The client of the current request or job, resolved for each operation:
     * this listener lives as long as its scope, but is built when the
     * application boots, before any unit of work has used Langfuse.
     */
    private function langfuse(): LangfuseClientInterface
    {
        /** @var LangfuseClientInterface $langfuse */
        $langfuse = Container::getInstance()->make(LangfuseClientInterface::class);

        return $langfuse;
    }
}
