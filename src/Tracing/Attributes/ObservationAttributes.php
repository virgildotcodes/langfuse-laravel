<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing\Attributes;

use Illuminate\Support\Facades\Log;
use VirgilDotCodes\Langfuse\Dto\EventBody;
use VirgilDotCodes\Langfuse\Dto\GenerationBody;
use VirgilDotCodes\Langfuse\Dto\SpanBody;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Enums\ObservationType;

/**
 * Everything a span tells Langfuse about its observation: the trace-level
 * attributes every span carries plus the observation's own. Identity comes
 * first - trace name, user, session, observation type - and metadata last, so a
 * host's attribute limit drops metadata before it drops what makes the span
 * findable.
 *
 * @phpstan-import-type AttributeMap from AttributeEncoder
 */
final class ObservationAttributes
{
    /**
     * @var list<non-empty-string>
     */
    private const IDENTITY_KEYS = ['langfuse.trace.name', 'user.id', 'session.id', 'langfuse.observation.type'];

    private const METADATA_MARKER = '.metadata.';

    public function __construct(
        private readonly AttributeEncoder $encoder = new AttributeEncoder(),
        private readonly TraceAttributes $traceAttributes = new TraceAttributes(),
    ) {}

    /**
     * The trace's root observation. It carries the trace's own input and
     * output, and describes the dataset item an experiment runs; its level and
     * status are set when the trace ends.
     *
     * @return AttributeMap
     */
    public function forRoot(TraceBody $trace, string $rootObservationId): array
    {
        $item = $trace->experimentItem;

        $this->warnAboutDroppedMetadata($trace->metadata, $trace->experiment?->metadata, $item?->metadata);

        return $this->ordered(array_merge(
            $this->traceAttributes->forTrace($trace, $rootObservationId),
            $this->encoder->withoutNulls([
                'langfuse.observation.type' => ObservationType::Span->value,
                'langfuse.observation.input' => $this->encoder->text($trace->input),
                'langfuse.observation.output' => $this->encoder->text($trace->output),
                'langfuse.experiment.description' => $trace->experiment?->description,
                'langfuse.experiment.item.expected_output' => $this->encoder->text($item?->expectedOutput),
            ]),
            $this->encoder->metadata('langfuse.experiment.item.metadata.', $item?->metadata),
        ));
    }

    /**
     * An observation below the root. Its own version and environment win over
     * the trace's for this span.
     *
     * @return AttributeMap
     */
    public function forObservation(
        SpanBody|GenerationBody|EventBody $body,
        TraceBody $trace,
        string $rootObservationId,
    ): array {
        $this->warnAboutDroppedMetadata($trace->metadata, $trace->experiment?->metadata, $body->metadata);

        return $this->ordered(array_merge(
            $this->traceAttributes->forTrace($trace, $rootObservationId),
            $this->common($body),
            $body instanceof GenerationBody ? $this->forGeneration($body) : [],
            $this->encoder->metadata('langfuse.observation.metadata.', $body->metadata),
        ));
    }

    /**
     * @return AttributeMap
     */
    private function common(SpanBody|GenerationBody|EventBody $body): array
    {
        return $this->encoder->withoutNulls([
            'langfuse.observation.type' => $this->type($body)->value,
            'langfuse.observation.level' => $body->level?->value,
            'langfuse.observation.status_message' => $body->statusMessage,
            'langfuse.observation.input' => $this->encoder->text($body->input),
            'langfuse.observation.output' => $this->encoder->text($body->output),
            'langfuse.version' => $body->version,
            'langfuse.environment' => $body->environment,
        ]);
    }

    /**
     * @return AttributeMap
     */
    private function forGeneration(GenerationBody $body): array
    {
        return $this->encoder->withoutNulls([
            'langfuse.observation.model.name' => $body->model,
            'langfuse.observation.model.parameters' => $this->encoder->text($body->modelParameters),
            'langfuse.observation.usage_details' => $this->details($body->usage?->usageDetails()),
            'langfuse.observation.cost_details' => $this->details($body->usage?->costDetails()),
            'langfuse.observation.prompt.name' => $body->promptName,
            'langfuse.observation.prompt.version' => $body->promptVersion,
            'langfuse.observation.completion_start_time' => $body->completionStartTime,
        ]);
    }

    /**
     * Usage and cost details go to Langfuse as one JSON object each.
     *
     * @param array<string, int|float>|null $details
     */
    private function details(?array $details): ?string
    {
        return $details === null || $details === [] ? null : $this->encoder->json($details);
    }

    private function type(SpanBody|GenerationBody|EventBody $body): ObservationType
    {
        return match (true) {
            $body instanceof GenerationBody => ObservationType::Generation,
            $body instanceof EventBody => ObservationType::Event,
            default => $body->type ?? ObservationType::Span,
        };
    }

    /**
     * @param array<string, mixed>|null ...$maps
     */
    private function warnAboutDroppedMetadata(?array ...$maps): void
    {
        $dropped = $this->encoder->droppedMetadataKeys(...$maps);

        if ($dropped > 0) {
            Log::warning('Langfuse metadata keys dropped', [
                'dropped' => $dropped,
                'limit' => AttributeEncoder::MAX_METADATA_KEYS,
            ]);
        }
    }

    /**
     * Identity keys first, metadata keys last, everything else in between in
     * the order it was given.
     *
     * @param AttributeMap $attributes
     * @return AttributeMap
     */
    private function ordered(array $attributes): array
    {
        $identity = [];

        foreach (self::IDENTITY_KEYS as $key) {
            if (array_key_exists($key, $attributes)) {
                $identity[$key] = $attributes[$key];
            }
        }

        $metadata = array_filter(
            $attributes,
            fn(string $key): bool => str_contains($key, self::METADATA_MARKER),
            ARRAY_FILTER_USE_KEY,
        );

        return $identity + array_diff_key($attributes, $identity, $metadata) + $metadata;
    }
}
