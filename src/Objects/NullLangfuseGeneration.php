<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Objects;

use OpenTelemetry\Context\ContextInterface;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Dto\Usage;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;

class NullLangfuseGeneration extends LangfuseGeneration
{
    public function __construct() {}

    public function getId(): string
    {
        return '';
    }

    public function getTraceId(): string
    {
        return '';
    }

    public function getBody(): GenerationBody
    {
        return new GenerationBody();
    }

    public function hasEnded(): bool
    {
        return true;
    }

    public function update(GenerationBody $body): void {}

    public function storeInContext(ContextInterface $context): ContextInterface
    {
        return $context;
    }

    public function span(SpanBody $span): LangfuseSpan
    {
        return new NullLangfuseSpan();
    }

    public function generation(GenerationBody $generation): LangfuseGeneration
    {
        return new NullLangfuseGeneration();
    }

    public function score(ScoreBody $score): void {}

    public function end(
        ?string $endTime = null,
        mixed $output = null,
        ?Usage $usage = null,
        ?string $statusMessage = null,
        ?ObservationLevel $level = null,
    ): void {}

    public function endOnShutdown(bool $failed = false): void {}
}
