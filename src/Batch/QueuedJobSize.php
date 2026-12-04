<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Batch;

/**
 * Estimates how many bytes a job takes once queued, against
 * `langfuse.queue_max_payload_bytes`: the serialized job as the JSON string the
 * queue stores it in (Illuminate\Queue\Queue::createPayload), plus an allowance
 * for the rest of the envelope - uuid, display name, retry settings and what
 * payload hooks add. Hooks that add more than the allowance, such as a large
 * Laravel Context, still push a payload over the budget; the JobQueueing
 * listener logs those.
 */
final class QueuedJobSize
{
    public const ENVELOPE_BYTES = 2 * 1024;

    public static function forJob(object $job): int
    {
        return self::escaped(serialize($job)) + self::ENVELOPE_BYTES;
    }

    /**
     * The bytes a serialized value takes inside the queued JSON string. Package
     * jobs carry valid UTF-8, so the encoding cannot fail.
     */
    public static function escaped(string $serialized): int
    {
        return strlen(json_encode($serialized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) - 2;
    }
}
