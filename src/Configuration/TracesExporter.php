<?php

declare(strict_types=1);

namespace n5s\WpObservability\Configuration;

/** OTEL_TRACES_EXPORTER values this slice supports. */
enum TracesExporter: string
{
    case Otlp = 'otlp';
    case None = 'none';
}
