<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\LaravelAi;

use Closure;
use Illuminate\Container\Container;
use Laravel\Ai\Events\AgentFailed;
use Laravel\Ai\Events\AgentFailedOver;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\AgentStreamed;
use Laravel\Ai\Events\InvokingTool;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Events\StreamingAgent;
use Laravel\Ai\Events\ToolFailed;
use Laravel\Ai\Events\ToolInvoked;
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
    /** @var array<string, LangfuseTrace> */
    private array $traces = [];

    /** @var array<string, true> Invocations whose trace this subscriber created itself. */
    private array $ownedInvocations = [];

    /** @var array<string, LangfuseGeneration> The open generation of each invocation's current attempt. */
    private array $generations = [];

    /** @var array<string, array<string, LangfuseSpan>> Open tool spans by invocation, then tool invocation. */
    private array $toolSpans = [];

    /** @var array<string, PromptInterface> */
    private array $managedPrompts = [];

    public function __construct(
        private readonly LangfuseConfig $config,
        private readonly CurrentPromptRegistry $prompts = new CurrentPromptRegistry(),
    ) {}

    /**
     * Opens the generation of an attempt as the agent starts, with the prompt
     * agent middleware revised. A provider failover retries the invocation under
     * the same id, and each attempt opens its own generation.
     */
    public function handlePromptingAgent(PromptingAgent $event): void
    {
        $prompt = $event->prompt;

        $this->generations[$event->invocationId] = $this->startAttempt(
            $event->invocationId,
            $prompt->agent,
            $prompt->model,
            $prompt->prompt,
        );
    }

    public function handleAgentPrompted(AgentPrompted $event): void
    {
        $invocationId = $event->invocationId;
        $prompt = $event->prompt;
        $response = $event->response;

        $generation = $this->currentAttempt($invocationId, $prompt->agent, $prompt->model, $prompt->prompt);
        $trace = $this->traces[$invocationId];

        // A new conversation's id is only known now: it goes on the root first,
        // and the generation's update takes it from there before both end.
        $this->updateTrace($trace, $event, isset($this->ownedInvocations[$invocationId]));
        $generation->update(new GenerationBody(model: $response->meta->model));
        $generation->end(output: $response->text, usage: $this->mapUsage($response->usage));

        $this->endInvocation($invocationId, $trace);
    }

    /**
     * Ends the failed attempt and its open tool spans at ERROR. When agent
     * middleware threw before the run started, PromptingAgent never fired: the
     * attempt's generation then starts here, from the event's prompt.
     */
    public function handleAgentFailed(AgentFailed $event): void
    {
        $invocationId = $event->invocationId;
        $prompt = $event->prompt;
        $message = $event->exception->getMessage();

        $generation = $this->currentAttempt($invocationId, $prompt->agent, $prompt->model, $prompt->prompt);
        $trace = $this->traces[$invocationId];

        $this->failAttempt($invocationId, $generation, $message);

        // The root observation cannot carry a level yet, so an owned trace records the error as metadata.
        if (isset($this->ownedInvocations[$invocationId])) {
            $trace->update(new TraceBody(metadata: ['error' => $message]));
        }

        $this->endInvocation($invocationId, $trace);
    }

    /**
     * laravel/ai dispatches this instead of AgentFailed when it retries the
     * invocation on the next provider. The failed attempt ends here, before the
     * retry opens its own generation; the invocation and its trace go on.
     */
    public function handleAgentFailedOver(AgentFailedOver $event): void
    {
        $generation = $this->currentAttempt($event->invocationId, $event->agent, $event->model, null);

        $this->failAttempt($event->invocationId, $generation, $event->exception->getMessage());
    }

    /**
     * The open generation of the invocation's current attempt, or one started
     * now for an attempt that failed or finished without a start event.
     */
    private function currentAttempt(string $invocationId, object $agent, string $model, ?string $input): LangfuseGeneration
    {
        return $this->generations[$invocationId] ?? $this->startAttempt($invocationId, $agent, $model, $input);
    }

    private function startAttempt(string $invocationId, object $agent, string $model, ?string $input): LangfuseGeneration
    {
        // Capture the prompt resolved before this invocation right away, so prompts
        // resolved by tools or nested agents during the run cannot replace it.
        $this->captureManagedPrompt($invocationId);

        $trace = $this->resolveTrace($invocationId, fn(): TraceBody => $this->traceBodyFor($agent, $model, $input));

        $body = new GenerationBody(name: $model, model: $model, input: $input);

        return $trace->generation($body->withPrompt($this->managedPrompts[$invocationId] ?? null));
    }

    private function captureManagedPrompt(string $invocationId): void
    {
        $managedPrompt = $this->prompts->consume();

        if ($managedPrompt !== null) {
            $this->managedPrompts[$invocationId] = $managedPrompt;
        }
    }

    /**
     * Ends the attempt's generation and the tool spans it left open at ERROR.
     */
    private function failAttempt(string $invocationId, LangfuseGeneration $generation, string $message): void
    {
        $toolSpans = $this->toolSpans[$invocationId] ?? [];

        unset($this->toolSpans[$invocationId], $this->generations[$invocationId]);

        foreach ($toolSpans as $span) {
            $span->end(statusMessage: $message, level: ObservationLevel::ERROR);
        }

        $generation->end(statusMessage: $message, level: ObservationLevel::ERROR);
    }

    public function handleInvokingTool(InvokingTool $event): void
    {
        $trace = $this->resolveTrace($event->invocationId, fn(): TraceBody => new TraceBody(
            name: 'laravel-ai-' . $this->getShortClassName($event->agent),
            metadata: ['source' => 'laravel-ai-auto-instrumentation'],
        ));
        $toolName = $this->getShortClassName($event->tool);

        $this->toolSpans[$event->invocationId][$event->toolInvocationId] = $trace->span(new SpanBody(
            name: "tool-{$toolName}",
            input: $event->arguments,
            type: ObservationType::Tool,
        ));
    }

    public function handleToolInvoked(ToolInvoked $event): void
    {
        $this->endToolSpan($event->invocationId, $event->toolInvocationId, output: $event->result);
    }

    public function handleToolFailed(ToolFailed $event): void
    {
        $this->endToolSpan(
            $event->invocationId,
            $event->toolInvocationId,
            statusMessage: $event->exception->getMessage(),
            level: ObservationLevel::ERROR,
        );
    }

    private function endToolSpan(
        string $invocationId,
        string $toolInvocationId,
        mixed $output = null,
        ?string $statusMessage = null,
        ?ObservationLevel $level = null,
    ): void {
        $span = $this->toolSpans[$invocationId][$toolInvocationId] ?? null;

        unset($this->toolSpans[$invocationId][$toolInvocationId]);

        $span?->end(output: $output, statusMessage: $statusMessage, level: $level);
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
            AgentFailedOver::class => 'handleAgentFailedOver',
            InvokingTool::class => 'handleInvokingTool',
            ToolInvoked::class => 'handleToolInvoked',
            ToolFailed::class => 'handleToolFailed',
        ];
    }

    private function traceBodyFor(object $agent, string $model, ?string $input): TraceBody
    {
        $context = $this->contextFor($agent);

        return new TraceBody(
            name: 'laravel-ai-' . $this->getShortClassName($agent),
            userId: $context->userId,
            sessionId: $context->sessionId,
            input: $input,
            metadata: [
                'model' => $model,
                'source' => 'laravel-ai-auto-instrumentation',
            ],
        );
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
            $this->generations[$invocationId],
            $this->toolSpans[$invocationId],
            $this->managedPrompts[$invocationId],
        );

        if (! $owned) {
            return;
        }

        $trace->end();

        $this->langfuse()->setCurrentTrace(new NullLangfuseTrace());
    }

    /**
     * The response text becomes the trace output only for traces this
     * subscriber created, so a request trace or a manual workflow trace keeps
     * its own output. Session and user ids are sent for every trace, since a
     * new conversation only gets its id after the run.
     */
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
