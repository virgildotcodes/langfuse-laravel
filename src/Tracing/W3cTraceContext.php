<?php

declare(strict_types=1);

namespace VirgilDotCodes\Langfuse\Tracing;

use OpenTelemetry\API\Baggage\Propagation\BaggagePropagator;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\Propagation\ArrayAccessGetterSetter;
use OpenTelemetry\Context\Propagation\MultiTextMapPropagator;
use OpenTelemetry\Context\Propagation\TextMapPropagatorInterface;
use Psr\Http\Message\RequestInterface;

/**
 * The W3C trace context - traceparent, tracestate and baggage - the package
 * carries across process boundaries: incoming and outgoing HTTP requests and
 * queued jobs.
 */
final class W3cTraceContext
{
    /**
     * Headers whose lines are parts of one list.
     */
    private const COMBINED_HEADERS = ['tracestate', 'baggage'];

    private static ?TextMapPropagatorInterface $propagator = null;

    /**
     * The headers that carry the context: none when it holds no valid span
     * and no baggage.
     *
     * @return array<string, string>
     */
    public static function inject(ContextInterface $context): array
    {
        $carrier = [];
        self::propagator()->inject($carrier, null, $context);

        $headers = [];

        foreach (self::propagator()->fields() as $field) {
            $value = ArrayAccessGetterSetter::getInstance()->get($carrier, $field);

            if ($value !== null) {
                $headers[$field] = $value;
            }
        }

        return $headers;
    }

    /**
     * The request with the given trace context headers in place of every trace
     * context header it had, whatever their case.
     *
     * @param array<string, string> $headers what inject() returned
     */
    public static function replaceHeaders(RequestInterface $request, array $headers): RequestInterface
    {
        foreach (self::propagator()->fields() as $field) {
            $request = $request->withoutHeader($field);
        }

        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $request;
    }

    /**
     * The context the carrier holds, on top of a clean one so nothing current
     * leaks into it. An invalid traceparent is discarded together with its
     * tracestate. Header names match whatever their case; a traceparent given
     * as a list of values is read by its first, a tracestate or baggage header
     * sent as several lines is combined into one, as W3C requires, and values
     * that are not strings are ignored.
     *
     * @param array<array-key, mixed> $carrier
     */
    public static function extract(array $carrier): ContextInterface
    {
        return self::propagator()->extract(self::combined($carrier), null, Context::getRoot());
    }

    /**
     * @param array<array-key, mixed> $carrier
     * @return array<array-key, mixed>
     */
    private static function combined(array $carrier): array
    {
        foreach ($carrier as $name => $value) {
            if (is_array($value) && in_array(strtolower((string) $name), self::COMBINED_HEADERS, true)) {
                $carrier[$name] = implode(',', array_filter($value, is_string(...)));
            }
        }

        return $carrier;
    }

    private static function propagator(): TextMapPropagatorInterface
    {
        return self::$propagator ??= new MultiTextMapPropagator([
            TraceContextPropagator::getInstance(),
            BaggagePropagator::getInstance(),
        ]);
    }
}
