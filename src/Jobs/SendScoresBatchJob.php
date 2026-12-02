<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use VirgilDotCodes\Langfuse\Contracts\ScoreApiClientInterface;

/**
 * Sends one chunk of serialized scores, exactly as the synchronous flush would.
 * Ids and timestamps were fixed when each ScoreBody was created.
 */
class SendScoresBatchJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /**
     * @param list<array<string, mixed>> $scores
     */
    public function __construct(
        public readonly array $scores,
    ) {}

    public function handle(ScoreApiClientInterface $apiClient): void
    {
        $apiClient->send($this->scores);
    }
}
