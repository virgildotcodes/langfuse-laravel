<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use OpenTelemetry\SDK\Trace\LinkInterface;
use OpenTelemetry\SDK\Trace\Sampler\TraceIdRatioBasedSampler;
use OpenTelemetry\SDK\Trace\SamplerInterface;
use OpenTelemetry\SDK\Trace\SamplingResult;

/**
 * The sampler of the package-owned provider: every span is kept or dropped by
 * its trace id at the configured rate, whatever its parent decided, so an
 * upstream "not sampled" flag never drops a Langfuse trace and an upstream
 * "sampled" flag never bypasses the rate. All spans of a trace share the
 * decision because they share the id.
 *
 * The ratio sampler is asked as if for a root span, which is all it decides on,
 * so it does not warn about running as a child sampler; the parent's tracestate
 * is carried over here instead.
 */
final class LangfuseSampler implements SamplerInterface
{
    private readonly TraceIdRatioBasedSampler $ratio;

    public function __construct(float $sampleRate)
    {
        $this->ratio = new TraceIdRatioBasedSampler($sampleRate);
    }

    /**
     * @param AttributesInterface&iterable<string, mixed> $attributes the span's attributes at start
     * @param list<LinkInterface> $links
     */
    public function shouldSample(
        ContextInterface $parentContext,
        string $traceId,
        string $spanName,
        int $spanKind,
        AttributesInterface $attributes,
        array $links,
    ): SamplingResult {
        $result = $this->ratio->shouldSample(Context::getRoot(), $traceId, $spanName, $spanKind, $attributes, $links);

        return new SamplingResult(
            $result->getDecision(),
            $result->getAttributes(),
            Span::fromContext($parentContext)->getContext()->getTraceState(),
        );
    }

    public function getDescription(): string
    {
        return sprintf('LangfuseSampler{%s}', $this->ratio->getDescription());
    }
}
