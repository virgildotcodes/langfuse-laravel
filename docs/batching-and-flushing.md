[Back to documentation](README.md)

# Batching and Flushing

## What gets batched

Spans and scores are batched apart and go to two different endpoints:

| Item | Batched by | Endpoint |
|---|---|---|
| Ended observations (root spans, spans, generations, events) | OpenTelemetry's batch span processor | `POST /api/public/otel/v1/traces` (OTLP/JSON) |
| Scores | the score batcher | `POST /api/public/scores` as JSON arrays of up to 100 scores |

An observation only reaches the span processor when it ends, so nothing is queued for work that is still in flight.

## Auto-flush

`LANGFUSE_FLUSH_AT` (default 10) sets both batch sizes, counted separately:

- **Spans** are exported `LANGFUSE_FLUSH_AT` at a time, as the batch fills. A value below 1 counts as 1, and one above 2048 - the most spans the processor holds - as 2048. A partial batch is exported too, at the next span end once five seconds have passed since its first span ended, so a long-running worker does not hold spans indefinitely. The export runs where that span ends: without `LANGFUSE_QUEUE` the code ending it waits for the HTTP request.
- **Scores** are sent once `LANGFUSE_FLUSH_AT` scores are buffered.

## Units of work

Each request, and each queue job attempt - completed, failed or released for retry - is a unit of work. When one ends (Laravel terminates, or the worker finishes the attempt), Langfuse, for every [project](tracing.md#several-projects) the unit of work used, at once:

1. ends every observation that is still open, each once, most recently opened first across projects, so a request or job that forgot to call `end()` still produces complete data. They end as `WARNING` with the status message `ended by shutdown`; after a failed job attempt, as `ERROR` with `ended by shutdown after a failure`;
2. sends each project's buffered scores, then exports the ended spans of every project in one flush;
3. restores the context active observations replaced, and resets each project's current trace and any prompt not yet linked to a generation, so the next unit of work starts clean.

An observation that throws while being ended is logged as a warning and the others still end; a failed span or score flush is logged and does not stop the others, so one project's failure does not keep another's data from being sent. A shutdown started again from inside one - by an export job that runs inline, say - returns at once.

Only a unit of work that used Langfuse is shut down this way, and only the projects it used. Creating a trace, opening an observation or sending a score marks the application (under Octane, the request's own sandbox) as using that project, the fake marks it the same way and when `Langfuse::fake()` installs it, and the shutdown clears the mark; work after a manual `Langfuse::shutdown()` marks it again. A unit of work that never used Langfuse constructs nothing - no client and no span processor - and a project nothing used builds no client, exporter or API client. If other libraries traced spans through a span processor that already exists, those spans are flushed, and that is all.

The span processor and tracer provider live as long as the worker: every unit of work flushes them, none shuts them down, so the next request or job exports through the same ones.

A job run inline with `dispatchSync()` or on a `sync`-driver connection is part of its caller's unit of work: it neither ends nor flushes the caller's trace.

To flush manually:

```php
Langfuse::flush();
```

To end everything still open and then flush - what those hooks do, and what a long-running CLI command should call at the end of each unit of work:

```php
Langfuse::shutdown();
```

Both act on one project: the [project in use](tracing.md#the-project-in-use), or the one you select. `Langfuse::project('team-eu')->flush()` exports `team-eu`'s ended spans and sends its buffered scores, leaving every other project's buffered. `Langfuse::project('team-eu')->shutdown()` ends the observations `team-eu`'s client opened, flushes `team-eu` and restores the context its own active observations replaced; other projects' observations, and the contexts they made current, stay as they are until they end or the unit of work does. With several projects, a long-running command calls `shutdown()` on each project it used.

## Request size

Langfuse Cloud caps an OTLP request at 5 MB. A synchronous export is split into as many requests as it needs to stay within `LANGFUSE_OTLP_MAX_REQUEST_BYTES` (4 MiB by default) of encoded spans. A single span larger than that is sent on its own; the server decides what to do with it. Base64 blobs in `input`/`output` count against that budget.

Scores go in arrays of at most 100, within the same budget, and an oversized score is sent on its own. Each OTLP request and each score array is sent separately, so one failure does not discard the others.

## Compression

Off by default. Turn it on to gzip the OTLP request body:

```env
LANGFUSE_COMPRESSION=true
```

## Queued batching

By default, batches are sent synchronously during the request. To dispatch them as queued jobs instead:

```env
LANGFUSE_QUEUE=langfuse
```

The SDK then dispatches `SendOtelBatchJob` for the observations and `SendScoresBatchJob` for the scores, onto that queue. Each job carries the name of its [project](configuration.md#several-projects), never its keys: the worker sends it with the keys and base URL that project has in the worker's own config. A job queued before 0.7, with no name, is the default project's. You get persistence, retries, and non-blocking flushes from your existing queue infrastructure. Splitting happens before dispatch, so a queued payload stays bounded: spans and score arrays are split so each job fits `LANGFUSE_QUEUE_MAX_PAYLOAD_BYTES` (900 KiB by default, under the 1 MB some queues such as SQS accept). A job is sized as its serialized form inside the queue's JSON payload plus a 2 KiB allowance for the rest of the envelope. A score or span too large to fit in a job on its own is logged and dropped; the rest of its batch is still queued.

What other payload hooks add to every job - a large [Laravel Context](https://laravel.com/docs/context), say - is not known before dispatch and can still push a payload past the budget. Where the queue exposes the final payload when the job is queued (the database, Redis and SQS drivers do), the package logs a warning for a Langfuse job whose payload is over the budget; it is queued all the same.

Both jobs try three times with a `10, 60, 300` second backoff and only retry what may succeed later:

- A `Retry-After` given in seconds releases the job for that delay, kept between 1 and 300 seconds.
- `429`, `502`, `503`, `504` and transport errors throw, so the worker retries with the backoff.
- On a connection with the `sync` driver the job runs inline and cannot be retried: a retryable failure is logged once as `Langfuse batch dropped: a sync queue cannot retry` and the batch is dropped. Retries need a real queue driver.
- `500`, `400` and friends are logged and dropped - the payload will not become valid.
- A partial success (an OTLP `partialSuccess`, or a scores `207` listing rejected scores) is logged and never retried.

A retried score job resends the same score ids and timestamps, so it overwrites rather than duplicates.

A job whose project the worker's config no longer names is dropped with one warning - `Langfuse OTLP batch dropped: its project is not configured` with `project` and `spans`, or `Langfuse score batch dropped: its project is not configured` with `project` and `scores` - without a request, a retry or a failed job.

## Failure handling

Nothing here throws into your application. A failed flush logs a warning and drops the batch, and the queue is reset either way so a failure cannot pile up.

## Checking if tracing is enabled

```php
if (Langfuse::isEnabled()) {
    // tracing is active
}
```

With `LANGFUSE_ENABLED=false` nothing is built: the package traces through OpenTelemetry's no-op tracer, so handles still work but record nothing, and scores are dropped. `OTEL_SDK_DISABLED=true` turns tracing off the same way, but scores are still sent.

---

Previous: [Middleware](middleware.md) | Next: [Testing](testing.md)
