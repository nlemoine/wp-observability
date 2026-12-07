<?php

declare(strict_types=1);

namespace n5s\WpObservability\Metrics;

use n5s\WpObservability\Trace\Attributes;

/**
 * An instrument that records a distribution in the buckets of its instrument: each record() is a measurement of its
 * series. It holds no number: its aggregator does. Created by Meter::createHistogram(). After the OTel API's
 * HistogramInterface::record() and the SDK's Histogram.
 */
final readonly class Histogram
{
    public function __construct(
        public Instrument $instrument,
        private MetricAggregator $aggregator,
    ) {
    }

    /** A finite amount of zero or more, else the package's InvalidArgumentException; null attributes are the empty set. */
    public function record(int|float $amount, ?Attributes $attributes = null): void
    {
        $this->aggregator->record($amount, $attributes ?? Attributes::create());
    }
}
