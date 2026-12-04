<?php

declare(strict_types=1);

namespace Tests\Support;

use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use RuntimeException;
use VirgilDotCodes\Langfuse\Config\LangfuseConfig;
use VirgilDotCodes\Langfuse\Testing\RecordedObservation;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;

/**
 * A Langfuse tracing owner with no Laravel application behind it: the
 * package-owned provider and span processor, recording every Langfuse span the
 * moment it ends instead of exporting it.
 */
final class InMemoryTracing
{
    public readonly LangfuseTracing $tracing;

    private readonly InMemoryExporter $exporter;

    public function __construct(?LangfuseConfig $config = null)
    {
        $this->exporter = new InMemoryExporter();

        $this->tracing = LangfuseTracing::recordingTo(
            $this->exporter,
            $config ?? new LangfuseConfig(publicKey: 'pk', secretKey: 'sk'),
        );
    }

    /**
     * Every span that ended, in the order it ended.
     *
     * @return list<RecordedObservation>
     */
    public function observations(): array
    {
        return array_values(array_map(
            fn(SpanDataInterface $span): RecordedObservation => new RecordedObservation($span),
            $this->exporter->getSpans(),
        ));
    }

    public function named(string $name): RecordedObservation
    {
        $matching = array_values(array_filter(
            $this->observations(),
            fn(RecordedObservation $observation): bool => $observation->name() === $name,
        ));

        if (count($matching) !== 1) {
            throw new RuntimeException(sprintf('Expected one ended span named "%s", found %d.', $name, count($matching)));
        }

        return $matching[0];
    }
}
