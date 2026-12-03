<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Contracts;

/**
 * An observation that is still being built in memory and has to be exported
 * before the process goes away.
 */
interface EndsOnShutdownInterface
{
    /**
     * Ends the observation as a WARNING, or as an ERROR when the unit of work
     * it belongs to failed.
     */
    public function endOnShutdown(bool $failed = false): void;

    public function hasEnded(): bool;
}
