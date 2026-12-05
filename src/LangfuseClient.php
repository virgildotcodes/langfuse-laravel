<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Log;
use Throwable;
use VirgilDotCodes\Langfuse\Api\ProjectApiClient;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Config\ProjectsConfig;
use VirgilDotCodes\Langfuse\Contracts\DatasetApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\DatasetItemApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\ExperimentApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Contracts\MetricsApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\ObservationApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\ProjectApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\PromptApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\PromptInterface;
use VirgilDotCodes\Langfuse\Contracts\ScoreApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\ScoreBatcherInterface;
use VirgilDotCodes\Langfuse\Contracts\TraceContextResolverInterface;
use VirgilDotCodes\Langfuse\Contracts\UnitOfWorkClientInterface;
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
use VirgilDotCodes\Langfuse\Dto\PromptListResponse;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Dto\ScoreListResponse;
use VirgilDotCodes\Langfuse\Dto\ScoreQuery;
use VirgilDotCodes\Langfuse\Dto\ScoreResponse;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Enums\ObservationType;
use VirgilDotCodes\Langfuse\Objects\CurrentTrace;
use VirgilDotCodes\Langfuse\Objects\LangfuseGeneration;
use VirgilDotCodes\Langfuse\Objects\LangfuseSpan;
use VirgilDotCodes\Langfuse\Objects\LangfuseTrace;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseTrace;
use VirgilDotCodes\Langfuse\Objects\OpenObservationRegistry;
use VirgilDotCodes\Langfuse\Prompt\CurrentPromptRegistry;
use VirgilDotCodes\Langfuse\Prompt\PromptManager;
use VirgilDotCodes\Langfuse\Tracing\ActiveObservations;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;
use VirgilDotCodes\Langfuse\Tracing\NullTraceContextResolver;
use VirgilDotCodes\Langfuse\Tracing\ScopeStack;

/**
 * @SuppressWarnings("PHPMD.ExcessiveParameterList")
 */
class LangfuseClient implements LangfuseClientInterface, UnitOfWorkClientInterface
{
    private LangfuseTrace $currentTrace;

    private bool $shuttingDown = false;

    private readonly ActiveObservations $activeObservations;

    private readonly ProjectApiClientInterface $projectApiClient;

    /** The client's view of the unit of work's open observations. */
    private readonly OpenObservationRegistry $registry;

    public function __construct(
        private readonly ScoreBatcherInterface $batcher,
        private readonly LangfuseTracing $tracing,
        private readonly LangfuseConfig $config,
        private readonly PromptManager $promptManager,
        private readonly ScoreApiClientInterface $scoreApiClient,
        private readonly PromptApiClientInterface $promptApiClient,
        private readonly ObservationApiClientInterface $observationApiClient,
        private readonly MetricsApiClientInterface $metricsApiClient,
        private readonly DatasetApiClientInterface $datasetApiClient,
        private readonly DatasetItemApiClientInterface $datasetItemApiClient,
        private readonly ExperimentApiClientInterface $experimentApiClient,
        OpenObservationRegistry $registry = new OpenObservationRegistry(),
        private readonly CurrentPromptRegistry $promptRegistry = new CurrentPromptRegistry(),
        private readonly TraceContextResolverInterface $contextResolver = new NullTraceContextResolver(),
        ?ProjectApiClientInterface $projectApiClient = null,
        private readonly string $project = ProjectsConfig::DEFAULT,
        ScopeStack $scopes = new ScopeStack(),
    ) {
        $this->registry = $registry->ownedBy();
        $this->projectApiClient = $projectApiClient ?? new ProjectApiClient($this->config);
        $this->currentTrace = new NullLangfuseTrace();
        $startTrace = fn(string $name): LangfuseTrace => $this->trace(new TraceBody(name: $name));
        $this->activeObservations = new ActiveObservations($this->registry, $startTrace, $this->tracing, $this->project, $scopes);
    }

    public function trace(TraceBody $body): LangfuseTrace
    {
        $this->tracing->markInUse(Container::getInstance(), $this->project);

        return new LangfuseTrace(
            body: $this->applyTraceContext(
                $body->withEnvironment($this->config->environment)->withRelease($this->config->release),
            ),
            tracing: $this->tracing,
            batcher: $this->batcher,
            registry: $this->registry,
            project: $this->project,
        );
    }

    public function createTraceId(?string $seed = null): string
    {
        return $seed === null ? IdGenerator::traceId() : IdGenerator::traceIdFromSeed($seed);
    }

    /**
     * Fills in userId and sessionId from the context resolver when the body does
     * not set them. Resolver failures must never break the traced code path.
     */
    private function applyTraceContext(TraceBody $body): TraceBody
    {
        try {
            return $body
                ->withUserId($this->resolveDefaultUserId($body))
                ->withSessionId($this->resolveDefaultSessionId($body));
        } catch (\Throwable $throwable) {
            Log::warning('Langfuse trace context resolution failed', ['message' => $throwable->getMessage()]);

            return $body;
        }
    }

    private function resolveDefaultUserId(TraceBody $body): ?string
    {
        if (! $this->config->userTracingEnabled || $body->userId !== null) {
            return null;
        }

        return $this->contextResolver->resolveUserId();
    }

    private function resolveDefaultSessionId(TraceBody $body): ?string
    {
        if (! $this->config->sessionTracingEnabled || $body->sessionId !== null) {
            return null;
        }

        return $this->contextResolver->resolveSessionId();
    }

    public function currentTrace(): LangfuseTrace
    {
        return $this->currentTrace;
    }

    /**
     * @throws \InvalidArgumentException for a trace of another project; the reset to a NullLangfuseTrace is always allowed
     */
    public function setCurrentTrace(LangfuseTrace $trace): void
    {
        $this->currentTrace = CurrentTrace::accepted($this->project, $trace);
    }

    public function observe(string $name, callable $fn, ObservationType $asType = ObservationType::Span): mixed
    {
        return $this->activeObservations->observe($name, $fn, $asType);
    }

    public function startActiveObservation(
        string $name,
        ObservationType $asType = ObservationType::Span,
    ): LangfuseSpan|LangfuseGeneration {
        return $this->activeObservations->startActive($name, $asType);
    }

    public function currentObservation(): LangfuseSpan|LangfuseGeneration|null
    {
        return $this->activeObservations->current();
    }

    public function activeObservations(): ActiveObservations
    {
        return $this->activeObservations;
    }

    /**
     * With tracing disabled it only runs the callback: nothing is stamped on
     * the application's spans for a Langfuse that sends nothing.
     */
    public function propagateAttributes(array $attributes, callable $fn): mixed
    {
        if ($this->tracing->isDisabled()) {
            return $fn();
        }

        return $this->activeObservations->propagate($attributes, $fn);
    }

    public function score(ScoreBody $body): void
    {
        $this->tracing->markInUse(Container::getInstance(), $this->project);

        $this->batcher->enqueueScore($body->withEnvironment($this->config->environment));
    }

    public function getScore(string $scoreId): ?ScoreResponse
    {
        return $this->scoreApiClient->get($scoreId);
    }

    public function getScores(?ScoreQuery $query = null): ?ScoreListResponse
    {
        return $this->scoreApiClient->getMany($query);
    }

    public function deleteScore(string $scoreId): bool
    {
        return $this->scoreApiClient->delete($scoreId);
    }

    public function getObservation(
        string $observationId,
        ?string $fromStartTime = null,
        ?string $toStartTime = null,
        ?string $fields = null,
    ): ?ObservationResponse {
        return $this->observationApiClient->get($observationId, $fromStartTime, $toStartTime, $fields);
    }

    public function getObservations(?ObservationQuery $query = null): ?ObservationListResponse
    {
        return $this->observationApiClient->getMany($query);
    }

    public function queryMetrics(MetricQuery $query): ?MetricsResponse
    {
        return $this->metricsApiClient->query($query);
    }

    public function getDataset(string $datasetName): ?DatasetResponse
    {
        return $this->datasetApiClient->get($datasetName);
    }

    public function listDatasets(?int $page = null, ?int $limit = null): ?DatasetListResponse
    {
        return $this->datasetApiClient->list($page, $limit);
    }

    public function createDataset(CreateDatasetBody $body): ?DatasetResponse
    {
        return $this->datasetApiClient->create($body);
    }

    public function getDatasetItem(string $id): ?DatasetItemResponse
    {
        return $this->datasetItemApiClient->get($id);
    }

    public function listDatasetItems(?DatasetItemQuery $query = null): ?DatasetItemListResponse
    {
        return $this->datasetItemApiClient->list($query);
    }

    public function createDatasetItem(CreateDatasetItemBody $body): ?DatasetItemResponse
    {
        return $this->datasetItemApiClient->create($body);
    }

    public function deleteDatasetItem(string $id): bool
    {
        return $this->datasetItemApiClient->delete($id);
    }

    public function listExperiments(ExperimentQuery $query): ?ExperimentListResponse
    {
        return $this->experimentApiClient->listExperiments($query);
    }

    public function listExperimentItems(ExperimentItemQuery $query): ?ExperimentItemListResponse
    {
        return $this->experimentApiClient->listExperimentItems($query);
    }

    public function getExperiment(string $experimentId, string $fromStartTime, ?string $toStartTime = null): ?ExperimentResponse
    {
        return $this->experimentApiClient->getExperiment($experimentId, $fromStartTime, $toStartTime);
    }

    /**
     * Exports the client's project's spans that have ended so far and sends
     * its buffered scores. Other projects' are left buffered.
     */
    public function flush(): void
    {
        $this->tracing->forceFlush($this->project);
        $this->batcher->flush();
    }

    public function flushScores(): void
    {
        $this->batcher->flush();
    }

    /**
     * Ends every observation the client opened that is still open - as an
     * ERROR when the unit of work failed - flushes its project's spans and
     * scores, and detaches the contexts its active observations made current.
     * Other clients' work - other projects', a fake's - and the contexts they
     * made current are left as they are. One step failing does not stop the
     * next, and a shutdown started from inside one (an export job run inline,
     * say) returns at once.
     */
    public function shutdown(bool $failed = false): void
    {
        if ($this->shuttingDown) {
            return;
        }

        $this->shuttingDown = true;

        try {
            $this->registry->endAll($failed);
            $this->attempt('spans', fn(): bool => $this->tracing->forceFlush($this->project));
            $this->attempt('scores', $this->flushScores(...));
        } finally {
            $this->attempt('context', $this->activeObservations->detachOwn(...), 'restore');

            $this->forgetUnitOfWork();
            $this->tracing->clearInUse(Container::getInstance(), $this->project);
            $this->shuttingDown = false;
        }
    }

    /**
     * Drops the references so a long-running process that shuts down
     * repeatedly does not accumulate them, and so the next unit of work
     * starts without the ended trace or an unconsumed prompt.
     */
    public function forgetUnitOfWork(): void
    {
        $this->registry->reset();
        $this->currentTrace = new NullLangfuseTrace();
        $this->promptRegistry->clear();
    }

    private function attempt(string $what, Closure $step, string $verb = 'flush'): void
    {
        try {
            $step();
        } catch (Throwable $throwable) {
            Log::warning("Langfuse shutdown could not {$verb} the {$what}", ['message' => $throwable->getMessage()]);
        }
    }

    public function isEnabled(): bool
    {
        return $this->config->enabled;
    }

    public function authCheck(): bool
    {
        return $this->projectApiClient->authCheck($this->project);
    }

    public function prompt(
        string $name,
        ?int $version = null,
        ?string $label = null,
        string|array|null $fallback = null,
    ): PromptInterface {
        // Cleared before fetching, so a lookup that throws leaves no earlier prompt
        // pending; set() ignores fallbacks, so a fallback leaves none either.
        $this->promptRegistry->clear();

        $prompt = $this->promptManager->get($name, $version, $label, $fallback);
        $this->promptRegistry->set($prompt);

        return $prompt;
    }

    public function createPrompt(CreatePromptBody $body): ?PromptInterface
    {
        return $this->promptApiClient->create($body);
    }

    public function listPrompts(?string $name = null, ?string $label = null, ?int $page = null, ?int $limit = null): ?PromptListResponse
    {
        return $this->promptApiClient->list($name, $label, $page, $limit);
    }
}
