<?php

declare(strict_types=1);

namespace Tests\Fixtures\Queue;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\LangfuseFacade;

/**
 * A queued job that records a span on whatever trace is current, as a job run
 * inline from a request would.
 */
class SpansCurrentTraceJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function handle(): void
    {
        LangfuseFacade::currentTrace()->span(new SpanBody(name: 'nested-job-span'))->end();
    }
}
