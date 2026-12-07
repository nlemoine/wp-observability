<?php

declare(strict_types=1);

namespace n5s\WpObservability\Metrics\Data;

use n5s\WpObservability\Trace\Attributes;

/**
 * The value of one series over a window ending at $epochNanos (Unix nanoseconds). The start is null when it is unknown:
 * the points of a process's first collection have none. After the OTel PHP SDK's Data\NumberDataPoint.
 */
final readonly class NumberDataPoint
{
    public function __construct(
        public int|float $value,
        public Attributes $attributes,
        public ?int $startEpochNanos,
        public int $epochNanos,
    ) {
    }
}
