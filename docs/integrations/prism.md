[Back to documentation](../README.md)

# Prism Integration

> See the [example project](https://github.com/axyr/laravel-langfuse-prism-examples) for a working demo. It is an upstream axyr/laravel-langfuse example that uses the `Axyr\Langfuse` namespace; replace it with `VirgilDotCodes\Langfuse`.

Auto-instrumentation for [Prism](https://github.com/prism-php/prism) LLM calls. No code changes required.

## Setup

```env
LANGFUSE_PRISM_ENABLED=true
```

## What gets traced

The SDK wraps Prism's provider layer. Every `text()`, `structured()`, and `stream()` call automatically creates a trace and generation - including model parameters, token usage, and error tracking.

Other Prism methods (`embeddings()`, `images()`, etc.) pass through without tracing.

## Nested spans

The generation opens when the Prism call starts, before the provider runs, and is the active OpenTelemetry span while it runs. Spans started inside the call - by HTTP client instrumentation, by a `gen_ai` library, by a tool calling `Langfuse::observe()` - nest under the generation instead of beside it. The generation ends with the response, or as an `ERROR` with the exception's message when the call throws (the exception is rethrown).

A stream's generation opens when `stream()` is called, on the Langfuse client of the scope it is called in, even if the stream is first iterated after an Octane request or queue job boundary. It is active while the provider produces each chunk, your code gets its own context back at every chunk, and it ends when the stream finishes or throws. A stream abandoned half way is ended by `Langfuse::shutdown()` as a `WARNING`.

If Langfuse itself cannot be resolved when a Prism call starts, a warning is logged and the call runs untraced; tracing never stops a Prism call.

## Request grouping

If an observation is active - one opened by `Langfuse::observe()` or `Langfuse::startActiveObservation()`, or the generation of an outer Prism call whose provider makes another Prism call - the generation nests under that observation. Otherwise, if a trace is already current - from `LangfuseMiddleware` or from manual tracing - Prism generations nest under it, and it is left open for whoever owns it. Multiple Prism calls then share that single trace.

When there is no current trace, Prism creates one for the call, ends it as soon as the generation ends, with the response text as the trace output. That keeps each standalone Prism call a complete unit of work, which matters in long-running CLI commands where the terminate hook fires late or not at all. A trace created for a stream is the current trace only while the stream produces a chunk, so between chunks `Langfuse::currentTrace()` is whatever it was before, and a second stream or call started meanwhile gets a trace of its own.

If you want several standalone Prism calls in one trace, set a trace yourself:

```php
$trace = Langfuse::trace(new TraceBody(name: 'my-workflow'));
Langfuse::setCurrentTrace($trace);

// ... several Prism calls ...

$trace->end();
```

---

Previous: [Prompt Management](../prompt-management.md) | Next: [Laravel AI Integration](laravel-ai.md)
