<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing\Attributes;

use Illuminate\Support\Facades\Log;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use WeakMap;

/**
 * Keeps each metadata map of a span - the attributes under one `*.metadata.`
 * prefix - within AttributeEncoder::MAX_METADATA_KEYS across everything set on
 * it: the observation's own metadata, the trace's, and what
 * Langfuse::propagateAttributes() carries. That leaves room under the span's
 * attribute limit for the name, output, usage and status set later, however
 * many propagated scopes add keys of their own.
 *
 * @phpstan-import-type AttributeMap from AttributeEncoder
 */
final class MetadataCap
{
    private const MARKER = '.metadata.';

    /** @var WeakMap<SpanInterface, true>|null the spans whose dropped keys were reported */
    private static ?WeakMap $reported = null;

    /**
     * Sets the attributes on the span: a metadata key it carries is set again,
     * a new one only while its map has room. The first time a span drops a
     * key, one warning is logged. A span that cannot be read is given them all:
     * it records nothing.
     *
     * @param AttributeMap $attributes
     */
    public static function set(SpanInterface $span, array $attributes): void
    {
        if (! $span instanceof ReadableSpanInterface) {
            $span->setAttributes($attributes);

            return;
        }

        $carried = array_map('strval', array_keys($span->toSpanData()->getAttributes()->toArray()));
        $kept = self::within($carried, $attributes);

        $span->setAttributes($kept);
        self::report($span, count($attributes) - count($kept));
    }

    /**
     * @param list<string> $carried the attribute keys the span carries
     * @param AttributeMap $attributes
     * @return AttributeMap
     */
    private static function within(array $carried, array $attributes): array
    {
        $carriedKeys = array_fill_keys($carried, true);
        $sizes = self::mapSizes($carried);
        $kept = [];

        foreach ($attributes as $key => $value) {
            if (self::admits($key, $carriedKeys, $sizes)) {
                $kept[$key] = $value;
            }
        }

        return $kept;
    }

    /**
     * Whether the key may be set: it is not metadata, the span carries it
     * already, or its map has room - which it then takes.
     *
     * @param array<string, true> $carriedKeys
     * @param array<string, int> $sizes
     */
    private static function admits(string $key, array $carriedKeys, array &$sizes): bool
    {
        $map = self::mapOf($key);

        if ($map === null || isset($carriedKeys[$key])) {
            return true;
        }

        $size = $sizes[$map] ?? 0;

        if ($size >= AttributeEncoder::MAX_METADATA_KEYS) {
            return false;
        }

        $sizes[$map] = $size + 1;

        return true;
    }

    /**
     * @param list<string> $keys
     * @return array<string, int> how many keys each metadata map has
     */
    private static function mapSizes(array $keys): array
    {
        $sizes = [];

        foreach ($keys as $key) {
            $map = self::mapOf($key);

            if ($map !== null) {
                $sizes[$map] = ($sizes[$map] ?? 0) + 1;
            }
        }

        return $sizes;
    }

    /**
     * The prefix of the metadata map the key belongs to, or null for a key
     * that is not metadata.
     */
    private static function mapOf(string $key): ?string
    {
        $position = strpos($key, self::MARKER);

        return $position === false ? null : substr($key, 0, $position + strlen(self::MARKER));
    }

    private static function report(SpanInterface $span, int $dropped): void
    {
        self::$reported ??= new WeakMap();

        if ($dropped === 0 || isset(self::$reported[$span])) {
            return;
        }

        self::$reported[$span] = true;

        Log::warning('Langfuse metadata keys dropped', [
            'dropped' => $dropped,
            'limit' => AttributeEncoder::MAX_METADATA_KEYS,
        ]);
    }
}
