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
- Queue jobs get the same treatment after every attempt, and Octane after every request, without extra code; after a failed job attempt what is left open ends as an `ERROR` with `ended by shutdown after a failure`. A long-running CLI command that loops over units of work should call `Langfuse::shutdown()` at the end of each one: it ends the observations the client of the [project in use](#the-project-in-use) opened, flushes that project and resets its current trace. With several projects, call it on each project the command used.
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
- When the callback returns a generator, `observe()` returns a generator that runs it step by step with the observation active: your code has its own context back at every `yield`, so several streams can be consumed in turn. The observation ends when the generator finishes or throws. One you stop consuming stays open and is ended as a `WARNING` at the end of the request or job, or by its project's `shutdown()`.
- Spans any library starts inside the callback nest under the observation, and attributes a library sets on the active span (`Span::getCurrent()->setAttribute('gen_ai.usage.input_tokens', 12)`, say) reach Langfuse on the observation.

`Langfuse::startActiveObservation()` starts the same kind of observation for code that cannot be wrapped in a callback. It is the active span until you end it:

```php
$import = Langfuse::startActiveObservation('import-orders', ObservationType::Agent);

// ... everything here nests under it

$import->end(output: $summary);
```

End active observations in the reverse order you started them. Ending one early logs a warning and the context still comes back right: the ones started inside it stay active until they end, and then the context that was current before the early one returns. The end of every request and job ends any still open as a `WARNING` and restores the context that was current when they started, even when that was a span of your own instrumentation; a client's `shutdown()` does the same for the observations it opened.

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
- The job also carries the [project in use](#several-projects) and runs in it, so a job queued inside `Langfuse::project('team-eu')->observe()` records into `team-eu`. See [Queued jobs and projects](#queued-jobs-and-projects).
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
- The baggage carries `langfuse_trace_id` when the active span is sent to Langfuse (inside `Langfuse::observe()`, say) or the request is handled under the [request middleware](middleware.md), which tells a Langfuse SDK on the other side that the trace already has its root, so its own spans are not marked as a separate app root. A claim the baggage already carries is kept when it is for the same trace; a stale claim for another trace is replaced, or dropped when the active span is not sent to Langfuse. With [several projects](#several-projects) the claim is for the project in use, and the headers never name a project.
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

A span sent to Langfuse whose parent is not (an incoming request span, say) is marked `langfuse.internal.is_app_root`, as the official SDKs do, so Langfuse can show it as the root of your application's part of the trace. When W3C baggage already carries `langfuse_trace_id` for the same trace, an upstream service has claimed that root and the span is not marked. With [several projects](#several-projects) both are decided per project: see [Roots and claims](#roots-and-claims).

The package's own requests to Langfuse - the OTLP posts that export spans and the score writes - are never traced into Langfuse, even when the scope of your HTTP client instrumentation is listed in `LANGFUSE_EXPORT_SCOPE_PREFIXES`: a span started while one is sent goes to no project, synchronously or inside the export jobs, so exporting never feeds the next export. Your other processors still receive it. Other requests the package makes - prompt fetches, the read API, `authCheck()` - are traced like any request of your application.

## Several projects

An application can send to [several Langfuse projects](configuration.md#several-projects). Every trace, span, generation, event and score goes to exactly one of them.

```php
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;

Langfuse::trace(new TraceBody(name: 'chat'));                     // the default project
Langfuse::project('team-eu')->trace(new TraceBody(name: 'chat')); // team-eu

Langfuse::project('team-eu')->observe('answer', function () use ($retriever, $agent, $question) {
    $context = Langfuse::observe('retrieve', fn() => $retriever->search($question)); // team-eu: the project in use

    return $agent->run($question, $context); // the integrations and library spans record into team-eu too
});
```

`Langfuse::project('team-eu')` returns that project's client, with the whole client API: traces, observations, scores, prompts, the read API, `flush()`, `shutdown()` and `authCheck()`, each sent with that project's keys to its base URL. `Langfuse::project('default')` is the client every other facade call uses, and the same one a constructor gets injected as `LangfuseClientInterface`. A name that is not configured throws an `InvalidArgumentException`.

### The project in use

Facade calls that name no project go to the project in use: the project of the `observe()` or `startActiveObservation()` the code runs in - `Langfuse::project('team-eu')->observe()`, an observation nested in it, an integration call inside it, or a job queued from it - and the default project elsewhere. Leaving the observation, normally or by an exception, and each `yield` of an observed generator, brings the previous project back.

- Every client's `observe()` and `startActiveObservation()` make its project the project in use, the default project's included: inside `Langfuse::project('default')->observe()` within `team-eu`'s work, unqualified calls go to the default project.
- `Langfuse::project('team-eu')->trace()`, `span()` and the other imperative calls record into `team-eu` but do not make it the project in use: code after them still runs in the project it was in.
- `Langfuse::project('team-eu')->propagateAttributes()` sets attributes for `team-eu`'s spans only, without entering the project; another project's spans never take them.
- `Langfuse::project('team-eu')->currentObservation()` returns only an observation of `team-eu`, and `setCurrentTrace()` refuses a trace of another project with an `InvalidArgumentException` (resetting it with a `NullLangfuseTrace` is always allowed).
- The project in use is entered even when `OTEL_SDK_DISABLED=true`, so scores still reach the right project: an active observation keeps its project until it ends, nested ones included, and an observed generator or stream gets its project back on every resume.
- The [request middleware](middleware.md) traces a request into the project in use where it runs - the default project, unless the route stack runs inside another project's observation. Nothing a caller sends chooses the project.
- The Prism, Laravel AI and Neuron AI integrations each take the project in use when a call starts and keep it until the call ends. A Prism call starts when Prism calls its provider: for `asText()` and `asStructured()` when they run, for `asStream()` when the stream is first iterated - Prism calls the provider's `stream()` only then - so iterate a stream inside the project's `observe()`, or at least start it there; it keeps that project for the chunks iterated after. A Laravel AI invocation starts at its first event - for a stream, when it is first iterated - and keeps its project through failover. A Neuron run starts at its first event and keeps its project however long it runs. See the [Prism](integrations/prism.md#several-projects), [Laravel AI](integrations/laravel-ai.md#several-projects) and [Neuron AI](integrations/neuron-ai.md#several-projects) pages.

### Which project a span goes to

The project of each span is decided once, when it starts:

1. A span of the package - a trace, observation, generation or event - goes to the project of the client that created it.
2. Any other span - an instrumented library's, `gen_ai.*` or under `LANGFUSE_EXPORT_SCOPE_PREFIXES` - goes where its parent went, through any number of spans that were not exported, even when it starts from a saved parent while another project's span is active.
3. A library span with no package ancestor goes to the project in use where it starts: the default project outside any project's work.

Each project receives only the spans [meant for Langfuse](#which-spans-reach-langfuse), and receives each once; your other processors still receive every span. Routing adds nothing to library spans. The package's own tracer is obtained with the instrumentation scope attribute `langfuse.project` set to the project's name, which Langfuse keeps with the observation's metadata; the same attribute on another library's scope is ignored.

### One project's work inside another's

Entering another project's observation - `Langfuse::project('b')->observe()` inside the default project's `observe()`, say - keeps one OpenTelemetry trace: with no observation of `b` active, `b`'s `observe()` starts a trace of its own under the outer span, as it does under any span of your instrumentation, so the trace stays whole in your APM and both projects show the same trace id. That trace's root is `b`'s app root: its parent, the outer span, is never sent to `b`. Nothing of the outer project carries over: not its `propagateAttributes()` user, session, tags, metadata or experiment, not its current observation, and not its trace claim. Staying in the same project changes nothing.

### Roots and claims

A span is the app root of its project when its parent is not sent to that same project and no claim for that project covers the trace. A claim - `langfuse_trace_id=<trace id>` in the baggage - holds for the project it was made for: the package records which one in the local context when it makes the claim (the request middleware, `Http::withLangfuseTracing()`, a queued job) or restores it from a queued job. The wire carries no project name. A job queued in `b` keeps the job's root from being an app root in `b` only.

While the default project is the only one configured, a claim a caller sends counts as it did before 0.7. With several, a claim that arrives on an incoming request never keeps the request's root from being an app root, and is not passed on: only a claim the application made itself, for a root it sent, reaches the jobs it queues and the requests it sends.

### Queued jobs and projects

A job queued in a project other than the default carries the project's name in its `langfuse` payload entry, next to the trace context; a job of the default project carries none, as before 0.7. The worker runs the job in that project, so unqualified facade calls, the integrations and library spans record into it:

- The worker always runs a job in the job's project, the default project included: a default-project job handled inside another project's work - run by a worker your test drives from inside an `observe()`, say - records into the default project.
- The project is carried even with OpenTelemetry disabled or no active span, so the job's scores still reach it. With no trace context to restore, the project is entered over the worker's own context: the worker's span stays the active one, and spans started under it go to the carried project.
- Queued outside any project's work while exactly one project has an open current trace (`setCurrentTrace()`), a job carries that project and - with no active span - that trace's root as its parent. With several open, it carries the default project and, with no active span, no parent.
- A job naming a project the worker does not have - one since removed from its config, say - runs with Langfuse recording switched off. Its code runs as usual, but facade calls that name no project make no request: observations record nothing, scores are dropped, `authCheck()` returns `false`, reads come back empty and a prompt is a failed fetch (its fallback, or `PromptNotFoundException`). A project named explicitly - `Langfuse::project('team-eu')->observe()`, `->trace()`, `->score()` - records into that project as it would anywhere, even under the worker's or another library's active span; no other span started in the job outside such a project's work reaches any project, the trace claim the job carried is not restored, and a job it queues carries the same switch.
- Jobs pushed on the `deferred` and `background` queue drivers, and jobs dispatched with `->afterResponse()`, carry no context ([#51](https://github.com/virgildotcodes/langfuse-laravel/issues/51)): their payload is built after the response is sent, once the request's project has been left, or in another process, so they record into the default project unless the job selects one itself, with `Langfuse::project('b')->observe()` in its `handle()`.

The package's own export jobs carry the project name too; see [queued batching](batching-and-flushing.md#queued-batching).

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
