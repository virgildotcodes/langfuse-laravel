<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

use Closure;
use Illuminate\Support\Facades\Log;
use OpenTelemetry\Contrib\Otlp\SpanExporter;
use OpenTelemetry\SDK\Trace\Event;
use OpenTelemetry\SDK\Trace\EventInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use Throwable;

/**
 * Encodes spans as the OTLP/JSON request bodies Langfuse ingests, using the
 * OpenTelemetry SDK's own encoding: hex ids, int64 values as strings, default
 * fields left out. Bodies over the byte budget are split until each fits or
 * carries a single span.
 *
 * Spans are encoded as Langfuse receives them: content masked by the
 * application's mask, and the configured environment and release added where a
 * span has none. Only this copy changes; the spans themselves stay as the
 * application's other exporters see them.
 */
final class OtlpJsonEncoder
{
    /**
     * Span attributes holding content the mask covers, besides every
     * `langfuse.*` metadata key and the flattened `gen_ai.prompt.*` and
     * `gen_ai.completion.*` keys.
     */
    private const CONTENT_KEYS = [
        'langfuse.observation.input',
        'langfuse.observation.output',
        'langfuse.trace.input',
        'langfuse.trace.output',
        'gen_ai.input.messages',
        'gen_ai.output.messages',
        'gen_ai.system_instructions',
        'gen_ai.prompt',
        'gen_ai.completion',
        'gen_ai.tool.call.arguments',
        'gen_ai.tool.call.result',
    ];

    private readonly CaptureTransport $transport;

    private readonly SpanExporter $exporter;

    /** @var array<non-empty-string, string> */
    private readonly array $defaults;

    /**
     * @param (Closure(): ((callable(mixed): mixed)|null))|null $mask reads the mask to apply, on every encode
     * @param string|null $environment added to a span without `langfuse.environment`
     * @param string|null $release added to a span without `langfuse.release`
     */
    public function __construct(
        private readonly ?Closure $mask = null,
        ?string $environment = null,
        ?string $release = null,
    ) {
        $this->transport = new CaptureTransport();
        $this->exporter = new SpanExporter($this->transport);
        $this->defaults = array_filter(
            ['langfuse.environment' => $environment, 'langfuse.release' => $release],
            fn(?string $value): bool => $value !== null,
        );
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
        $mask = $this->mask === null ? null : ($this->mask)();
        $copies = [];

        foreach ($spans as $span) {
            $copies[] = $this->exportCopy($span, $mask);
        }

        $kept = array_values(array_filter($copies, fn(?SpanDataInterface $copy): bool => $copy !== null));
        $dropped = count($copies) - count($kept);

        if ($dropped > 0) {
            $this->warnAboutDroppedSpans($dropped);
        }

        return $kept;
    }

    /**
     * A fake used outside a Laravel application has no log to warn in, and
     * still returns the spans that were kept.
     */
    private function warnAboutDroppedSpans(int $dropped): void
    {
        $app = Log::getFacadeApplication();

        if ($app !== null && $app->bound('log')) {
            Log::warning('Langfuse mask failed, spans dropped', ['dropped' => $dropped]);
        }
    }

    /**
     * The span as Langfuse receives it, or null when the mask throws on it:
     * a span the mask cannot handle is left out rather than sent unmasked.
     *
     * @param (callable(mixed): mixed)|null $mask
     */
    private function exportCopy(SpanDataInterface $span, ?callable $mask): ?SpanDataInterface
    {
        $attributes = $span->getAttributes();
        $values = $attributes->toArray();
        $events = $span->getEvents();

        if ($mask !== null) {
            try {
                $values = $this->masked($values, $mask, $this->isContent(...));
                $events = array_map(fn(EventInterface $event): EventInterface => $this->maskedEvent($event, $mask), $events);
            } catch (Throwable) {
                return null;
            }
        }

        return new ExportSpanData(
            $span,
            new ExportAttributes($values + $this->defaults, $attributes->getDroppedAttributesCount()),
            $events,
        );
    }

    /**
     * A GenAI event carries content in any attribute, so all of them are masked.
     *
     * @param callable(mixed): mixed $mask
     */
    private function maskedEvent(EventInterface $event, callable $mask): EventInterface
    {
        if (! str_starts_with($event->getName(), 'gen_ai.')) {
            return $event;
        }

        $attributes = $event->getAttributes();
        $values = $this->masked($attributes->toArray(), $mask, static fn(): bool => true);

        return new Event(
            $event->getName(),
            $event->getEpochNanos(),
            new ExportAttributes($values, $attributes->getDroppedAttributesCount()),
        );
    }

    /**
     * Each selected value replaced by what the mask returns for it: null
     * removes the attribute, anything but a scalar is sent as JSON.
     *
     * @param array<array-key, mixed> $values
     * @param callable(mixed): mixed $mask
     * @param Closure(string): bool $selects
     * @return array<array-key, mixed>
     */
    private function masked(array $values, callable $mask, Closure $selects): array
    {
        $masked = [];

        foreach ($values as $key => $value) {
            $masked[$key] = $selects((string) $key) ? $this->sendable($mask($value)) : $value;
        }

        // Attribute values are never null, so only the mask removes any.
        return array_filter($masked, fn(mixed $value): bool => $value !== null);
    }

    private function sendable(mixed $result): mixed
    {
        return $result === null || is_scalar($result)
            ? $result
            : json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function isContent(string $key): bool
    {
        return in_array($key, self::CONTENT_KEYS, true)
            || preg_match('/^(langfuse\.(.*\.)?metadata(\.|$)|gen_ai\.(prompt|completion)\.)/', $key) === 1;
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
