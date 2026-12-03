[Back to documentation](README.md)

# Configuration

All configuration lives in `config/langfuse.php`. Override anything via environment variables:

| Variable | Default | Description |
|---|---|---|
| `LANGFUSE_PUBLIC_KEY` | `""` | Your Langfuse project public key |
| `LANGFUSE_SECRET_KEY` | `""` | Your Langfuse project secret key |
| `LANGFUSE_BASE_URL` | `https://cloud.langfuse.com` | API base URL (change for self-hosted) |
| `LANGFUSE_ENABLED` | `true` | Set to `false` to disable all tracing |
| `LANGFUSE_FLUSH_AT` | `10` | Completed observations and scores queued before auto-flushing |
| `LANGFUSE_REQUEST_TIMEOUT` | `15` | HTTP timeout in seconds |
| `LANGFUSE_PROMPT_CACHE_TTL` | `60` | Prompt cache TTL in seconds |
| `LANGFUSE_QUEUE` | `null` | Queue name for async batching (e.g. `langfuse`). Dispatches `SendOtelBatchJob` for observations and `SendScoresBatchJob` for scores |
| `LANGFUSE_SERVICE_NAME` | `APP_NAME` | Reported as the OpenTelemetry `service.name` resource attribute |
| `LANGFUSE_COMPRESSION` | `false` | Gzip the OTLP request body |
| `LANGFUSE_RELEASE` | `null` | Default release stamped on traces that do not set one |
| `LANGFUSE_TRACING_ENVIRONMENT` | `null` | Langfuse [environment](https://langfuse.com/docs/observability/features/environments) stamped on every event (e.g. `production`, `staging`) |
| `LANGFUSE_USER_TRACING` | `true` | Fill the trace `userId` from the authenticated user, or from the agent's conversation participant for Laravel AI |
| `LANGFUSE_SESSION_TRACING` | `true` | Fill the trace `sessionId` from the Laravel AI conversation, or from a custom resolver |
| `LANGFUSE_PRISM_ENABLED` | `false` | Auto-trace Prism LLM calls |
| `LANGFUSE_LARAVEL_AI_ENABLED` | `false` | Auto-trace Laravel AI SDK calls |
| `LANGFUSE_NEURON_AI_ENABLED` | `false` | Auto-trace Neuron AI agents |
| `LANGFUSE_SAMPLE_RATE` | `1.0` | Fraction of traces to keep, from `0` to `1` (`tracing.sample_rate`). See [tracing engine settings](#tracing-engine-settings) |

## Publishing the config file

```bash
php artisan vendor:publish --tag=langfuse-config
```

## Environments

Set `LANGFUSE_TRACING_ENVIRONMENT` (the same variable the official Langfuse SDKs use) to organize traces, observations, and scores from different deployments (for example `production`, `staging`, `local`) within a single Langfuse project.

Traces and scores created through the client are stamped with the configured environment unless they set their own. A trace passes its environment down to every span, generation, event and score created from it, so a per-trace override such as `new TraceBody(environment: 'staging')` keeps the whole trace together. This matters because **Langfuse environments are immutable after first ingestion**: it must be set before the observation is exported, so set it when the trace is created rather than on a later update.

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
],
```

`sample_rate` must be a number from `0` to `1`; anything else throws an `InvalidArgumentException` when the config is loaded, because it would otherwise keep or drop every trace without warning. In this development build the value is read and validated but not yet applied: every trace is kept until trace sampling lands in the 0.6.0 tracing engine.

A config file published before this array existed keeps working: a missing `tracing` key, or a missing key inside it, falls back to the default.

## Disabling tracing

Set `LANGFUSE_ENABLED=false`. The SDK swaps in a no-op batcher - observations are still built in memory but nothing is queued and nothing is sent, no code changes needed. Useful for local dev or test environments.

---

Next: [Tracing](tracing.md)
