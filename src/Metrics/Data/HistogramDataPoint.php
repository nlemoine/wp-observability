<?php

declare(strict_types=1);

namespace n5s\WpObservability\Metrics\Data;

use n5s\WpObservability\Trace\Attributes;

/**
 * The distribution of one series over a window ending at $epochNanos (Unix nanoseconds), the start null when it is
 * unknown. The bucket counts are one longer than the bounds: the last one counts the values above the last bound. After
 * the OTel PHP SDK's Data\HistogramDataPoint.
 */
final readonly class HistogramDataPoint
{
    /**
     * @param list<int> $bucketCounts
     * @param list<int|float> $explicitBounds
     */
    public function __construct(
        public int $count,
        public int|float $sum,
        public int|float $min,
        public int|float $max,
        public array $bucketCounts,
        public array $explicitBounds,
        public Attributes $attributes,
        public ?int $startEpochNanos,
        public int $epochNanos,
    ) {
    }
}
