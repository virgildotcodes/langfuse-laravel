<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

use OpenTelemetry\API\Baggage\Baggage;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\ContextKeyInterface;

/**
 * The claim the W3C baggage makes on a trace - `langfuse_trace_id=<trace id>`
 * - that its root is already in Langfuse, so a span joining it is not the
 * application's root, and which Langfuse project that claim is known to hold
 * for. The wire carries no project: what a claim holds for is kept in the
 * local context beside it, where the package minted it or restored it from a
 * queued job, and only a claim for the project and trace in hand counts.
 *
 * While the default project is the only one, every claim on the trace counts,
 * as it did before projects: one sent by a caller included.
 */
final class TraceClaim
{
    /** @var ContextKeyInterface<array{project: string, traceId: string}>|null */
    private static ?ContextKeyInterface $key = null;

    /**
     * The context claiming its trace for the project's root.
     */
    public static function minted(ContextInterface $context, string $project, string $traceId): ContextInterface
    {
        $baggage = Baggage::fromContext($context)->toBuilder()->set(LangfuseSpanProcessor::TRACE_ID_BAGGAGE_KEY, $traceId)->build();

        return $baggage->storeInContext($context)->with(self::key(), ['project' => $project, 'traceId' => $traceId]);
    }

    /**
     * The context with the claim its baggage makes, if any, known to hold for
     * the project: what a queued job carried from where it was queued.
     */
    public static function restored(ContextInterface $context, string $project): ContextInterface
    {
        $claimed = self::claimedTrace($context);

        return $claimed === null ? $context : $context->with(self::key(), ['project' => $project, 'traceId' => $claimed]);
    }

    /**
     * The context with no claim on any trace.
     */
    public static function withoutClaim(ContextInterface $context): ContextInterface
    {
        if (self::claimedTrace($context) === null) {
            return $context;
        }

        $baggage = Baggage::fromContext($context)->toBuilder()->remove(LangfuseSpanProcessor::TRACE_ID_BAGGAGE_KEY)->build();

        return $baggage->storeInContext($context);
    }

    /**
     * Whether the context claims the trace for the project's root.
     *
     * @param bool $onlyProject whether the default project is the only one configured
     */
    public static function covers(ContextInterface $context, string $traceId, string $project, bool $onlyProject): bool
    {
        if (self::claimedTrace($context) !== $traceId) {
            return false;
        }

        $held = $context->get(self::key());

        return $onlyProject || $held === ['project' => $project, 'traceId' => $traceId];
    }

    /**
     * The trace the baggage claims, in lower case as trace ids are, or null.
     */
    private static function claimedTrace(ContextInterface $context): ?string
    {
        $claimed = Baggage::fromContext($context)->getValue(LangfuseSpanProcessor::TRACE_ID_BAGGAGE_KEY);

        return is_string($claimed) ? strtolower($claimed) : null;
    }

    /**
     * @return ContextKeyInterface<array{project: string, traceId: string}>
     */
    private static function key(): ContextKeyInterface
    {
        return self::$key ??= Context::createKey('langfuse.trace_claim');
    }
}
