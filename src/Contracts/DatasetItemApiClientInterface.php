<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Contracts;

use VirgilDotCodes\Langfuse\Dto\CreateDatasetItemBody;
use VirgilDotCodes\Langfuse\Dto\DatasetItemListResponse;
use VirgilDotCodes\Langfuse\Dto\DatasetItemQuery;
use VirgilDotCodes\Langfuse\Dto\DatasetItemResponse;

interface DatasetItemApiClientInterface
{
    public function get(string $id): ?DatasetItemResponse;

    public function list(?DatasetItemQuery $query = null): ?DatasetItemListResponse;

    public function create(CreateDatasetItemBody $body): ?DatasetItemResponse;

    public function delete(string $id): bool;
}
