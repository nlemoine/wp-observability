<?php

declare(strict_types=1);

namespace n5s\WpObservability\Configuration;

/**
 * OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN: where a captured error is exported. LogsDup, the default, is both signals, a
 * log record and an exception event on its span (for OpenTelemetry, unset means span events only: the package is a
 * new instrumentation, and its log record is the only signal of an unsampled request). Logs leaves the exception
 * events out of the trace; the statuses and error.type stay.
 */
enum ExceptionSignal: string
{
    case Logs = 'logs';
    case LogsDup = 'logs/dup';
}
