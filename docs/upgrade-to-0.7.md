[Back to documentation](README.md)

# Upgrading to 0.7

0.7.0 lets one application send to several Langfuse projects, each with its own keys
and base URL, and adds `authCheck()` to check a project's keys. An application with
one project upgrades without code or config changes: everything still goes to the
`default` project, configured as before.

Read section 2 before any code queues work for a named project: queued jobs carry
the project's name, which a 0.6 worker does not understand. Section 7 lists the
constructor and signature changes, which matter only to code that builds the
package's classes itself.

## 1. What changes with one project

- **Configuration.** A config file without a `projects` key - every config published
  before 0.7 - has only the `default` project.
- **What Langfuse receives.** The package's spans carry the instrumentation scope
  attribute `langfuse.project` with the name of their project, `default` here;
  Langfuse keeps scope attributes with the observation's metadata. Nothing else
  changes on the wire.
- **The exporter no longer traces itself.** With your HTTP client's instrumentation
  scope in `LANGFUSE_EXPORT_SCOPE_PREFIXES`, the spans of the package's own OTLP posts
  and score writes used to join the next export, which made another request, and so
  on. They now reach no Langfuse project; your APM still receives them
  ([#33](https://github.com/virgildotcodes/langfuse-laravel/issues/33)).
- **Fakes.** A fake installed while a real observation is active no longer nests its
  work under it ([#34](https://github.com/virgildotcodes/langfuse-laravel/issues/34)),
  and an observation opened through a retained fake handle after `shutdown()` is
  ended at the end of the request or job, as with the real client
  ([#47](https://github.com/virgildotcodes/langfuse-laravel/issues/47)).
- The SDK reports itself as version `0.7.0`.

## 2. Queued jobs and rollout

Jobs queued by 0.6 drain. A `SendOtelBatchJob` or `SendScoresBatchJob` without a
project name is the default project's, and an application job whose `langfuse`
payload entry names no project runs in the default project, as before.

What 0.7 queues:

- The export jobs carry the name of their project, never its keys. The worker sends
  each with the keys and base URL that project has in the worker's own config.
- An application job queued in a named project carries the name as `project` in its
  `langfuse` entry, and runs in that project on the worker. A job of the default
  project carries no `project`, so its payload is the same as in 0.6. A job queued
  while Langfuse recording is switched off - inside a job naming a project its
  worker did not have - carries `project: false`.

A 0.6 worker knows nothing of projects. It sends a named project's export job with
the default project's keys, into the default project, and runs a named project's
application job in the default project. (It still sends the default project's 0.7
export jobs correctly; PHP may log a deprecation for their new `project` property.)
So:

1. **Upgrade and restart every queue worker before any code queues work for a named
   project.** Deploying 0.7 is safe in any order while only the default project is
   used; add a project, or start using one, once every consumer runs 0.7.
2. **Drain before pointing an existing name at a different Langfuse project.** Jobs
   are resolved by name when they run, so jobs queued for the old project would be
   sent to the new one. Let the queue drain first - including delayed jobs, jobs a
   worker has reserved, and failed jobs that `queue:retry` would push again - or
   give the new project a new name.
3. **Rotating keys needs no drain**, nor does a base URL change that still reaches
   the same project: waiting jobs are sent with the keys the worker has when it runs
   them.
4. **Removing a project** drops the export jobs still queued for it, each with one
   warning - `Langfuse OTLP batch dropped: its project is not configured` (with
   `project` and `spans`) or `Langfuse score batch dropped: its project is not
   configured` (with `project` and `scores`) - without a request, a retry or a
   failed job. An application job naming it runs with Langfuse recording switched
   off (see [queued jobs and projects](tracing.md#queued-jobs-and-projects)).
5. **To roll back to 0.6**, stop using named projects and drain their jobs first.

Jobs pushed on the `deferred` and `background` queue drivers, and jobs dispatched
with `->afterResponse()`, carry no project
([#51](https://github.com/virgildotcodes/langfuse-laravel/issues/51)): their payload
is built after the response is sent, once the request's project has been left, or in
another process, so they record into the default
project unless the job selects one itself.

## 3. New configuration

Named projects go in a new `projects` array of `config/langfuse.php`. A config file
published before 0.7 does not have it; add it when you need a second project:

```php
'projects' => [
    'team-eu' => [
        'public_key' => env('LANGFUSE_TEAM_EU_PUBLIC_KEY', ''),
        'secret_key' => env('LANGFUSE_TEAM_EU_SECRET_KEY', ''),
        'base_url' => env('LANGFUSE_TEAM_EU_BASE_URL', 'https://cloud.langfuse.com'),
    ],
],
```

Each project has its own keys and base URL; every other setting is shared. `default`
is reserved for the top-level keys. See
[Several projects](configuration.md#several-projects) for the rules.

## 4. Sending to a project

`Langfuse::project('team-eu')` returns that project's client, with the whole client
API. Facade calls that name no project go to the project in use - the project whose
`observe()` or `startActiveObservation()` the code runs in, or the default project -
and so do the Prism, Laravel AI and Neuron AI integrations, the request middleware
and other libraries' spans, which follow their parent span:

```php
Langfuse::project('team-eu')->observe('answer', function () use ($retriever, $agent, $question) {
    $context = Langfuse::observe('retrieve', fn() => $retriever->search($question)); // team-eu

    return $agent->run($question, $context); // team-eu
});
```

A `LangfuseClientInterface` the container injects is the default project's client.
See [Several projects](tracing.md#several-projects) for the routing rules, how one
project's work nests inside another's, and how trace claims work per project.

## 5. Checking keys

`Langfuse::authCheck()` - and `Langfuse::project('team-eu')->authCheck()` - asks
Langfuse whether the keys name a project, with one uncached request. It never
throws: `false` comes with one `Langfuse auth check failed` warning giving the
project and the status, or a `failure` of `missing_credentials`, `connection`,
`timeout`, `invalid_response` or `error`. With `LANGFUSE_ENABLED=false` it returns
`false` without a request or a warning. See
[Troubleshooting](troubleshooting.md#check-your-keys-first).

## 6. Changed behaviour

These matter once several projects are configured; with one, each behaves as in 0.6.

- **`flush()` and `shutdown()`** act on one project: `Langfuse::flush()` exports the
  spans and sends the scores of the project in use, leaving other projects' buffered.
  The end of a request or job attempt still ends and flushes every project it used,
  once. A long-running command calls `shutdown()` on each project it used. See
  [Units of work](batching-and-flushing.md#units-of-work).
- **`setCurrentTrace()`** throws an `InvalidArgumentException` for a trace of another
  project. Resetting it with a `NullLangfuseTrace` is always allowed.
- **Incoming claims.** With several projects, a `langfuse_trace_id` baggage claim on
  an incoming request no longer keeps the request's root from being an app root, and
  is not passed on to the jobs and requests it sends. See
  [Roots and claims](tracing.md#roots-and-claims).
- **Shutting one client down** - `Langfuse::shutdown()`, or a fake's - ends only the
  observations that client opened and restores only the context its own active
  observations replaced, leaving another project's, a fake's or a real client's in
  place until the request or job ends.

## 7. Changed API

| 0.6.0 | 0.7.0 |
|---|---|
| `LangfuseClientInterface` | adds `authCheck(): bool`; a client of your own implements it |
| `new SendOtelBatchJob($payload, $spanCount = 0)` | `new SendOtelBatchJob($payload, $spanCount, $project)`; `handle()` takes `ProjectServices` |
| `new SendScoresBatchJob($scores)` | `new SendScoresBatchJob($scores, $project)`; `handle()` takes `ProjectServices` |
| `new LangfuseSpanExporter($encoder, $client, $config)` | adds `$project` |
| `new LangfuseMiddleware($client, $tracing)` | `new LangfuseMiddleware($projects, $tracing, $scopes)` - resolve it from the container |
| `new LangfuseFake(..., markInUse:, clearInUse:)` | `new LangfuseFake(..., project:, application:, registry:, scopes:)` |
| `new LangfuseClient(...)` | adds optional `projectApiClient`, `project` and `scopes` at the end |
| `ScoreChunker::forQueue($scores, $maxBytes)` | `ScoreChunker::forQueue($scores, $maxBytes, $project, $queue)` |
| `LangfuseTracing::tracer()`, `forceFlush()` | take an optional project |

The new public classes are `Config\ProjectsConfig`, `Projects\LangfuseProjects`,
`Projects\ProjectServices`, `Api\ProjectApiClient` and
`Contracts\ProjectApiClientInterface`; see [Architecture](architecture.md#projects).

## 8. Test suites

`Langfuse::fake()` keeps every assertion, for the default project. While faked,
`Langfuse::project('team-eu')` - or `$fake->project('team-eu')` - is that project's
own fake, which accepts any well-formed name without a `projects` config, and
`failAuthCheck()` makes a fake's `authCheck()` return `false`. See
[Testing](testing.md#several-projects).

## 9. Verifying the upgrade

1. `Langfuse::authCheck()` returns `true`, and `Langfuse::project($name)->authCheck()`
   does for every named project.
2. A trace of each project appears in that project, with the third-party spans
   nested under it, and nowhere else.
3. With `LANGFUSE_QUEUE` set, a job queued inside a named project's `observe()`
   records into that project, and its export jobs are sent with that project's keys.

---

Previous: [Upgrading to 0.6](upgrade-to-0.6.md)
