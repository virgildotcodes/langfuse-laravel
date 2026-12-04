<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Batch;

use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Config\ProjectsConfig;
use VirgilDotCodes\Langfuse\Jobs\SendScoresBatchJob;

/**
 * Hands the encoded scores to the queue, each job naming the batcher's
 * project. Splitting happens before dispatch, so a queued payload stays
 * bounded.
 */
class QueuedScoreBatcher extends AbstractScoreBatcher
{
    public function __construct(
        LangfuseConfig $config,
        private readonly string $project = ProjectsConfig::DEFAULT,
    ) {
        parent::__construct($config);
    }

    protected function scoreChunks(array $scores): array
    {
        return ScoreChunker::forQueue($scores, $this->config->queueMaxPayloadBytes, $this->project, $this->config->queue);
    }

    protected function sendScores(array $scores): void
    {
        SendScoresBatchJob::dispatch($scores, $this->project)
            ->onQueue($this->config->queue);
    }
}
