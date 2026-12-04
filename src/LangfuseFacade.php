<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse;

use Illuminate\Support\Facades\Facade;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\SDK\Trace\SpanProcessorInterface;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Contracts\TraceContextResolverInterface;
use VirgilDotCodes\Langfuse\Objects\OpenObservationRegistry;
use VirgilDotCodes\Langfuse\Projects\LangfuseProjects;
use VirgilDotCodes\Langfuse\Prompt\CurrentPromptRegistry;
use VirgilDotCodes\Langfuse\Testing\LangfuseFake;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;
use VirgilDotCodes\Langfuse\Tracing\ScopeStack;

/**
 * @method static \VirgilDotCodes\Langfuse\Objects\LangfuseTrace trace(\VirgilDotCodes\Langfuse\Dto\TraceBody $body)
 * @method static string createTraceId(?string $seed = null)
 * @method static \VirgilDotCodes\Langfuse\Objects\LangfuseTrace currentTrace()
 * @method static void setCurrentTrace(\VirgilDotCodes\Langfuse\Objects\LangfuseTrace $trace)
 * @method static mixed observe(string $name, callable $fn, \VirgilDotCodes\Langfuse\Enums\ObservationType $asType = \VirgilDotCodes\Langfuse\Enums\ObservationType::Span)
 * @method static \VirgilDotCodes\Langfuse\Objects\LangfuseSpan|\VirgilDotCodes\Langfuse\Objects\LangfuseGeneration startActiveObservation(string $name, \VirgilDotCodes\Langfuse\Enums\ObservationType $asType = \VirgilDotCodes\Langfuse\Enums\ObservationType::Span)
 * @method static \VirgilDotCodes\Langfuse\Objects\LangfuseSpan|\VirgilDotCodes\Langfuse\Objects\LangfuseGeneration|null currentObservation()
 * @method static mixed propagateAttributes(array<string, mixed> $attributes, callable $fn)
 * @method static void score(\VirgilDotCodes\Langfuse\Dto\ScoreBody $body)
 * @method static \VirgilDotCodes\Langfuse\Dto\ScoreResponse|null getScore(string $scoreId)
 * @method static \VirgilDotCodes\Langfuse\Dto\ScoreListResponse|null getScores(?\VirgilDotCodes\Langfuse\Dto\ScoreQuery $query = null)
 * @method static bool deleteScore(string $scoreId)
 * @method static \VirgilDotCodes\Langfuse\Dto\ObservationResponse|null getObservation(string $observationId, ?string $fromStartTime = null, ?string $toStartTime = null, ?string $fields = null)
 * @method static \VirgilDotCodes\Langfuse\Dto\ObservationListResponse|null getObservations(?\VirgilDotCodes\Langfuse\Dto\ObservationQuery $query = null)
 * @method static \VirgilDotCodes\Langfuse\Dto\MetricsResponse|null queryMetrics(\VirgilDotCodes\Langfuse\Dto\MetricQuery $query)
 * @method static \VirgilDotCodes\Langfuse\Dto\DatasetResponse|null getDataset(string $datasetName)
 * @method static \VirgilDotCodes\Langfuse\Dto\DatasetListResponse|null listDatasets(?int $page = null, ?int $limit = null)
 * @method static \VirgilDotCodes\Langfuse\Dto\DatasetResponse|null createDataset(\VirgilDotCodes\Langfuse\Dto\CreateDatasetBody $body)
 * @method static \VirgilDotCodes\Langfuse\Dto\DatasetItemResponse|null getDatasetItem(string $id)
 * @method static \VirgilDotCodes\Langfuse\Dto\DatasetItemListResponse|null listDatasetItems(?\VirgilDotCodes\Langfuse\Dto\DatasetItemQuery $query = null)
 * @method static \VirgilDotCodes\Langfuse\Dto\DatasetItemResponse|null createDatasetItem(\VirgilDotCodes\Langfuse\Dto\CreateDatasetItemBody $body)
 * @method static bool deleteDatasetItem(string $id)
 * @method static \VirgilDotCodes\Langfuse\Dto\ExperimentListResponse|null listExperiments(\VirgilDotCodes\Langfuse\Dto\ExperimentQuery $query)
 * @method static \VirgilDotCodes\Langfuse\Dto\ExperimentItemListResponse|null listExperimentItems(\VirgilDotCodes\Langfuse\Dto\ExperimentItemQuery $query)
 * @method static \VirgilDotCodes\Langfuse\Dto\ExperimentResponse|null getExperiment(string $experimentId, string $fromStartTime, ?string $toStartTime = null)
 * @method static void flush()
 * @method static void shutdown(bool $failed = false)
 * @method static bool isEnabled()
 * @method static bool authCheck()
 * @method static \VirgilDotCodes\Langfuse\Contracts\PromptInterface prompt(string $name, ?int $version = null, ?string $label = null, string|array<int, array<string, mixed>>|null $fallback = null)
 * @method static \VirgilDotCodes\Langfuse\Contracts\PromptInterface|null createPrompt(\VirgilDotCodes\Langfuse\Dto\CreatePromptBody $body)
 * @method static \VirgilDotCodes\Langfuse\Dto\PromptListResponse|null listPrompts(?string $name = null, ?string $label = null, ?int $page = null, ?int $limit = null)
 *
 * Calls that name no project go to the project in use - inside
 * `Langfuse::project('b')->observe()`, project `b` - and to the default
 * project elsewhere; while faked, to that project's fake.
 *
 * @see \VirgilDotCodes\Langfuse\LangfuseClient
 */
class LangfuseFacade extends Facade
{
    /**
     * Swaps the client for a fake that records instead of sending. The fake
     * traces through its own in-memory setup; the application's mask still
     * applies to what it exports. As the real client does, the fake marks the
     * application as using Langfuse - when it is installed and whenever it or
     * one of its handles traces or scores - and its shutdown clears the mark,
     * so the end of a request or job attempt ends the fake's work only when
     * that unit of work used it. It shares the unit of work's open
     * observations and active contexts with the real clients, each still
     * seeing only its own. While faked, project() gives each project a fake
     * of its own.
     */
    public static function fake(): LangfuseFake
    {
        $tracing = self::tracing();
        $app = app();

        $fake = new LangfuseFake(
            app(CurrentPromptRegistry::class),
            app(LangfuseConfig::class),
            app(TraceContextResolverInterface::class),
            mask: static fn(): ?callable => $tracing->currentMask(),
            application: $tracing,
            registry: app(OpenObservationRegistry::class),
            scopes: app(ScopeStack::class),
        );

        static::swap($fake);
        $app->instance(LangfuseProjects::class, new LangfuseProjects($app, $fake));
        $tracing->markInUse($app);

        return $fake;
    }

    /**
     * The client of a Langfuse project: `default` is the client every other
     * facade call uses; another is one configured under `projects`, sending
     * with that project's keys to its base URL. While faked, the fake of that
     * project.
     *
     * @throws \InvalidArgumentException for a project that is not configured
     */
    public static function project(string $name): LangfuseClientInterface
    {
        return app(LangfuseProjects::class)->project($name);
    }

    /**
     * The processor that exports spans to Langfuse, for adding to the
     * application's own tracer provider. Tracing-level: it belongs to the
     * worker's tracing owner, not the client, so fake() leaves it untouched.
     */
    public static function spanProcessor(): SpanProcessorInterface
    {
        return self::tracing()->spanProcessor();
    }

    /**
     * Traces through the application's own provider, which then carries
     * spanProcessor(), instead of one the package owns. Tracing-level, like
     * spanProcessor(): fake() leaves it untouched.
     */
    public static function useTracerProvider(TracerProviderInterface $provider): void
    {
        self::tracing()->useTracerProvider($provider);
    }

    /**
     * Masks span content before it is sent to Langfuse: the callback receives
     * each input, output, metadata value and GenAI message and returns what to
     * send instead; null stops masking. Tracing-level, like spanProcessor():
     * fake() leaves it untouched.
     *
     * @param (callable(mixed): mixed)|null $mask
     */
    public static function mask(?callable $mask): void
    {
        self::tracing()->mask($mask);
    }

    /**
     * Forwards a call that names no project to the client of the project in
     * use.
     *
     * @param string $method
     * @param array<int|string, mixed> $args
     */
    public static function __callStatic($method, $args): mixed
    {
        return app(LangfuseProjects::class)->current()->{$method}(...$args);
    }

    private static function tracing(): LangfuseTracing
    {
        return app(LangfuseTracing::class);
    }

    protected static function getFacadeAccessor(): string
    {
        return LangfuseClientInterface::class;
    }
}
