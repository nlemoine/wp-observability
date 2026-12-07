<?php

declare(strict_types=1);

namespace n5s\WpObservability\Metrics\Data;

/** The points of a counter: one per attribute set. After the OTel PHP SDK's Data\Sum. */
final readonly class Sum
{
    /**
     * @param list<NumberDataPoint> $dataPoints
     */
    public function __construct(
        public array $dataPoints,
        public Temporality $temporality,
        public bool $monotonic,
    ) {
    }
}
