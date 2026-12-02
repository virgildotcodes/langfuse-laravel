<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Contracts;

use VirgilDotCodes\Langfuse\Dto\MetricQuery;
use VirgilDotCodes\Langfuse\Dto\MetricsResponse;

interface MetricsApiClientInterface
{
    public function query(MetricQuery $query): ?MetricsResponse;
}
