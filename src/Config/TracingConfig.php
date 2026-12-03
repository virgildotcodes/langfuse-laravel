<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Config;

use InvalidArgumentException;

/**
 * Settings of the OpenTelemetry tracing engine, read from the `langfuse.tracing` array.
 */
readonly class TracingConfig
{
    public const DEFAULT_MAX_REQUEST_BYTES = 4 * 1024 * 1024;

    /**
     * @param float $sampleRate the fraction of traces the package-owned provider keeps, decided by trace id
     * @param int $maxRequestBytes the largest OTLP or score request body sent at once, in bytes
     * @param list<string> $exportScopePrefixes instrumentation scopes, besides the package's own, whose spans are exported
     */
    public function __construct(
        public float $sampleRate = 1.0,
        public int $maxRequestBytes = self::DEFAULT_MAX_REQUEST_BYTES,
        public array $exportScopePrefixes = [],
    ) {}

    /**
     * @param array<array-key, mixed> $config
     */
    public static function fromArray(array $config): self
    {
        return new self(
            sampleRate: self::parseFloat($config['sample_rate'] ?? null, 1.0, 'sample rate'),
            maxRequestBytes: ByteBudget::parse($config['max_request_bytes'] ?? null, self::DEFAULT_MAX_REQUEST_BYTES, 'request byte budget'),
            exportScopePrefixes: self::parseList($config['export_scope_prefixes'] ?? null),
        );
    }

    /**
     * A comma-separated env string or a list from a published config file, with
     * blank entries left out.
     *
     * @return list<string>
     */
    private static function parseList(mixed $value): array
    {
        $items = is_array($value) ? $value : explode(',', is_string($value) ? $value : '');

        $trimmed = array_map(static fn(mixed $item): string => is_string($item) ? trim($item) : '', $items);

        return array_values(array_filter($trimmed, static fn(string $item): bool => $item !== ''));
    }

    /**
     * A value outside 0..1 would silently keep or drop every trace, so it is
     * refused up front, like a malformed environment.
     */
    private static function parseFloat(mixed $value, float $default, string $setting): float
    {
        if ($value === null || $value === '') {
            return $default;
        }

        $ratio = self::toRatio($value);

        if ($ratio === null) {
            throw new InvalidArgumentException(sprintf(
                'Invalid Langfuse %s "%s": it must be a number from 0 to 1.',
                $setting,
                self::describe($value),
            ));
        }

        return $ratio;
    }

    private static function toRatio(mixed $value): ?float
    {
        if (! is_numeric($value)) {
            return null;
        }

        $ratio = (float) $value;

        return $ratio >= 0.0 && $ratio <= 1.0 ? $ratio : null;
    }

    private static function describe(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : get_debug_type($value);
    }
}
