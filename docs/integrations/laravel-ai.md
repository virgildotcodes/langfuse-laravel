[Back to documentation](../README.md)

# Laravel AI Integration

> See the [example project](https://github.com/axyr/laravel-langfuse-ai-examples) for a working demo. It is an upstream axyr/laravel-langfuse example that uses the `Axyr\Langfuse` namespace; replace it with `VirgilDotCodes\Langfuse`.

Auto-instrumentation for the official [Laravel AI SDK](https://laravel.com/docs/ai-sdk). No code changes required.

## Setup

```env
LANGFUSE_LARAVEL_AI_ENABLED=true
```

## What gets traced

The SDK listens to Laravel AI's event system:

- **Agent prompts** - each `prompt()` or `stream()` call creates a trace and generation with model name, token usage, input, and output
- **Tool invocations** - each tool call creates a span under the agent's trace with arguments and results, marked with the `tool` observation type
- **Failures** - `AgentFailed` ends the run's generation as an `ERROR` with the exception's message (a trace the integration created gets the error in its metadata), and `ToolFailed` ends the tool's span as an `ERROR`; with provider failover, `AgentFailedOver` does the same for the failed attempt. See [Trace lifecycle](#trace-lifecycle)

## Users and sessions

Agent traces are tagged with `userId` and `sessionId` so the Langfuse Users and Sessions views can group them. Both come from Laravel AI's own conversation state, so nothing needs to be implemented on the agent:

- **`sessionId`** is the conversation id of an agent that uses `RemembersConversations`. A brand new conversation only gets its id after the first run, so the trace and the run's generation are tagged when the run completes, just before they end.
- **`userId`** is the conversation participant passed to `forUser()`, `continue()` or `continueLastConversation()`. This also works for queued agent runs, where no authenticated user exists. Agents without a participant fall back to the [package-wide default](../configuration.md#users-and-sessions), the authenticated user.

```php
class SupportAgent implements Agent
{
    use Promptable, RemembersConversations;
}

$response = (new SupportAgent)->forUser($user)->prompt('Hi');
// trace: userId = $user->getKey(), sessionId = $response->conversationId
```

When agent calls nest under a request trace from `LangfuseMiddleware` or a manual trace, the session and user are added to that trace as well. Its output is left alone: only traces the integration created itself receive the agent's response text as output.

Only the agent's public `currentConversation()` and `conversationParticipant()` methods are read. Private or protected helpers with those names are never called, and if reading the conversation throws, the trace is simply left untagged: tracing never replaces the exception your application sees.

Set `LANGFUSE_SESSION_TRACING=false` or `LANGFUSE_USER_TRACING=false` to stop forwarding either identifier. For a session that is not a Laravel AI conversation (a support ticket, a checkout), bind a custom `TraceContextResolverInterface` as described in the configuration docs.

## Trace lifecycle

Since 0.4.0 an observation is only sent when it ends, so the integration ends what it creates:

- The generation opens when the agent starts (`PromptingAgent`, or `StreamingAgent` once a stream is first iterated), so its start time is the real start of the run, and ends when the agent answers (`AgentPrompted`, `AgentStreamed`). It is explicitly parented under the trace; it is not made the active OpenTelemetry span, so spans started by other libraries during the run do not nest under it.
- A failed run ends its generation as an `ERROR` with the exception's message. Tool spans still open when the agent fails mid-tool end as `ERROR` with the same message. A run that failed in agent middleware before it started is still recorded as an `ERROR` generation.
- Every tool span ends as soon as its `ToolInvoked` or `ToolFailed` event fires.
- With provider failover, each attempt gets its own generation in the same trace. When an attempt fails and Laravel AI retries the next provider (`AgentFailedOver`), the failed attempt's generation and open tool spans end as `ERROR`, under that attempt's model and prompt, before the retry opens its own generation. A stream that never finishes and never fails is ended by `Langfuse::shutdown()` as a `WARNING`.
- A trace the integration created itself is ended when the invocation completes, and the current trace is reset, so the next invocation starts a fresh trace.
- A trace it adopted - from `LangfuseMiddleware` or from your own `setCurrentTrace()` - is never ended by the integration. It stays open for its owner, who ends it or relies on the application shutdown hook.

## Request grouping

If a trace is already current, agent generations nest under it and multiple agent calls within the same request share it. With `LangfuseMiddleware` that happens automatically.

## Combining with manual tracing

Set a custom trace before the agent call. Laravel AI generations will nest under it:

```php
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\Dto\TraceBody;

$trace = Langfuse::trace(new TraceBody(
    name: 'my-custom-workflow',
    userId: 'user-42',
));
Langfuse::setCurrentTrace($trace);

// This agent call now appears under your custom trace
$response = (new MyAgent)->prompt('Do something');

// You own this trace, so you end it
$trace->end(output: $response->text);
```

In a queued job, anything still open is ended and flushed after the attempt. In a long-running CLI command, call `Langfuse::shutdown()` at the end of each unit of work.

## Several projects

An agent invocation records into the [project in use](../tracing.md#the-project-in-use) when it starts (`PromptingAgent`, or `StreamingAgent` once a stream is first iterated) - the default project, or the project whose `observe()` it runs in - and keeps that project until it ends, through failover: its generations, tool spans, the trace it adopts or creates (that project's current trace, which it resets at the end of an invocation it owns) and the pending prompt it links. To record an agent into another project, run it inside that project's work:

```php
$response = Langfuse::project('team-eu')->observe('support', fn() => (new MyAgent)->prompt('Do something'));
```

A `LangfuseClientInterface` the container injects into your own classes is the default project's client: use `Langfuse::project('team-eu')`, or work inside that project's `observe()`, to reach another - and set a trace for an agent of `team-eu` with `Langfuse::project('team-eu')->setCurrentTrace()`.

---

Previous: [Prism Integration](prism.md) | Next: [Neuron AI Integration](neuron-ai.md)
