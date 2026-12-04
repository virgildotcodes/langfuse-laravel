# Changelog

All notable changes to `virgildotcodes/langfuse-laravel` are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.7.0] - Unreleased

One application can send to several Langfuse projects, each with its own keys and
base URL, and `authCheck()` checks a project's keys. Facade calls, the integrations
and other libraries' spans follow the project in use; an application with one project
sends everything to the `default` project as before. Queued jobs carry the project's
name: upgrade and restart queue workers before code queues work for a named project.
See [docs/upgrade-to-0.7.md](docs/upgrade-to-0.7.md) for the migration guide.

Compatibility: unchanged from 0.6.0 - Langfuse Cloud and self-hosted **v4.59.0+**;
PHP 8.3-8.5; Laravel 12.x and 13.x; laravel/ai ^1.0; neuron-core/neuron-ai ^4.0;
prism-php/prism 0.100-0.103; `open-telemetry/api` ^1.13, `open-telemetry/context`
^1.4, `open-telemetry/sdk` ^1.18, `open-telemetry/exporter-otlp` ^1.6.

### Added

- **Several projects** - a `projects` array in `config/langfuse.php` adds named
  projects, each with `public_key`, `secret_key` and `base_url`; the top-level keys
  are the `default` project, and every other setting is shared.
  `Langfuse::project('name')` returns that project's client, with traces,
  observations, scores, prompts, the read API, `flush()`, `shutdown()` and
  `authCheck()` sent with its keys to its base URL.
- **The project in use** - inside a project's `observe()` or
  `startActiveObservation()`, facade calls that name no project, the request
  middleware and the Prism, Laravel AI and Neuron AI integrations record into that
  project, and an integration keeps the project it started in until its call ends.
- **Routing** - one `Langfuse::spanProcessor()` routes each span to one project:
  the package's spans to their client's project, other libraries' spans to their
  parent's, and a library span with no package ancestor to the project in use, the
  default project outside one. Each project's pipeline is built when its first span
  ends, so an unused project builds nothing.
- **Queued jobs carry the project** - an application job queued in a named project
  runs in it on the worker, even with OpenTelemetry disabled, and the export jobs
  name their project and are sent with the worker's keys for it. A job naming a
  project the worker does not have runs with Langfuse recording switched off for
  calls that name no project; an export job for one is dropped with a warning.
- **`authCheck()`** on the client, the fake and the facade - one
  `GET /api/public/projects`, uncached, redirects not followed. It never throws:
  `false` comes with one `Langfuse auth check failed` warning giving the project and
  the status or a `failure` (`missing_credentials`, `connection`, `timeout`,
  `invalid_response`, `error`), never the keys; with `LANGFUSE_ENABLED=false` it
  returns `false` without a request.
- **Per-project fakes** - while faked, `Langfuse::project('name')` is that project's
  own fake, for any well-formed name; `failAuthCheck()` makes a fake's
  `authCheck()` return `false`.
- Package spans carry the instrumentation scope attribute `langfuse.project`.

### Changed

- **Units of work** end every project they used at once: every open observation once,
  most recently opened first, then each project's scores, then one span flush. A
  client's own `flush()` and `shutdown()` act on its project only, and its shutdown
  ends only the observations it opened and detaches only the contexts it attached.
- **Trace claims are per project** - a `langfuse_trace_id` claim keeps a root from
  being an app root only in the project it was made for. With several projects, a
  claim on an incoming request is ignored and not passed on. Entering another
  project's work keeps the OpenTelemetry trace but drops the outer project's claim,
  propagated attributes and current observation.
- **Prompts** - each project has its own prompt manager and pending prompt link; all
  share one cache, a named project's entries under keys prefixed `project:<name>:`.
- `setCurrentTrace()` throws an `InvalidArgumentException` for a trace of another
  project.
- `SendOtelBatchJob` and `SendScoresBatchJob` take the project name and resolve their
  sender through `ProjectServices`; jobs queued by 0.5.0 and 0.6.0 drain to the
  default project. `LangfuseSpanExporter` takes the project name, and
  `LangfuseMiddleware` resolves the project in use instead of taking a client.
- `Version::SDK_VERSION` is `0.7.0`.

### Fixed

- The exporter's own OTLP posts and score writes are no longer exported to Langfuse
  when the HTTP client's scope is in `LANGFUSE_EXPORT_SCOPE_PREFIXES`, which made
  every export produce another
  ([#33](https://github.com/virgildotcodes/langfuse-laravel/issues/33)).
- `Langfuse::fake()` installed while a real observation is active no longer opens its
  observations through the real handle, sending them to Langfuse
  ([#34](https://github.com/virgildotcodes/langfuse-laravel/issues/34)).
- An observation opened through a retained fake handle after `shutdown()` is ended at
  the end of the request or job, as with the real client
  ([#47](https://github.com/virgildotcodes/langfuse-laravel/issues/47)).

## [0.6.0] - 2026-12-04

Tracing runs on the OpenTelemetry PHP SDK. Every trace, span, generation and event
is an OpenTelemetry span: other instrumentation nests under it, one tracer provider
can feed both an APM and Langfuse, and W3C trace context follows queued jobs and HTTP
requests. See [docs/upgrade-to-0.6.md](docs/upgrade-to-0.6.md) for the migration
guide.

Compatibility: Langfuse Cloud and self-hosted **v4.59.0+**; PHP 8.3-8.5;
Laravel 12.x and 13.x; laravel/ai ^1.0; neuron-core/neuron-ai ^4.0;
prism-php/prism 0.100-0.103; `open-telemetry/api` ^1.13, `open-telemetry/context`
^1.4, `open-telemetry/sdk` ^1.18, `open-telemetry/exporter-otlp` ^1.6.

### Changed

- **OpenTelemetry SDK engine** - spans are built by the SDK's tracer provider and
  exported by its batch span processor, encoded with the SDK's own OTLP/JSON encoding
  (integers as strings, hex ids). Requires the four `open-telemetry/*` packages; the
  Composer plugins `php-http/discovery` and `tbachert/spi` are optional, `ext-protobuf`
  must be absent or 4.31+, and `ext-bcmath` is not needed. By default the package
  traces through a tracer provider of its own, held in the container and never
  registered globally.
- **Observation ids** are assigned by OpenTelemetry. `SpanBody`, `GenerationBody` and
  `EventBody` lost `id`, `traceId` and `parentObservationId` (positional construction
  shifts: `name` comes first), `withContext()` and `withTraceId()`.
  `TraceBody::$id` is `?string`: null or empty asks for no id, and an all-zero id is
  now hashed as a seed rather than kept. A trace with an id starts that trace even
  inside an active span. `ScoreBody::$observationId` is sent exactly as given.
- **Trace attributes** go on the root and on each child as it starts, under
  `user.id` and `session.id` instead of `langfuse.user.id` and `langfuse.session.id`.
  A trace update reaches the root and the children started after it, no longer
  children that already ended. Each metadata map is capped at 64 keys, with a warning.
- **Batching** - spans and scores are batched apart. `LANGFUSE_FLUSH_AT` is the number
  of spans per export (below 1 counts as 1, above 2048 as 2048) and, separately, of
  scores per send; a partial span batch is also exported once five seconds have
  passed since its first span ended. Span jobs carry the encoded JSON body; jobs
  queued by 0.5.0 still drain.
- **Score-only batchers** - `EventBatcherInterface`, `AbstractEventBatcher`,
  `EventBatcher`, `QueuedEventBatcher` and `NullEventBatcher` are renamed
  `ScoreBatcherInterface`, `AbstractScoreBatcher`, `ScoreBatcher`,
  `QueuedScoreBatcher` and `NullScoreBatcher`, and `enqueue()` is gone.
- **Shutdown** - `shutdown(bool $failed = false)` on the client, the fake and
  `EndsOnShutdownInterface::endOnShutdown()`. After a failed job attempt what is left
  open ends as `ERROR` with `ended by shutdown after a failure`. Each end, flush and
  context restore runs in its own try, and a shutdown started from inside one returns
  at once. Only a unit of work that used Langfuse is shut down; one that did not
  builds nothing.
- **Fake** - `Langfuse::fake()` traces through its own in-memory OpenTelemetry setup.
  `observations()` returns `RecordedObservation[]`, `RecordingEventBatcher` is
  `RecordingScoreBatcher` (scores only), and what was recorded survives `shutdown()`.
- **Integrations open their generations when the call starts** - Prism (the active
  span while the call runs, and while each stream chunk is produced), Laravel AI (at
  `PromptingAgent`/`StreamingAgent`, closed on every outcome including failover) and
  Neuron AI (at `InferenceStart`; a retried inference ends the earlier one as
  `WARNING`).
- **Disabled tracing** builds nothing: with `LANGFUSE_ENABLED=false` the package uses
  OpenTelemetry's no-op tracer and drops scores; `OTEL_SDK_DISABLED=true` turns
  tracing off but keeps sending scores.

### Added

- **Your own tracer provider** - `Langfuse::spanProcessor()` and
  `Langfuse::useTracerProvider()`. Langfuse receives the package's spans, spans with
  `gen_ai.*` attributes and the scopes listed in `LANGFUSE_EXPORT_SCOPE_PREFIXES`;
  a span sent without its parent is marked `langfuse.internal.is_app_root`.
- **Masking** - `Langfuse::mask()` masks observation and trace input and output,
  metadata and GenAI content on the copy sent to Langfuse; a span whose mask throws is
  dropped from the export, never sent unmasked.
- **Active observations** - `Langfuse::observe()`, `startActiveObservation()` and
  `currentObservation()`, including generators that stay observed across `yield`.
- `Langfuse::propagateAttributes()` puts user, session, tags, metadata and the
  experiment on every span started inside its callback.
- `Langfuse::createTraceId(?string $seed = null)`.
- **W3C trace context** - queued jobs carry `traceparent`, `tracestate` and `baggage`
  and run under them; `LangfuseMiddleware` continues an incoming trace; the
  `Http::withLangfuseTracing()` macro sends the context with outgoing requests.
- **Sampling** - `LANGFUSE_SAMPLE_RATE` keeps or drops each trace by its trace id; an
  upstream sampled flag never overrides it.
- `$span->score()`, `$generation->score()`, `$span->update()`,
  `$generation->update()`, child spans and generations on a generation, and `level`
  and `statusMessage` on `LangfuseTrace::end()`.
- Config: `LANGFUSE_SAMPLE_RATE`, `LANGFUSE_EXPORT_SCOPE_PREFIXES`,
  `LANGFUSE_OTLP_MAX_REQUEST_BYTES` (4 MiB) and `LANGFUSE_QUEUE_MAX_PAYLOAD_BYTES`
  (900 KiB, shared by span and score jobs, with a warning when a queued payload ends
  up over it).
- `LANGFUSE_TRACING_ENVIRONMENT` and `LANGFUSE_RELEASE` are added to spans sent to
  Langfuse without their own, other libraries' spans included.
- Neuron AI tool outputs: a `ToolOutput` without text is recorded as the types of its
  content blocks, and `ToolOutput::error()` ends the span as `ERROR`; token usage is
  split into Langfuse's exclusive buckets per provider.

### Fixed

- A trace's root observation carries its level and status, so `shutdown()` marks a
  root it ends `WARNING`.
- Experiment item attributes are on every span of the item's trace, not only the root.
- An OTLP partial-success `rejectedSpans` sent as a string is read correctly.
- A `Retry-After` header is clamped to 1-300 seconds, logged response bodies are
  capped at 2 KiB, and a retryable failure on a `sync` queue connection - which
  cannot retry - is logged once as dropped, for span and score jobs alike.
- A prompt fetch that throws no longer leaves the previous managed prompt pending.
- A Prism stream records on the client of the scope `stream()` was called in, and a
  failure to resolve Langfuse lets the call run untraced.
- `shutdown()` stays safe when ending an observation or a flush throws, and the
  terminate hook no longer builds a client for a request that never used Langfuse.
- An empty score `timestamp` counts as unset.
- Laravel AI: tool spans left open when the agent fails mid-tool end as `ERROR`, a
  failover failure is attributed to the attempt that failed, and only the agent's
  public conversation methods are read.
- Laravel AI and Neuron AI record on the Langfuse client of the current request or
  job, not the one they were first built with.
- Neuron AI: the listener forgets an adopted trace when its workflow ends, a
  `WorkflowError` raised by another observer no longer marks the run failed, an
  inference that never stopped ends with the input it started with, and runs sharing
  a run id keep their own observations.

### Removed

- The hand-rolled OTLP engine: `Otlp\*`, `Dto\Otlp\*`, `Tracing\TraceContext`,
  `Tracing\CompletedObservation`, `LangfuseTrace::getContext()` and
  `OtelTraceApiClientInterface::export()`/`exportRaw()` (replaced by `send()`).
- `IdGenerator::spanId()`, `spanIdFromSeed()` and `normalizeObservationId()`.
- `LangfuseFake::recorder()`.
- Swoole coroutines are not supported: OpenTelemetry keeps one active context per
  process.

## [0.5.0] - 2026-12-03

Forked from axyr/laravel-langfuse 0.4.0 as `virgildotcodes/langfuse-laravel`; the
namespace is now `VirgilDotCodes\Langfuse` and the SDK reports itself as
`langfuse-laravel`. MIT licensed, keeping the original author's copyright notice.

Compatibility: Langfuse Cloud and self-hosted **v4.59.0+**; PHP 8.3-8.5;
Laravel 12.x and 13.x; laravel/ai ^1.0; neuron-core/neuron-ai ^4.0;
prism-php/prism 0.100-0.103.

### Changed

- **PHP 8.3 floor** - PHP 8.2 reaches end of life on 2026-12-31. CI tests PHP 8.3,
  8.4 and 8.5 against Laravel 12 and 13 at the lowest and the latest dependency
  versions, against the real laravel/ai, Neuron AI and Prism packages.
- **Scores use `POST /api/public/scores`** - scores are sent as JSON arrays of at
  most 100, split by size (4 MB per request; queued jobs sized to stay below about
  900 KB, dropping with a warning a score too large to queue on its own). Queued
  mode dispatches `SendScoresBatchJob`, which retries `429`/`502`/`503`/`504` and
  transport errors (honouring `Retry-After` seconds) and drops `500` and other `4xx`
  with a log. A `207` reporting rejected scores is logged once and not retried.
  Each OTLP request and each score array is sent in its own try, so one failure no
  longer discards the rest of the flush. Needs self-hosted Langfuse v4.59.0 or later.
- **Score timestamp is a `ScoreBody` field** - `timestamp` defaults to the moment the
  body is created and is kept by every copy, so retried and resent scores keep their
  identity. `Langfuse::score()`, `LangfuseTrace::score()` and
  `EventBatcherInterface::enqueueScore()` lost their `?string $timestamp` argument;
  pass `new ScoreBody(..., timestamp: '...')` instead.
- **Prism** - tracing is enabled only by `LANGFUSE_PRISM_ENABLED`
  (`laravel_ai_enabled` no longer turns it on). A Prism-owned trace now starts when
  the Prism call starts, and each call records on the Langfuse client of the
  current container scope, so Octane requests and queue jobs use their own client.
- **Queue jobs** - Langfuse is shut down (open observations ended, buffers flushed,
  the current trace and pending prompt reset) after every queue job attempt -
  completed, failed or released - instead of losing sub-threshold buffers when the
  worker resets its scope. Jobs run inline (`dispatchSync`, `sync` driver) and jobs
  that never used Langfuse are left alone. `Langfuse::shutdown()` and the fake now
  reset the current trace and the pending prompt.

### Added

- **laravel/ai 1.x support** - token usage is read from `inputTokens` /
  `outputTokens` and mapped to Langfuse's exclusive usage buckets: uncached input,
  `input_cached_tokens`, `input_cache_creation`, output without reasoning and
  `output_reasoning_tokens`.
- **Laravel AI failures** - `AgentFailed` records an `ERROR` generation and ends the
  invocation (an owned trace gets the error in its metadata), so a failed agent no
  longer leaves its trace current; `ToolFailed` ends the tool span as `ERROR`.
- **Neuron AI 4** - traced through a PSR-14 event listener on Neuron's
  `subscribe()` API.
- **`billable-units` metrics view** - accepted by `MetricQuery`; needs Langfuse
  v4.90.0 or later.

### Fixed

- A prompt fetch that falls back no longer leaves the previous managed prompt
  pending, so the next generation is not linked to the wrong prompt.
- `ChatPrompt::compile()` no longer fails on chat messages with non-string fields
  (for example a nullable `type`).

### Removed

- Neuron AI 3 support.
- The legacy ingestion client: `IngestionApiClient`, `IngestionApiClientInterface`,
  `SendIngestionBatchJob`, the `Ingestion*` DTOs, `ScoreBatchFactory`, `EventType`,
  `LangfuseConfig::ingestionUrl()` and `ScoreApiClientInterface::ingest()`.
- `LangfuseConfig::shouldEnablePrism()`: Prism tracing follows `LANGFUSE_PRISM_ENABLED`
  only.

### Known issues (fixed in 0.6.0)

- A trace's root observation cannot carry a level or status message, so
  `shutdown()` marks the spans and generations it ends `WARNING` but not the root.
- Experiment item attributes are set on the root observation only, not on child
  spans.
- An OTLP partial-success response whose `rejectedSpans` is sent as a string is
  read as 0 rejected spans.

## [0.4.0] - 2026-09-10

Langfuse v4. Tracing moves to the OpenTelemetry endpoint and the read APIs move to
their current versions. **Langfuse Cloud removes every deprecated endpoint on
2026-11-16**, so this release is required to keep sending data after that date.
See [docs/upgrade-to-0.4.md](docs/upgrade-to-0.4.md) for the migration guide.

Compatibility: Langfuse Cloud (v3 and v4) and self-hosted 3.22.0+ for tracing and
scores; **Langfuse v4** for the observations, metrics and experiments read APIs.

### Changed

- **OTLP ingestion** - traces, spans, generations and events are posted to
  `POST /api/public/otel/v1/traces` as OTLP/JSON with the
  `x-langfuse-ingestion-version: 4` header. Scores stay on
  `POST /api/public/ingestion` as `score-create` events, which v4 keeps supporting.
- **Export once** - v4 is append-only, so an observation is assembled in memory and
  exported exactly once, when it ends. Creating a trace, span or generation sends
  nothing; `end()` does. `update()` folds fields into the in-memory trace instead of
  emitting a second event, keeping fields the update leaves `null` and merging
  metadata key by key. A second `end()`, or an `update()` after `end()`, is ignored
  and logs a warning.
- **`end()` and `shutdown()`** - `LangfuseTrace::end(?string $endTime, mixed $output)`
  exports the trace's root observation. `Langfuse::shutdown()` ends every observation
  that is still open and flushes; the application terminate hook calls it, so HTTP
  requests keep working unchanged. Observations ended by the shutdown hook are marked
  `WARNING` with the status message `ended by shutdown`. Long-running processes -
  queue workers, Octane, CLI commands - should call `shutdown()` themselves.
- **Hex IDs** - trace IDs are 32 lowercase hex characters and observation IDs 16, as
  OpenTelemetry requires. A custom `id` is normalised into that shape once, so the
  same input always yields the same ID and existing call sites keep working;
  `getId()` can therefore differ from what was passed in. New
  `LangfuseTrace::getRootObservationId()`.
- **Trace-level attributes on every span** - name, user, session, tags, metadata,
  release, version, environment and `public` are copied onto every observation of the
  trace when the batch is serialised, which is what the v4 observations and metrics
  filters read. Values set on the trace after a child ended are still picked up.
- **Hierarchy** - observations created from a trace now nest under the trace's root
  observation instead of becoming additional roots.
- **`flush_at` semantics** - `LANGFUSE_FLUSH_AT` counts completed observations and
  scores, not raw events. A trace with one generation is 2 items, not 3.
- **Observation reads** - `getObservation()` uses `GET /api/public/v2/observations`
  with an `id` filter and gained `$fromStartTime`, `$toStartTime` and `$fields`
  arguments; without a window it looks back 30 days. `ObservationResponse` gained the
  v2 field groups (`isRootObservation`, `userId`, `sessionId`, `traceName`, `tags`,
  `release`, `totalCost`, `timeToFirstToken`, `promptId`, and more).
- **Metrics** - `queryMetrics()` targets `GET /api/public/v2/metrics`. The `traces`
  view is gone; use `observations` filtered or grouped on `isRootObservation`.
  `MetricQuery` validates the view at construction.
- **Score reads** - `getScore()` and `getScores()` use `GET /api/public/v3/scores`:
  cursor pagination, comma-separated list filters, polymorphic `value`, and a
  `subject` describing what the score is attached to.
- **Score writes** - `value` accepts `float|bool|string`; string scores go into
  `value` because v4 has no `stringValue` on the wire (the `stringValue` argument is
  kept and mapped for you). `Langfuse::score()` and `LangfuseTrace::score()` take a
  second `?string $timestamp` argument, the ingestion envelope timestamp that decides
  whether a score overwrites an earlier one.
- **Queue jobs** - `SendIngestionBatchJob` now carries scores only and gained a retry
  policy; the new `SendOtelBatchJob` carries observations.
- **Fake assertions** - `assertEventCount()` counts what a flush would send
  (exported observations plus queued scores), so there is no create/update double
  counting and an observation that never ended is not counted.

### Added

- `Axyr\Langfuse\Version` with `SDK_NAME`, `SDK_LANGUAGE` and `SDK_VERSION`,
  reported as the OTLP resource attributes, the instrumentation scope and the score
  batch metadata.
- **Experiments** - `listExperiments()`, `getExperiment()` and
  `listExperimentItems()` on `GET /api/public/experiments` and
  `/api/public/experiment-items`, with `ExperimentQuery`, `ExperimentItemQuery`,
  `ExperimentResponse`, `ExperimentListResponse`, `ExperimentItemResponse` and
  `ExperimentItemListResponse`. On the write side, `ExperimentContext`,
  `ExperimentItemContext` and `TraceBody::forExperimentItem()` turn a trace into an
  experiment item.
- **Observation types** - `ObservationType` enum (`agent`, `tool`, `chain`,
  `retriever`, `evaluator`, `embedding`, `guardrail` next to span, generation and
  event) and a `type` override on `SpanBody`. The Laravel AI and Neuron AI
  integrations mark their tool spans as `tool`, and Neuron AI's RAG spans as
  `retriever`.
- **Usage details** - `Usage::$details` and `Usage::$costDetails` carry arbitrary
  usage and cost keys (cached tokens, reasoning tokens) next to `input`, `output`
  and `total`.
- `ScoreBody::$datasetRunId` (the experiment ID), `$metadata` and `$queueId`;
  `ScoreDataType::TEXT` and `ScoreDataType::CORRECTION`.
- `ObservationQuery::$sessionId`, `$isRootObservation` and `ObservationQuery::idFilter()`.
- New config keys: `LANGFUSE_SERVICE_NAME` (the OpenTelemetry `service.name`),
  `LANGFUSE_COMPRESSION` (gzip the OTLP body, off by default) and `LANGFUSE_RELEASE`
  (default release for traces that do not set one).
- New fake assertions and accessors: `assertTraceEnded()`, `assertSpanEnded()`,
  `assertGenerationEnded()`, `assertObservationHas()`,
  `assertExperimentItemTraced()`, `traces()`, `spans()`, `generations()`,
  `observations()`, `scores()`, `exported()`, `withExperiment()`,
  `withExperimentItem()`. `Langfuse::fake()` now applies environment and trace
  context stamping the same way the real client does.
- Batches are split so each OTLP request stays below 4 MB, under the 5 MB server
  limit.

### Removed

- Legacy ingestion for observations. `EventType` keeps only `ScoreCreate`;
  `IngestionEvent`, `IngestionBatch` and `IngestionResponse` now serve scores only.
- `Langfuse::getDatasetRun()`, `listDatasetRuns()`, `deleteDatasetRun()`,
  `createDatasetRunItem()` and `listDatasetRunItems()`, together with
  `DatasetRunApiClient`, `DatasetRunResponse`, `DatasetRunListResponse`,
  `DatasetRunWithItemsResponse`, `DatasetRunItemResponse`,
  `DatasetRunItemListResponse` and `CreateDatasetRunItemBody`. v4 has no endpoint
  that deletes an experiment; the manual path is `DELETE /api/public/traces` with the
  item trace IDs, which is rate limited to 50 requests per day on Hobby.
- `ScoreTraceData` and the `ScoreResponse` fields it fed (`traceId`, `sessionId`,
  `observationId`, `datasetRunId`, `trace`, `stringValue`), replaced by `subject`
  and the `traceId()`, `observationId()`, `sessionId()` and `experimentId()`
  accessors.
- `Usage::$unit` - v4 has no usage unit.
- `LangfuseConfig::batchMetadata()`, `observationsUrl()`, `metricsUrl()`,
  `scoresV2Url()`, `datasetRunsUrl()` and `datasetRunItemsUrl()`.
- `RecordingEventBatcher::events()` and `eventsOfType()`, replaced by
  `observations()`, `observationsOfType()` and `scores()`.

## [0.3.0] - 2026-09-09

### Added

- **Environments** - new `environment` config (`LANGFUSE_TRACING_ENVIRONMENT`, matching the
  official Langfuse SDKs). Traces and scores created through the client are stamped with it
  unless they set their own, and a trace passes its environment down to every span,
  generation, event and score created from it. Langfuse environments are immutable after
  first ingestion, so they are applied when the event is created. Malformed values are
  rejected at config load with an `InvalidArgumentException` instead of silently failing
  ingestion.
- **Prompt-to-generation linking** - prompts resolved through `Langfuse::prompt()` are
  registered in a request-scoped `CurrentPromptRegistry`. The Laravel AI, Prism and Neuron AI
  integrations consume the registered prompt when they record their next generation and set
  `promptName`/`promptVersion`, enabling per-prompt-version metrics in Langfuse. Fallback
  prompts are never linked, and each resolved prompt links to at most one generation.
  `GenerationBody::withPrompt()` is available for manual tracing, and `Langfuse::fake()`
  registers prompts too so linking can be asserted in tests.
- **User and session tracing** - traces created through the client get a default `userId`
  and `sessionId` from a `TraceContextResolverInterface` when they do not set their own.
  The default resolver reads the already authenticated user without triggering
  authentication. The Laravel AI integration tags agent traces with the conversation id as
  `sessionId` and the conversation participant as `userId`, including the first turn of a
  new conversation and traces adopted from `LangfuseMiddleware` or manual tracing. Two new
  switches, `LANGFUSE_USER_TRACING` and `LANGFUSE_SESSION_TRACING` (both default `true`),
  turn either off. Resolver failures are logged and never interrupt the traced code.

### Fixed

- **Laravel AI traces had no output** - the response text is now set as the trace output,
  but only on traces the integration created itself, so request traces, manual workflow
  traces and traces shared by nested agents keep their own output.
- `LangfuseTrace::update()` keeps the original trace timestamp instead of re-sending the
  current time.

## [0.2.0] - 2026-06-28

### Added

- **Read / query API** for fetching evaluation data back out of Langfuse via the
  public REST API. New facade/client methods:
  - **Scores** — `getScore()`, `getScores(ScoreQuery)` (v2 list + get-by-id; `deleteScore()` unchanged on v1).
  - **Observations** — `getObservation()`, `getObservations(ObservationQuery)` (cursor pagination, field-group selection via the v2 endpoint).
  - **Metrics / Query API** — `queryMetrics(MetricQuery)` for `traces`, `observations`, `scores-numeric`, and `scores-categorical` views (the trace-level analytics path; there is no traces-list endpoint).
  - **Datasets** — `getDataset()`, `listDatasets()`, `createDataset()`.
  - **Dataset items** — `getDatasetItem()`, `listDatasetItems()`, `createDatasetItem()`, `deleteDatasetItem()`.
  - **Dataset runs & run items** — `getDatasetRun()`, `listDatasetRuns()`, `deleteDatasetRun()`, `createDatasetRunItem()`, `listDatasetRunItems()`.
- New typed DTOs for every read surface (queries, responses, list responses with
  pagination meta) and a `DatasetStatus` enum.
- `LangfuseFake` read support: seeders (`withScore()`, `withObservation()`,
  `withMetrics()`, `withDataset()`, `withDatasetItem()`, `withDatasetRun()`) and
  creation assertions (`assertDatasetCreated()`, `assertDatasetItemCreated()`,
  `assertDatasetRunItemCreated()`).
- Documentation: [`docs/querying.md`](docs/querying.md) (read API + evaluation
  workflow), expanded testing docs, and a cross-link from the scores docs.

### Notes

- All read methods are **resilient**: on a network error or non-2xx response they
  log a warning and return `null` (a successful-but-empty list returns a list DTO
  with an empty `data` array — distinct from `null`).
- Array query filters (e.g. `environment`, `traceTags`) are serialised as repeated
  bare keys (`environment=prod&environment=staging`) to match the Langfuse API.
- Reads go through the public REST API only; the package never queries the
  Langfuse database directly.

### Changed

- Bumped the reported Langfuse SDK-protocol version to `2.1.0` (the value sent in
  ingestion metadata for v3 compatibility; unrelated to this package's release version).

## [0.1.0]

- Baseline: ingestion (traces, spans, generations, events, scores), prompt
  management, automatic batching/flushing, and auto-instrumentation for Prism,
  Laravel AI, and Neuron AI. See the [documentation](docs/README.md).
