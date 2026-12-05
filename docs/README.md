# Documentation

Laravel Langfuse SDK - full reference.

For installation and quick start, see the [main README](../README.md).

## Contents

- [Configuration](configuration.md) - environment variables, config publishing, several projects, disabling tracing
- [Tracing](tracing.md) - traces, IDs, active observations, propagated attributes, W3C context, your own OpenTelemetry provider, several projects, masking
- [Generations](generations.md) - LLM generation tracking, usage and cost, error tracking
- [Spans and Events](spans-and-events.md) - spans for non-LLM work, lightweight event logging
- [Scores](scores.md) - numeric, boolean, categorical, text and correction quality scores
- [Prompt Management](prompt-management.md) - fetch, cache, compile, create, and list prompts
- [Querying (read API)](querying.md) - read scores/observations, the metrics/query API, and the datasets → experiments → experiment-items evaluation workflow
- **Integrations**
  - [Prism](integrations/prism.md) - auto-instrumentation for Prism LLM calls
  - [Laravel AI](integrations/laravel-ai.md) - auto-instrumentation for the Laravel AI SDK
  - [Neuron AI](integrations/neuron-ai.md) - event-listener tracing for Neuron AI 4 agents and workflows
- [Middleware](middleware.md) - request middleware for automatic trace context
- [Batching and Flushing](batching-and-flushing.md) - auto-flush, manual flush, queued dispatch
- [Testing](testing.md) - fakes, assertions, disabling tracing in tests
- [Architecture](architecture.md) - system diagram, Octane compatibility
- [Troubleshooting](troubleshooting.md) - Langfuse v4 tracing, common issues, debugging
- [Upgrading to 0.4](upgrade-to-0.4.md) - what changed for Langfuse v4 and what you need to do
- [Upgrading to 0.6](upgrade-to-0.6.md) - the OpenTelemetry SDK tracing engine: dependencies, IDs, batching, sampling and the fake
- [Upgrading to 0.7](upgrade-to-0.7.md) - several Langfuse projects, `authCheck()`, queued-job compatibility and rollout order
