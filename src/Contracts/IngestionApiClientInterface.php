<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Contracts;

use VirgilDotCodes\Langfuse\Dto\IngestionBatch;
use VirgilDotCodes\Langfuse\Dto\IngestionResponse;

interface IngestionApiClientInterface
{
    public function send(IngestionBatch $batch): ?IngestionResponse;

    /**
     * @param array<string, mixed> $payload
     */
    public function sendRaw(array $payload): ?IngestionResponse;
}
