<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Objects;

use InvalidArgumentException;

/**
 * What a client accepts as its current trace: one of its own project, or the
 * NullLangfuseTrace that resets it.
 */
final class CurrentTrace
{
    /**
     * @throws InvalidArgumentException for a trace of another project
     */
    public static function accepted(string $project, LangfuseTrace $trace): LangfuseTrace
    {
        if (! $trace instanceof NullLangfuseTrace && $trace->project() !== $project) {
            throw new InvalidArgumentException(sprintf(
                'A trace of the Langfuse project "%s" cannot be the current trace of the project "%s".',
                $trace->project(),
                $project,
            ));
        }

        return $trace;
    }
}
