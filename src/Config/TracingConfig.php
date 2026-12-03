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
     * @param int $maxRequestBytes the largest OTLP or score request body sent at once, in bytes
     */
    public function __construct(
        public float $sampleRate = 1.0,
        public int $maxRequestBytes = self::DEFAULT_MAX_REQUEST_BYTES,
    ) {}

    /**
     * @param array<array-key, mixed> $config
     */
    public static function fromArray(array $config): self
    {
        return new self(
            sampleRate: self::parseFloat($config['sample_rate'] ?? null, 1.0, 'sample rate'),
            maxRequestBytes: ByteBudget::parse($config['max_request_bytes'] ?? null, self::DEFAULT_MAX_REQUEST_BYTES, 'request byte budget'),
        );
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
