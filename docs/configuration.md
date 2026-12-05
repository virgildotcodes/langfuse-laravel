[Back to documentation](README.md)

# Configuration

All configuration lives in `config/langfuse.php`. Override anything via environment variables:

| Variable | Default | Description |
|---|---|---|
| `LANGFUSE_PUBLIC_KEY` | `""` | Your Langfuse project public key |
| `LANGFUSE_SECRET_KEY` | `""` | Your Langfuse project secret key |
| `LANGFUSE_BASE_URL` | `https://cloud.langfuse.com` | API base URL (change for self-hosted) |
| `LANGFUSE_ENABLED` | `true` | Set to `false` to disable all tracing |
| `LANGFUSE_FLUSH_AT` | `10` | Spans per export, and scores buffered before they are sent, counted separately. See [auto-flush](batching-and-flushing.md#auto-flush) |
| `LANGFUSE_REQUEST_TIMEOUT` | `15` | HTTP timeout in seconds |
| `LANGFUSE_PROMPT_CACHE_TTL` | `60` | Prompt cache TTL in seconds |
| `LANGFUSE_QUEUE` | `null` | Queue name for async batching (e.g. `langfuse`). Dispatches `SendOtelBatchJob` for observations and `SendScoresBatchJob` for scores |
| `LANGFUSE_SERVICE_NAME` | `APP_NAME` | Reported as the OpenTelemetry `service.name` resource attribute |
| `LANGFUSE_COMPRESSION` | `false` | Gzip the OTLP request body |
| `LANGFUSE_RELEASE` | `null` | Default release stamped on traces that do not set one, and on spans sent to Langfuse without one |
| `LANGFUSE_TRACING_ENVIRONMENT` | `null` | Langfuse [environment](https://langfuse.com/docs/observability/features/environments) stamped on every event (e.g. `production`, `staging`) |
| `LANGFUSE_USER_TRACING` | `true` | Fill the trace `userId` from the authenticated user, or from the agent's conversation participant for Laravel AI |
| `LANGFUSE_SESSION_TRACING` | `true` | Fill the trace `sessionId` from the Laravel AI conversation, or from a custom resolver |
| `LANGFUSE_PRISM_ENABLED` | `false` | Auto-trace Prism LLM calls |
| `LANGFUSE_LARAVEL_AI_ENABLED` | `false` | Auto-trace Laravel AI SDK calls |
| `LANGFUSE_NEURON_AI_ENABLED` | `false` | Auto-trace Neuron AI agents |
| `LANGFUSE_SAMPLE_RATE` | `1.0` | Fraction of traces to keep, from `0` to `1` (`tracing.sample_rate`). See [tracing engine settings](#tracing-engine-settings) |
| `LANGFUSE_OTLP_MAX_REQUEST_BYTES` | `4194304` (4 MiB) | Largest span or score request body sent at once without a queue (`tracing.max_request_bytes`). See [tracing engine settings](#tracing-engine-settings) |
| `LANGFUSE_EXPORT_SCOPE_PREFIXES` | empty | Comma-separated instrumentation scopes whose spans are exported besides the package's own and `gen_ai.*` spans (`tracing.export_scope_prefixes`). See [tracing engine settings](#tracing-engine-settings) |
| `LANGFUSE_QUEUE_MAX_PAYLOAD_BYTES` | `921600` (900 KiB) | Budget for one queued span or score job's payload (`queue_max_payload_bytes`). See [queued batching](batching-and-flushing.md#queued-batching) |

## Publishing the config file

```bash
php artisan vendor:publish --tag=langfuse-config
```

## Environments

Set `LANGFUSE_TRACING_ENVIRONMENT` (the same variable the official Langfuse SDKs use) to organize traces, observations, and scores from different deployments (for example `production`, `staging`, `local`) within a single Langfuse project.

Traces and scores created through the client are stamped with the configured environment unless they set their own. A trace passes its environment down to every span, generation, event and score created from it, so a per-trace override such as `new TraceBody(environment: 'staging')` keeps the whole trace together. This matters because **Langfuse environments are immutable after first ingestion**: it must be set before the observation is exported, so set it when the trace is created rather than on a later update.

Spans sent to Langfuse without their own `langfuse.environment` - those of another OpenTelemetry library, say - get the configured environment on the way out, and `LANGFUSE_RELEASE` works the same way for `langfuse.release`. Only the copy sent to Langfuse carries them; see [masking sensitive data](tracing.md#masking-sensitive-data).

Must match `^(?!langfuse)[a-z0-9-_]+$` (max 40 chars). Malformed values throw an `InvalidArgumentException` when the config is loaded, because Langfuse would otherwise reject every event. When unset, Langfuse assigns `default`.

## Users and sessions

Langfuse groups traces by `userId` in the Users view and by `sessionId` in the Sessions view. Every trace created through the client gets both filled in when it does not set them itself:

- **`userId`** defaults to the user already authenticated on the default guard. The guard is only read, never asked to authenticate, so tracing never triggers a remember-me login or a token lookup. In queue workers and commands there is usually no authenticated user, so nothing is set. The [Laravel AI integration](integrations/laravel-ai.md#users-and-sessions) additionally uses the agent's conversation participant, which does work in queued agent runs.
- **`sessionId`** has no framework-wide default. The Laravel AI integration uses the conversation id. For anything else, bind a resolver.

Both are on by default and can be switched off with `LANGFUSE_USER_TRACING=false` and `LANGFUSE_SESSION_TRACING=false`. Explicit values on a `TraceBody` always win.

To change where the defaults come from, bind your own `TraceContextResolverInterface`:

```php
use VirgilDotCodes\Langfuse\Contracts\TraceContextResolverInterface;

$this->app->singleton(TraceContextResolverInterface::class, fn() => new class () implements TraceContextResolverInterface {
    public function resolveUserId(): ?string
    {
        return auth()->id() !== null ? 'tenant-' . tenant()->id . ':' . auth()->id() : null;
    }

    public function resolveSessionId(): ?string
    {
        return request()->route('ticket')?->id;
    }
});
```

Resolver exceptions are logged as warnings and never interrupt the code being traced.

## Tracing engine settings

Settings of the OpenTelemetry tracing engine sit in a nested `tracing` array of `config/langfuse.php`:

```php
'tracing' => [
    'sample_rate' => env('LANGFUSE_SAMPLE_RATE', 1.0),
    'max_request_bytes' => env('LANGFUSE_OTLP_MAX_REQUEST_BYTES', 4 * 1024 * 1024),
    'export_scope_prefixes' => env('LANGFUSE_EXPORT_SCOPE_PREFIXES', ''),
],
```

`sample_rate` must be a number from `0` to `1`; anything else throws an `InvalidArgumentException` when the config is loaded, because it would otherwise keep or drop every trace without warning. The package-owned tracer provider keeps or drops each trace by its trace id at this rate, so all spans of a trace share the decision. It decides every trace entering the application, including one continued from an incoming request: an upstream "not sampled" flag never drops a Langfuse trace and an upstream "sampled" flag never bypasses the rate, so `1` keeps everything. The rate applies to the package-owned provider only; when you [use your own provider](tracing.md#using-your-own-opentelemetry-provider) its sampler decides. The PHP and Python OpenTelemetry SDKs pick different trace ids at the same fractional rate, so a trace shared with a Python service is not guaranteed the same decision on both sides.

`export_scope_prefixes` lists the instrumentation scopes, besides the package's own, whose spans are sent to Langfuse, as a comma-separated string or an array. A prefix matches its own scope and the scopes nested under it (`acme.llm` matches `acme.llm` and `acme.llm.openai`, not `acme.llmx`). Spans with any `gen_ai.*` attribute are always sent; every other span stays out of Langfuse while your other processors still receive it. See [which spans reach Langfuse](tracing.md#which-spans-reach-langfuse).

`max_request_bytes` bounds each request body sent to Langfuse synchronously, spans and scores alike: a batch over it is split into several requests, and a single span or score larger than it is sent on its own for the server to judge. Langfuse Cloud refuses OTLP requests over 5 MB; raise or lower the budget for a self-hosted server or a proxy with a different limit. With `LANGFUSE_QUEUE` set, the body a queued job sends is bounded by `queue_max_payload_bytes` instead, not by this budget, so keep `queue_max_payload_bytes` at or below your proxy's request limit too: a request refused as too large is dropped, not retried. It must be a positive whole number of bytes, like `queue_max_payload_bytes` at the top level of the file; anything else throws an `InvalidArgumentException` when the config is loaded.

A config file published before this array existed keeps working: a missing `tracing` key, or a missing key inside it, falls back to the default.

## Several projects

The top-level `public_key`, `secret_key` and `base_url` are the `default` project. Further Langfuse projects go in the `projects` array of `config/langfuse.php`, keyed by name:

```php
'projects' => [
    'team-eu' => [
        'public_key' => env('LANGFUSE_TEAM_EU_PUBLIC_KEY', ''),
        'secret_key' => env('LANGFUSE_TEAM_EU_SECRET_KEY', ''),
        'base_url' => env('LANGFUSE_TEAM_EU_BASE_URL', 'https://cloud.langfuse.com'),
    ],
],
```

- A name may contain letters, digits, hyphens and underscores, and is used exactly as written (`0` and `01` are different projects). `default` is reserved.
- Each entry needs all three keys. `base_url` is required and never taken from the top level; surrounding whitespace and a trailing slash are removed. The keys may be empty, as at the top level, so an environment without them still boots; such a project fails `authCheck()`, and Langfuse rejects what it sends with a `401`, which is logged.
- The package reads no environment variables for a named project itself: the entry's `env()` calls do. `LANGFUSE_<NAME>_PUBLIC_KEY`, `LANGFUSE_<NAME>_SECRET_KEY` and `LANGFUSE_<NAME>_BASE_URL`, with the name upper-cased and hyphens turned into underscores, is the convention the published config's example follows.
- Each project has its own keys and base URL only. Every other setting applies to all projects: `enabled`, `queue`, `flush_at`, `request_timeout`, `prompt_cache_ttl`, `environment`, `release`, `service_name`, `compression`, `user_tracing`, `session_tracing`, `queue_max_payload_bytes`, `tracing.*`, the integration switches and `Langfuse::mask()`.

A malformed entry throws an `InvalidArgumentException` when the config is loaded. A config file without a `projects` key has only the `default` project, and behaves as it did before 0.7.

The name is the project's identity inside the application: queued jobs carry it, never the keys, and the worker looks the keys up in its own config when it runs the job. See [Upgrading to 0.7](upgrade-to-0.7.md#2-queued-jobs-and-rollout) before pointing an existing name at a different Langfuse project.

Calls that name no project go to the default project, or to the project whose work they run in; `Langfuse::project('team-eu')` selects one explicitly. See [Several projects](tracing.md#several-projects) for how traces, spans and scores are routed, and check each project's keys with `Langfuse::project('team-eu')->authCheck()`.

## Disabling tracing

Set `LANGFUSE_ENABLED=false`. Nothing is built: the package traces through OpenTelemetry's no-op tracer, so handles still work but record nothing, scores are dropped, and `Langfuse::spanProcessor()` returns OpenTelemetry's no-op processor, so a provider of your own that includes it keeps working. No code changes needed. Useful for local dev or test environments.

OpenTelemetry's own `OTEL_SDK_DISABLED=true` turns tracing off the same way, but leaves scores, prompts and the read API working.

---

Next: [Tracing](tracing.md)
