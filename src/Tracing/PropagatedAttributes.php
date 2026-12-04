<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\ContextKeyInterface;
use VirgilDotCodes\Langfuse\Dto\ExperimentContext;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Tracing\Attributes\AttributeEncoder;
use VirgilDotCodes\Langfuse\Tracing\Attributes\TraceAttributes;

/**
 * Trace-level attributes carried in the OpenTelemetry context, for every span
 * started while that context is current: user, session, tags, metadata and the
 * experiment, under the keys the trace's own spans use. Identity comes first,
 * so a span already at its attribute limit drops metadata before it drops who
 * the work was for.
 *
 * Each Langfuse project's are kept apart: a span, trace or observation reads
 * only those of the project it goes to.
 *
 * @phpstan-import-type AttributeMap from AttributeEncoder
 *
 * @phpstan-type Propagated array{
 *     userId?: string|null,
 *     sessionId?: string|null,
 *     tags?: array<string>|null,
 *     metadata?: array<string, mixed>|null,
 *     experiment?: ExperimentContext|null,
 * }
 */
final class PropagatedAttributes
{
    private const TAGS = 'langfuse.trace.tags';

    /** @var ContextKeyInterface<array<string, AttributeMap>>|null */
    private static ?ContextKeyInterface $key = null;

    /**
     * @param Propagated $attributes
     * @return AttributeMap
     */
    public static function map(array $attributes): array
    {
        return (new TraceAttributes())->forTrace(new TraceBody(
            userId: $attributes['userId'] ?? null,
            sessionId: $attributes['sessionId'] ?? null,
            metadata: $attributes['metadata'] ?? null,
            tags: $attributes['tags'] ?? null,
            experiment: $attributes['experiment'] ?? null,
        ), '');
    }

    /**
     * The context with these attributes added to the ones it already
     * propagates for the project: a key given again is replaced, tags are
     * combined.
     *
     * @param AttributeMap $attributes
     */
    public static function add(ContextInterface $context, string $project, array $attributes): ContextInterface
    {
        if ($attributes === []) {
            return $context;
        }

        $current = self::from($context, $project);
        $merged = array_merge($current, $attributes);

        if (isset($current[self::TAGS], $attributes[self::TAGS])) {
            $merged[self::TAGS] = array_values(array_unique(array_merge(
                (array) $current[self::TAGS],
                (array) $attributes[self::TAGS],
            )));
        }

        $all = self::all($context);
        $all[$project] = $merged;

        return $context->with(self::key(), $all);
    }

    /**
     * What the context propagates for the project.
     *
     * @return AttributeMap
     */
    public static function from(ContextInterface $context, string $project): array
    {
        return self::all($context)[$project] ?? [];
    }

    /**
     * The context without what it propagates for any other project.
     */
    public static function only(ContextInterface $context, string $project): ContextInterface
    {
        $all = self::all($context);

        if (array_diff_key($all, [$project => true]) === []) {
            return $context;
        }

        return $context->with(self::key(), isset($all[$project]) ? [$project => $all[$project]] : []);
    }

    /**
     * @return array<string, AttributeMap>
     */
    private static function all(ContextInterface $context): array
    {
        return $context->get(self::key()) ?? [];
    }

    /**
     * @return ContextKeyInterface<array<string, AttributeMap>>
     */
    private static function key(): ContextKeyInterface
    {
        return self::$key ??= Context::createKey('langfuse.propagated_attributes');
    }
}
