<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Contracts;

use VirgilDotCodes\Langfuse\Dto\IngestionBatch;
use VirgilDotCodes\Langfuse\Dto\IngestionResponse;
use VirgilDotCodes\Langfuse\Dto\ScoreListResponse;
use VirgilDotCodes\Langfuse\Dto\ScoreQuery;
use VirgilDotCodes\Langfuse\Dto\ScoreResponse;
use VirgilDotCodes\Langfuse\Dto\ScoreWriteResult;

interface ScoreApiClientInterface
{
    /**
     * Writes a batch of `score-create` events.
     */
    public function ingest(IngestionBatch $batch): ?IngestionResponse;

    /**
     * Writes serialized scores (`ScoreBody::toArray()`, at most 100) as one
     * array to POST /api/public/scores. Never throws; failures are logged.
     *
     * @param list<array<string, mixed>> $scores
     */
    public function send(array $scores): ScoreWriteResult;

    public function get(string $scoreId): ?ScoreResponse;

    public function getMany(?ScoreQuery $query = null): ?ScoreListResponse;

    public function delete(string $scoreId): bool;
}
