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
- **Tool calls** - creates a span per call with its arguments and result, marked with the `tool` observation type, and ends it. Parallel calls are traced one span each, even when they share a call id
- **RAG retrieval** - creates a span with query and document count, marked with the `retriever` observation type, and ends it
- **Errors** - see below

Generations and spans are attached to the trace explicitly; the listener never makes them the active OpenTelemetry span, so the context of your code does not change while an agent runs or streams.

A run is one execution of one workflow instance. When a tool runs another traced agent, each workflow keeps its own observations, even when both were started with the same run id.

## Failures and observer errors

Neuron reports a `WorkflowError` in two cases: when the run fails, and when another observer subscribed to the same agent throws while the run goes on. The listener tells them apart when the workflow ends, from the state's status:

- **The run failed** - the inference, tool and retrieval observations it left open end at `ERROR` with the failure's message. A failure that interrupted none of them, such as structured output that fails validation after its inference ended, is recorded as a `workflow-error` event at `ERROR`. A trace the listener created ends at `ERROR` and records the exception as `error` and `error_trace` metadata
- **Another observer threw** - nothing is marked as an error: the run's observations end normally

An inference that never stopped - because the run ended before it did - is ended when its workflow ends, with the input captured when it started.

## Trace lifecycle

Since 0.4.0 an observation is only sent when it ends. The listener ends every generation and span it creates, and ends the trace when the workflow ends (also after an error) - but only when it created that trace itself.

A trace it adopted - from `LangfuseMiddleware` or from your own `setCurrentTrace()` - is left open for its owner, so a workflow nested inside a larger unit of work does not close the enclosing trace. The listener never sets an adopted trace's output and never adds error metadata to it; its owner decides both. When the workflow ends, the listener forgets the adopted trace, so the same listener reused later attaches to whatever trace is current then.

## Request grouping

If you use `LangfuseMiddleware`, Neuron AI observations nest under the request trace automatically. In a queued job, anything still open is ended and flushed after the attempt; in a long-running CLI command, call `Langfuse::shutdown()` at the end of each unit of work. The listener resolves the Langfuse client and the managed-prompt registry of the current request or job for every event, so an agent that outlives one unit of work reports to the next.

---

Previous: [Laravel AI Integration](laravel-ai.md) | Next: [Middleware](../middleware.md)

Need help? See [Troubleshooting](../troubleshooting.md)
