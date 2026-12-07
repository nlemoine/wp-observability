<?php

declare(strict_types=1);

namespace n5s\WpObservability\Propagation;

use n5s\WpObservability\Trace\SpanContext;

/**
 * The Server-Timing field that hands the trace context to the browser, after OTel PHP contrib's ServerTimingPropagator:
 * the metric traceparent, which Grafana Faro and Splunk RUM read, its description the W3C traceparent of the context.
 * Pure: Bootstrap sends it.
 */
final class ServerTimingPropagator
{
    public const string TRACEPARENT = 'traceparent';

    private function __construct()
    {
    }

    /**
     * The field value: traceparent;desc="00-{trace-id}-{span-id}-{flags}". The description is a valid token unquoted,
     * but Splunk's parser of the raw header requires the quotes; a browser's PerformanceServerTiming.description strips
     * them for the other readers.
     */
    public static function render(SpanContext $context): string
    {
        return \sprintf('%s;desc="%s"', self::TRACEPARENT, $context->toTraceparent());
    }
}
