<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Contracts;

use VirgilDotCodes\Langfuse\Dto\CreateDatasetBody;
use VirgilDotCodes\Langfuse\Dto\CreateDatasetItemBody;
use VirgilDotCodes\Langfuse\Dto\CreatePromptBody;
use VirgilDotCodes\Langfuse\Dto\DatasetItemListResponse;
use VirgilDotCodes\Langfuse\Dto\DatasetItemQuery;
use VirgilDotCodes\Langfuse\Dto\DatasetItemResponse;
use VirgilDotCodes\Langfuse\Dto\DatasetListResponse;
use VirgilDotCodes\Langfuse\Dto\DatasetResponse;
use VirgilDotCodes\Langfuse\Dto\ExperimentContext;
use VirgilDotCodes\Langfuse\Dto\ExperimentItemListResponse;
use VirgilDotCodes\Langfuse\Dto\ExperimentItemQuery;
use VirgilDotCodes\Langfuse\Dto\ExperimentListResponse;
use VirgilDotCodes\Langfuse\Dto\ExperimentQuery;
use VirgilDotCodes\Langfuse\Dto\ExperimentResponse;
use VirgilDotCodes\Langfuse\Dto\MetricQuery;
use VirgilDotCodes\Langfuse\Dto\MetricsResponse;
use VirgilDotCodes\Langfuse\Dto\ObservationListResponse;
use VirgilDotCodes\Langfuse\Dto\ObservationQuery;
use VirgilDotCodes\Langfuse\Dto\ObservationResponse;
use VirgilDotCodes\Langfuse\Dto\PromptListResponse;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Dto\ScoreListResponse;
use VirgilDotCodes\Langfuse\Dto\ScoreQuery;
use VirgilDotCodes\Langfuse\Dto\ScoreResponse;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Enums\ObservationType;
use VirgilDotCodes\Langfuse\Objects\LangfuseGeneration;
use VirgilDotCodes\Langfuse\Objects\LangfuseSpan;
use VirgilDotCodes\Langfuse\Objects\LangfuseTrace;
use VirgilDotCodes\Langfuse\Tracing\ActiveObservations;

interface LangfuseClientInterface
{
    public function trace(TraceBody $body): LangfuseTrace;

    /**
     * A 32 hex trace id: random, or derived from the seed (the first 16 bytes
     * of its SHA-256), so the same seed always names the same trace.
     */
    public function createTraceId(?string $seed = null): string;

    public function currentTrace(): LangfuseTrace;

    public function setCurrentTrace(LangfuseTrace $trace): void;

    /**
     * Runs $fn inside a new observation that is the active OpenTelemetry span
     * while it runs, so spans started inside - by the package, a library or the
     * application - nest under it. It nests under the active observation or,
     * with none, starts a trace of the same name under any active span. The
     * observation ends with what $fn returns as its output, or as an ERROR
     * when $fn throws, and the exception is rethrown. A generator returned by
     * $fn is wrapped so each step runs inside the observation, which ends when
     * the generator finishes; one abandoned is ended by shutdown(). With
     * tracing turned off nothing is activated: the code inside keeps the
     * application's active span. So does a span of another tracer provider -
     * an APM's - which stays active over the observation; observations
     * started inside still nest under it.
     *
     * @param callable(LangfuseSpan|LangfuseGeneration): mixed $fn
     * @return mixed what $fn returns, or a generator that runs the one it returns
     */
    public function observe(string $name, callable $fn, ObservationType $asType = ObservationType::Span): mixed;

    /**
     * Starts an observation, as observe() does, that is the active span until
     * it ends. End it in the reverse order of starting; one ended early logs a
     * warning and the context still comes back right. shutdown() ends one left
     * open and restores the context it started in. With tracing turned off it
     * is never made active.
     */
    public function startActiveObservation(
        string $name,
        ObservationType $asType = ObservationType::Span,
    ): LangfuseSpan|LangfuseGeneration;

    /**
     * The observation started by observe() or startActiveObservation() that
     * the code runs in, or null.
     */
    public function currentObservation(): LangfuseSpan|LangfuseGeneration|null;

    /**
     * The observations made active through this client, which an integration
     * activates an observation it opened itself through, so it shares the
     * stack observe() and startActiveObservation() use.
     *
     * @internal for the package's integrations
     */
    public function activeObservations(): ActiveObservations;

    /**
     * Runs $fn with the user, session, tags, metadata and experiment given set
     * on the active span and on every span that starts inside - the package's
     * and any other instrumentation's. Nested calls add to the outer ones.
     *
     * @template T
     *
     * @param array{
     *     userId?: string|null,
     *     sessionId?: string|null,
     *     tags?: array<string>|null,
     *     metadata?: array<string, mixed>|null,
     *     experiment?: ExperimentContext|null,
     * } $attributes
     * @param callable(): T $fn
     * @return T
     */
    public function propagateAttributes(array $attributes, callable $fn): mixed;

    /**
     * The body's `timestamp`, together with its id and name, decides whether a
     * score overwrites an earlier one.
     */
    public function score(ScoreBody $body): void;

    public function getScore(string $scoreId): ?ScoreResponse;

    public function getScores(?ScoreQuery $query = null): ?ScoreListResponse;

    public function deleteScore(string $scoreId): bool;

    public function getObservation(
        string $observationId,
        ?string $fromStartTime = null,
        ?string $toStartTime = null,
        ?string $fields = null,
    ): ?ObservationResponse;

    public function getObservations(?ObservationQuery $query = null): ?ObservationListResponse;

    public function queryMetrics(MetricQuery $query): ?MetricsResponse;

    public function getDataset(string $datasetName): ?DatasetResponse;

    public function listDatasets(?int $page = null, ?int $limit = null): ?DatasetListResponse;

    public function createDataset(CreateDatasetBody $body): ?DatasetResponse;

    public function getDatasetItem(string $id): ?DatasetItemResponse;

    public function listDatasetItems(?DatasetItemQuery $query = null): ?DatasetItemListResponse;

    public function createDatasetItem(CreateDatasetItemBody $body): ?DatasetItemResponse;

    public function deleteDatasetItem(string $id): bool;

    public function listExperiments(ExperimentQuery $query): ?ExperimentListResponse;

    public function listExperimentItems(ExperimentItemQuery $query): ?ExperimentItemListResponse;

    public function getExperiment(string $experimentId, string $fromStartTime, ?string $toStartTime = null): ?ExperimentResponse;

    /**
     * Exports the client's project's spans that have ended so far and sends
     * its buffered scores, leaving other projects' buffered.
     */
    public function flush(): void;

    /**
     * Ends the observations this client opened that are still open - as an
     * ERROR when $failed - flushes its project, detaches the contexts its own
     * active observations made current, and resets its current trace and
     * pending prompt for the next unit of work. Other clients' work - other
     * projects', a fake's or a real client's - is left as it is. The end of
     * each request and queue job attempt ends every project's open work once
     * without it; a long-running CLI command calls it at the end of each unit
     * of work, on the client of each project it used.
     */
    public function shutdown(bool $failed = false): void;

    public function isEnabled(): bool;

    /**
     * Asks Langfuse whether the keys are valid: true only when they name a
     * project. Every call sends one request, so use it to diagnose a setup
     * rather than on every request. Never throws: a rejection, an unexpected
     * answer or a network failure returns false and logs one warning. False
     * without a request when Langfuse is disabled or a key is missing.
     */
    public function authCheck(): bool;

    /**
     * @param string|array<int, array<string, mixed>>|null $fallback
     */
    public function prompt(
        string $name,
        ?int $version = null,
        ?string $label = null,
        string|array|null $fallback = null,
    ): PromptInterface;

    public function createPrompt(CreatePromptBody $body): ?PromptInterface;

    public function listPrompts(?string $name = null, ?string $label = null, ?int $page = null, ?int $limit = null): ?PromptListResponse;
}
