<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use Throwable;
use VirgilDotCodes\Langfuse\Batch\QueuedJobSize;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Contracts\OtelTraceApiClientInterface;
use VirgilDotCodes\Langfuse\Jobs\SendOtelBatchJob;

/**
 * Exports spans to Langfuse's OTLP endpoint as OTLP/JSON: sent right away, one
 * request per body within `langfuse.tracing.max_request_bytes`, or - with
 * `langfuse.queue` set - queued as one SendOtelBatchJob per body within
 * `langfuse.queue_max_payload_bytes`, each job naming the exporter's project.
 * Nothing it meets is thrown at the span processor: a failure is logged and
 * the batch reported as not exported.
 * Each export completes before it returns, so the SDK's cancellations have
 * nothing to cancel.
 *
 * @SuppressWarnings("PHPMD.UnusedFormalParameter")
 */
final class LangfuseSpanExporter implements SpanExporterInterface
{
    public function __construct(
        private readonly OtlpJsonEncoder $encoder,
        private readonly OtelTraceApiClientInterface $client,
        private readonly LangfuseConfig $config,
        private readonly string $project,
    ) {}

    /**
     * @param iterable<SpanDataInterface> $batch
     * @return FutureInterface<bool>
     */
    public function export(iterable $batch, ?CancellationInterface $cancellation = null): FutureInterface
    {
        try {
            $exported = $this->config->queue === null
                ? $this->send($batch)
                : $this->enqueue($batch, $this->config->queue);
        } catch (Throwable $throwable) {
            Log::warning('Langfuse span export error', ['message' => $throwable->getMessage()]);

            $exported = false;
        }

        return new CompletedFuture($exported);
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return true;
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return true;
    }

    /**
     * Each body is sent on its own, so a failed request does not stop the next;
     * a span over the budget on its own is sent alone for the server to judge.
     *
     * @param iterable<SpanDataInterface> $batch
     */
    private function send(iterable $batch): bool
    {
        $exported = true;

        foreach ($this->encoder->encode($batch, $this->config->tracing->maxRequestBytes) as $body) {
            $exported = $this->attempt(fn(): bool => $this->client->send($body->json, $body->spanCount)->accepted) && $exported;
        }

        return $exported;
    }

    /**
     * @param iterable<SpanDataInterface> $batch
     */
    private function enqueue(iterable $batch, string $queue): bool
    {
        $budget = $this->config->queueMaxPayloadBytes;
        $exported = true;

        $bodies = $this->encoder->encode(
            $batch,
            $budget,
            fn(EncodedSpans $body): int => QueuedJobSize::forJob($this->job($body, $queue)),
        );

        foreach ($bodies as $body) {
            $job = $this->job($body, $queue);

            $exported = $this->attempt(fn(): bool => $this->dispatchWithin($job, $budget)) && $exported;
        }

        return $exported;
    }

    /**
     * A span too large for the queue on its own is dropped rather than queued
     * into a payload the queue may refuse.
     */
    private function dispatchWithin(SendOtelBatchJob $job, int $budget): bool
    {
        $bytes = QueuedJobSize::forJob($job);

        if ($bytes > $budget) {
            Log::warning('Langfuse span too large to queue, dropped', [
                'bytes' => $bytes,
                'budget' => $budget,
            ]);

            return false;
        }

        Bus::dispatch($job);

        return true;
    }

    private function job(EncodedSpans $body, string $queue): SendOtelBatchJob
    {
        return (new SendOtelBatchJob($body->json, $body->spanCount, $this->project))->onQueue($queue);
    }

    /**
     * @param \Closure(): bool $delivery
     */
    private function attempt(\Closure $delivery): bool
    {
        try {
            return $delivery();
        } catch (Throwable $throwable) {
            Log::warning('Langfuse span export error', ['message' => $throwable->getMessage()]);

            return false;
        }
    }
}
