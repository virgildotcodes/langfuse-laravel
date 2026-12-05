[Back to documentation](../README.md)

# Neuron AI Integration

> See the [example project](https://github.com/axyr/laravel-langfuse-neuron-ai-examples) for a working demo. It is an upstream axyr/laravel-langfuse example that uses the `Axyr\Langfuse` namespace; replace it with `VirgilDotCodes\Langfuse`.

Event-listener tracing for [Neuron AI](https://github.com/neuron-core/neuron-ai) 4 agents and workflows.

## Setup

Requires `neuron-core/neuron-ai` ^4.0. Enable tracing:

```env
LANGFUSE_NEURON_AI_ENABLED=true
```

Subscribe the listener to Neuron's observability events on your agent or workflow:

```php
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Observability\ObservabilityEvent;
use VirgilDotCodes\Langfuse\NeuronAi\NeuronAiListener;

// The thread id names the conversation whose chat history the agent keeps
$agent = MyAgent::make()
    ->setThreadId($conversationId)
    ->subscribe(ObservabilityEvent::class, NeuronAiListener::make());

$state = $agent->chat(new UserMessage('Hello!'));
```

Neuron 4 deprecates `observe()` and `ObserverInterface`; the listener uses the PSR-14 `subscribe()` API that replaces them.

## What gets traced

The listener maps Neuron AI's observability events to Langfuse:

- **Workflow start/end** - creates a trace, then sets the workflow state as its output and ends it
- **Inference** - opens a generation with its input when the inference starts, so its timing covers the whole provider call (and a streamed answer). When the inference stops, the generation gets the response, the token usage and, from Neuron 4.1, the provider's model, and ends. The managed prompt registered by `Langfuse::prompt()` is linked when the generation opens
- **Retried inference** - when structured output retries an inference that failed before it answered, the earlier generation ends at `WARNING` with the status message `superseded by a retried inference`, and the retry opens a generation of its own
- **Tool calls** - creates a span per call with its arguments and result, marked with the `tool` observation type, and ends it. Parallel calls are traced one span each, even when they share a call id. A result with text is recorded as its text; a `ToolOutput` with no text, such as an image or a file, is recorded as a list of its content blocks' type, source type and media type (never their content). A `ToolOutput::error()` result, which the model sees and the run continues past, ends the span at `ERROR` with the error text as its output (so a mask covers it) and the fixed status message "The tool returned an error"
- **RAG retrieval** - creates a span with query and document count, marked with the `retriever` observation type, and ends it
- **Errors** - see below

Generations and spans are attached to the trace explicitly; the listener never makes them the active OpenTelemetry span, so the context of your code does not change while an agent runs or streams.

A run is one execution of one workflow instance. When a tool runs another traced agent, each workflow keeps its own observations, even when both were started with the same run id.

## Token usage

Neuron reports each answer's input and output tokens together with the cached input and reasoning tokens inside or beside them. The listener splits them into Langfuse's exclusive usage buckets, so each token is priced once, and sends `total` as the sum of the buckets:

- **Input** - `input_cached_tokens` is the cached input, taken out of `input` (Neuron counts it inside the input on every adapter). With Anthropic, the tokens written to the prompt cache are taken out as `input_cache_creation` too
- **Output** - `output_reasoning_tokens` is the reasoning, and whether it comes out of `output` depends on the provider. OpenAI's adapters (chat completions and responses, and every adapter built on them, such as Deepseek, Grok or `OpenAILike`) count reasoning inside the output, so it is subtracted; Gemini's adapters report it apart, so the output stays as reported. For any other provider, and before Neuron 4.1 (whose `InferenceStop` does not name the provider), the output is kept as reported and no reasoning bucket is sent

When a breakdown adds up to more than the count it is part of (more cached than input tokens, or more reasoning than output tokens from an OpenAI adapter), that count is kept whole and the breakdown left out. Neuron reports a missing cached or reasoning count as `0`, which is sent as `0`.

## Failures and observer errors

Neuron reports a `WorkflowError` in two cases: when the run fails, and when another observer subscribed to the same agent throws while the run goes on. The listener tells them apart when the workflow ends, from the state's status:

- **The run failed** - the inference, tool and retrieval observations it left open end at `ERROR` with the failure's message. A failure that interrupted none of them, such as structured output that fails validation after its inference ended, is recorded as a `workflow-error` event at `ERROR`. A trace the listener created ends at `ERROR` and records the exception as `error` and `error_trace` metadata
- **Another observer threw** - nothing is marked as an error: the run's observations end normally

An inference that never stopped - because the run ended before it did - is ended when its workflow ends, with the input captured when it started.

## Trace lifecycle

Since 0.4.0 an observation is only sent when it ends. The listener ends every generation and span it creates, and ends the trace when the workflow ends (also after an error) - but only when it created that trace itself.

A trace it adopted - from `LangfuseMiddleware` or from your own `setCurrentTrace()` - is left open for its owner, so a workflow nested inside a larger unit of work does not close the enclosing trace. The listener never sets an adopted trace's output and never adds error metadata to it; its owner decides both. When the workflow ends, the listener forgets the adopted trace, so the same listener reused later attaches to whatever trace is current then.

## Request grouping

If you use `LangfuseMiddleware`, Neuron AI observations nest under the request trace automatically. In a queued job, anything still open is ended and flushed after the attempt; in a long-running CLI command, call `Langfuse::shutdown()` at the end of each unit of work. The listener resolves the Langfuse client and the managed-prompt registry of the current request or job when each run starts, so an agent that outlives one unit of work reports to the next.

## Several projects

A run records into the [project in use](../tracing.md#the-project-in-use) when it starts - the default project, or the project whose `observe()` it runs in - and keeps that project until it ends. A run nested in another of the same project shares its caller's trace, as before; runs started in different projects each keep their own trace, however they overlap. To record a run into another project, start it inside that project's work:

```php
$answer = Langfuse::project('team-eu')->observe('research', fn() => $agent->chat(new UserMessage($question)));
```

A `LangfuseClientInterface` the container injects into your own classes is the default project's client: use `Langfuse::project('team-eu')`, or work inside that project's `observe()`, to reach another.

---

Previous: [Laravel AI Integration](laravel-ai.md) | Next: [Middleware](../middleware.md)

Need help? See [Troubleshooting](../troubleshooting.md)
