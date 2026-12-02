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
- **Inference** - creates a generation with input, response, token usage and, from Neuron 4.1, the provider's model, and ends it
- **Tool calls** - creates a span per call with its arguments and result, marked with the `tool` observation type, and ends it. Parallel calls are traced one span each, even when they share a call id
- **RAG retrieval** - creates a span with query and document count, marked with the `retriever` observation type, and ends it
- **Errors** - ends the inference, tool and retrieval observations the error interrupted at `ERROR` with the exception message, and records the exception on the trace. An error that interrupted none of them, such as structured output that fails validation after its inference ended, is recorded as a `workflow-error` event at `ERROR` instead

## Trace lifecycle

Since 0.4.0 an observation is only sent when it ends. The listener ends every generation and span it creates, and ends the trace when the workflow ends (also after an error) - but only when it created that trace itself.

A trace it adopted - from `LangfuseMiddleware` or from your own `setCurrentTrace()` - is left open for its owner, so a workflow nested inside a larger unit of work does not close the enclosing trace.

## Request grouping

If you use `LangfuseMiddleware`, Neuron AI observations nest under the request trace automatically. In a queued job, anything still open is ended and flushed after the attempt; in a long-running CLI command, call `Langfuse::shutdown()` at the end of each unit of work.

---

Previous: [Laravel AI Integration](laravel-ai.md) | Next: [Middleware](../middleware.md)

Need help? See [Troubleshooting](../troubleshooting.md)
