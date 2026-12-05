<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Contracts;

/**
 * A client whose project's work the end of a request or job attempt ends
 * together with every other project's: the end of the unit of work ends the
 * open observations and flushes the spans of every project at once, and asks
 * each client used only for what is its own.
 *
 * @internal for the end of the unit of work
 */
interface UnitOfWorkClientInterface
{
    /**
     * Sends the scores the client has buffered.
     */
    public function flushScores(): void;

    /**
     * Forgets what belongs to the unit of work that ended: the current trace,
     * the pending prompt and the observations it opened.
     */
    public function forgetUnitOfWork(): void;
}
