<?php

declare(strict_types=1);

namespace Tests\Fixtures\Shutdown;

use Closure;
use VirgilDotCodes\Langfuse\Contracts\EndsOnShutdownInterface;

/**
 * An open observation that records how shutdown ended it and then runs what
 * the test asks of it: throwing, say, or shutting down again.
 */
class ShutdownProbe implements EndsOnShutdownInterface
{
    /** @var list<bool> Whether each ending was after a failure. */
    public array $endings = [];

    /**
     * @param (Closure(self): void)|null $onEnd
     */
    public function __construct(private readonly ?Closure $onEnd = null) {}

    public function endOnShutdown(bool $failed = false): void
    {
        $this->endings[] = $failed;

        if ($this->onEnd !== null) {
            ($this->onEnd)($this);
        }
    }

    public function hasEnded(): bool
    {
        return $this->endings !== [];
    }
}
