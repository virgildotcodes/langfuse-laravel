<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Batch;

use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Contracts\OtelTraceApiClientInterface;
use VirgilDotCodes\Langfuse\Contracts\ScoreApiClientInterface;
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
    ) {
        parent::__construct($config, $requestFactory);
    }

    protected function sendObservations(OtlpExportRequest $request): void
    {
        $this->otelClient->export($request);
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
