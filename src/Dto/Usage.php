<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Dto;

use VirgilDotCodes\Langfuse\Contracts\SerializableInterface;

/**
 * Token and cost counts for a generation. v4 has no usage `unit`, and accepts
 * arbitrary usage and cost keys next to the conventional input/output/total
 * ones (cached tokens, reasoning tokens, ...): pass those through `$details`
 * and `$costDetails`.
 */
readonly class Usage implements SerializableInterface
{
    /**
     * @param array<string, int|float>|null $details
     * @param array<string, int|float>|null $costDetails
     */
    public function __construct(
        public ?int $input = null,
        public ?int $output = null,
        public ?int $total = null,
        public ?float $inputCost = null,
        public ?float $outputCost = null,
        public ?float $totalCost = null,
        public ?array $details = null,
        public ?array $costDetails = null,
    ) {}

    /**
     * Splits an inclusive count into the reported subsets plus the remainder
     * under `$key`, so each token lands in one of Langfuse's exclusive usage
     * buckets and is priced once. Unreported (null) subsets are left out; a
     * subset reported as 0 is kept. When the subsets add up to more than the
     * inclusive count, the count is kept whole and the breakdown dropped, so
     * the priced units never exceed what was reported.
     *
     * @param array<string, int|null> $subsets
     *
     * @return array<string, int>
     */
    public static function exclusiveBuckets(string $key, int $inclusive, array $subsets): array
    {
        $reported = array_filter($subsets, fn(?int $tokens): bool => $tokens !== null);
        $remainder = $inclusive - array_sum($reported);

        if ($remainder < 0) {
            return [$key => $inclusive];
        }

        return [$key => $remainder, ...$reported];
    }

    /**
     * Usage made of exclusive buckets, totalled as their sum.
     *
     * @param array<string, int> $buckets The `input` and `output` buckets plus any breakdown keys,
     *                                    such as `input_cached_tokens` or `output_reasoning_tokens`.
     */
    public static function fromBuckets(array $buckets): self
    {
        $details = array_diff_key($buckets, ['input' => true, 'output' => true]);

        return new self(
            input: $buckets['input'] ?? null,
            output: $buckets['output'] ?? null,
            total: array_sum($buckets),
            details: $details === [] ? null : $details,
        );
    }

    /**
     * Usage keys as Langfuse stores them, conventional keys first.
     *
     * @return array<string, int|float>
     */
    public function usageDetails(): array
    {
        return array_merge(
            array_filter([
                'input' => $this->input,
                'output' => $this->output,
                'total' => $this->total,
            ], fn(mixed $value): bool => $value !== null),
            $this->details ?? [],
        );
    }

    /**
     * @return array<string, int|float>
     */
    public function costDetails(): array
    {
        return array_merge(
            array_filter([
                'input' => $this->inputCost,
                'output' => $this->outputCost,
                'total' => $this->totalCost,
            ], fn(mixed $value): bool => $value !== null),
            $this->costDetails ?? [],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'input' => $this->input,
            'output' => $this->output,
            'total' => $this->total,
            'inputCost' => $this->inputCost,
            'outputCost' => $this->outputCost,
            'totalCost' => $this->totalCost,
            'details' => $this->details,
            'costDetails' => $this->costDetails,
        ], fn(mixed $value): bool => $value !== null);
    }
}
