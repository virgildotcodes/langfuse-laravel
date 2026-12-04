<?php

declare(strict_types=1);

namespace Tests\Support;

use VirgilDotCodes\Langfuse\Enums\ObservationType;
use VirgilDotCodes\Langfuse\Testing\LangfuseFake;
use VirgilDotCodes\Langfuse\Testing\RecordedObservation;

/**
 * Picks observations out of what a fake recorded.
 */
final class RecordedObservations
{
    /**
     * @return list<RecordedObservation>
     */
    public static function ofType(LangfuseFake $fake, ObservationType $type): array
    {
        return array_values(array_filter(
            $fake->observations(),
            fn(RecordedObservation $observation): bool => $observation->type() === $type,
        ));
    }
}
