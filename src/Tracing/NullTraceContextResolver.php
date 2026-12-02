<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

use VirgilDotCodes\Langfuse\Contracts\TraceContextResolverInterface;

class NullTraceContextResolver implements TraceContextResolverInterface
{
    public function resolveUserId(): ?string
    {
        return null;
    }

    public function resolveSessionId(): ?string
    {
        return null;
    }
}
