<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Dto;

/**
 * Outcome of one POST /api/public/scores request. The client logs failures, so
 * the synchronous batcher can ignore it.
 */
readonly class ScoreWriteResult
{
    public function __construct(
        public bool $accepted,
        public ?int $status = null,
        public ?string $errorMessage = null,
    ) {}

    public static function accepted(int $status): self
    {
        return new self(accepted: true, status: $status);
    }

    public static function failed(int $status, ?string $errorMessage = null): self
    {
        return new self(accepted: false, status: $status, errorMessage: $errorMessage);
    }

    /**
     * No response at all, so the scores may still be valid.
     */
    public static function transportError(string $errorMessage): self
    {
        return new self(accepted: false, errorMessage: $errorMessage);
    }
}
