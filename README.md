<p><img src="art/banner.png" alt="Laravel Langfuse" style="border: none; outline: none; box-shadow: none;"></p>

# Laravel Langfuse

[![CI](https://github.com/virgildotcodes/langfuse-laravel/actions/workflows/ci.yml/badge.svg)](https://github.com/virgildotcodes/langfuse-laravel/actions/workflows/ci.yml)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%209-brightgreen.svg?style=flat)](https://phpstan.org/)
[![PHP Version](https://img.shields.io/badge/PHP-8.3%2B-777BB4.svg?style=flat&logo=php)](https://www.php.net/)
[![Laravel](https://img.shields.io/badge/Laravel-12%20|%2013-FF2D20.svg?style=flat&logo=laravel)](https://laravel.com)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](https://opensource.org/licenses/MIT)

[Langfuse](https://langfuse.com) is an open-source observability platform for LLM applications. It gives you a dashboard to trace every LLM call, track token usage and costs, manage prompt versions, and evaluate output quality - all in one place. It's self-hostable or available as a managed cloud service.

This package connects your Laravel app to Langfuse. Send traces, generations, scores, and prompts with a clean, idiomatic API - or let the auto-instrumentation do it for you.

```php
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;

$trace = Langfuse::trace(new TraceBody(name: 'chat-request'));

$generation = $trace->generation(new GenerationBody(
    name: 'chat',
    model: 'gpt-4',
    input: [['role' => 'user', 'content' => 'Hello!']],
));

// After the LLM responds:
$generation->end(
    output: 'Hi there!',
    usage: new Usage(input: 12, output: 85, total: 97),
);

$trace->end(output: 'Hi there!');
```

Observations are batched and flushed automatically. Zero-code auto-instrumentation is available for [Laravel AI](https://laravel.com/docs/ai-sdk), [Prism](https://github.com/prism-php/prism), and [Neuron AI](https://github.com/neuron-core/neuron-ai).

<p><img src="art/langfuse-screenshot.png" alt="Langfuse trace view showing a RAG pipeline with nested spans, token usage, costs, and evaluation scores - all sent from Laravel"></p>

## Features

- **Full observability** - traces, spans, generations, events, and scores with automatic parent-child nesting
- **OpenTelemetry native** - every observation is an OpenTelemetry span: instrumented libraries nest under `Langfuse::observe()`, W3C trace context follows queued jobs and HTTP requests, and one tracer provider can feed both your APM and Langfuse, with content masked on the Langfuse copy only
- **Read & evaluate** - query scores, observations, and metrics, and manage datasets, dataset items and experiments to build evaluation workflows ([read API](docs/querying.md))
- **Prompt management** - fetch, cache, compile, create, and list prompts with stale-while-revalidate caching
- **Auto-instrumentation** - zero-code tracing for Prism, Laravel AI, and Neuron AI
- **Automatic batching** - ended spans and scores sent in batches, with optional async dispatch via Laravel queues and trace sampling
- **Several projects** - send different parts of an application to different Langfuse projects, each with its own keys and base URL
- **Production-ready** - Octane compatible, graceful degradation, auto-end and auto-flush on shutdown, testing fakes

## Installation

Requires PHP 8.3+ and Laravel 12 or 13. Tracing runs on the [OpenTelemetry PHP SDK](https://opentelemetry.io/docs/languages/php/), installed with the package. No PHP extensions beyond the core `hash`, `random_bytes` and `json`; `zlib` is only needed when you turn on `LANGFUSE_COMPRESSION`. The `protobuf` extension is optional, but if it is installed it must be 4.31 or newer (older versions conflict with the OpenTelemetry protobuf package).

**Compatibility (0.7.0).** Traces go over OpenTelemetry (OTLP/JSON), scores to `POST /api/public/scores`, and reads use the v2/v3 APIs:

| Dependency | Supported |
|---|---|
| Langfuse | Langfuse Cloud, or self-hosted **v4.59.0+** (score array writes need v4.55.0+; the `billable-units` metrics view needs v4.90.0+) |
| PHP | 8.3, 8.4, 8.5 |
| Laravel | 12.x, 13.x |
| laravel/ai (optional) | ^1.0 |
| neuron-core/neuron-ai (optional) | ^4.0 |
| prism-php/prism (optional) | 0.100 - 0.103 |
| OpenTelemetry (installed with the package) | `open-telemetry/api` ^1.13, `open-telemetry/context` ^1.4, `open-telemetry/sdk` ^1.18, `open-telemetry/exporter-otlp` ^1.6 |

Installing needs no extra Composer plugins to be allowed. Composer may ask whether to allow `php-http/discovery` and `tbachert/spi`, plugins the OpenTelemetry packages depend on; both are optional, and declining them changes nothing for this package.

```bash
composer require virgildotcodes/langfuse-laravel
```

Add your Langfuse credentials to `.env`:

```env
LANGFUSE_PUBLIC_KEY=pk-lf-...
LANGFUSE_SECRET_KEY=sk-lf-...
```

Check them, from `php artisan tinker` say:

```php
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;

Langfuse::authCheck(); // true when Langfuse accepts the keys
```

It never throws: `false` comes with a `Langfuse auth check failed` warning in the log saying why - the status Langfuse answered, or a `failure` of `missing_credentials`, `connection`, `timeout`, `invalid_response` or `error` - never the keys. It sends a request every time, so keep it out of your request path.

Already running OpenTelemetry? Add `Langfuse::spanProcessor()` to your own tracer provider and hand it over with `Langfuse::useTracerProvider($provider)` - see [Using your own OpenTelemetry provider](docs/tracing.md#using-your-own-opentelemetry-provider).

Upgrading from 0.6? See [Upgrading to 0.7](docs/upgrade-to-0.7.md). From 0.5? See [Upgrading to 0.6](docs/upgrade-to-0.6.md) first.

Optionally publish the configuration file:

```bash
php artisan vendor:publish --tag=langfuse-config
```

### Several projects

The keys above are the `default` project. Add further Langfuse projects to the `projects` array of the published `config/langfuse.php`:

```php
'projects' => [
    'team-eu' => [
        'public_key' => env('LANGFUSE_TEAM_EU_PUBLIC_KEY', ''),
        'secret_key' => env('LANGFUSE_TEAM_EU_SECRET_KEY', ''),
        'base_url' => env('LANGFUSE_TEAM_EU_BASE_URL', 'https://cloud.langfuse.com'),
    ],
],
```

`Langfuse::project('team-eu')` is that project's client. Inside its `observe()`, facade calls that name no project, the integrations and other libraries' spans record into `team-eu` too, as do the jobs queued there:

```php
Langfuse::project('team-eu')->authCheck();

Langfuse::project('team-eu')->observe('answer', fn() => $agent->run($question));
```

Everything else goes to the default project. See [Several projects](docs/tracing.md#several-projects).

## Examples

Working example projects for each integration, maintained upstream for axyr/laravel-langfuse (they use its `Axyr\Langfuse` namespace and package name; replace those with `VirgilDotCodes\Langfuse` and `virgildotcodes/langfuse-laravel`):

- [Laravel AI + Langfuse](https://github.com/axyr/laravel-langfuse-ai-examples) - agents, tools, streaming, and scoring with the official Laravel AI SDK
- [Prism + Langfuse](https://github.com/axyr/laravel-langfuse-prism-examples) - text, structured output, and streaming with Prism
- [Neuron AI + Langfuse](https://github.com/axyr/laravel-langfuse-neuron-ai-examples) - agent workflows with Neuron AI

## Documentation

Full documentation in the [`docs/`](docs/README.md) directory:

- [Configuration](docs/configuration.md) - env vars, config publishing, several projects
- [Tracing](docs/tracing.md) - traces, active observations, propagated attributes, your own OpenTelemetry provider, masking
- [Generations](docs/generations.md) - LLM generation tracking, usage and cost
- [Spans and Events](docs/spans-and-events.md) - non-LLM work, event logging
- [Scores](docs/scores.md) - numeric, boolean, categorical, text and correction scores
- [Prompt Management](docs/prompt-management.md) - fetch, cache, compile, create
- [Querying (read API)](docs/querying.md) - read scores/observations, metrics, and the experiment workflow
- [Integrations](docs/integrations/prism.md) - Prism, Laravel AI, Neuron AI
- [Middleware](docs/middleware.md) - request trace context
- [Batching and Flushing](docs/batching-and-flushing.md) - flush control, queued dispatch
- [Testing](docs/testing.md) - fakes and assertions
- [Architecture](docs/architecture.md) - system diagram, Octane compatibility
- [Troubleshooting](docs/troubleshooting.md) - Langfuse v4 tracing, common issues
- [Upgrading to 0.4](docs/upgrade-to-0.4.md) - what changed for Langfuse v4 and what you need to do
- [Upgrading to 0.6](docs/upgrade-to-0.6.md) - the OpenTelemetry SDK tracing engine and what you need to do
- [Upgrading to 0.7](docs/upgrade-to-0.7.md) - several Langfuse projects, `authCheck()`, and the rollout order for queued jobs

See the [Changelog](CHANGELOG.md) for release history.

## Contributing

Contributions welcome. Open an issue first to discuss what you'd like to change.

```bash
composer test         # Run tests
composer format       # Fix code style
composer quality      # Style check, PHPStan, PHPMD and tests
```

## License

MIT. See [LICENSE](LICENSE).

## Author

Originally built by [Martijn van Nieuwenhoven](https://martijnvannieuwenhoven.com) as [axyr/laravel-langfuse](https://github.com/axyr/laravel-langfuse). This package is a fork maintained by Virgil.
