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
}
