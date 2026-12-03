<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

use OpenTelemetry\API\Trace\SpanContextInterface;
use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use OpenTelemetry\SDK\Common\Instrumentation\InstrumentationScopeInterface;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\EventInterface;
use OpenTelemetry\SDK\Trace\LinkInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\StatusDataInterface;

/**
 * An ended span as Langfuse receives it: the original span with its attributes
 * and events replaced, so masking and Langfuse-only attributes never reach the
 * span the application's other exporters see.
 */
final class ExportSpanData implements SpanDataInterface
{
    /**
     * @param AttributesInterface&iterable<non-empty-string, mixed> $attributes
     * @param list<EventInterface> $events
     */
    public function __construct(
        private readonly SpanDataInterface $span,
        private readonly AttributesInterface $attributes,
        private readonly array $events,
    ) {}

    public function getName(): string
    {
        return $this->span->getName();
    }

    public function getKind(): int
    {
        return $this->span->getKind();
    }

    public function getContext(): SpanContextInterface
    {
        return $this->span->getContext();
    }

    public function getParentContext(): SpanContextInterface
    {
        return $this->span->getParentContext();
    }

    public function getTraceId(): string
    {
        return $this->span->getTraceId();
    }

    public function getSpanId(): string
    {
        return $this->span->getSpanId();
    }

    public function getParentSpanId(): string
    {
        return $this->span->getParentSpanId();
    }

    public function getStatus(): StatusDataInterface
    {
        return $this->span->getStatus();
    }

    public function getStartEpochNanos(): int
    {
        return $this->span->getStartEpochNanos();
    }

    /**
     * @return AttributesInterface&iterable<non-empty-string, mixed>
     */
    public function getAttributes(): AttributesInterface
    {
        return $this->attributes;
    }

    /**
     * @return list<EventInterface>
     */
    public function getEvents(): array
    {
        return $this->events;
    }

    /**
     * @return list<LinkInterface>
     */
    public function getLinks(): array
    {
        return $this->span->getLinks();
    }

    public function getEndEpochNanos(): int
    {
        return $this->span->getEndEpochNanos();
    }

    public function hasEnded(): bool
    {
        return $this->span->hasEnded();
    }

    public function getInstrumentationScope(): InstrumentationScopeInterface
    {
        return $this->span->getInstrumentationScope();
    }

    public function getResource(): ResourceInfo
    {
        return $this->span->getResource();
    }

    public function getTotalDroppedEvents(): int
    {
        return $this->span->getTotalDroppedEvents();
    }

    public function getTotalDroppedLinks(): int
    {
        return $this->span->getTotalDroppedLinks();
    }
}
