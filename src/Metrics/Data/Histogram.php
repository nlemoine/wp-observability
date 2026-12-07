<?php

declare(strict_types=1);

namespace n5s\WpObservability\Metrics\Data;

/** The points of a histogram: one per attribute set. After the OTel PHP SDK's Data\Histogram. */
final readonly class Histogram
{
    /**
     * @param list<HistogramDataPoint> $dataPoints
     */
    public function __construct(
        public array $dataPoints,
        public Temporality $temporality,
    ) {
    }
}
