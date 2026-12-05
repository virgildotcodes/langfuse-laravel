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
use VirgilDotCodes\Langfuse\Config\ProjectsConfig;
use VirgilDotCodes\Langfuse\Contracts\LangfuseClientInterface;
use VirgilDotCodes\Langfuse\Dto\TraceBody;
use VirgilDotCodes\Langfuse\Enums\ObservationLevel;
use VirgilDotCodes\Langfuse\Objects\LangfuseTrace;
use VirgilDotCodes\Langfuse\Projects\LangfuseProjects;
use VirgilDotCodes\Langfuse\Tracing\LangfuseTracing;
use VirgilDotCodes\Langfuse\Tracing\ProjectFrame;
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
 *
 * The request is traced into the Langfuse project in use where the middleware
 * is entered - the default project, unless it runs inside another project's
 * observation - and the route runs in that project's frame. What the caller
 * sends never chooses the project. While the default project is the only one,
 * a caller's baggage claim on the trace keeps the root from being the
 * application's; with several, it does not, and only a root that is sent
 * claims the trace for the jobs and requests the route sends on (see
 * TraceClaim).
 */
class LangfuseMiddleware
{
    /**
     * @param ScopeStack $scopes the unit of work's stack, shared with the clients' active observations
     */
    public function __construct(
        private readonly LangfuseProjects $projects,
        private readonly LangfuseTracing $tracing,
        private readonly ScopeStack $scopes,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $langfuse = $this->projects->current();

        if (! $langfuse->isEnabled()) {
            return $next($request);
        }

        $attached = [];

        try {
            $attached[] = $this->scopes->attach($this->incomingContext($request), $this);

            $trace = $this->startTrace($langfuse, $request);
            $attached[] = $this->scopes->attach($this->claimedBy($trace), $this);

            return $this->handleWithin($trace, $request, $next);
        } finally {
            // Only what the middleware attached: an observation active around it stays active.
            foreach (array_reverse($attached) as $id) {
                $this->scopes->detach($id);
            }
        }
    }

    /**
     * The context the request is handled under: the current one when it holds
     * the application's own server span, otherwise the one the caller sent -
     * either way in the frame of the project in use where the middleware was
     * entered, the default project's when no frame is set, so the route never
     * runs unframed.
     */
    private function incomingContext(Request $request): ContextInterface
    {
        $current = Context::getCurrent();
        $span = Span::fromContext($current);
        $frame = ProjectFrame::from($current) ?? ProjectsConfig::DEFAULT;

        // Only a server span the application's instrumentation recorded for this request outranks the headers.
        if ($span instanceof ReadableSpanInterface && $span->getKind() === SpanKind::KIND_SERVER) {
            return ProjectFrame::with($current, $frame);
        }

        return ProjectFrame::with(W3cTraceContext::extract($request->headers->all()), $frame);
    }

    private function startTrace(LangfuseClientInterface $langfuse, Request $request): LangfuseTrace
    {
        $trace = $langfuse->trace(new TraceBody(
            name: $request->route()?->getName() ?? $request->method() . ' ' . $request->path(),
            userId: TraceUserId::from($request->user()),
            metadata: [
                'method' => $request->method(),
                'url' => $request->fullUrl(),
                'source' => 'langfuse-middleware',
            ],
        ));

        $langfuse->setCurrentTrace($trace);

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
        $claimed = $this->tracing->claimed($trace->storeInContext($current), $trace->project());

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
