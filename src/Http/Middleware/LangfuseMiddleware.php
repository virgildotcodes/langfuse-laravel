<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\Objects\LangfuseTrace;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;
use VirgilDotCodes\Langfuse\Tracing\ScopeStack;
use VirgilDotCodes\Langfuse\Tracing\TraceUserId;
use VirgilDotCodes\Langfuse\Tracing\W3cTraceContext;

/**
 * Traces each request as a Langfuse trace whose root is the active span while
 * the request is handled, so what the handler traces - and the jobs and HTTP
 * requests it sends on - nests under it.
 *
 * The root continues the trace the caller sent in its W3C headers, unless the
 * application's own instrumentation already made a server span active, which
 * the root then nests under. When that span belongs to another tracer
 * provider - an APM's, alongside the package's own - or the sample rate
 * leaves the root out, the server span stays the active one (see
 * LangfuseTracing::activates()), so the APM's spans keep their own parent;
 * what is sent on still claims the trace for the root. The context is
 * restored once the request is handled, whatever happens.
 */
class LangfuseMiddleware
{
    public function __construct(
        private readonly LangfuseClientInterface $langfuse,
        private readonly LangfuseTracing $tracing,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->langfuse->isEnabled()) {
            return $next($request);
        }

        $scopes = new ScopeStack();

        try {
            $scopes->attach($this->incomingContext($request));

            $trace = $this->startTrace($request);
            $scopes->attach($this->claimedBy($trace));

            return $this->handleWithin($trace, $request, $next);
        } finally {
            $scopes->detachAll();
        }
    }

    /**
     * The context the request is handled under: the current one when it holds
     * the application's own server span, otherwise the one the caller sent.
     */
    private function incomingContext(Request $request): ContextInterface
    {
        $current = Context::getCurrent();
        $span = Span::fromContext($current);

        // Only a server span the application's instrumentation recorded for this request outranks the headers.
        if ($span instanceof ReadableSpanInterface && $span->getKind() === SpanKind::KIND_SERVER) {
            return $current;
        }

        return W3cTraceContext::extract($request->headers->all());
    }

    private function startTrace(Request $request): LangfuseTrace
    {
        $trace = $this->langfuse->trace(new TraceBody(
            name: $request->route()?->getName() ?? $request->method() . ' ' . $request->path(),
            userId: TraceUserId::from($request->user()),
            metadata: [
                'method' => $request->method(),
                'url' => $request->fullUrl(),
                'source' => 'langfuse-middleware',
            ],
        ));

        $this->langfuse->setCurrentTrace($trace);

        return $trace;
    }

    /**
     * The trace's root as the active span - unless the span active now stays -
     * with the baggage claim that tells services and jobs further down that
     * this trace already has its root in Langfuse - only when it does: a root
     * the sample rate left out claims nothing.
     */
    private function claimedBy(LangfuseTrace $trace): ContextInterface
    {
        $current = Context::getCurrent();
        $claimed = $this->tracing->claimed($trace->storeInContext($current));

        return $this->tracing->activates(Span::fromContext($claimed), $current)
            ? $claimed
            : Span::fromContext($current)->storeInContext($claimed);
    }

    /**
     * The root observation is only exported once it ends. Ending it here
     * captures the handler - as an ERROR when it throws; the terminate hook is
     * the safety net for work that happens after the response is sent.
     */
    private function handleWithin(LangfuseTrace $trace, Request $request, Closure $next): Response
    {
        try {
            /** @var Response $response */
            $response = $next($request);
        } catch (Throwable $throwable) {
            $trace->end(statusMessage: $throwable->getMessage(), level: ObservationLevel::ERROR);

            throw $throwable;
        }

        $trace->end(output: ['status' => $response->getStatusCode()]);

        return $response;
    }
}
