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
            Trace["Trace · Span · Generation\nbuilt in memory"]
            Registry["OpenObservationRegistry\nwhat is still open"]
            Facade --> Trace
            Trace --> Registry
        end

        subgraph Batching [" Batching "]
            direction TB
            Serializer["ObservationSerializer\nOTLP spans + attributes"]
            EB["EventBatcher\nsync"]
            QEB["QueuedEventBatcher\nSendOtelBatchJob · SendScoresBatchJob"]
            Serializer --> EB & QEB
        end

        Prompt["Prompt Management\nfetch, cache & compile"]
    end

    OTLP(["Langfuse\n/api/public/otel/v1/traces"])
    Scores(["Langfuse\n/api/public/scores"])
    Read(["Langfuse read API"])

    App -->|"Langfuse::trace()"| Facade
    App -->|"Langfuse::prompt()"| Prompt
    Trace -->|"end()"| Serializer
    Facade -->|"score()"| EB & QEB
    EB & QEB --> OTLP & Scores
    Prompt --> Read
```

All DTOs are immutable readonly classes with auto-generated IDs and timestamps.

## Export once

Langfuse v4 is append-only: re-sending a span ID creates a duplicate row rather than updating the original. So an observation is assembled in memory and handed to the batcher exactly once, when it ends. `OpenObservationRegistry` tracks what is still open so `Langfuse::shutdown()` - and the application terminate hook - can end it before the process goes away.

`ObservationSerializer` turns each completed observation plus its live `TraceContext` into one OTLP span. Reading the trace context at serialisation time is what lets trace-level attributes (user, session, tags, metadata) land on every span of the trace, even values set after a child already ended.

## Two endpoints

Observations go to the OTLP endpoint as OTLP/JSON; scores go to `POST /api/public/scores` as JSON arrays. `ScoreApiClient` owns both the score reads and the score writes, and the synchronous batcher and the queued job share its single writer.

The SDK uses `EventBatcher` (sync) by default. Set `LANGFUSE_QUEUE` to switch to `QueuedEventBatcher`, which dispatches `SendOtelBatchJob` and `SendScoresBatchJob` instead of making HTTP calls directly.

API and batching failures are caught and logged. They never propagate exceptions to your application.

## Tracing engine

From 0.6.0 spans are built with the [OpenTelemetry PHP SDK](https://opentelemetry.io/docs/languages/php/). `LangfuseTracing` owns the OpenTelemetry pieces for the lifetime of the worker: it is resolved once when the application boots, so Octane's per-request clones share it, and it holds no request state. Nothing is built until it is first used.

- **Span processor.** `Langfuse::spanProcessor()` returns the `LangfuseSpanProcessor`, which batches ended spans (`LANGFUSE_FLUSH_AT` spans per export, capped at 2048; a partial batch is exported at the next span end once five seconds have passed, and on every flush) and exports them through the exporter bound as `langfuse.span_exporter`. It passes on only spans meant for Langfuse - the package's own, spans with a `gen_ai.*` attribute, and spans of a scope under `LANGFUSE_EXPORT_SCOPE_PREFIXES` - and marks such a span whose parent is left out with `langfuse.internal.is_app_root` (see [which spans reach Langfuse](tracing.md#which-spans-reach-langfuse)).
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

  The application's provider then decides sampling and span limits, and its shutdown stays the application's to register.

`spanProcessor()` and `useTracerProvider()` are tracing-level: they belong to the worker's tracing owner rather than the client, so `Langfuse::fake()` does not replace them. With `LANGFUSE_ENABLED=false` or `OTEL_SDK_DISABLED=true` nothing is built: `spanProcessor()` returns OpenTelemetry's no-op processor, so a provider that includes it keeps working for its other processors.

- **Span exporter.** `langfuse.span_exporter` is bound to `LangfuseSpanExporter`. It encodes spans with the OpenTelemetry SDK's own OTLP/JSON encoding (`OtlpJsonEncoder`, the SDK's `SpanExporter` over a transport that keeps the body instead of sending it) and splits a batch until each body fits its byte budget. Without `LANGFUSE_QUEUE` it posts each body through `OtelTraceApiClient::send()`, one request at a time so a failed request does not stop the next; with it, it dispatches one `SendOtelBatchJob` per body. Nothing it meets is thrown at the span processor: a failure is logged and the batch reported as not exported.

> In this development build traces made through `Langfuse::trace()` still go through the engine described above; only spans the application creates through a provider carrying `Langfuse::spanProcessor()` use the OpenTelemetry pipeline until the switch lands in the 0.6.0 tracing engine.

## Octane compatibility

The `EventBatcher`, `OpenObservationRegistry` and `LangfuseClient` use scoped bindings that reset per request. No leakage between requests.

Works out of the box with Octane, RoadRunner, and FrankenPHP. No additional configuration needed.

---

Previous: [Testing](testing.md)
