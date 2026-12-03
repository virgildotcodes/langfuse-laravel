<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

use Illuminate\Support\Facades\Log;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Trace\RandomIdGenerator;
use VirgilDotCodes\Langfuse\Dto\EventBody;
use VirgilDotCodes\Langfuse\Dto\Timestamp;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\Tracing\Attributes\AttributeEncoder;

/**
 * The OpenTelemetry span behind one observation handle. Handles never make
 * their span the active one: a child names its parent explicitly, so code that
 * runs between a handle's start and end keeps the context it had.
 *
 * Times arrive as the ISO 8601 strings of the body DTOs and are sent as
 * nanoseconds; one that cannot be parsed is replaced by the current time, with
 * a warning, because tracing must never throw.
 *
 * @phpstan-import-type AttributeMap from AttributeEncoder
 */
final class ObservationSpan
{
    /**
     * Makes a span the root of its trace in Langfuse even though it has a parent.
     */
    public const AS_ROOT_ATTRIBUTE = 'langfuse.internal.as_root';

    private function __construct(
        private readonly SpanInterface $span,
    ) {}

    /**
     * The root of a trace. With a requested trace id it starts that trace under
     * a stand-in remote parent and is marked as the root; otherwise it nests
     * under the active span, if there is one, or starts a new trace.
     */
    public static function root(TracerInterface $tracer, ?string $name, ?string $traceId, string $startTime): self
    {
        $builder = $tracer->spanBuilder(self::spanName($name))
            ->setStartTimestamp(self::nanos($startTime));

        if ($traceId !== null) {
            $builder->setParent(self::seededParent($traceId))->setAttribute(self::AS_ROOT_ATTRIBUTE, true);
        }

        return new self($builder->startSpan());
    }

    /**
     * @param AttributeMap $attributes
     */
    public static function child(
        TracerInterface $tracer,
        self $parent,
        ?string $name,
        array $attributes,
        string $startTime,
    ): self {
        return new self($tracer->spanBuilder(self::spanName($name))
            ->setParent($parent->span->storeInContext(Context::getRoot()))
            ->setAttributes($attributes)
            ->setStartTimestamp(self::nanos($startTime))
            ->startSpan());
    }

    /**
     * An event: a span that starts and ends at the event's time.
     *
     * @param AttributeMap $attributes
     */
    public static function event(TracerInterface $tracer, self $parent, EventBody $event, array $attributes): void
    {
        self::child($tracer, $parent, $event->name ?? 'event', $attributes, $event->startTime)
            ->end($event->startTime, $event->level, $event->statusMessage);
    }

    public function spanId(): string
    {
        return $this->span->getContext()->getSpanId();
    }

    public function traceId(): string
    {
        return $this->span->getContext()->getTraceId();
    }

    /**
     * Whether the SDK gave the span real ids: not when tracing is disabled.
     */
    public function hasValidIds(): bool
    {
        return $this->span->getContext()->isValid();
    }

    /**
     * @param AttributeMap $attributes
     */
    public function setAttributes(array $attributes): void
    {
        $this->span->setAttributes($attributes);
    }

    /**
     * Renames the span to the name an update gives; no name leaves it as it is.
     */
    public function rename(?string $name): void
    {
        if ($name !== null && $name !== '') {
            $this->span->updateName($name);
        }
    }

    /**
     * An ERROR level also marks the span itself as failed.
     */
    public function end(string $endTime, ?ObservationLevel $level, ?string $statusMessage): void
    {
        if ($level === ObservationLevel::ERROR) {
            $this->span->setStatus(StatusCode::STATUS_ERROR, $statusMessage);
        }

        $this->span->end(self::nanos($endTime));
    }

    private static function seededParent(string $traceId): ContextInterface
    {
        $parent = SpanContext::createFromRemoteParent(
            $traceId,
            (new RandomIdGenerator())->generateSpanId(),
            TraceFlags::SAMPLED,
        );

        return Span::wrap($parent)->storeInContext(Context::getRoot());
    }

    /**
     * @return non-empty-string
     */
    private static function spanName(?string $name): string
    {
        return $name === null || $name === '' ? 'span' : $name;
    }

    private static function nanos(string $iso): int
    {
        $nanoseconds = Timestamp::toUnixNano($iso);

        if ($nanoseconds === null) {
            Log::warning('Langfuse timestamp could not be parsed', ['timestamp' => $iso]);

            $nanoseconds = Timestamp::nowUnixNano();
        }

        return (int) $nanoseconds;
    }
}
