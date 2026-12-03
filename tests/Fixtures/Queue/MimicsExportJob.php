<?php

declare(strict_types=1);

namespace Tests\Fixtures\Queue;

use VirgilDotCodes\Langfuse\Jobs\SendOtelBatchJob;

/**
 * An application job whose display name is that of the package's span export
 * job; it runs the callback a test registered under its name.
 */
class MimicsExportJob extends RunsCallbackJob
{
    public function displayName(): string
    {
        return SendOtelBatchJob::class;
    }
}
