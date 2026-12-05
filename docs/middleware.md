[Back to documentation](README.md)

# Request Middleware

The `LangfuseMiddleware` auto-creates a trace for each HTTP request. All observations during that request nest under it.

## Setup

```php
use VirgilDotCodes\Langfuse\Http\Middleware\LangfuseMiddleware;

Route::middleware(LangfuseMiddleware::class)->group(function () {
    Route::post('/chat', ChatController::class);
});
```

The trace name is set to the route name, or `METHOD /path` as fallback. The authenticated user ID and request metadata are captured automatically.

The trace goes to the [project in use](tracing.md#the-project-in-use) where the middleware runs - the default project, unless the request is handled inside another project's observation - and the route runs in that project, so unqualified facade calls and the integrations record into it. Nothing the caller sends chooses the project.

The trace's root is the active OpenTelemetry span while the request is handled, so whatever starts a span inside it - `Langfuse::observe()`, an instrumented library, a job you queue, a request sent with [`Http::withLangfuseTracing()`](tracing.md#outgoing-http-requests) - nests under it in the same trace.

The middleware ends the trace's root observation once the response is ready, with the response status as the trace output (`{"status": 200}`). When an exception reaches the middleware, the root ends as an `ERROR` with the exception message and the exception is rethrown.

Through the full HTTP kernel, though, Laravel's router renders an exception thrown by the route - or by middleware inside this one - into a response before it gets back here, so the middleware sees a response, not an exception: a request that fails with a `500` ends its root normally, with `{"status": 500}` as the output and no `ERROR` level. Find failed requests by that status.

Work that happens after the response is sent - `terminate()` middleware, deferred callbacks - is covered by the application shutdown hook, which ends whatever is still open before the final flush.

## Incoming trace context

A request that arrives with W3C trace context headers continues the caller's trace:

- `traceparent` and `tracestate` make the root the child of the caller's span, in the caller's trace. An invalid `traceparent` is ignored together with its `tracestate`, and the request starts a new trace.
- `baggage` is kept for everything the request does. A `langfuse_trace_id` entry naming the incoming trace means a Langfuse SDK upstream already sent that trace's root, so this root is not marked as an app root; without it the root is marked as the app root of its trace in Langfuse. With [several projects](configuration.md#several-projects) configured, an incoming claim is ignored - it cannot say which project it holds for - so the root is marked, and the claim is not passed on.
- The middleware adds `langfuse_trace_id` with the request's trace id to the baggage when it sends the root, so jobs it queues and requests it sends with `Http::withLangfuseTracing()` claim the trace the same way, for the request's project (see [Roots and claims](tracing.md#roots-and-claims)).
- The upstream sampled flag never decides whether Langfuse keeps the trace: the package-owned provider decides by trace id at `LANGFUSE_SAMPLE_RATE`, so a request the caller did not sample is still traced at a rate of 1.

When the application's own OpenTelemetry instrumentation already made its server span active for the request, the middleware does not read the headers again - that instrumentation already did - and the root nests under that span instead. Any other active span - a worker's, say - does not stop the middleware continuing the trace the headers carry.

When that server span belongs to an APM with its own tracer provider while Langfuse traces through the package's, it stays the active span while the request is handled - as it does when the sample rate leaves the root out - so the spans the APM starts nest under its own. The root still nests under it and jobs and requests sent on still claim the trace for it, but a trace started while the request is handled - by `Langfuse::observe()`, say - nests under the server span too, in the same trace, rather than under the root. For one combined tree in both, [use your own provider](tracing.md#using-your-own-opentelemetry-provider).

Once the request is handled, the context goes back to what it was before, whether the route returned or threw, so nothing carries over to the next request a long-running worker handles.

## Manual trace context

Set a trace manually for the same nesting behavior:

```php
$trace = Langfuse::trace(new TraceBody(name: 'my-job'));
Langfuse::setCurrentTrace($trace);

// Subsequent observations nest under this trace

$trace->end(output: $result);
```

You own a trace you set yourself: the integrations adopt it but never end it. End it when the unit of work is done; otherwise the terminate hook, or the end of the queue job attempt, ends it for you. In a long-running command there is neither to fall back on, so call `Langfuse::shutdown()`.

Use `Langfuse::currentTrace()` to get the current request trace. Returns a `NullLangfuseTrace` no-op instance if none is set.

---

Previous: [Neuron AI Integration](integrations/neuron-ai.md) | Next: [Batching and Flushing](batching-and-flushing.md)
