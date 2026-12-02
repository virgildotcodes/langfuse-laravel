<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Contracts;

use VirgilDotCodes\Langfuse\Dto\ScoreListResponse;
use VirgilDotCodes\Langfuse\Dto\ScoreQuery;
use VirgilDotCodes\Langfuse\Dto\ScoreResponse;
use VirgilDotCodes\Langfuse\Dto\ScoreWriteResult;

interface ScoreApiClientInterface
{
    /**
     * Writes encoded score JSON objects (at most 100) as one JSON array to
     * POST /api/public/scores, byte-for-byte as encoded. Never throws; failures
     * are logged.
     *
     * @param list<string> $scores
     */
    public function send(array $scores): ScoreWriteResult;

    public function get(string $scoreId): ?ScoreResponse;

    public function getMany(?ScoreQuery $query = null): ?ScoreListResponse;

    public function delete(string $scoreId): bool;
}
