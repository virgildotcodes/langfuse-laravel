<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Batch;

use Illuminate\Support\Facades\Log;
use VirgilDotCodes\Langfuse\Jobs\SendScoresBatchJob;

/**
 * Splits encoded scores into the arrays POST /api/public/scores takes: at most
 * 100 items each, and bounded in bytes. A request chunk stays below 4 MB of
 * JSON and an oversized score is sent on its own for the server to judge. A
 * queued chunk is sized against the encoded job payload, so it fits a ~1 MB
 * queue message; a score that cannot fit even alone is dropped with a warning.
 */
readonly class ScoreChunker
{
    public const MAX_ITEMS = 100;

    public const MAX_REQUEST_BYTES = 4 * 1024 * 1024;

    public const MAX_QUEUED_BYTES = 900 * 1024;

    /**
     * Each item costs its JSON plus a separating comma inside `[...]`.
     *
     * @param list<EncodedScore> $scores
     * @return list<list<string>>
     */
    public static function forRequests(array $scores): array
    {
        $sized = array_map(
            fn(EncodedScore $score): array => [$score->json, strlen($score->json) + 1],
            $scores,
        );

        return self::split($sized, self::MAX_REQUEST_BYTES, 2);
    }

    /**
     * @param list<EncodedScore> $scores
     * @return list<list<string>>
     */
    public static function forQueue(array $scores): array
    {
        $baseBytes = self::queuedSize(serialize(new SendScoresBatchJob([])));
        $sized = [];

        foreach ($scores as $score) {
            $size = self::queuedSize(serialize($score->json)) + strlen('i:' . self::MAX_ITEMS . ';');

            if ($baseBytes + $size > self::MAX_QUEUED_BYTES) {
                self::warnTooLargeToQueue($score, $baseBytes + $size);

                continue;
            }

            $sized[] = [$score->json, $size];
        }

        return self::split($sized, self::MAX_QUEUED_BYTES, $baseBytes);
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

    /**
     * The queue stores the serialized job as a JSON string, the way
     * Illuminate\Queue\Queue::createPayload encodes it. Encoded scores are
     * valid UTF-8, so this cannot fail.
     */
    private static function queuedSize(string $serialized): int
    {
        return strlen(json_encode($serialized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) - 2;
    }

    private static function warnTooLargeToQueue(EncodedScore $score, int $bytes): void
    {
        Log::warning('Langfuse score too large to queue, dropped', [
            'scoreId' => $score->id,
            'bytes' => $bytes,
        ]);
    }
}
