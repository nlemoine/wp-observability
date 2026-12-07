<?php

declare(strict_types=1);

namespace n5s\WpObservability\Export\Otlp;

/**
 * The three kinds of OTLP data, each with its own export request and its own `OTEL_EXPORTER_OTLP_{SIGNAL}_*` variables.
 * The values are OTLP's paths (`/v1/traces`, `/v1/logs`, `/v1/metrics`); the cases follow the OTel API's `Signals`.
 */
enum Signal: string
{
    case Traces = 'traces';
    case Logs = 'logs';
    case Metrics = 'metrics';

    /** What a signal's items are called in a line: `span(s)`, `log record(s)`, `data point(s)`. */
    public function getItemLabel(): string
    {
        return match ($this) {
            self::Traces => 'span(s)',
            self::Logs => 'log record(s)',
            self::Metrics => 'data point(s)',
        };
    }

    /** The field of a partial success that counts the signal's rejected items, as OTLP/JSON writes it. */
    public function getRejectedField(): string
    {
        return match ($this) {
            self::Traces => 'rejectedSpans',
            self::Logs => 'rejectedLogRecords',
            self::Metrics => 'rejectedDataPoints',
        };
    }
}
