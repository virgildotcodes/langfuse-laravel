<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Batch;

/**
 * One score encoded once, at enqueue, into the JSON object that is sent as-is:
 * object shapes, keys and numbers stay byte-for-byte what was encoded. The id
 * is kept alongside for logging, so the JSON is never decoded again.
 */
readonly class EncodedScore
{
    public function __construct(
        public string $id,
        public string $json,
    ) {}
}
