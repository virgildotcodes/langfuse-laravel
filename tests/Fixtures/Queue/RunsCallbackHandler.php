<?php

declare(strict_types=1);

namespace Tests\Fixtures\Queue;

use Illuminate\Contracts\Queue\Job;

/**
 * A queue handler pushed by its "class@method" string, with plain data rather
 * than a job object: it runs the RunsCallbackJob callback its data names.
 */
class RunsCallbackHandler
{
    /**
     * @param array{callback: string} $data
     */
    public function handle(Job $job, array $data): void
    {
        (RunsCallbackJob::$callbacks[$data['callback']])();

        $job->delete();
    }
}
