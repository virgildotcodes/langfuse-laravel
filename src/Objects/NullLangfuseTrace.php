<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Objects;

use OpenTelemetry\Context\ContextInterface;
use VirgilDotCodes\Langfuse\Dto\EventBody;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;

/**
 * The "no current trace" sentinel: it starts no span, registers nothing and
 * exports nothing.
 */
class NullLangfuseTrace extends LangfuseTrace
{
    public function __construct() {}

    public function getId(): string
    {
        return '';
    }

    public function getRootObservationId(): string
    {
        return '';
    }

    public function getBody(): TraceBody
    {
        return new TraceBody();
    }

    public function storeInContext(ContextInterface $context): ContextInterface
    {
        return $context;
    }

    public function hasEnded(): bool
    {
        return true;
    }

    public function update(TraceBody $body): void {}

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
