<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Batch;

use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Contracts\ScoreApiClientInterface;

/**
 * Sends the scores inside the current process.
 */
class ScoreBatcher extends AbstractScoreBatcher
{
    public function __construct(
        private readonly ScoreApiClientInterface $scoreApiClient,
        LangfuseConfig $config,
    ) {
        parent::__construct($config);
    }

    protected function scoreChunks(array $scores): array
    {
        return ScoreChunker::forRequests($scores, $this->config->tracing->maxRequestBytes);
    }

    protected function sendScores(array $scores): void
    {
        $this->scoreApiClient->send($scores);
    }
}
