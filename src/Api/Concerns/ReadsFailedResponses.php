<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Api\Concerns;

use Illuminate\Http\Client\Response;

/**
 * What a failed write response is allowed to tell the caller: a retry delay
 * the queue can live with, and a body short enough to log and keep.
 */
trait ReadsFailedResponses
{
    /** The shortest and longest delay a `Retry-After` may ask for; the jobs' longest backoff is also five minutes. */
    private const RETRY_AFTER_MIN_SECONDS = 1;

    private const RETRY_AFTER_MAX_SECONDS = 300;

    /** A proxy's HTML error page can be many kilobytes; this much of it is enough to diagnose. */
    private const BODY_LIMIT_BYTES = 2048;

    private const TRUNCATION_MARKER = '…[truncated]';

    /**
     * A `Retry-After` in seconds, clamped so a broken or hostile value neither
     * retries at once nor parks the batch for days. An HTTP date is ignored.
     */
    private function retryAfter(Response $response): ?int
    {
        $header = $response->header('Retry-After');

        if (! ctype_digit($header)) {
            return null;
        }

        return max(self::RETRY_AFTER_MIN_SECONDS, min(self::RETRY_AFTER_MAX_SECONDS, (int) $header));
    }

    /**
     * The response body, cut on a UTF-8 character boundary and marked when it
     * was cut, at most 2 KiB with the marker.
     */
    private function truncatedBody(Response $response): string
    {
        $body = $response->body();

        if (strlen($body) <= self::BODY_LIMIT_BYTES) {
            return $body;
        }

        $cut = substr($body, 0, self::BODY_LIMIT_BYTES - strlen(self::TRUNCATION_MARKER));

        // Drops a trailing UTF-8 lead byte left without all its continuation
        // bytes. Plain byte work: the mbstring polyfill has no mb_strcut().
        $whole = preg_replace('/(?:[\xC0-\xDF]|[\xE0-\xEF][\x80-\xBF]?|[\xF0-\xF7][\x80-\xBF]{0,2})\z/', '', $cut);

        return ($whole ?? $cut) . self::TRUNCATION_MARKER;
    }
}
