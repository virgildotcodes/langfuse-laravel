[Back to documentation](README.md)

# Tracing

Traces are the top-level container. Each trace represents one unit of work - an API request, a background job, a pipeline run.

## Creating a trace

IDs and timestamps are auto-generated. Just pass the fields you care about:

```php
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;
use VirgilDotCodes\Langfuse\Dto\TraceBody;

$trace = Langfuse::trace(new TraceBody(
    name: 'chat-request',
    userId: 'user-42',
    sessionId: 'session-abc',
    metadata: ['key' => 'value'],
    tags: ['chat', 'gpt-4'],
    environment: 'production',
    release: 'v1.2.0',
    version: '1',
    public: false,
));
```

All fields except `name` are optional. Use `$trace->getId()` to get the trace ID.

## IDs

Langfuse v4 speaks OpenTelemetry, which identifies observations by hex IDs:

- a **trace ID** is 32 lowercase hex characters,
- an **observation ID** (span, generation, event, and the trace's root observation) is 16.

Every observation is an OpenTelemetry span, and OpenTelemetry assigns its ID: an observation's ID cannot be chosen. Use `getId()` and `getTraceId()` on the handle.

A trace's ID can be. Without one, a trace nests under the active OpenTelemetry span - an incoming request's, say - and joins its trace, or starts a new one. With an `id`, the trace starts with that ID even inside an active span. The ID is normalised into the right shape when the body is constructed: 32 hex characters are kept (lowercased), a UUID loses its dashes, and anything else - an all-zero ID included, which OpenTelemetry treats as invalid - is hashed deterministically (the first 16 bytes of its SHA-256). The same input always produces the same ID, so passing `'order-42'` twice links to the same trace.

That means `getId()` can return something different from what you passed in. **Always use the returned value** when you write scores or dataset items:

```php
$trace = Langfuse::trace(new TraceBody(id: 'order-42'));

$trace->getId();                  // 32 hex characters, not 'order-42'
$trace->getRootObservationId();   // 16 hex characters: the trace's root span
```

`Langfuse::createTraceId()` returns a new random trace ID, and `Langfuse::createTraceId('order-42')` the one that seed produces, so you can know a trace's ID before it starts - to hand to another service, say.

Timestamps stay ISO 8601 strings on the PHP side; the nanosecond format OpenTelemetry wants is an implementation detail of the wire payload.

> Auto-generated IDs and timestamps apply to all observation types - traces, spans, generations, events. Mentioned once here, applies everywhere.

## Ending a trace

v4 is append-only: an observation cannot be edited after it arrives. Each one is an OpenTelemetry span that is exported once, after it ends.

```php
$trace = Langfuse::trace(new TraceBody(name: 'chat-request', input: $question));

// ... do work, create spans and generations ...

$trace->end(output: $answer);
```

- `end()` ends the trace's root observation. It also takes `level` and `statusMessage`. A second `end()` is ignored and logs a warning.
- Anything still open when the application terminates is ended for you by the shutdown hook, so middleware and the integrations keep working without extra code. Observations ended that way - the root included - are marked `WARNING` with the status message `ended by shutdown`.
- Queue jobs get the same treatment after every attempt, and Octane after every request, without extra code; after a failed job attempt what is left open ends as an `ERROR` with `ended by shutdown after a failure`. A long-running CLI command that loops over units of work should call `Langfuse::shutdown()` at the end of each one: it ends every open observation, flushes, and resets the current trace.
- A crash between creating and ending an observation loses that observation.

## Updating a trace

`update()` sets fields on the trace while it is open. Fields the update leaves `null` keep their current value, and metadata is merged key by key:

```php
$trace->update(new TraceBody(
    output: 'The final response text',
    metadata: ['tokens' => 150, 'cached' => false],
    tags: ['completed'],
));
```

Updates after `end()` are ignored and log a warning.

## Trace-level attributes

In v4, trace-level values live on every observation row, and the observations and metrics APIs filter on them. The package puts them on every span of the trace:

`name`, `userId`, `sessionId`, `tags`, `metadata`, `release`, `version`, `environment`, `public`, and the experiment and dataset item the trace runs.

They go on the root, and on each child **when the child starts**: an OpenTelemetry span cannot change once it has ended. So `$trace->update()` reaches the root and the children started after it; a child already started keeps what it started with, except that `update()` on an open span or generation also refreshes its user and session from the trace. Set the values you filter on when the trace is created. To put them on spans of other instrumentation too, use [`Langfuse::propagateAttributes()`](#propagating-attributes).

Per-observation `version` and `environment` win over the trace value for that span. Each metadata map keeps at most 64 keys; more are dropped with a `Langfuse metadata keys dropped` warning. Only top-level metadata keys are filterable in Langfuse; nested values are stored as JSON strings.

## Nesting observations

Spans and generations nest to represent complex workflows:

```php
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Dto\Usage;

$trace = Langfuse::trace(new TraceBody(name: 'rag-pipeline'));

$retrievalSpan = $trace->span(new SpanBody(name: 'retrieval'));

    $embeddingGen = $retrievalSpan->generation(new GenerationBody(
        name: 'embed-query',
        model: 'text-embedding-3-small',
    ));
    $embeddingGen->end(output: [0.1, 0.2, 0.3], usage: new Usage(input: 8, total: 8));

    $searchSpan = $retrievalSpan->span(new SpanBody(name: 'vector-search'));
    $searchSpan->end(output: '5 results found');

$retrievalSpan->end(output: 'context ready');

$completionGen = $trace->generation(new GenerationBody(
    name: 'answer',
    model: 'gpt-4',
    input: [['role' => 'user', 'content' => 'What is RAG?']],
));
$completionGen->end(
    output: [['role' => 'assistant', 'content' => 'RAG stands for...']],
    usage: new Usage(input: 120, output: 200, total: 320),
);

$trace->end(output: 'RAG stands for...');
```

Call `span()`, `generation()`, or `event()` on both traces and spans, and `span()` or `generation()` on a generation (a tool call it made, say). Parent-child relationships are set automatically: observations created from the trace nest under its root observation, observations created from a span nest under that span.

These handles never become the active OpenTelemetry span, so code that runs while one is open does not nest under it on its own. To nest everything that runs inside - your own observations, an instrumented library's spans - use an active observation.

## Active observations

`Langfuse::observe()` runs a callback inside a new observation that is the active OpenTelemetry span while the callback runs:

```php
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Enums\ObservationType;
use VirgilDotCodes\Langfuse\Objects\LangfuseGeneration;

$answer = Langfuse::observe('answer-question', function () use ($question) {
    $context = Langfuse::observe('retrieve', fn() => $retriever->search($question), ObservationType::Retriever);

    return Langfuse::observe('llm', function (LangfuseGeneration $generation) use ($question, $context) {
        $generation->update(new GenerationBody(model: 'gpt-4o', input: $question));

        return $llm->complete($question, $context);
    }, ObservationType::Generation);
});
```

- The callback receives the observation: a `LangfuseGeneration` for `ObservationType::Generation`, a `LangfuseSpan` of the given type otherwise.
- An observation nests under the active one. With none active, `observe()` starts a trace of the same name - under the active span of your own OpenTelemetry instrumentation, if there is one - and the observation is that trace's child; the trace ends with it, with the same level, status and output.
- What the callback returns is the observation's output (scalars, arrays and `JsonSerializable` objects; other objects are left out) and is returned from `observe()`. When the callback throws, the observation ends as an `ERROR` with the exception's message and the same exception is rethrown, so every enclosing `observe()` ends as an `ERROR` too. An observation the callback ended itself is left as it ended.
- When the callback returns a generator, `observe()` returns a generator that runs it step by step with the observation active: your code has its own context back at every `yield`, so several streams can be consumed in turn. The observation ends when the generator finishes or throws. One you stop consuming stays open and is ended by `Langfuse::shutdown()` as a `WARNING`.
- Spans any library starts inside the callback nest under the observation, and attributes a library sets on the active span (`Span::getCurrent()->setAttribute('gen_ai.usage.input_tokens', 12)`, say) reach Langfuse on the observation.

`Langfuse::startActiveObservation()` starts the same kind of observation for code that cannot be wrapped in a callback. It is the active span until you end it:

```php
$import = Langfuse::startActiveObservation('import-orders', ObservationType::Agent);

// ... everything here nests under it

$import->end(output: $summary);
```

End active observations in the reverse order you started them. Ending one early logs a warning and the context still comes back right: the ones started inside it stay active until they end, and then the context that was current before the early one returns. `Langfuse::shutdown()` - run at the end of every request and job - ends any still open as a `WARNING` and restores the context that was current when they started, even when that was a span of your own instrumentation.

`Langfuse::currentObservation()` returns the observation started by `observe()` or `startActiveObservation()` that the code runs in, or `null`.

Alongside an APM that has its own tracer provider while Langfuse traces through the package's, the APM's span stays the active one inside `observe()`, `startActiveObservation()` and the [request middleware](middleware.md) - as it does when the sample rate leaves the Langfuse span out - so the spans the APM starts there nest under its own and its trace stays whole. Langfuse nesting is unaffected: observations started inside still nest under the current one, which `currentObservation()` returns. For one combined tree in both, [use your own provider](#using-your-own-opentelemetry-provider).

## Propagating attributes

`Langfuse::propagateAttributes()` puts trace-level attributes on the active span and on every span started while its callback runs - the package's own and any other instrumentation's, through [your own provider](#using-your-own-opentelemetry-provider) too - so Langfuse can filter all of them by user, session, tag, metadata or experiment:

```php
use VirgilDotCodes\Langfuse\Dto\ExperimentContext;

$answer = Langfuse::propagateAttributes([
    'userId' => (string) $user->id,
    'sessionId' => $conversation->id,
    'tags' => ['beta'],
    'metadata' => ['plan' => 'pro'],
    'experiment' => ExperimentContext::named('prompt-v2', datasetId: $dataset->id),
], fn() => $agent->run($question));
```

Nested calls add to the outer ones: a key given again replaces the outer value and tags are combined. The values go on under the keys a trace's own use (`user.id`, `session.id`, `langfuse.trace.tags`, `langfuse.trace.metadata.*`, `langfuse.experiment.*`) and replace what a span set for those keys itself. They are set best effort: a span of your own provider already at its attribute limit keeps its own attributes and the propagated ones are dropped.

## Queued jobs

A job queued while a span is active carries that span's W3C trace context - `traceparent`, `tracestate` and `baggage` - in its payload, under the `langfuse` key. With no active span, a job queued while the current trace (`Langfuse::setCurrentTrace()`) is open carries that trace's root. The worker runs each attempt under the context the job carries, so a trace the job starts nests under the span that queued it, in the same Langfuse trace:

```php
Langfuse::observe('checkout', function () use ($order) {
    SendReceipt::dispatch($order); // traces inside the job join the checkout trace
});
```

- Nothing is added when nothing is active and Langfuse was not used in the request or job that queues it; no Langfuse client is constructed for the check.
- When the span carried is sent to Langfuse, the baggage claims its trace with `langfuse_trace_id`, so the job's own root is not marked as a separate app root. A claim the baggage already carries is kept when it is for the same trace; a stale claim for another trace is replaced, or dropped when the span carried is not sent to Langfuse.
- After the attempt - completed, failed or released - the worker returns to the context it had before.
- A job run with `dispatchSync()` or on a `sync` connection runs inside its caller and keeps the caller's context.
- The package's own export jobs (`SendOtelBatchJob`, `SendScoresBatchJob`) carry nothing and run under no carried context.
- Sampling follows the trace across the queue. The package-owned provider decides by trace id at `LANGFUSE_SAMPLE_RATE`, so the job's spans are kept or dropped with the trace that queued them, and the sampled flag the job carries never overrides the rate. With [your own provider](#using-your-own-opentelemetry-provider) its sampler decides; a parent-based one follows the flag the job carries.
- The context is added by a queue payload hook, which `Queue::fake()` bypasses. Each application registers it once when it boots.

## Outgoing HTTP requests

`Http::withLangfuseTracing()` sends the W3C trace context of the active span - `traceparent`, `tracestate` and `baggage` - as request headers, so a service you call that also traces with OpenTelemetry continues the same trace under the span that called it:

```php
Langfuse::observe('lookup', function () {
    return Http::withLangfuseTracing()->get('https://inventory.internal/stock');
});
```

- The headers are taken when `withLangfuseTracing()` is called, from the span active at that moment. With no active span and no baggage nothing is added.
- The baggage carries `langfuse_trace_id` when the active span is sent to Langfuse (inside `Langfuse::observe()`, say) or the request is handled under the [request middleware](middleware.md), which tells a Langfuse SDK on the other side that the trace already has its root, so its own spans are not marked as a separate app root. A claim the baggage already carries is kept when it is for the same trace; a stale claim for another trace is replaced, or dropped when the active span is not sent to Langfuse.
- An application macro named `withLangfuseTracing` on `PendingRequest` takes precedence; the package's is then not registered.

## Using your own OpenTelemetry provider

An application that already runs OpenTelemetry - for an APM, say - adds the Langfuse span processor to its own tracer provider and hands that provider to the package, so one provider feeds both:

```php
use OpenTelemetry\SDK\Trace\TracerProviderBuilder;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;

// In a service provider's boot() method
$provider = (new TracerProviderBuilder())
    ->addSpanProcessor($yourApmProcessor)
    ->addSpanProcessor(Langfuse::spanProcessor())
    ->build();

Langfuse::useTracerProvider($provider);
```

From then on the package traces through that provider: `Langfuse::trace()`, `observe()`, the middleware and the integrations all start their spans with it, so a Langfuse generation nests under your HTTP server span and an instrumented library's spans nest under the generation. Spans that provider ends and that are [meant for Langfuse](#which-spans-reach-langfuse) are exported to Langfuse as OTLP/JSON, through `LANGFUSE_QUEUE` when it is set; your other processors receive every span, unmasked.

Your provider decides sampling (`LANGFUSE_SAMPLE_RATE` does not apply) and span limits, and registering its shutdown stays your application's job. The package-owned provider allows 1024 attributes per span; OpenTelemetry's default is 128, and a span at its limit drops new attributes, so raise your provider's limit if your spans carry many attributes of their own. The package sets identity first and metadata last, so a limit drops metadata before it drops what makes a span findable.

Without this setup the package traces through a tracer provider of its own, held in the container. Neither mode registers a global OpenTelemetry provider, so spans that other libraries create through OpenTelemetry's `Globals` reach Langfuse only when your application registers the provider it handed over as the global one. See [Architecture](architecture.md#tracing-engine) for how the pieces fit together.

### Which spans reach Langfuse

Your provider ends spans for HTTP requests, database queries and everything else your instrumentation covers. Langfuse receives only:

- the package's own spans,
- spans with any `gen_ai.*` attribute when they end (OpenTelemetry's GenAI conventions), even one set after the span started,
- spans whose instrumentation scope is listed in `LANGFUSE_EXPORT_SCOPE_PREFIXES`, or nested under one (`acme.llm` matches `acme.llm` and `acme.llm.openai`, not `acme.llmx`).

Your other processors still receive every span. This default is narrower than the official Python and JS SDKs, whose built-in list of known LLM instrumentation scopes names Python and JavaScript libraries; a PHP library that does not set `gen_ai.*` attributes needs its scope added:

```dotenv
LANGFUSE_EXPORT_SCOPE_PREFIXES=acme.llm,io.vendor.ai
```

A span sent to Langfuse whose parent is not (an incoming request span, say) is marked `langfuse.internal.is_app_root`, as the official SDKs do, so Langfuse can show it as the root of your application's part of the trace. When W3C baggage already carries `langfuse_trace_id` for the same trace, an upstream service has claimed that root and the span is not marked.

## Masking sensitive data

Register a mask to change span content before it is sent to Langfuse, in a service provider's `boot()` method:

```php
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;

Langfuse::mask(function (mixed $data): mixed {
    return is_string($data)
        ? preg_replace('/\b[\w.+-]+@[\w-]+\.[\w.]+\b/', '[email]', $data)
        : $data;
});
```

The callback receives each value separately and returns what Langfuse receives instead. It covers:

- `langfuse.observation.input` and `langfuse.observation.output`, `langfuse.trace.input` and `langfuse.trace.output`,
- every metadata value (`langfuse.trace.metadata.*`, `langfuse.observation.metadata.*`, `langfuse.experiment.metadata.*`, `langfuse.experiment.item.metadata.*`),
- OpenTelemetry GenAI content: `gen_ai.input.messages`, `gen_ai.output.messages`, `gen_ai.system_instructions`, `gen_ai.prompt` and the flattened `gen_ai.prompt.*` keys, `gen_ai.completion` and `gen_ai.completion.*`, `gen_ai.tool.call.arguments` and `gen_ai.tool.call.result`,
- every attribute of a span event whose name starts with `gen_ai.`.

Returning `null` removes the attribute. A string, number or boolean is sent as it is; anything else is sent as a JSON string. If the callback throws, that span is left out of the Langfuse export rather than sent unmasked: the other spans of the batch are still sent, and one warning per export counts the spans left out.

The mask is read on every export, so it applies to spans that end after it is registered, including when `Langfuse::spanProcessor()` was already added to your own provider. `Langfuse::mask(null)` stops masking. Like `spanProcessor()`, it belongs to the worker's tracing engine rather than the client, so `Langfuse::fake()` leaves it in place.

Only the copy sent to Langfuse is masked. When you [use your own provider](#using-your-own-opentelemetry-provider), your other processors and exporters - an APM, say - still receive every span unchanged.

The configured `LANGFUSE_TRACING_ENVIRONMENT` and `LANGFUSE_RELEASE` are added to that Langfuse copy too, only to spans that do not already carry `langfuse.environment` or `langfuse.release`: a value set on the trace or observation, or by another library, wins. Your other exporters never see them.

---

Previous: [Configuration](configuration.md) | Next: [Generations](generations.md)
