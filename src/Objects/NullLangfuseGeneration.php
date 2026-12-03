<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Objects;

use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\ScoreBody;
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
