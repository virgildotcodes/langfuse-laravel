[Back to documentation](README.md)

# Upgrading to 0.6

0.6.0 replaces the package's hand-rolled OTLP engine with the
[OpenTelemetry PHP SDK](https://opentelemetry.io/docs/languages/php/). Every trace,
span, generation and event is now a real OpenTelemetry span: it nests under the
spans of other instrumentation, can share a tracer provider with your APM, and
carries W3C trace context into queued jobs and across HTTP requests. Scores, prompts
and the read API are unchanged.

Most applications upgrade without code changes. Read sections 4 to 6 if you
construct body DTOs positionally, pass your own observation ids, update a trace after
its children started, or tuned `LANGFUSE_FLUSH_AT`; section 12 if your tests use
`Langfuse::fake()` beyond its assertions.

## 1. Dependencies

The package now requires `open-telemetry/api` ^1.13, `open-telemetry/context` ^1.4,
`open-telemetry/sdk` ^1.18 and `open-telemetry/exporter-otlp` ^1.6, installed with it.

- **Composer plugins.** Composer may ask whether to allow `php-http/discovery` and
  `tbachert/spi`, plugins the OpenTelemetry packages depend on. Both are optional:
  declining them changes nothing for this package, which wires the SDK itself.
- **`ext-protobuf`.** Not needed. If it is installed it must be 4.31 or newer: the
  OpenTelemetry protobuf package conflicts with older versions, so Composer refuses
  to install alongside them.
- **No `ext-bcmath`.** The package encodes and reads OTLP as JSON, so the pure-PHP
  protobuf path that would need bcmath is never used.
- Langfuse itself: Cloud, or self-hosted **v4.59.0+**, as for 0.5.0.

## 2. Queued jobs from 0.5.0

Upgrade with jobs still on the queue: they drain. A `SendOtelBatchJob` queued by
0.5.0 carries its OTLP request as an array, which the 0.6.0 job encodes and sends
when it runs; `SendScoresBatchJob` is unchanged. There is no need to empty the queue
first, and no need to keep a 0.5.0 worker running.

New span jobs carry the request body as the encoded JSON string, which a 0.5.0 worker
cannot read: its job declares the payload as an `array`, so unserializing a 0.6.0 span
job fails and the job fails with it. When producers and workers share a queue and are
deployed one after the other, upgrade and restart the queue workers before the code
that queues spans, or together with it, or, for the length of the rollout, point
`LANGFUSE_QUEUE` at a separate queue that only upgraded workers process. To roll back to 0.5.0, let the
workers drain the span jobs 0.6.0 queued first.

Span and score jobs
are sized against the new `LANGFUSE_QUEUE_MAX_PAYLOAD_BYTES` (900 KiB by default, the
budget 0.5.0 applied to score jobs); a span too large to queue on its own is dropped
with a warning. That size is an estimate made before dispatch: what other queue payload hooks add - a large
[Laravel Context](https://laravel.com/docs/context), say - is not known then and can
still push a payload past the budget. Where the queue exposes the final payload (the
database, Redis and SQS drivers), a Langfuse job over the budget is logged as
`Langfuse queued job payload is over the queue budget`; it is queued all the same.

## 3. What Langfuse receives

- **User and session keys.** Spans carry the user and session as `user.id` and
  `session.id`, the OpenTelemetry keys Langfuse reads, instead of
  `langfuse.user.id` and `langfuse.session.id`. Nothing changes in the Langfuse UI.
- **Integer attributes** are written the way the OpenTelemetry SDK writes them,
  as strings: `{"intValue": "7"}` rather than `{"intValue": 7}`. Langfuse v4.59.0
  and later read both; it only matters if you inspect request bodies yourself (for
  example through `$fake->exported()`).
- **Metadata is capped at 64 keys per map** (trace, observation, experiment and
  experiment item metadata, each). Excess keys are dropped and one
  `Langfuse metadata keys dropped` warning is logged per span. Top-level values keep
  their scalar type; nested values are sent as JSON strings, as before.
- **Environment and release** from `LANGFUSE_TRACING_ENVIRONMENT` and
  `LANGFUSE_RELEASE` are added to the copy of each span sent to Langfuse, only where
  the span has none: a value on the trace or observation, or set by another
  library, wins.
- **A trace's root** now carries its level and status: `Langfuse::shutdown()` ends a
  root left open as a `WARNING` (`ERROR` after a failed job attempt), and experiment
  item attributes are on every span of an item's trace, not just the root.
- **OTLP partial success** responses whose `rejectedSpans` is a string are read
  correctly.

## 4. IDs

Observation ids are assigned by OpenTelemetry. **You can no longer choose them**:

- `SpanBody`, `GenerationBody` and `EventBody` lost their `id`, `traceId` and
  `parentObservationId` constructor arguments, and `withContext()` and
  `withTraceId()` are gone. Parents come from the handle you create the observation
  on. **Positional construction shifts**: the first argument of each is now `name`
  (`new SpanBody(null, null, 'retrieve')` becomes `new SpanBody('retrieve')`), and the
  arguments after `statusMessage` move up one place where `parentObservationId` was.
  Use named arguments.
- `IdGenerator::spanId()`, `spanIdFromSeed()` and `normalizeObservationId()` are
  removed.
- `getTraceId()` on a span or generation handle returns a `string`, never `null`.

Trace ids you choose still work, with one change:

- `TraceBody::$id` is now `?string`. `null` or `''` means no id was asked for, and the
  property stays `null` through every copy; the trace then takes the id of the span
  it nests under, or a new one. `$trace->getId()` always returns the real id.
- An id of 32 hex characters is kept (lowercased), a UUID loses its dashes, and
  anything else is hashed as a seed (the first 16 bytes of its SHA-256). **An all-zero
  id is now hashed too**: 0.5.0 kept it, but OpenTelemetry treats an all-zero id as
  invalid and would replace it with a random one.
- A trace with an id you chose starts that trace even inside an active span, instead
  of nesting under the span.
- New `Langfuse::createTraceId(?string $seed = null)` returns a random trace id, or
  the one a seed hashes to, so you can know a trace's id before it starts.

Scores: `ScoreBody::$traceId` is normalised the same way, so a score written against
`'order-42'` lands on the trace created from `'order-42'`. **`observationId` is sent
exactly as given**, no longer normalised: use the 16 hex id `getId()` returns, or
score through the handle (`$span->score()`, `$generation->score()`). A free-form id
such as `'gen-1'` matches no observation and may fail to link server-side.

## 5. Trace attributes set late

0.5.0 copied a trace's user, session, tags, metadata and the rest onto every span
when the batch was serialised, so a `$trace->update()` reached children that had
already ended. In 0.6.0 each span is a real OpenTelemetry span, which cannot change
once it ends: the trace's fields go on its root and on each child **as the child
starts**.

- `$trace->update()` reaches the root and the children started after it. Children
  that already started keep the values they started with, except that `update()` on
  an open span or generation also refreshes its user and session from the trace.
- Set what you filter on - user, session, tags, metadata, environment - when the
  trace is created.
- `Langfuse::propagateAttributes()` puts trace-level values on every span started
  inside its callback, including other libraries' spans.

Updates and a second `end()` after an observation ended are still ignored with a
warning.

## 6. Batching and flushing

`LANGFUSE_FLUSH_AT` used to count ended observations and scores together. In 0.6.0
spans and scores are batched apart, each against the same number:

- **Spans** are exported by OpenTelemetry's batch span processor: `LANGFUSE_FLUSH_AT`
  spans per export. A value below 1 counts as 1 and one above 2048 as 2048, the
  processor's queue size. A partial batch is also exported at the next span end once
  five seconds have passed since its first span ended, and at every flush.
- **Scores** are sent when `LANGFUSE_FLUSH_AT` scores are buffered.

Every request and every queue job attempt still ends with a shutdown that ends what is
open and flushes both.

## 7. New configuration

| Variable | Default | |
|---|---|---|
| `LANGFUSE_SAMPLE_RATE` | `1.0` | fraction of traces kept - see [section 8](#8-sampling) |
| `LANGFUSE_EXPORT_SCOPE_PREFIXES` | empty | extra instrumentation scopes sent to Langfuse from your own provider - see [section 9](#9-opentelemetry-integration) |
| `LANGFUSE_OTLP_MAX_REQUEST_BYTES` | 4 MiB | largest span or score request body sent at once without a queue; a larger batch is split. Queued jobs are bounded by `LANGFUSE_QUEUE_MAX_PAYLOAD_BYTES` instead, so keep that at or below a proxy's request limit |
| `LANGFUSE_QUEUE_MAX_PAYLOAD_BYTES` | 900 KiB | budget for one queued span or score job - see [section 2](#2-queued-jobs-from-050) |

The first three sit in a nested `tracing` array of `config/langfuse.php`. A config file
published for 0.5.0 keeps working: missing keys fall back to their defaults. See
[Configuration](configuration.md).

## 8. Sampling

New `LANGFUSE_SAMPLE_RATE` (default `1.0`) keeps that fraction of traces, decided by
trace id so every span of a trace shares the decision:

- It decides every trace entering the application. An upstream "not sampled" flag -
  on an incoming `traceparent` or a queued job - never drops a Langfuse trace, and an
  upstream "sampled" flag never bypasses the rate. At `1` everything is kept.
- A trace with an id you chose obeys the rate too, by that id.
- The PHP and Python OpenTelemetry SDKs pick different trace ids at the same
  fractional rate, so a trace shared with a Python service is not guaranteed the same
  decision on both sides.
- It applies to the package-owned tracer provider only; with your own provider (next
  section) its sampler decides.

## 9. OpenTelemetry integration

By default the package traces through a tracer provider of its own, **held in the
container**. It never registers a global OpenTelemetry provider, so spans other
libraries create through `Globals` do not reach Langfuse in this mode.

An application that already runs OpenTelemetry adds the Langfuse span processor to
its own provider and hands that provider over, so one provider feeds both your APM
and Langfuse:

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

Your provider then decides sampling and span limits, and its shutdown stays yours to
register. Langfuse receives only the package's own spans, spans with a `gen_ai.*`
attribute, and spans of the instrumentation scopes listed in the new
`LANGFUSE_EXPORT_SCOPE_PREFIXES`; your other processors receive everything. That
default is narrower than the official Python and JS SDKs, whose built-in list of
LLM instrumentation scopes names Python and JavaScript libraries: a PHP library that
sets no `gen_ai.*` attribute needs its scope listed. See
[Using your own OpenTelemetry provider](tracing.md#using-your-own-opentelemetry-provider).

**Masking.** New `Langfuse::mask(?callable $mask)` changes span content on the copy
sent to Langfuse: observation and trace input and output, every `langfuse.*` metadata
value, and OpenTelemetry GenAI content (`gen_ai.input.messages`,
`gen_ai.output.messages`, `gen_ai.system_instructions`, `gen_ai.prompt*`,
`gen_ai.completion*`, `gen_ai.tool.call.arguments`, `gen_ai.tool.call.result` and the
attributes of `gen_ai.*` span events). A span whose mask throws is left out of the
Langfuse export rather than sent unmasked. Your other exporters see spans unmasked.
See [Masking sensitive data](tracing.md#masking-sensitive-data).

`Langfuse::spanProcessor()`, `useTracerProvider()` and `mask()` belong to the worker's
tracing engine, not the client, so `Langfuse::fake()` leaves them in place.

## 10. New tracing API and changed behaviour

New:

- `Langfuse::observe()`, `startActiveObservation()` and `currentObservation()` run
  code inside an observation that is the active OpenTelemetry span, so spans any
  library starts inside nest under it. With nothing active, a top-level `observe()`
  starts a trace of the same name and the observation is that trace's child. Handles
  from `Langfuse::trace()` and `$trace->span()` are still never made active. See
  [Active observations](tracing.md#active-observations).
- `Langfuse::propagateAttributes()` - see [section 5](#5-trace-attributes-set-late).
- Queued jobs carry the W3C trace context of the code that queued them, and
  `Http::withLangfuseTracing()` sends it with outgoing requests.
  `LangfuseMiddleware` continues the trace of an incoming `traceparent`.
- `$span->score()` and `$generation->score()` score an observation directly;
  `$span->update()` and `$generation->update()` set fields on an open one; a
  generation can open child spans and generations.
- `LangfuseTrace::end()` takes `statusMessage` and `level`.

Changed:

- **`shutdown(bool $failed = false)`** on the client, the fake and the facade, and
  `EndsOnShutdownInterface::endOnShutdown(bool $failed = false)`. After a failed job
  attempt what is left open ends as an `ERROR` with the status message
  `ended by shutdown after a failure`; otherwise as a `WARNING`, `ended by shutdown`.
  Implement the new argument if you implement either interface.
- **Requests that throw.** `LangfuseMiddleware` ends the request's root as an `ERROR`
  when the route throws through it. Through the full HTTP kernel, though, Laravel
  renders the exception into a response before the middleware sees it, so a request
  that ends in a `500` ends its root normally, with `{"status": 500}` as its output.
- **Disabled tracing builds nothing.** With `LANGFUSE_ENABLED=false` the package
  traces through OpenTelemetry's no-op tracer and drops scores; with
  `OTEL_SDK_DISABLED=true`, tracing is off the same way but scores are still sent.
- **Swoole coroutines are not supported.** OpenTelemetry keeps one active context
  per process, so requests that run concurrently as coroutines in one worker would
  share it. Octane with RoadRunner, FrankenPHP, or Swoole without coroutines works.

## 11. Removed and renamed API

| 0.5.0 | 0.6.0 |
|---|---|
| `EventBatcherInterface`, `AbstractEventBatcher`, `EventBatcher`, `QueuedEventBatcher`, `NullEventBatcher` | `ScoreBatcherInterface`, `AbstractScoreBatcher`, `ScoreBatcher`, `QueuedScoreBatcher`, `NullScoreBatcher` - scores only |
| `EventBatcherInterface::enqueue(CompletedObservation)` | gone: spans go through the OpenTelemetry span processor |
| `Tracing\CompletedObservation` | `Testing\RecordedObservation`, the fake's read model of an ended span |
| `Testing\RecordingEventBatcher` | `Testing\RecordingScoreBatcher`, scores only |
| `LangfuseFake::recorder()` | `observations()`, `scores()` and `exported()` on the fake |
| `OtelTraceApiClientInterface::export()`, `exportRaw()` | `send(string $json, int $spanCount)` |
| `Tracing\TraceContext`, `LangfuseTrace::getContext()` | gone |
| `Otlp\*`, `Dto\Otlp\*` (the hand-rolled encoder) | `Tracing\OtlpJsonEncoder` over the SDK's own encoding (internal) |
| `IdGenerator::spanId()`, `spanIdFromSeed()`, `normalizeObservationId()` | gone - observation ids come from OpenTelemetry |
| `SpanBody`/`GenerationBody`/`EventBody` `id`, `traceId`, `parentObservationId`, `withContext()`, `withTraceId()` | gone - see [section 4](#4-ids) |

## 12. Test suites

`Langfuse::fake()` keeps every assertion. It now traces through its own in-memory
OpenTelemetry setup - the same provider, attribute mapping and span processor as the
real client - so what it records is exactly what would be sent:

- `recorder()` is gone.
- `observations()` returns `RecordedObservation[]` (it returned
  `CompletedObservation[]`): a read model of each ended span with `name()`, `type()`,
  `level()`, `statusMessage()`, `isRoot()`, `traceId()`, `spanId()`,
  `parentSpanId()`, `attributes()`, `attribute()`, `input()`, `output()` and
  `metadata()`. Predicates given to `assertObservationHas()` receive one.
- `scores()` returns the `ScoreBody[]` enqueued; `exported()` the decoded OTLP
  request bodies, masked by the application's `Langfuse::mask()` (or `$fake->mask()`).
- What the fake recorded survives `Langfuse::shutdown()`, which ends what is still
  open as the real client does.

```php
use VirgilDotCodes\Langfuse\Testing\RecordedObservation;

$fake->assertObservationHas('chat', fn(RecordedObservation $observation): bool =>
    $observation->attribute('langfuse.observation.model.name') === 'gpt-4'
    && $observation->attribute('user.id') === 'user-1');
```

See [Testing](testing.md).

## 13. Verifying the upgrade

After deploying, check one real trace in the Langfuse UI:

1. The root, the generations and the child spans appear with the right nesting and
   times, and spans other libraries started inside `Langfuse::observe()` nest under it.
2. User, session, tags and metadata are on the observations you filter by.
3. Scores written through a handle, or with `traceId` plus the 16 hex id `getId()`
   returned, show up under that observation.
4. With your own provider, your APM still receives every span and Langfuse only the
   ones meant for it.

---

Previous: [Upgrading to 0.4](upgrade-to-0.4.md) | Next: [Upgrading to 0.7](upgrade-to-0.7.md)
