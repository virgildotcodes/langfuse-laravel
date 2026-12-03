<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Contracts;

use VirgilDotCodes\Langfuse\Dto\OtelExportResult;
use VirgilDotCodes\Langfuse\Dto\Otlp\OtlpExportRequest;

interface OtelTraceApiClientInterface
{
    public function export(OtlpExportRequest $request): OtelExportResult;

    /**
     * @param array<string, mixed> $payload
     */
    public function exportRaw(array $payload): OtelExportResult;

    /**
     * Posts one encoded OTLP/JSON body, unchanged.
     *
     * @param int $spanCount how many spans the body carries, for the logs
     */
    public function send(string $json, int $spanCount): OtelExportResult;
}
