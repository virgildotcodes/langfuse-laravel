<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Config;

use InvalidArgumentException;

/**
 * Reads a size limit in bytes. Zero, a negative or a fractional size would
 * split every batch into nothing or past the limit it is meant to keep, so it
 * is refused up front, like a malformed environment.
 */
final readonly class ByteBudget
{
    public static function parse(mixed $value, int $default, string $setting): int
    {
        if ($value === null || $value === '') {
            return $default;
        }

        return self::toPositiveInt($value) ?? throw new InvalidArgumentException(sprintf(
            'Invalid Langfuse %s "%s": it must be a positive whole number of bytes.',
            $setting,
            is_scalar($value) ? (string) $value : get_debug_type($value),
        ));
    }

    private static function toPositiveInt(mixed $value): ?int
    {
        $bytes = is_bool($value) ? false : filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($bytes) ? $bytes : null;
    }
}
