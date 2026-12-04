[Back to documentation](README.md)

# Troubleshooting

Common issues and solutions when using Laravel Langfuse.

## Langfuse v4 tracing

The package writes observations to the OTLP endpoint
`POST /api/public/otel/v1/traces` and, since 0.5.0, scores to
`POST /api/public/scores`. It no longer uses the deprecated ingestion endpoint.

### Check your keys first

`Langfuse::authCheck()` asks Langfuse (`GET /api/public/projects`) whether the
configured keys belong to a project. Run it from `php artisan tinker`:

```php
VirgilDotCodes\Langfuse\LangfuseFacade::authCheck(); // true: the keys and LANGFUSE_BASE_URL are right
```

It never throws. `false` without a request means Langfuse is disabled
(`LANGFUSE_ENABLED=false`). Otherwise it logs one warning saying why, never the
keys:

```
[2026-12-04] local.WARNING: Langfuse auth check failed {"project":"default","status":401}
```

- `"status":401` or `403` - the keys are wrong, or belong to another region or
  instance than `LANGFUSE_BASE_URL`.
- `"status":3xx` or `404` - `LANGFUSE_BASE_URL` does not point at Langfuse; redirects
  are not followed.
- `"failure":"missing_credentials"` - `LANGFUSE_PUBLIC_KEY` or `LANGFUSE_SECRET_KEY`
  is empty (often a cached config: run `php artisan config:clear`).
- `"failure":"connection"` or `"timeout"` - Langfuse could not be reached within
  `LANGFUSE_REQUEST_TIMEOUT`.
- `"failure":"invalid_response"` - something answered 2xx but did not name a
  project, such as a proxy or a login page.
- `"failure":"error"` - anything else kept the request from an answer.

With [several projects](configuration.md#several-projects), check each one with
`Langfuse::project('team-eu')->authCheck()`; the warning's `project` names the one
that failed.

Every call sends one request, uncached, so use it to diagnose a setup or in a
deploy check, not on every request. `OTEL_SDK_DISABLED` does not affect it.

### Nothing appears in Langfuse

**In v4 an observation is only sent when it ends.** Nothing is queued while the
work is in flight, and an observation that never ends is never exported.

- Call `end()` on the spans, generations and traces you create.
- The application terminate hook ends whatever is still open, so HTTP requests
  and Octane requests are covered without extra code; queue jobs are covered
  the same way after every attempt.
- In a long-running command, call `Langfuse::shutdown()` at the end of each
  unit of work: it ends the open observations of the project in use, flushes that
  project, and resets its current trace. With several projects, call it on each
  project the command used.
- An observation ended by the shutdown hook - the trace's root included - is marked
  `WARNING` with the status message `ended by shutdown` (`ERROR` with
  `ended by shutdown after a failure` after a failed job attempt). Seeing those in
  Langfuse means the code path is missing an explicit `end()`.
- With `LANGFUSE_SAMPLE_RATE` below `1`, a share of traces is dropped on purpose.
- With [your own tracer provider](tracing.md#using-your-own-opentelemetry-provider),
  its sampler decides, and only the package's spans, `gen_ai.*` spans and the scopes
  in `LANGFUSE_EXPORT_SCOPE_PREFIXES` reach Langfuse.
- A span whose [mask](tracing.md#masking-sensitive-data) throws is left out; look for
  `Langfuse mask failed, spans dropped` in the log.
- `OTEL_SDK_DISABLED=true` in the environment turns tracing off.

### Traces show up 10-15 minutes late

Langfuse needs the `x-langfuse-ingestion-version: 4` header to write straight
into the v4 model; without it OpenTelemetry data can be delayed by 10-15
minutes. The package always sends it, so a delay means something stripped the
header in transit - usually a proxy or a WAF between your app and Langfuse.
Check that your egress proxy forwards `x-langfuse-*` headers.

### `Langfuse OTLP partial success`

```
[2026-09-10] local.WARNING: Langfuse OTLP partial success
{"rejectedSpans":2,"errorMessage":"..."}
```

Langfuse accepted the request but rejected some spans. The OTLP spec forbids
retrying a partial success, so the package logs it and moves on. The
`errorMessage` says which spans were rejected and why - usually a malformed
attribute value.

### `Langfuse OTLP export failed`

```
[2026-09-10] local.WARNING: Langfuse OTLP export failed
{"status":400,"retryable":false,"body":"..."}
```

- `400`, `401`, `403`, `404`, `405` are not retried: the payload will not become
  valid. Check credentials for a `401`/`403` and the base URL for a `404`.
- `429`, `502`, `503`, `504` and transport errors are retryable. On the queued
  path the job retries three times with a `10, 60, 300` second backoff, and a
  `Retry-After` given in seconds releases it for that delay, kept between 1 and
  300 seconds.
- `body` holds at most 2 KiB: the start of the response, ending in
  `…[truncated]` when it was cut.

### `Langfuse batch dropped: a sync queue cannot retry`

`LANGFUSE_QUEUE` is set but the queue connection uses the `sync` driver, so the
job ran inline and a retryable failure cannot be retried: the batch is dropped.
Use a real queue driver (database, Redis, SQS) for retries.

### Rate limits

Langfuse Cloud limits ingestion to 1,000 requests per minute on Hobby, 4,000 on
Core and 20,000 on Pro and up. If you hit them, batch more aggressively by
raising `LANGFUSE_FLUSH_AT` and move to the queue with `LANGFUSE_QUEUE`.

The Metrics API v2 is limited separately and much more tightly: 100 requests per
day on Hobby, 100 per hour on Core and 500 per hour on Pro and up.

### Request too large

Langfuse Cloud caps an OTLP request at 5 MB. A synchronous export is split to stay
within `LANGFUSE_OTLP_MAX_REQUEST_BYTES` (4 MiB by default), and a single span larger
than that is sent on its own for the server to judge. With `LANGFUSE_QUEUE` set, a
span too large to fit a job on its own is dropped instead:

```
[2026-09-10] local.WARNING: Langfuse span too large to queue, dropped
{"bytes":1048576,"budget":921600}
```

Base64 blobs in `input`/`output` are the usual cause. The package does not use
the Media API, so upload large payloads elsewhere and reference them.

### `Langfuse queued job payload is over the queue budget`

A Langfuse job was sized to fit `LANGFUSE_QUEUE_MAX_PAYLOAD_BYTES` before dispatch,
but the payload the queue received is larger: other payload hooks - a large
[Laravel Context](https://laravel.com/docs/context), say - added to it. The job is
queued all the same; a queue with a hard limit (SQS accepts 1 MB) may refuse it. Lower
`LANGFUSE_QUEUE_MAX_PAYLOAD_BYTES` to leave room for what the hooks add.

### `Langfuse metadata keys dropped`

A metadata map had more than 64 keys. The first 64 are sent and the rest dropped;
move bulky data into `input`, `output` or a nested value, which is sent as JSON.

### Which Langfuse versions work

| Surface | Requirement |
|---|---|
| Tracing (OTLP) | Cloud, self-hosted v4.59.0+ |
| Scores (write) | Cloud, self-hosted v4.59.0+ |
| Scores (read v3) | Cloud v3 and v4, self-hosted v3+ |
| Observations v2, Metrics v2, Experiments | Langfuse v4 |

The package supports self-hosted v4.59.0 and later, which reads the `user.id` and
`session.id` span attributes and integer attributes sent as strings, as the
OpenTelemetry SDK writes them. Score writes send arrays to `POST /api/public/scores`
(array writes arrived in v4.55.0); a self-hosted v3 server answers them with a `404`.

### Checking for errors

```bash
tail -f storage/logs/laravel.log | grep "Langfuse"
```

## General Issues

### Events not appearing

**Check if tracing is enabled:**
```bash
php artisan tinker
>>> config('langfuse.enabled')
```

**Check credentials:**
```bash
>>> config('langfuse.public_key')
>>> config('langfuse.secret_key')
```

**Force a manual flush:**
```php
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;

// Ends what the project in use left open, then flushes that project
Langfuse::shutdown();
```

### High memory usage

If you're seeing memory issues, reduce the batch size (spans per export and scores
per send):

```env
LANGFUSE_FLUSH_AT=5  # Default is 10
```

Or enable queue-based batching:

```env
LANGFUSE_QUEUE=langfuse
```

### Auto-instrumentation not working

**Laravel AI not tracing:**
```env
LANGFUSE_LARAVEL_AI_ENABLED=true  # Must be explicitly enabled
```

**Prism not tracing:**
```env
LANGFUSE_PRISM_ENABLED=true  # Must be explicitly enabled
```

**Neuron AI not tracing:**
```env
LANGFUSE_NEURON_AI_ENABLED=true
```

### Testing issues

If tests are failing due to Langfuse API calls, use the fake:

```php
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;

Langfuse::fake();

// Your test code...

Langfuse::assertNothingSent();
```

## Getting Help

If you're still experiencing issues:

1. **Enable debug logging** - Set `LOG_LEVEL=debug` in `.env`
2. **Check compatibility** - Verify PHP 8.3+, Laravel 12/13, and a Langfuse version from the table above
3. **Review logs** - Check both Laravel and Langfuse logs
4. **Create an issue** - [GitHub Issues](https://github.com/virgildotcodes/langfuse-laravel/issues) with:
   - Package version (`composer show virgildotcodes/langfuse-laravel`)
   - Langfuse version (cloud or self-hosted version)
   - Error messages from logs
   - Minimal reproduction steps

---

Previous: [Neuron AI Integration](integrations/neuron-ai.md)
