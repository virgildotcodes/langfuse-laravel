<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Testing;

use OpenTelemetry\SDK\Trace\SpanDataInterface;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\Enums\ObservationType;
use VirgilDotCodes\Langfuse\Tracing\LangfuseSpanProcessor;
use VirgilDotCodes\Langfuse\Tracing\ObservationSpan;

/**
 * One observation the fake recorded: a read model over the span that ended for
 * it, carrying exactly the attributes the real client sends to Langfuse.
 */
final class RecordedObservation
{
    public function __construct(
        private readonly SpanDataInterface $span,
    ) {}

    public function span(): SpanDataInterface
    {
        return $this->span;
    }

    public function name(): string
    {
        return $this->span->getName();
    }

    public function type(): ObservationType
    {
        $type = $this->attribute('langfuse.observation.type');

        return ObservationType::tryFrom(is_string($type) ? $type : '') ?? ObservationType::Span;
    }

    public function level(): ?ObservationLevel
    {
        $level = $this->attribute('langfuse.observation.level');

        return is_string($level) ? ObservationLevel::tryFrom($level) : null;
    }

    public function statusMessage(): ?string
    {
        $message = $this->attribute('langfuse.observation.status_message');

        return is_string($message) ? $message : null;
    }

    /**
     * The trace's root observation in this process: it has no parent span or
     * only a remote one - a trace continued from an incoming request or a
     * queued job - starts a trace with a requested id, or is the first
     * Langfuse span under a span Langfuse does not receive.
     */
    public function isRoot(): bool
    {
        $parent = $this->span->getParentContext();

        return ! $parent->isValid()
            || $parent->isRemote()
            || $this->attribute(ObservationSpan::AS_ROOT_ATTRIBUTE) === true
            || $this->attribute(LangfuseSpanProcessor::APP_ROOT_ATTRIBUTE) === true;
    }

    public function traceId(): string
    {
        return $this->span->getTraceId();
    }

    public function spanId(): string
    {
        return $this->span->getSpanId();
    }

    public function parentSpanId(): ?string
    {
        return $this->span->getParentContext()->isValid() ? $this->span->getParentSpanId() : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function attributes(): array
    {
        return $this->span->getAttributes()->toArray();
    }

    public function attribute(string $key): mixed
    {
        return $this->span->getAttributes()->get($key);
    }

    /**
     * As sent: a string as given, anything else as JSON.
     */
    public function input(): mixed
    {
        return $this->attribute('langfuse.observation.input');
    }

    /**
     * As sent: a string as given, anything else as JSON.
     */
    public function output(): mixed
    {
        return $this->attribute('langfuse.observation.output');
    }

    /**
     * The observation's own metadata, or the trace's on the root: top-level
     * keys with scalar values as given and nested values as JSON.
     *
     * @return array<string, mixed>
     */
    public function metadata(): array
    {
        $prefix = $this->isRoot() ? 'langfuse.trace.metadata.' : 'langfuse.observation.metadata.';
        $metadata = [];

        foreach ($this->attributes() as $key => $value) {
            if (str_starts_with((string) $key, $prefix)) {
                $metadata[substr((string) $key, strlen($prefix))] = $value;
            }
        }

        return $metadata;
    }
}
