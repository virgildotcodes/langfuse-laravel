<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

use IteratorAggregate;
use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use Traversable;

/**
 * The attributes of a span or event as Langfuse receives them: the values of
 * the export copy, with the count the span's own limits dropped, so masking or
 * an added attribute never hides that the application lost some.
 *
 * @implements IteratorAggregate<non-empty-string, mixed>
 */
final class ExportAttributes implements AttributesInterface, IteratorAggregate
{
    /**
     * @param array<non-empty-string, mixed> $values
     */
    public function __construct(
        private readonly array $values,
        private readonly int $droppedAttributesCount,
    ) {}

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->values);
    }

    public function get(string $name): mixed
    {
        return $this->values[$name] ?? null;
    }

    public function count(): int
    {
        return count($this->values);
    }

    /**
     * @return Traversable<non-empty-string, mixed>
     */
    public function getIterator(): Traversable
    {
        yield from $this->values;
    }

    /**
     * @return array<non-empty-string, mixed>
     */
    public function toArray(): array
    {
        return $this->values;
    }

    public function getDroppedAttributesCount(): int
    {
        return $this->droppedAttributesCount;
    }
}
