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
 * A queued job that opens a trace, ends a span under it and leaves the trace
 * open for the end of the attempt; optionally released back onto the queue.
 */
class TracesLangfuseJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(
        public readonly string $traceName = 'queued-trace',
        public readonly bool $releaseForRetry = false,
    ) {}

    public function handle(): void
    {
        $trace = LangfuseFacade::trace(new TraceBody(name: $this->traceName));
        LangfuseFacade::setCurrentTrace($trace);

        $trace->span(new SpanBody(name: $this->traceName . '-span'))->end();

        if ($this->releaseForRetry) {
            $this->release(60);
        }
    }
}
