<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Contracts;

use VirgilDotCodes\Langfuse\Dto\CreateDatasetBody;
use VirgilDotCodes\Langfuse\Dto\DatasetListResponse;
use VirgilDotCodes\Langfuse\Dto\DatasetResponse;

interface DatasetApiClientInterface
{
    public function get(string $datasetName): ?DatasetResponse;

    public function list(?int $page = null, ?int $limit = null): ?DatasetListResponse;

    public function create(CreateDatasetBody $body): ?DatasetResponse;
}
