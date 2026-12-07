<?php

declare(strict_types=1);

namespace n5s\WpObservability\Configuration;

/**
 * OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS values the package supports, under the names the OTel PHP contrib packages
 * register their response propagators with.
 */
enum ResponsePropagator: string
{
    /** Server-Timing: traceparent;desc="…", the trace context a RUM SDK reads from the document's response. */
    case ServerTiming = 'servertiming';
}
