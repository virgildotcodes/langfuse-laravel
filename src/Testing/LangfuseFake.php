<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Testing;

use Closure;
use Illuminate\Container\Container;
use InvalidArgumentException;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use PHPUnit\Framework\Assert;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Config\ProjectsConfig;
use VirgilDotCodes\Langfuse\Config\TracingConfig;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Contracts\PromptInterface;
use VirgilDotCodes\Langfuse\Contracts\TraceContextResolverInterface;
use VirgilDotCodes\Langfuse\Contracts\UnitOfWorkClientInterface;
use VirgilDotCodes\Langfuse\Dto\CreatePromptBody;
use VirgilDotCodes\Langfuse\Dto\IdGenerator;
use VirgilDotCodes\Langfuse\Dto\PromptFactory;
use VirgilDotCodes\Langfuse\Dto\PromptListResponse;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Enums\ObservationType;
use VirgilDotCodes\Langfuse\Exceptions\PromptNotFoundException;
use VirgilDotCodes\Langfuse\Objects\CurrentTrace;
use VirgilDotCodes\Langfuse\Objects\LangfuseGeneration;
use VirgilDotCodes\Langfuse\Objects\LangfuseSpan;
use VirgilDotCodes\Langfuse\Objects\LangfuseTrace;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseTrace;
use VirgilDotCodes\Langfuse\Objects\OpenObservationRegistry;
use VirgilDotCodes\Langfuse\Prompt\CurrentPromptRegistry;
use VirgilDotCodes\Langfuse\Testing\Concerns\AssertsTracing;
use VirgilDotCodes\Langfuse\Testing\Concerns\FakesDatasets;
use VirgilDotCodes\Langfuse\Testing\Concerns\FakesExperiments;
use VirgilDotCodes\Langfuse\Testing\Concerns\FakesReads;
use VirgilDotCodes\Langfuse\Tracing\ActiveObservations;
use VirgilDotCodes\Langfuse\Tracing\EncodedSpans;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;
use VirgilDotCodes\Langfuse\Tracing\NullTraceContextResolver;
use VirgilDotCodes\Langfuse\Tracing\OtlpJsonEncoder;
use VirgilDotCodes\Langfuse\Tracing\ScopeStack;

/**
 * Test double mirroring the full LangfuseClientInterface; its weighted method
 * count scales with the interface and is expected to be high.
 *
 * It traces through its own in-memory OpenTelemetry setup - the same tracer
 * provider, attribute mapping and span processor as the real client - so every
 * observation is recorded the moment it ends, exactly as it would be sent.
 * Nothing leaves the process, and nothing needs a Laravel application.
 *
 * Langfuse::fake() hands it the application's tracing owner, open observation
 * registry and scope stack, so the end of the application's unit of work ends
 * what the fake left open together with everything else, while the fake still
 * sees and shuts down only its own. A fake built on its own keeps them apart.
 *
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
class LangfuseFake implements LangfuseClientInterface, UnitOfWorkClientInterface
{
    use AssertsTracing;
    use FakesDatasets;
    use FakesExperiments;
    use FakesReads;

    private readonly RecordingScoreBatcher $batcher;

    private readonly OpenObservationRegistry $observationRegistry;

    private readonly InMemoryExporter $recorded;

    private readonly LangfuseTracing $tracing;

    private readonly LangfuseConfig $tracingConfig;

    private readonly ActiveObservations $activeObservations;

    private LangfuseTrace $currentTrace;

    private bool $shuttingDown = false;

    private bool $authCheckPasses = true;

    /** @var array<PromptInterface> */
    private array $promptResponses = [];

    /** @var array<CreatePromptBody> */
    private array $createdPrompts = [];

    /** @var array<string, self> the fakes of other projects, by name */
    private array $projects = [];

    /** The fake whose project() created this one, which keeps every project's fake. */
    private ?self $origin = null;

    /**
     * @param (Closure(): ((callable(mixed): mixed)|null))|null $mask reads a mask to apply to exported()
     *     when none was set on the fake itself, such as the application's Langfuse::mask()
     * @param string $project the Langfuse project the fake stands in for
     * @param LangfuseTracing|null $application the application's tracing owner, on which the fake marks its project in use
     *     whenever it traces or scores, and whose spans are never the fake's
     * @param OpenObservationRegistry $registry the unit of work's registry the fake's observations register in
     * @param ScopeStack $scopes the unit of work's stack the fake's active observations attach to
     */
    public function __construct(
        private readonly CurrentPromptRegistry $promptRegistry = new CurrentPromptRegistry(),
        private readonly ?LangfuseConfig $config = null,
        private readonly TraceContextResolverInterface $contextResolver = new NullTraceContextResolver(),
        private readonly ?Closure $mask = null,
        private readonly string $project = ProjectsConfig::DEFAULT,
        private readonly ?LangfuseTracing $application = null,
        private readonly OpenObservationRegistry $registry = new OpenObservationRegistry(),
        private readonly ScopeStack $scopes = new ScopeStack(),
    ) {
        $this->batcher = new RecordingScoreBatcher();
        $this->observationRegistry = $registry->ownedBy();
        $this->currentTrace = new NullLangfuseTrace();
        $this->recorded = new InMemoryExporter();

        $this->tracingConfig = self::tracingConfig($config);
        $this->tracing = LangfuseTracing::recordingTo($this->recorded, $this->tracingConfig, $project, $application);
        $this->activeObservations = new ActiveObservations(
            $this->observationRegistry,
            fn(string $name): LangfuseTrace => $this->trace(new TraceBody(name: $name)),
            $this->tracing,
            $project,
            $scopes,
        );
    }

    /**
     * Always on, whatever the application's config says, like the fake itself.
     */
    private static function tracingConfig(?LangfuseConfig $config): LangfuseConfig
    {
        return new LangfuseConfig(
            publicKey: 'pk-fake',
            secretKey: 'sk-fake',
            serviceName: $config->serviceName ?? 'laravel',
            environment: $config?->environment,
            release: $config?->release,
            tracing: $config->tracing ?? new TracingConfig(),
        );
    }

    public function registry(): OpenObservationRegistry
    {
        return $this->observationRegistry;
    }

    public function trace(TraceBody $body): LangfuseTrace
    {
        $this->markInUse();

        return new LangfuseTrace(
            body: $this->applyTraceContext(
                $body->withEnvironment($this->config?->environment)->withRelease($this->config?->release),
            ),
            tracing: $this->tracing,
            batcher: $this->batcher,
            registry: $this->observationRegistry,
            project: $this->project,
        );
    }

    public function createTraceId(?string $seed = null): string
    {
        return $seed === null ? IdGenerator::traceId() : IdGenerator::traceIdFromSeed($seed);
    }

    /**
     * Mirrors LangfuseClient: the resolver fills in userId and sessionId when the
     * body does not set them.
     */
    private function applyTraceContext(TraceBody $body): TraceBody
    {
        $userTracing = $this->config->userTracingEnabled ?? true;
        $sessionTracing = $this->config->sessionTracingEnabled ?? true;

        return $body
            ->withUserId($userTracing ? $this->contextResolver->resolveUserId() : null)
            ->withSessionId($sessionTracing ? $this->contextResolver->resolveSessionId() : null);
    }

    public function currentTrace(): LangfuseTrace
    {
        return $this->currentTrace;
    }

    /**
     * Mirrors LangfuseClient: another project's trace is refused.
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

    public function propagateAttributes(array $attributes, callable $fn): mixed
    {
        return $this->activeObservations->propagate($attributes, $fn);
    }

    public function score(ScoreBody $body): void
    {
        $this->markInUse();

        $this->batcher->enqueueScore($body->withEnvironment($this->config?->environment));
    }

    /**
     * Every observation that has ended, in the order it ended.
     *
     * @return list<RecordedObservation>
     */
    public function observations(): array
    {
        return array_values(array_map(
            fn(SpanDataInterface $span): RecordedObservation => new RecordedObservation($span),
            $this->recorded->getSpans(),
        ));
    }

    /**
     * @return list<ScoreBody>
     */
    public function scores(): array
    {
        return $this->batcher->scores();
    }

    /**
     * Masks what exported() returns, as Langfuse::mask() does for the real
     * client; null stops masking.
     *
     * @param (callable(mixed): mixed)|null $mask
     */
    public function mask(?callable $mask): void
    {
        $this->tracing->mask($mask);
    }

    /**
     * The OTLP/JSON request bodies the real client would post for what has
     * ended so far, decoded, for payload-level assertions.
     *
     * @return list<array<string, mixed>>
     */
    public function exported(): array
    {
        $encoder = new OtlpJsonEncoder(
            mask: fn(): ?callable => $this->tracing->currentMask() ?? ($this->mask === null ? null : ($this->mask)()),
            environment: $this->tracingConfig->environment,
            release: $this->tracingConfig->release,
        );

        return array_map(
            static function (EncodedSpans $body): array {
                /** @var array<string, mixed> $decoded */
                $decoded = json_decode($body->json, true, flags: JSON_THROW_ON_ERROR);

                return $decoded;
            },
            $encoder->encode($this->recorded->getSpans(), $this->tracingConfig->tracing->maxRequestBytes),
        );
    }

    public function flush(): void
    {
        $this->batcher->flush();
    }

    public function flushScores(): void
    {
        $this->batcher->flush();
    }

    /**
     * Mirrors LangfuseClient, except that the observations the fake opened
     * are kept, so assertions still see them once the unit of work is over.
     */
    public function forgetUnitOfWork(): void
    {
        $this->currentTrace = new NullLangfuseTrace();
        $this->promptRegistry->clear();
    }

    /**
     * Mirrors LangfuseClient, except that what was recorded is kept so
     * assertions can still see it.
     */
    public function shutdown(bool $failed = false): void
    {
        if ($this->shuttingDown) {
            return;
        }

        $this->shuttingDown = true;

        try {
            $this->observationRegistry->endAll($failed);
            $this->batcher->flush();
        } finally {
            $this->activeObservations->detachOwn();
            $this->forgetUnitOfWork();
            $this->tracing->clearInUse(Container::getInstance(), $this->project);
            $this->shuttingDown = false;
        }
    }

    private function markInUse(): void
    {
        $this->tracing->markInUse(Container::getInstance(), $this->project);
    }

    /**
     * The fake of the named Langfuse project - this fake for its own project,
     * otherwise one created on first use with its own recordings, prompts and
     * credentials check. Any well-formed name is accepted: the projects need
     * not be configured.
     *
     * @throws InvalidArgumentException for a name a project cannot have
     */
    public function project(string $name): self
    {
        if ($this->origin !== null) {
            return $this->origin->project($name);
        }

        if ($name === $this->project) {
            return $this;
        }

        if (preg_match(ProjectsConfig::NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException(sprintf('"%s" is not a valid Langfuse project name.', $name));
        }

        return $this->projects[$name] ??= $this->fakeOf($name);
    }

    /**
     * The prompt this fake last resolved, which the integrations link to the
     * next generation they record for its project.
     *
     * @internal for the integrations, through LangfuseProjects
     */
    public function pendingPrompts(): CurrentPromptRegistry
    {
        return $this->promptRegistry;
    }

    private function fakeOf(string $project): self
    {
        $fake = new self(
            config: $this->config,
            contextResolver: $this->contextResolver,
            mask: $this->mask,
            project: $project,
            application: $this->application,
            registry: $this->registry,
            scopes: $this->scopes,
        );
        $fake->origin = $this;

        return $fake;
    }

    public function isEnabled(): bool
    {
        return true;
    }

    /**
     * True, like a real client with valid keys, until failAuthCheck().
     */
    public function authCheck(): bool
    {
        return $this->authCheckPasses;
    }

    /**
     * Makes authCheck() return false, like a real client whose keys Langfuse rejects.
     */
    public function failAuthCheck(): self
    {
        $this->authCheckPasses = false;

        return $this;
    }

    public function prompt(
        string $name,
        ?int $version = null,
        ?string $label = null,
        string|array|null $fallback = null,
    ): PromptInterface {
        // Mirrors LangfuseClient: cleared before the lookup, so a missing prompt leaves no
        // earlier prompt pending; set() ignores fallbacks, so a seeded fallback leaves none either.
        $this->promptRegistry->clear();

        if (isset($this->promptResponses[$name])) {
            $this->promptRegistry->set($this->promptResponses[$name]);

            return $this->promptResponses[$name];
        }

        if ($fallback === null) {
            throw PromptNotFoundException::forName($name);
        }

        return is_string($fallback)
            ? PromptFactory::fallbackText($name, $fallback)
            : PromptFactory::fallbackChat($name, $fallback);
    }

    public function createPrompt(CreatePromptBody $body): ?PromptInterface
    {
        $this->createdPrompts[] = $body;

        return PromptFactory::fromApiResponse($body->toArray());
    }

    public function listPrompts(?string $name = null, ?string $label = null, ?int $page = null, ?int $limit = null): ?PromptListResponse
    {
        return PromptListResponse::fromArray([
            'data' => [],
            'meta' => ['totalItems' => 0, 'totalPages' => 0, 'page' => $page ?? 1, 'limit' => $limit ?? 10],
        ]);
    }

    public function withPrompt(PromptInterface $prompt): self
    {
        $this->promptResponses[$prompt->getName()] = $prompt;

        return $this;
    }

    public function assertPromptCreated(?string $name = null): self
    {
        Assert::assertNotEmpty($this->createdPrompts, 'Expected at least one prompt to be created, but none were.');

        if ($name !== null) {
            $names = array_map(fn(CreatePromptBody $p): string => $p->name, $this->createdPrompts);
            Assert::assertContains($name, $names, "Expected a prompt named '{$name}' to be created but it was not.");
        }

        return $this;
    }
}
