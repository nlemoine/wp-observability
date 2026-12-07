<?php

declare(strict_types=1);

namespace n5s\WpObservability\Configuration;

/** OTEL_LOGS_EXPORTER values the package supports. */
enum LogsExporter: string
{
    case Otlp = 'otlp';
    case None = 'none';
}
