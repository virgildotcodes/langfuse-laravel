[Back to documentation](README.md)

# Testing

## Using fakes

The SDK provides a fake that records observations without making HTTP calls. It traces through its own in-memory OpenTelemetry setup - the same tracer provider, attribute mapping and span processor as the real client - so every observation is recorded the moment it ends, exactly as it would be sent:

```php
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\LangfuseFacade as Langfuse;

$fake = Langfuse::fake();

// Run your application code...
$trace = Langfuse::trace(new TraceBody(name: 'test'));
$generation = $trace->generation(new GenerationBody(name: 'chat'));
$generation->end(output: 'answer');
$trace->end();

// Assert what was recorded
$fake->assertTraceCreated('test')
    ->assertGenerationEnded('chat')
    ->assertEventCount(2);
```

### Created vs ended

The v4 lifecycle separates the two, and so do the assertions:

| Assertion | Meaning |
|---|---|
| `assertTraceCreated(?string $name)` | a trace was created, ended or not |
| `assertSpanCreated(?string $name)` | a span object was created |
| `assertGenerationCreated(?string $name)` | a generation object was created |
| `assertTraceEnded(?string $name)` | the trace reached `end()` |
| `assertSpanEnded(?string $name)` | the span reached `end()` |
| `assertGenerationEnded(?string $name)` | the generation reached `end()` |
| `assertEventCreated(?string $name)` | an event was recorded (an event ends as it is created) |
| `assertScoreCreated(?string $name)` | a score was enqueued |
| `assertScoreDeleted(?string $scoreId)` | a score was deleted |
| `assertPromptCreated(?string $name)` | a prompt was created |
| `assertNothingSent()` | nothing was created and nothing recorded |
| `assertEventCount(int)` | counts what a flush would send |
| `assertObservationHas(string $name, callable $predicate)` | an ended observation of that name matches the predicate |

`assertEventCount()` counts ended observations - the trace's root included - plus
queued scores, so a trace with one generation is `2`. An observation that never ended
is not counted at all.

### Inspecting what was recorded

```php
use VirgilDotCodes\Langfuse\Testing\RecordedObservation;

// The handles that were created, ended or not
$fake->traces();
$fake->spans();
$fake->generations();

// What a flush would send
$fake->observations();  // RecordedObservation[], in the order they ended
$fake->scores();        // ScoreBody[]

// Assert on the contents of one ended observation
$fake->assertObservationHas('chat', function (RecordedObservation $observation): bool {
    return $observation->attribute('langfuse.observation.model.name') === 'gpt-4'
        && $observation->attribute('user.id') === 'user-1';
});

// The OTLP request bodies a flush would post, decoded, for payload-level tests
$fake->exported();
```

A `RecordedObservation` reads one ended span as Langfuse would receive it:

| Method | Returns |
|---|---|
| `name()`, `type()` | the observation's name and `ObservationType` |
| `level()`, `statusMessage()` | its `ObservationLevel` and status message, when set |
| `isRoot()` | whether it is the trace's root observation in this process, including the local root of a trace continued from an incoming request or queued job |
| `traceId()`, `spanId()`, `parentSpanId()` | its OpenTelemetry ids |
| `input()`, `output()` | as sent: a string as given, anything else as JSON |
| `metadata()` | its own metadata, or the trace's on the root |
| `attributes()`, `attribute(string $key)` | every span attribute, or one (`user.id`, `session.id`, `langfuse.*`, `gen_ai.*`) |
| `span()` | the OpenTelemetry `SpanDataInterface` itself |

`exported()` encodes what was recorded the way the real exporter does, with the
configured environment and release added and content masked by the application's
`Langfuse::mask()` - or by `$fake->mask()`, which masks only what the fake exports.

`Langfuse::spanProcessor()`, `Langfuse::useTracerProvider()` and `Langfuse::mask()`
belong to the worker's tracing engine rather than the client, so `Langfuse::fake()`
leaves them in place: the fake records through its own setup, not through a provider
you handed over.

### Testing the shutdown path

`Langfuse::shutdown()` on the fake behaves like the real client: it ends every
observation the fake opened that is still open (as `ERROR` with `shutdown(failed: true)`,
`WARNING` otherwise), flushes, restores the context its active observations replaced,
and resets the current trace and the pending prompt. A real client's observations,
and another project's fake's, are left to their own shutdown or the end of the request. The fake keeps what it recorded, so assertions still see it. The
application terminate hook and the end of every queue job attempt that used
the fake call it for you, so a job run by a worker in your test is ended the same way.

```php
$trace = Langfuse::trace(new TraceBody(name: 'job'));
$trace->span(new SpanBody(name: 'work'));

Langfuse::shutdown();

$fake->assertTraceEnded('job')->assertSpanEnded('work');
```

## Several projects

While Langfuse is faked, every [project](tracing.md#several-projects) has a fake of its own, with its own recordings, prompts, read responses and credentials check. `Langfuse::project('team-eu')` returns it, and so does `$fake->project('team-eu')`; `Langfuse::fake()` itself is the default project's. Any well-formed name works, configured or not, so tests need no `projects` config; a name a project cannot have throws an `InvalidArgumentException`. Unqualified facade calls go to the fake of the [project in use](tracing.md#the-project-in-use), as they would to the real client:

```php
$fake = Langfuse::fake();

Langfuse::project('team-eu')->observe('answer', fn() => $agent->run('Hi'));

$fake->project('team-eu')->assertTraceCreated('answer');
$fake->assertNothingSent(); // the default project's fake recorded nothing
```

Each fake's assertions see only its own project. The fakes share the request's open observations with the real clients, so the end of a request or job attempt ends what any of them left open, and each still sees only its own: a fake installed while a real observation is active never nests its work under it. What a fake recorded survives the end of the unit of work and its own `shutdown()`.

## Checking credentials

The fake's `authCheck()` returns `true`, like a real client with valid keys. `failAuthCheck()` makes it return `false`, per project:

```php
Langfuse::fake()->project('team-eu')->failAuthCheck();

Langfuse::authCheck();                      // true
Langfuse::project('team-eu')->authCheck(); // false
```

## Pre-configured prompts

Set up prompt responses for the fake:

```php
use VirgilDotCodes\Langfuse\Dto\TextPrompt;

$fake = Langfuse::fake();
$fake->withPrompt(new TextPrompt(name: 'test', version: 1, prompt: 'Hello {{name}}'));

$prompt = Langfuse::prompt('test');
$prompt->compile(['name' => 'World']); // "Hello World"
```

## Faking read calls

The fake also serves the read/query API ([Querying](querying.md)) without hitting
the network. Seed it with the responses your code should receive, then assert on the
reads and creates it performed.

```php
use VirgilDotCodes\Langfuse\Dto\DatasetItemResponse;
use VirgilDotCodes\Langfuse\Dto\DatasetResponse;
use VirgilDotCodes\Langfuse\Dto\ExperimentItemResponse;
use VirgilDotCodes\Langfuse\Dto\ExperimentResponse;
use VirgilDotCodes\Langfuse\Dto\ObservationResponse;
use VirgilDotCodes\Langfuse\Dto\ScoreResponse;

$fake = Langfuse::fake();

// Seed read responses
$fake->withScore(ScoreResponse::fromArray([
    'id' => 'score-abc', 'name' => 'accuracy', 'dataType' => 'NUMERIC', 'value' => 0.95,
]));
$fake->withObservation(ObservationResponse::fromArray(['id' => '0192f1b42c7e7a1b', 'type' => 'GENERATION']));
$fake->withMetrics([['traceName' => 'chat', 'count_count' => 42]]); // rows returned by queryMetrics()
$fake->withDataset(DatasetResponse::fromArray(['id' => 'ds-1', 'name' => 'qa-eval']));
$fake->withDatasetItem(DatasetItemResponse::fromArray(['id' => 'di-1', 'datasetName' => 'qa-eval']));
$fake->withExperiment(ExperimentResponse::fromArray([
    'id' => 'nightly-eval', 'name' => 'nightly-eval', 'datasetId' => 'ds-1',
]));
$fake->withExperimentItem(ExperimentItemResponse::fromArray([
    'id' => 'aaaaaaaaaaaaaaaa', 'traceId' => '0192f1b42c7e7a1b8d3e9f0a1b2c3d4e', 'experimentItemId' => 'di-1',
]));

// Reads now return the seeded data
expect(Langfuse::getScore('score-abc')?->value)->toBe(0.95);

// Assert on creates performed against the fake
$fake->assertDatasetCreated('qa-eval')
    ->assertDatasetItemCreated('qa-eval')
    ->assertExperimentItemTraced('nightly-eval');
```

Seeders: `withScore()`, `withObservation()`, `withMetrics(array $rows)`,
`withDataset()`, `withDatasetItem()`, `withExperiment()`, `withExperimentItem()`.
Read-side assertions: `assertDatasetCreated(?string $name)`,
`assertDatasetItemCreated(?string $datasetName)`,
`assertExperimentItemTraced(?string $experimentName)` - which reads the experiment
context off the traces that were created, because writing an experiment item is
tracing in v4.
Each assertion (and `with*` seeder) returns `$this` for chaining. Unseeded reads
return `null`, matching the resilient behaviour of the real clients.

## Disabling tracing in tests

Set `LANGFUSE_ENABLED=false` in `.env.testing`. The package then traces through OpenTelemetry's no-op tracer - handles still work but nothing is recorded, queued or sent - and drops scores, no code changes needed.

---

Previous: [Batching and Flushing](batching-and-flushing.md) | Next: [Architecture](architecture.md)
