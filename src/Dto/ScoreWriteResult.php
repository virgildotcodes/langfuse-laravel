<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Dto;

/**
 * Outcome of one POST /api/public/scores request. The client logs failures and
 * rejections, so the synchronous batcher can ignore it.
 *
 * `accepted` means the server processed the request and it must not be sent
 * again: a 202, or a 207 that reports which scores it rejected. A failure is
 * `retryable` on 429/502/503/504 and transport errors; the queued job uses it
 * and `retryAfterSeconds` to decide whether to retry. For a failed response the
 * client has already clamped `retryAfterSeconds` to 1-300 and cut `errorMessage`
 * to at most 2 KiB of the body.
 */
readonly class ScoreWriteResult
{
    /**
     * @param list<string> $errors
     */
    public function __construct(
        public bool $accepted,
        public ?int $status = null,
        public ?string $errorMessage = null,
        public int $acceptedScores = 0,
        public int $rejectedScores = 0,
        public array $errors = [],
        public bool $retryable = false,
        public ?int $retryAfterSeconds = null,
    ) {}

    public static function accepted(int $status, int $scores): self
    {
        return new self(accepted: true, status: $status, acceptedScores: $scores);
    }

    /**
     * A 207: the batch was processed, some or all of its scores were rejected,
     * and resending it would not change that.
     *
     * @param list<string> $errors
     */
    public static function partial(int $acceptedScores, int $rejectedScores, array $errors): self
    {
        return new self(
            accepted: true,
            status: 207,
            acceptedScores: $acceptedScores,
            rejectedScores: $rejectedScores,
            errors: $errors,
        );
    }

    public static function failed(int $status, bool $retryable, ?int $retryAfterSeconds = null, ?string $errorMessage = null): self
    {
        return new self(
            accepted: false,
            status: $status,
            errorMessage: $errorMessage,
            retryable: $retryable,
            retryAfterSeconds: $retryAfterSeconds,
        );
    }

    /**
     * No response at all, so the scores may still be valid.
     */
    public static function transportError(string $errorMessage): self
    {
        return new self(accepted: false, errorMessage: $errorMessage, retryable: true);
    }
}
