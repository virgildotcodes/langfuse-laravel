<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Objects;

use OpenTelemetry\Context\ContextInterface;
use VirgilDotCodes\Langfuse\Dto\EventBody;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;

class NullLangfuseSpan extends LangfuseSpan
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

    public function getBody(): SpanBody
    {
        return new SpanBody();
    }

    public function hasEnded(): bool
    {
        return true;
    }

    public function update(SpanBody $body): void {}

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

    public function event(EventBody $event): void {}

    public function score(ScoreBody $score): void {}

    public function end(
        ?string $endTime = null,
        mixed $output = null,
        ?string $statusMessage = null,
        ?ObservationLevel $level = null,
    ): void {}

    public function endOnShutdown(bool $failed = false): void {}
}
