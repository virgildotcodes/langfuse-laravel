[Back to documentation](README.md)

# Architecture

```mermaid
graph LR
    App(["Your Application"])

    subgraph SDK ["Laravel Langfuse SDK"]
        direction LR

        subgraph Observability [" Observability "]
            direction TB
            Facade["LangfuseFacade"]
            Trace["Trace · Span · Generation\nOpenTelemetry spans"]
            Registry["OpenObservationRegistry\nwhat is still open"]
            Facade --> Trace
            Trace --> Registry
        end

        subgraph Engine [" Tracing engine "]
            direction TB
            Provider["Tracer provider\npackage-owned or yours"]
            Processor["LangfuseSpanProcessor\nfilter · batch"]
            Exporter["LangfuseSpanExporter\nmask · encode · split"]
            Provider --> Processor --> Exporter
        end

        Scores["ScoreBatcher · QueuedScoreBatcher"]
        Prompt["Prompt Management\nfetch, cache & compile"]
    end

    OTLP(["Langfuse\n/api/public/otel/v1/traces"])
    ScoresApi(["Langfuse\n/api/public/scores"])
    Read(["Langfuse read API"])

    App -->|"Langfuse::trace() · observe()"| Facade
    App -->|"Langfuse::prompt()"| Prompt
    Trace -->|"spans"| Provider
    Facade -->|"score()"| Scores
    Exporter -->|"sync or SendOtelBatchJob"| OTLP
    Scores -->|"sync or SendScoresBatchJob"| ScoresApi
    Prompt --> Read
```

All DTOs are immutable readonly classes with auto-generated timestamps.

## Export once

Langfuse v4 is append-only: re-sending a span ID creates a duplicate row rather than updating the original. Every trace, span, generation and event is an OpenTelemetry span, exported once, after it ends; OpenTelemetry assigns its ID. The trace's fields are set on each span as it starts, so they reach every observation of the trace without editing what was already sent. `OpenObservationRegistry` tracks what is still open so `Langfuse::shutdown()` - and the application terminate hook - can end it before the process goes away.

## Two endpoints

Spans go to the OTLP endpoint as OTLP/JSON, through the tracing engine below; scores go to `POST /api/public/scores` as JSON arrays. `ScoreApiClient` owns both the score reads and the score writes, and the synchronous batcher and the queued job share its single writer.

Scores use `ScoreBatcher` (sync) by default. Set `LANGFUSE_QUEUE` to switch to `QueuedScoreBatcher`, which dispatches `SendScoresBatchJob` instead of making HTTP calls directly; the span exporter dispatches `SendOtelBatchJob` the same way.

API and batching failures are caught and logged. They never propagate exceptions to your application.

## Tracing engine

From 0.6.0 spans are built with the [OpenTelemetry PHP SDK](https://opentelemetry.io/docs/languages/php/). `LangfuseTracing` owns the OpenTelemetry pieces for the lifetime of the worker: it is resolved once when the application boots, so Octane's per-request clones share it. The only request state it holds is which containers - the application, or each Octane request's sandbox - used Langfuse in their unit of work. Nothing is built until it is first used.

- **Span processor.** `Langfuse::spanProcessor()` returns the `LangfuseSpanProcessor`, which batches ended spans (`LANGFUSE_FLUSH_AT` spans per export, capped at 2048; a partial batch is exported at the next span end once five seconds have passed since its first span ended, and on every flush) and exports them through the exporter bound as `langfuse.span_exporter`. It passes on only spans meant for Langfuse - the package's own, spans with a `gen_ai.*` attribute, and spans of a scope under `LANGFUSE_EXPORT_SCOPE_PREFIXES` - and marks such a span whose parent is left out with `langfuse.internal.is_app_root` (see [which spans reach Langfuse](tracing.md#which-spans-reach-langfuse)).
- **Package-owned provider (the default).** Without further setup the package traces through a tracer provider of its own, carrying only the Langfuse span processor, with `service.name` from `LANGFUSE_SERVICE_NAME` and room for 1024 attributes per span. Its `LangfuseSampler` keeps or drops every span by its trace id at `LANGFUSE_SAMPLE_RATE`, whatever its parent decided. Its shutdown is registered for the end of the process. It is never registered as the global OpenTelemetry provider, so spans other libraries create through `Globals` do not reach Langfuse in this mode.
- **App-provider mode.** An application that already runs OpenTelemetry (for an APM, say) adds the Langfuse span processor to its own provider and hands that provider to the package, which then builds no provider of its own:

  ```php
  use OpenTelemetry\SDK\Trace\TracerProviderBuilder;
  use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;

  $provider = (new TracerProviderBuilder())
      ->addSpanProcessor($yourApmProcessor)
      ->addSpanProcessor(Langfuse::spanProcessor())
      ->build();

  Langfuse::useTracerProvider($provider);
  ```

  `Langfuse::trace()`, `observe()`, the middleware and the integrations then start their spans with the application's provider, which decides sampling and span limits; its shutdown stays the application's to register.

`spanProcessor()`, `useTracerProvider()` and `mask()` are tracing-level: they belong to the worker's tracing owner rather than the client, so `Langfuse::fake()` does not replace them. With `LANGFUSE_ENABLED=false` or `OTEL_SDK_DISABLED=true` nothing is built: `spanProcessor()` returns OpenTelemetry's no-op processor, so a provider that includes it keeps working for its other processors.

- **Span exporter.** `langfuse.span_exporter` is bound to `LangfuseSpanExporter`. It masks each span's content on the copy it encodes (`Langfuse::mask()`, dropping a span whose mask throws), adds the configured environment and release where a span has none, and encodes spans with the OpenTelemetry SDK's own OTLP/JSON encoding (`OtlpJsonEncoder`, the SDK's `SpanExporter` over a transport that keeps the body instead of sending it) and splits a batch until each body fits its byte budget. Without `LANGFUSE_QUEUE` it posts each body through `OtelTraceApiClient::send()`, one request at a time so a failed request does not stop the next; with it, it dispatches one `SendOtelBatchJob` per body. Nothing it meets is thrown at the span processor: a failure is logged and the batch reported as not exported.

## Octane compatibility

The `LangfuseClient`, the score batcher and `OpenObservationRegistry` use scoped bindings that reset per request, and every request ends with a shutdown that ends what is open and restores the OpenTelemetry context. The tracing owner, and with it the span processor and tracer provider, is shared by the worker's requests and only flushed between them. No leakage between requests.

Works out of the box with Octane, RoadRunner, and FrankenPHP. No additional configuration needed.

Swoole coroutines are not supported: OpenTelemetry keeps one active context per process, which requests running concurrently as coroutines in one worker would share.

---

Previous: [Testing](testing.md)
