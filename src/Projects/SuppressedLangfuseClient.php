<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Projects;

use Generator;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Contracts\PromptInterface;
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
use VirgilDotCodes\Langfuse\Dto\IdGenerator;
use VirgilDotCodes\Langfuse\Dto\MetricQuery;
use VirgilDotCodes\Langfuse\Dto\MetricsResponse;
use VirgilDotCodes\Langfuse\Dto\ObservationListResponse;
use VirgilDotCodes\Langfuse\Dto\ObservationQuery;
use VirgilDotCodes\Langfuse\Dto\ObservationResponse;
use VirgilDotCodes\Langfuse\Dto\PromptFactory;
use VirgilDotCodes\Langfuse\Dto\PromptListResponse;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Dto\ScoreListResponse;
use VirgilDotCodes\Langfuse\Dto\ScoreQuery;
use VirgilDotCodes\Langfuse\Dto\ScoreResponse;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Enums\ObservationType;
use VirgilDotCodes\Langfuse\Exceptions\PromptNotFoundException;
use VirgilDotCodes\Langfuse\Objects\LangfuseGeneration;
use VirgilDotCodes\Langfuse\Objects\LangfuseSpan;
use VirgilDotCodes\Langfuse\Objects\LangfuseTrace;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseGeneration;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseSpan;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseTrace;
use VirgilDotCodes\Langfuse\Objects\OpenObservationRegistry;
use VirgilDotCodes\Langfuse\Tracing\ActiveObservations;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;
use VirgilDotCodes\Langfuse\Tracing\ObservedGenerator;
use VirgilDotCodes\Langfuse\Tracing\ProjectFrame;
use VirgilDotCodes\Langfuse\Tracing\ScopeStack;

/**
 * The client of the project in use inside a suppressed frame - a queued job
 * that named a project this worker does not have - which reaches no Langfuse
 * project. It makes no request: callbacks run and return or throw as they
 * would, handles record nothing, scores are dropped, credentials check as
 * invalid, reads come back empty and a prompt is a failed fetch - its
 * fallback, or PromptNotFoundException. What its callbacks and integrations
 * run is in the suppressed frame (see ActiveObservations), so spans started
 * there go nowhere either - except through a project named explicitly, which
 * records as it would anywhere.
 *
 * @SuppressWarnings("PHPMD.UnusedFormalParameter") the interface's signatures, which it ignores
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") the client interface
 */
final class SuppressedLangfuseClient implements LangfuseClientInterface
{
    private readonly ActiveObservations $activeObservations;

    /**
     * @param ScopeStack $scopes the unit of work's stack, which the contexts it enters are attached to
     */
    public function __construct(LangfuseTracing $tracing, ScopeStack $scopes = new ScopeStack())
    {
        $this->activeObservations = new ActiveObservations(
            new OpenObservationRegistry(),
            static fn(): LangfuseTrace => new NullLangfuseTrace(),
            $tracing,
            ProjectFrame::SUPPRESSED,
            $scopes,
        );
    }

    public function trace(TraceBody $body): LangfuseTrace
    {
        return new NullLangfuseTrace();
    }

    public function createTraceId(?string $seed = null): string
    {
        return $seed === null ? IdGenerator::traceId() : IdGenerator::traceIdFromSeed($seed);
    }

    public function currentTrace(): LangfuseTrace
    {
        return new NullLangfuseTrace();
    }

    public function setCurrentTrace(LangfuseTrace $trace): void {}

    /**
     * Runs $fn in the suppressed frame; a generator it returns runs each step
     * there too, wherever it is resumed.
     */
    public function observe(string $name, callable $fn, ObservationType $asType = ObservationType::Span): mixed
    {
        $observation = $this->startActiveObservation($name, $asType);
        $result = $this->activeObservations->run($observation, static fn(): mixed => $fn($observation));

        if (! $result instanceof Generator) {
            return $result;
        }

        return ObservedGenerator::wrap(
            $result,
            $this->activeObservations->stepping($observation, $result),
            static function (): void {},
        );
    }

    public function startActiveObservation(
        string $name,
        ObservationType $asType = ObservationType::Span,
    ): LangfuseSpan|LangfuseGeneration {
        return $asType === ObservationType::Generation ? new NullLangfuseGeneration() : new NullLangfuseSpan();
    }

    public function currentObservation(): LangfuseSpan|LangfuseGeneration|null
    {
        return null;
    }

    public function activeObservations(): ActiveObservations
    {
        return $this->activeObservations;
    }

    public function propagateAttributes(array $attributes, callable $fn): mixed
    {
        return $fn();
    }

    public function score(ScoreBody $body): void {}

    public function getScore(string $scoreId): ?ScoreResponse
    {
        return null;
    }

    public function getScores(?ScoreQuery $query = null): ?ScoreListResponse
    {
        return null;
    }

    public function deleteScore(string $scoreId): bool
    {
        return false;
    }

    public function getObservation(
        string $observationId,
        ?string $fromStartTime = null,
        ?string $toStartTime = null,
        ?string $fields = null,
    ): ?ObservationResponse {
        return null;
    }

    public function getObservations(?ObservationQuery $query = null): ?ObservationListResponse
    {
        return null;
    }

    public function queryMetrics(MetricQuery $query): ?MetricsResponse
    {
        return null;
    }

    public function getDataset(string $datasetName): ?DatasetResponse
    {
        return null;
    }

    public function listDatasets(?int $page = null, ?int $limit = null): ?DatasetListResponse
    {
        return null;
    }

    public function createDataset(CreateDatasetBody $body): ?DatasetResponse
    {
        return null;
    }

    public function getDatasetItem(string $id): ?DatasetItemResponse
    {
        return null;
    }

    public function listDatasetItems(?DatasetItemQuery $query = null): ?DatasetItemListResponse
    {
        return null;
    }

    public function createDatasetItem(CreateDatasetItemBody $body): ?DatasetItemResponse
    {
        return null;
    }

    public function deleteDatasetItem(string $id): bool
    {
        return false;
    }

    public function listExperiments(ExperimentQuery $query): ?ExperimentListResponse
    {
        return null;
    }

    public function listExperimentItems(ExperimentItemQuery $query): ?ExperimentItemListResponse
    {
        return null;
    }

    public function getExperiment(string $experimentId, string $fromStartTime, ?string $toStartTime = null): ?ExperimentResponse
    {
        return null;
    }

    public function flush(): void {}

    public function shutdown(bool $failed = false): void {}

    public function isEnabled(): bool
    {
        return false;
    }

    public function authCheck(): bool
    {
        return false;
    }

    public function prompt(
        string $name,
        ?int $version = null,
        ?string $label = null,
        string|array|null $fallback = null,
    ): PromptInterface {
        return match (true) {
            is_string($fallback) => PromptFactory::fallbackText($name, $fallback),
            is_array($fallback) => PromptFactory::fallbackChat($name, $fallback),
            default => throw PromptNotFoundException::forName($name),
        };
    }

    public function createPrompt(CreatePromptBody $body): ?PromptInterface
    {
        return null;
    }

    public function listPrompts(?string $name = null, ?string $label = null, ?int $page = null, ?int $limit = null): ?PromptListResponse
    {
        return null;
    }
}
