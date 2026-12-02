<?php

declare(strict_types=1);

namespace Tests\Fixtures\Queue;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * A queued job that never touches Langfuse.
 */
class PlainJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function handle(): void {}
}
