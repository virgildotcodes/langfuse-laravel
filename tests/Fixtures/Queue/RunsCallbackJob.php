<?php

declare(strict_types=1);

namespace Tests\Fixtures\Queue;

use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * A queued job that runs the callback a test registered under its name, so a
 * test can describe what one job attempt does next to what it asserts.
 */
class RunsCallbackJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    /** @var array<string, Closure(): void> */
    public static array $callbacks = [];

    public function __construct(public readonly string $callback) {}

    public function handle(): void
    {
        (self::$callbacks[$this->callback])();
    }
}
