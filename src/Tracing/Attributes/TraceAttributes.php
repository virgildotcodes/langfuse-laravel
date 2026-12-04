<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing\Attributes;

use VirgilDotCodes\Langfuse\Dto\ExperimentContext;
use VirgilDotCodes\Langfuse\Dto\ExperimentItemContext;
use VirgilDotCodes\Langfuse\Dto\TraceBody;

/**
 * The attributes every span of a trace carries. Langfuse keeps trace-level
 * values on each observation row, and its observations and metrics APIs filter
 * on them, so a span without them is invisible to those filters. That includes
 * the experiment and dataset item the trace runs, so every span of an item
 * links to it.
 *
 * Identity comes first and metadata last, so a host's attribute limit drops
 * metadata before it drops what makes the span findable.
 *
 * @phpstan-import-type AttributeMap from AttributeEncoder
 */
final class TraceAttributes
{
    public function __construct(
        private readonly AttributeEncoder $encoder = new AttributeEncoder(),
    ) {}

    /**
     * Metadata maps are capped but not reported here: the caller warns once per span.
     *
     * @param string $rootObservationId the span id of the trace's root, which experiment items link to
     * @return AttributeMap
     */
    public function forTrace(TraceBody $trace, string $rootObservationId): array
    {
        $attributes = $this->encoder->withoutNulls([
            'langfuse.trace.name' => $trace->name,
            'user.id' => $trace->userId,
            'session.id' => $trace->sessionId,
            'langfuse.trace.tags' => $this->encoder->stringList($trace->tags),
            'langfuse.trace.public' => $trace->public,
            'langfuse.version' => $trace->version,
            'langfuse.release' => $trace->release,
            'langfuse.environment' => $trace->environment,
        ]);

        return array_merge(
            $attributes,
            $this->forExperiment($trace->experiment),
            $this->forExperimentItem($trace->experimentItem, $rootObservationId),
            $this->encoder->metadata('langfuse.trace.metadata.', $trace->metadata),
            $this->experimentMetadata($trace),
        );
    }

    /**
     * The experiment the trace runs, its metadata and its dataset item, which
     * link a span to the item.
     *
     * @return AttributeMap
     */
    public function forExperimentRun(TraceBody $trace, string $rootObservationId): array
    {
        return array_merge(
            $this->forExperiment($trace->experiment),
            $this->forExperimentItem($trace->experimentItem, $rootObservationId),
            $this->experimentMetadata($trace),
        );
    }

    /**
     * @return AttributeMap
     */
    private function experimentMetadata(TraceBody $trace): array
    {
        return $this->encoder->metadata('langfuse.experiment.metadata.', $trace->experiment?->metadata);
    }

    /**
     * @return AttributeMap
     */
    private function forExperiment(?ExperimentContext $experiment): array
    {
        return $this->encoder->withoutNulls([
            'langfuse.experiment.id' => $experiment?->id,
            'langfuse.experiment.name' => $experiment?->name,
            'langfuse.experiment.dataset.id' => $experiment?->datasetId,
        ]);
    }

    /**
     * @return AttributeMap
     */
    private function forExperimentItem(?ExperimentItemContext $item, string $rootObservationId): array
    {
        if ($item === null) {
            return [];
        }

        return $this->encoder->withoutNulls([
            'langfuse.experiment.item.id' => $item->itemId,
            'langfuse.experiment.item.root_observation_id' => $rootObservationId,
            'langfuse.experiment.item.version' => $item->version,
        ]);
    }
}
