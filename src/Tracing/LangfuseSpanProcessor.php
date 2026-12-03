<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use OpenTelemetry\SDK\Trace\ReadWriteSpanInterface;
use OpenTelemetry\SDK\Trace\SpanProcessorInterface;

/**
 * The span processor that carries spans to Langfuse, in the package-owned
 * provider or added to the application's own provider. It hands every span to
 * the batch processor that exports them.
 */
final class LangfuseSpanProcessor implements SpanProcessorInterface
{
    public function __construct(
        private readonly SpanProcessorInterface $batch,
    ) {}

    public function onStart(ReadWriteSpanInterface $span, ContextInterface $parentContext): void
    {
        $this->batch->onStart($span, $parentContext);
    }

    public function onEnd(ReadableSpanInterface $span): void
    {
        $this->batch->onEnd($span);
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return $this->batch->forceFlush($cancellation);
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return $this->batch->shutdown($cancellation);
    }
}
