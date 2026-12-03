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

The package generates those for you. If you pass your own `id`, it is normalised into the right shape once, when the body is constructed: a value that is already the right length is kept, a UUID trace ID loses its dashes, and anything else is hashed deterministically. The same input always produces the same ID, so passing `'order-42'` twice links to the same trace.

That means `getId()` can return something different from what you passed in. **Always use the returned value** when you write scores or dataset items:

```php
$trace = Langfuse::trace(new TraceBody(id: 'order-42'));

$trace->getId();                  // 32 hex characters, not 'order-42'
$trace->getRootObservationId();   // 16 hex characters: the trace's root span
```

Timestamps stay ISO 8601 strings on the PHP side; the nanosecond format OpenTelemetry wants is an implementation detail of the wire payload.

> Auto-generated IDs and timestamps apply to all observation types - traces, spans, generations, events. Mentioned once here, applies everywhere.

## Ending a trace

v4 is append-only: nothing is sent when an observation is created, and an observation cannot be edited after it arrives. Each one is assembled in memory and exported exactly once, when it ends.

```php
$trace = Langfuse::trace(new TraceBody(name: 'chat-request', input: $question));

// ... do work, create spans and generations ...

$trace->end(output: $answer);
```

- `end()` exports the trace's root observation. A second `end()` is ignored and logs a warning.
- Anything still open when the application terminates is ended for you by the shutdown hook, so middleware and the integrations keep working without extra code. Children ended that way are marked `WARNING` with the status message `ended by shutdown`.
- Queue jobs get the same treatment after every attempt, and Octane after every request, without extra code. A long-running CLI command that loops over units of work should call `Langfuse::shutdown()` at the end of each one: it ends every open observation, flushes, and resets the current trace.
- A crash between creating and ending an observation loses that observation.

## Updating a trace

`update()` folds fields into the in-memory trace. Nothing is sent by the call itself; the values travel with the trace when it is exported. Fields the update leaves `null` keep their current value, and metadata is merged key by key:

```php
$trace->update(new TraceBody(
    output: 'The final response text',
    metadata: ['tokens' => 150, 'cached' => false],
    tags: ['completed'],
));
```

Updates after `end()` are ignored and log a warning.

## Trace-level attributes

In v4, trace-level values live on every observation row, and the observations and metrics APIs filter on them. The package copies them onto every span of the trace when the batch is serialised:

`name`, `userId`, `sessionId`, `tags`, `metadata`, `release`, `version`, `environment`, `public`.

Because the copy happens at flush time, anything set on the trace before the batch leaves the process is picked up - including values set after a child already ended. A flush triggered by `LANGFUSE_FLUSH_AT` in the middle of a request can still ship early spans before a late update, so set the values you filter on as early as you can, ideally when the trace is created.

Per-observation `version` and `environment` win over the trace value for that span. Only top-level metadata keys are filterable in Langfuse; nested values are stored as JSON strings.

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

Call `span()`, `generation()`, or `event()` on both traces and spans. Parent-child relationships are set automatically: observations created from the trace nest under its root observation, observations created from a span nest under that span.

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

Spans that provider ends and that are [meant for Langfuse](#which-spans-reach-langfuse) are exported to Langfuse as OTLP/JSON, through `LANGFUSE_QUEUE` when it is set. Your provider decides sampling and span limits, and registering its shutdown stays your application's job. The package never registers a global OpenTelemetry provider. See [Architecture](architecture.md#tracing-engine) for how the pieces fit together.

> In this development build traces made through `Langfuse::trace()` do not go through this provider yet; that lands with the rest of the 0.6.0 tracing engine.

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

> In this development build the mask applies to spans exported through `Langfuse::spanProcessor()`; traces made through `Langfuse::trace()` reach it with the rest of the 0.6.0 tracing engine.

---

Previous: [Configuration](configuration.md) | Next: [Generations](generations.md)
