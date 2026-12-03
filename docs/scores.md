[Back to documentation](README.md)

# Scores

Attach quality metrics to traces, observations, sessions or experiments. Data types: `NUMERIC`, `BOOLEAN`, `CATEGORICAL`, `TEXT` and `CORRECTION`.

Scores are sent as JSON arrays of up to 100 scores to `POST /api/public/scores` (self-hosted Langfuse v4.59.0 or later); observations go to the OTLP endpoint.

## Scoring a trace

```php
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Enums\ScoreDataType;

$trace->score(new ScoreBody(
    name: 'user-satisfaction',
    value: 4.5,
    dataType: ScoreDataType::NUMERIC,
    comment: 'User rated the response positively',
));
```

## Scoring a specific observation

Score a span or generation through its handle. The score points at that observation's span and its trace, and takes the trace's environment when it has none:

```php
$generation->score(new ScoreBody(
    name: 'relevance',
    value: 'high',
    dataType: ScoreDataType::CATEGORICAL,
));

$span->score(new ScoreBody(name: 'latency-ok', value: true, dataType: ScoreDataType::BOOLEAN));
```

This works after the observation has ended. Handles from a disabled client ignore it. With only tracing off (`OTEL_SDK_DISABLED=true`), an observation has no span of its own to point at, so its score goes to its trace without an `observationId`, and `getId()` returns a random ID of its own rather than that of an upstream span.

To score an observation without its handle, pass the trace ID and the observation's 16 hex character ID, which is exactly what `getId()` returns:

```php
Langfuse::score(new ScoreBody(
    name: 'relevance',
    traceId: $generation->getTraceId(),
    observationId: $generation->getId(),
    value: 'high',
    dataType: ScoreDataType::CATEGORICAL,
));
```

`observationId` is sent exactly as given. Observation IDs are assigned by OpenTelemetry, so a free-form ID such as `'gen-1'` matches no observation and may fail to link server-side. A `traceId` you pass yourself is normalised the way a trace's ID is, so a score written against `'order-42'` still lands on the trace created from `'order-42'`. Use `getId()` and `getTraceId()` where you can.

## Score values

`value` is polymorphic in v4:

| Data type | Value |
|---|---|
| `NUMERIC` | a number |
| `BOOLEAN` | a bool, sent as `1` / `0` |
| `CATEGORICAL`, `TEXT`, `CORRECTION` | a string (1-500 characters) |

There is no `stringValue` on the wire any more. The `stringValue` constructor argument still exists for backwards compatibility and is mapped into `value` for you, but prefer passing the string straight to `value`.

## Overwriting a score

Unlike traces and observations, a score can be overwritten. Langfuse identifies it by `id`, `name` and `timestamp` at date granularity. `timestamp` is a `ScoreBody` field: it defaults to the moment the body is created (an empty string counts as unset) and is kept by every copy, so a score sent again (or retried from the queue) keeps its identity. Set it to write to an earlier day:

```php
Langfuse::score(new ScoreBody(
    id: 'daily-quality',
    name: 'quality',
    traceId: $trace->getId(),
    value: 0.9,
    timestamp: '2026-09-10T00:00:00.000000Z',
));
```

The same applies to `$trace->score()`, `$span->score()` and `$generation->score()`.

## Scoring via the facade

Score without a trace object by providing the trace ID directly:

```php
Langfuse::score(new ScoreBody(
    name: 'hallucination',
    traceId: $trace->getId(),
    value: false,
    dataType: ScoreDataType::BOOLEAN,
    environment: 'production',
));
```

A score has one target: a trace (with `observationId` for one of its observations), a session (`sessionId`) or an experiment (`datasetRunId`). Set only the fields of that target. To score a whole session instead of one trace:

```php
Langfuse::score(new ScoreBody(
    name: 'conversation-quality',
    sessionId: 'session-abc',
    value: 0.8,
));
```

## Experiment scores

Point a score at an experiment with `datasetRunId` - the field kept its v2 name, but in v4 it holds the experiment ID:

```php
Langfuse::score(new ScoreBody(
    name: 'accuracy',
    datasetRunId: 'nightly-eval',
    value: 0.87,
    dataType: ScoreDataType::NUMERIC,
));
```

To score one item of an experiment instead, use the item trace's `traceId` and its root observation ID. See [Experiments](querying.md#experiments).

`ScoreBody` also carries `metadata` and `queueId` for annotation workflows.

## Deleting a score

```php
Langfuse::deleteScore('score-id');
```

## Reading scores back

This page covers *writing* scores. To fetch scores by id, list them with filters,
or aggregate them, see [Querying (read API)](querying.md#scores).

---

Previous: [Spans and Events](spans-and-events.md) | Next: [Prompt Management](prompt-management.md)
