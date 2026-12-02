<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Exceptions;

use RuntimeException;

/**
 * Thrown from a queue job when Langfuse answered with a status that may be
 * retried, so the worker retries the batch instead of dropping it.
 */
class LangfuseExportRetryException extends RuntimeException
{
    public static function forStatus(?int $status, ?string $message = null): self
    {
        return new self(sprintf(
            'Langfuse OTLP export failed with a retryable status (%s): %s',
            $status === null ? 'transport error' : (string) $status,
            $message ?? 'no message',
        ));
    }

    public static function forScores(?int $status, ?string $message = null): self
    {
        return new self(sprintf(
            'Langfuse score write failed with a retryable status (%s): %s',
            $status === null ? 'transport error' : (string) $status,
            $message ?? 'no message',
        ));
    }
}
