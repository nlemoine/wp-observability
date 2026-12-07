<?php

declare(strict_types=1);

namespace n5s\WpObservability\Configuration;

/**
 * OTEL_PROPAGATORS values the package knows, under the names of the OTel SDK's KnownValues (VALUE_TRACECONTEXT,
 * VALUE_BAGGAGE). One propagator reads the incoming context and writes the outgoing one.
 */
enum Propagator: string
{
    /** W3C Trace Context: traceparent and tracestate, extracted from the request and injected into outgoing calls. */
    case TraceContext = 'tracecontext';

    /**
     * W3C Baggage: accepted so that the specification's default, unset or written out, is silent. The package has no
     * baggage, so it injects nothing, and an incoming baggage header is not forwarded.
     */
    case Baggage = 'baggage';
}
