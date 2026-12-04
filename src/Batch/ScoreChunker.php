<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Batch;

use Illuminate\Support\Facades\Log;
use VirgilDotCodes\Langfuse\Jobs\SendScoresBatchJob;

/**
 * Splits encoded scores into the arrays POST /api/public/scores takes: at most
 * 100 items each, and bounded in bytes. A request chunk stays within the
 * request budget (`langfuse.tracing.max_request_bytes`, shared with span
 * requests) and an oversized score is sent on its own for the server to judge.
 * A queued chunk is sized against the queued job payload
 * (`langfuse.queue_max_payload_bytes`); a score that cannot fit even alone is
 * dropped with a warning.
 */
readonly class ScoreChunker
{
    public const MAX_ITEMS = 100;

    /**
     * Each item costs its JSON plus a separating comma inside `[...]`.
     *
     * @param list<EncodedScore> $scores
     * @return list<list<string>>
     */
    public static function forRequests(array $scores, int $maxBytes): array
    {
        $sized = array_map(
            fn(EncodedScore $score): array => [$score->json, strlen($score->json) + 1],
            $scores,
        );

        return self::split($sized, $maxBytes, 2);
    }

    /**
     * Sized as the job that carries them: for the same project, on the same
     * queue.
     *
     * @param list<EncodedScore> $scores
     * @return list<list<string>>
     */
    public static function forQueue(array $scores, int $maxBytes, string $project, ?string $queue): array
    {
        $baseBytes = QueuedJobSize::forJob((new SendScoresBatchJob([], $project))->onQueue($queue));
        $sized = [];

        foreach ($scores as $score) {
            $size = QueuedJobSize::escaped(serialize($score->json)) + strlen('i:' . self::MAX_ITEMS . ';');

            if ($baseBytes + $size > $maxBytes) {
                self::warnTooLargeToQueue($score, $baseBytes + $size);

                continue;
            }

            $sized[] = [$score->json, $size];
        }

        return self::split($sized, $maxBytes, $baseBytes);
    }

    /**
     * @param list<array{0: string, 1: int}> $sized
     * @return list<list<string>>
     */
    private static function split(array $sized, int $maxBytes, int $baseBytes): array
    {
        $chunks = [];
        $current = [];
        $bytes = $baseBytes;

        foreach ($sized as [$score, $size]) {
            if (self::isFull($current, $bytes + $size, $maxBytes)) {
                $chunks[] = $current;
                $current = [];
                $bytes = $baseBytes;
            }

            $current[] = $score;
            $bytes += $size;
        }

        return $current === [] ? $chunks : [...$chunks, $current];
    }

    /**
     * @param list<string> $current
     */
    private static function isFull(array $current, int $bytes, int $maxBytes): bool
    {
        return $current !== [] && (count($current) >= self::MAX_ITEMS || $bytes > $maxBytes);
    }

    private static function warnTooLargeToQueue(EncodedScore $score, int $bytes): void
    {
        Log::warning('Langfuse score too large to queue, dropped', [
            'scoreId' => $score->id,
            'bytes' => $bytes,
        ]);
    }
}
