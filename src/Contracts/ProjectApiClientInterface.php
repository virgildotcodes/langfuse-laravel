<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Contracts;

interface ProjectApiClientInterface
{
    /**
     * Asks GET /api/public/projects which project the configured keys belong
     * to: true only when Langfuse names one. Otherwise logs one warning naming
     * $project and why - the status or the kind of failure, never the keys -
     * and returns false. Sends nothing, and returns false, when Langfuse is
     * disabled (silently) or a key is missing. Never throws.
     */
    public function authCheck(string $project): bool;
}
