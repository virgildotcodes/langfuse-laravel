<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing\Attributes;

use Illuminate\Support\Facades\Log;

/**
 * Turns PHP values into OpenTelemetry attribute values. Scalars keep their type,
 * anything else is JSON encoded into a string; encoding failures fall back to
 * readable text, because mapping an observation must never throw.
 *
 * @phpstan-type AttributeValue string|bool|int|float|list<string|bool|int|float>
 * @phpstan-type AttributeMap array<non-empty-string, AttributeValue>
 */
final class AttributeEncoder
{
    /**
     * Keys kept per metadata map, leaving room under the span's attribute limit
     * for the output, usage, cost, level and status written when it ends.
     */
    public const MAX_METADATA_KEYS = 64;

    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /**
     * Scalars keep their type, everything else becomes a JSON string.
     */
    public function scalar(mixed $value): string|bool|int|float|null
    {
        return $value === null || is_scalar($value) ? $value : $this->json($value);
    }

    /**
     * Free text: strings are passed through as-is, everything else is JSON encoded.
     */
    public function text(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return is_string($value) ? $value : $this->json($value);
    }

    /**
     * @param array<int, mixed>|null $values
     * @return list<string>|null
     */
    public function stringList(?array $values): ?array
    {
        if ($values === null || $values === []) {
            return null;
        }

        return array_map(fn(mixed $value): string => $this->text($value) ?? 'null', array_values($values));
    }

    /**
     * One attribute per top-level key, so each stays filterable in Langfuse;
     * nested values are stored as JSON strings. Only the first $limit keys
     * with a value are kept.
     *
     * @param non-empty-string $prefix
     * @param array<string, mixed>|null $metadata
     * @return AttributeMap
     */
    public function metadata(string $prefix, ?array $metadata, ?int $limit = self::MAX_METADATA_KEYS): array
    {
        $attributes = [];

        foreach (array_slice($this->withValues($metadata), 0, $limit, true) as $key => $value) {
            $attributes[$prefix . $key] = $this->scalar($value);
        }

        return $this->withoutNulls($attributes);
    }

    /**
     * How many keys metadata() leaves out of the given maps together.
     *
     * @param array<string, mixed>|null ...$maps
     */
    public function droppedMetadataKeys(?array ...$maps): int
    {
        return array_sum(array_map(
            fn(?array $metadata): int => max(0, count($this->withValues($metadata)) - self::MAX_METADATA_KEYS),
            $maps,
        ));
    }

    /**
     * @param array<non-empty-string, AttributeValue|null> $attributes
     * @return AttributeMap
     */
    public function withoutNulls(array $attributes): array
    {
        return array_filter($attributes, fn(mixed $value): bool => $value !== null);
    }

    public function json(mixed $value): string
    {
        try {
            return json_encode($value, self::JSON_FLAGS);
        } catch (\Throwable $throwable) {
            Log::warning('Langfuse attribute encoding failed', ['message' => $throwable->getMessage()]);

            return print_r($value, true);
        }
    }

    /**
     * @param array<string, mixed>|null $metadata
     * @return array<string, mixed>
     */
    private function withValues(?array $metadata): array
    {
        return array_filter($metadata ?? [], fn(mixed $value): bool => $value !== null);
    }
}
