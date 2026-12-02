<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Batch;

use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Contracts\OtelTraceApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\ScoreApiClientInterface;
use VirgilDotCodes\Langfuse\Dto\IngestionBatch;
use VirgilDotCodes\Langfuse\Dto\Otlp\OtlpExportRequest;
use VirgilDotCodes\Langfuse\Otlp\OtlpRequestFactory;

/**
 * Sends the batch inside the current process.
 */
class EventBatcher extends AbstractEventBatcher
{
    public function __construct(
        private readonly OtelTraceApiClientInterface $otelClient,
        private readonly ScoreApiClientInterface $scoreApiClient,
        LangfuseConfig $config,
        OtlpRequestFactory $requestFactory,
        ScoreBatchFactory $scoreBatchFactory,
    ) {
        parent::__construct($config, $requestFactory, $scoreBatchFactory);
    }

    protected function sendObservations(OtlpExportRequest $request): void
    {
        $this->otelClient->export($request);
    }

    protected function sendScores(IngestionBatch $batch): void
    {
        $this->scoreApiClient->ingest($batch);
    }
}
