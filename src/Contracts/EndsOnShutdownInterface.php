<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Contracts;

/**
 * An observation that is still being built in memory and has to be exported
 * before the process goes away.
 */
interface EndsOnShutdownInterface
{
    public function endOnShutdown(): void;

    public function hasEnded(): bool;
}
