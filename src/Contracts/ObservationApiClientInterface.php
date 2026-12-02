<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Contracts;

use VirgilDotCodes\Langfuse\Dto\ObservationListResponse;
use VirgilDotCodes\Langfuse\Dto\ObservationQuery;
use VirgilDotCodes\Langfuse\Dto\ObservationResponse;

interface ObservationApiClientInterface
{
    public function get(
        string $observationId,
        ?string $fromStartTime = null,
        ?string $toStartTime = null,
        ?string $fields = null,
    ): ?ObservationResponse;

    public function getMany(?ObservationQuery $query = null): ?ObservationListResponse;
}
