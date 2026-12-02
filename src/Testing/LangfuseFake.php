<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Testing;

use PHPUnit\Framework\Assert;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Contracts\PromptInterface;
use VirgilDotCodes\Langfuse\Contracts\TraceContextResolverInterface;
use VirgilDotCodes\Langfuse\Dto\CreatePromptBody;
use VirgilDotCodes\Langfuse\Dto\PromptFactory;
use VirgilDotCodes\Langfuse\Dto\PromptListResponse;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Exceptions\PromptNotFoundException;
use VirgilDotCodes\Langfuse\Objects\LangfuseTrace;
use VirgilDotCodes\Langfuse\Objects\NullLangfuseTrace;
use VirgilDotCodes\Langfuse\Objects\OpenObservationRegistry;
use VirgilDotCodes\Langfuse\Otlp\OtlpRequestFactory;
use VirgilDotCodes\Langfuse\Prompt\CurrentPromptRegistry;
use VirgilDotCodes\Langfuse\Testing\Concerns\AssertsTracing;
use VirgilDotCodes\Langfuse\Testing\Concerns\FakesDatasets;
use VirgilDotCodes\Langfuse\Testing\Concerns\FakesExperiments;
use VirgilDotCodes\Langfuse\Testing\Concerns\FakesReads;
use VirgilDotCodes\Langfuse\Tracing\NullTraceContextResolver;

/**
 * Test double mirroring the full LangfuseClientInterface; its weighted method
 * count scales with the interface and is expected to be high.
 *
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 */
class LangfuseFake implements LangfuseClientInterface
{
    use AssertsTracing;
    use FakesDatasets;
    use FakesExperiments;
    use FakesReads;

    private readonly RecordingEventBatcher $batcher;

    private readonly OpenObservationRegistry $observationRegistry;

    private LangfuseTrace $currentTrace;

    /** @var array<PromptInterface> */
    private array $promptResponses = [];

    /** @var array<CreatePromptBody> */
    private array $createdPrompts = [];

    public function __construct(
        private readonly CurrentPromptRegistry $promptRegistry = new CurrentPromptRegistry(),
        private readonly ?LangfuseConfig $config = null,
        private readonly TraceContextResolverInterface $contextResolver = new NullTraceContextResolver(),
    ) {
        $this->batcher = new RecordingEventBatcher();
        $this->observationRegistry = new OpenObservationRegistry();
        $this->currentTrace = new NullLangfuseTrace();
    }

    public function recorder(): RecordingEventBatcher
    {
        return $this->batcher;
    }

    public function registry(): OpenObservationRegistry
    {
        return $this->observationRegistry;
    }

    public function trace(TraceBody $body): LangfuseTrace
    {
        return new LangfuseTrace(
            body: $this->applyTraceContext(
                $body->withEnvironment($this->config?->environment)->withRelease($this->config?->release),
            ),
            batcher: $this->batcher,
            registry: $this->observationRegistry,
        );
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

    public function setCurrentTrace(LangfuseTrace $trace): void
    {
        $this->currentTrace = $trace;
    }

    public function score(ScoreBody $body): void
    {
        $this->batcher->enqueueScore($body->withEnvironment($this->config?->environment));
    }

    /**
     * The OTLP request bodies a flush would post, for payload-level assertions.
     *
     * @return array<int, array<string, mixed>>
     */
    public function exported(): array
    {
        $factory = new OtlpRequestFactory($this->config ?? new LangfuseConfig(publicKey: 'pk-fake', secretKey: 'sk-fake'));

        return array_map(
            fn(\VirgilDotCodes\Langfuse\Dto\Otlp\OtlpExportRequest $request): array => $request->toArray(),
            $factory->build($this->batcher->observations()),
        );
    }

    public function flush(): void
    {
        $this->batcher->flush();
    }

    /**
     * Mirrors LangfuseClient, except that the registry keeps what was recorded
     * so assertions can still see it.
     */
    public function shutdown(): void
    {
        $this->observationRegistry->endAll();
        $this->batcher->flush();
        $this->currentTrace = new NullLangfuseTrace();
        $this->promptRegistry->clear();
    }

    public function isEnabled(): bool
    {
        return true;
    }

    public function prompt(
        string $name,
        ?int $version = null,
        ?string $label = null,
        string|array|null $fallback = null,
    ): PromptInterface {
        if (isset($this->promptResponses[$name])) {
            // Mirrors LangfuseClient: set() ignores fallbacks, so a seeded fallback leaves no earlier prompt pending.
            $this->promptRegistry->clear();
            $this->promptRegistry->set($this->promptResponses[$name]);

            return $this->promptResponses[$name];
        }

        if ($fallback === null) {
            throw PromptNotFoundException::forName($name);
        }

        $this->promptRegistry->clear();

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
