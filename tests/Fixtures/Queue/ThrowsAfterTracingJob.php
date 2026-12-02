<?php

declare(strict_types=1);

namespace Tests\Fixtures\Queue;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\LangfuseFacade;

/**
 * A queued job that opens a trace and a child span, flushes nothing, then
 * throws, so the worker releases it for another try.
 */
class ThrowsAfterTracingJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public function handle(): void
    {
        $trace = LangfuseFacade::trace(new TraceBody(name: 'throwing-trace'));
        LangfuseFacade::setCurrentTrace($trace);

        $trace->span(new SpanBody(name: 'throwing-trace-span'));

        throw new \RuntimeException('Job failed after tracing');
    }
}
