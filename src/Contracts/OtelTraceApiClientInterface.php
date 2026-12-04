<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Contracts;

use VirgilDotCodes\Langfuse\Dto\OtelExportResult;

interface OtelTraceApiClientInterface
{
    /**
     * Posts one encoded OTLP/JSON body, unchanged.
     *
     * @param int $spanCount how many spans the body carries, for the logs
     */
    public function send(string $json, int $spanCount): OtelExportResult;
}
