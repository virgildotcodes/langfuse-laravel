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
use VirgilDotCodes\Langfuse\Objects\LangfuseTrace;

interface LangfuseClientInterface
{
    public function trace(TraceBody $body): LangfuseTrace;

    public function currentTrace(): LangfuseTrace;

    public function setCurrentTrace(LangfuseTrace $trace): void;

    /**
     * `$timestamp` sets the ingestion envelope timestamp, which together with
     * the score id and name decides whether a score overwrites an earlier one.
     */
    public function score(ScoreBody $body, ?string $timestamp = null): void;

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

    public function flush(): void;

    /**
     * Ends every observation that is still open and flushes. This is what the
     * application terminate hook calls; call it yourself in long-running
     * processes such as queue workers and CLI commands.
     */
    public function shutdown(): void;

    public function isEnabled(): bool;

    /**
     * @param string|array<int, array<string, string>>|null $fallback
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
