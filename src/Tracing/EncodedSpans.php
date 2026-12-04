<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

/**
 * One OTLP/JSON request body, sent as-is, and how many spans it carries.
 */
final readonly class EncodedSpans
{
    public function __construct(
        public string $json,
        public int $spanCount,
    ) {}
}
