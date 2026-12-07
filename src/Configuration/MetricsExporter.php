<?php

declare(strict_types=1);

namespace n5s\WpObservability\Configuration;

/**
 * OTEL_METRICS_EXPORTER values the package supports. Unlike the two other signals, unset means none: metrics cost one
 * more request per page view, so they are exported only when asked for.
 */
enum MetricsExporter: string
{
    case Otlp = 'otlp';
    case None = 'none';
}
