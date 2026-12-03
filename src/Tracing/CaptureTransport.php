<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

use LogicException;
use OpenTelemetry\Contrib\Otlp\ContentTypes;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;

/**
 * Keeps the OTLP/JSON body the SDK's span exporter encodes instead of sending
 * it, so the package sends it through Laravel's HTTP client or the queue.
 * Nothing waits on it, so the SDK's cancellations have nothing to cancel.
 *
 * @SuppressWarnings("PHPMD.UnusedFormalParameter")
 *
 * @implements TransportInterface<'application/json'>
 */
final class CaptureTransport implements TransportInterface
{
    private ?string $payload = null;

    public function contentType(): string
    {
        return ContentTypes::JSON;
    }

    /**
     * @return FutureInterface<null>
     */
    public function send(string $payload, ?CancellationInterface $cancellation = null): FutureInterface
    {
        $this->payload = $payload;

        return new CompletedFuture(null);
    }

    public function reset(): void
    {
        $this->payload = null;
    }

    public function payload(): string
    {
        return $this->payload ?? throw new LogicException('The span exporter encoded no OTLP payload.');
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return true;
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return true;
    }
}
