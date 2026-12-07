<?php

declare(strict_types=1);

namespace n5s\WpObservability\Metrics\Data;

use n5s\WpObservability\Trace\InstrumentationScope;

/**
 * What one instrument recorded over one collection, as consumers receive it. It carries no resource, which an exporter
 * reads at the send, as the span and log record exporters do. Its instrumentation scope is its instrument's: null for
 * the package's, which the exporter writes. After the OTel PHP SDK's Data\Metric.
 */
final readonly class Metric
{
    public function __construct(
        public string $name,
        public ?string $unit,
        public ?string $description,
        public Sum|Histogram $data,
        public ?InstrumentationScope $instrumentationScope = null,
    ) {
    }
}
