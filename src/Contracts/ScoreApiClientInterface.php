<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Contracts;

use VirgilDotCodes\Langfuse\Dto\IngestionBatch;
use VirgilDotCodes\Langfuse\Dto\IngestionResponse;
use VirgilDotCodes\Langfuse\Dto\ScoreListResponse;
use VirgilDotCodes\Langfuse\Dto\ScoreQuery;
use VirgilDotCodes\Langfuse\Dto\ScoreResponse;

interface ScoreApiClientInterface
{
    /**
     * Writes a batch of `score-create` events.
     */
    public function ingest(IngestionBatch $batch): ?IngestionResponse;

    public function get(string $scoreId): ?ScoreResponse;

    public function getMany(?ScoreQuery $query = null): ?ScoreListResponse;

    public function delete(string $scoreId): bool;
}
