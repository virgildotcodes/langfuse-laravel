<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

use Closure;
use OpenTelemetry\Contrib\Otlp\SpanExporter;
use OpenTelemetry\SDK\Trace\SpanDataInterface;

/**
 * Encodes spans as the OTLP/JSON request bodies Langfuse ingests, using the
 * OpenTelemetry SDK's own encoding: hex ids, int64 values as strings, default
 * fields left out. Bodies over the byte budget are split until each fits or
 * carries a single span.
 */
final class OtlpJsonEncoder
{
    private readonly CaptureTransport $transport;

    private readonly SpanExporter $exporter;

    public function __construct()
    {
        $this->transport = new CaptureTransport();
        $this->exporter = new SpanExporter($this->transport);
    }

    /**
     * @param iterable<SpanDataInterface> $spans
     * @param (Closure(EncodedSpans): int)|null $size what a body costs against $maxBytes, its length by default
     * @return list<EncodedSpans>
     */
    public function encode(iterable $spans, int $maxBytes, ?Closure $size = null): array
    {
        $size ??= static fn(EncodedSpans $body): int => strlen($body->json);

        return $this->fit($this->exportCopies($spans), $maxBytes, $size);
    }

    /**
     * The spans as Langfuse receives them, each prepared once however often
     * the batch is split.
     *
     * @param iterable<SpanDataInterface> $spans
     * @return list<SpanDataInterface>
     */
    private function exportCopies(iterable $spans): array
    {
        $copies = [];

        foreach ($spans as $span) {
            $copies[] = $span;
        }

        return $copies;
    }

    /**
     * Halves an oversized batch, keeping span order, until every body fits.
     *
     * @param list<SpanDataInterface> $spans
     * @param Closure(EncodedSpans): int $size
     * @return list<EncodedSpans>
     */
    private function fit(array $spans, int $maxBytes, Closure $size): array
    {
        if ($spans === []) {
            return [];
        }

        $body = $this->encodeOnce($spans);

        if (count($spans) === 1 || $size($body) <= $maxBytes) {
            return [$body];
        }

        $half = intdiv(count($spans), 2);

        return [
            ...$this->fit(array_slice($spans, 0, $half), $maxBytes, $size),
            ...$this->fit(array_slice($spans, $half), $maxBytes, $size),
        ];
    }

    /**
     * @param list<SpanDataInterface> $spans
     */
    private function encodeOnce(array $spans): EncodedSpans
    {
        $this->transport->reset();
        $this->exporter->export($spans)->await();

        return new EncodedSpans($this->transport->payload(), count($spans));
    }
}
