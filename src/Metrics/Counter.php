<?php

declare(strict_types=1);

namespace n5s\WpObservability\Metrics;

use n5s\WpObservability\Trace\Attributes;

/**
 * An instrument that only goes up: each add() is a measurement of its series. It holds no number: its aggregator
 * does. Created by Meter::createCounter(). After the OTel API's CounterInterface::add() and the SDK's Counter.
 */
final readonly class Counter
{
    public function __construct(
        public Instrument $instrument,
        private MetricAggregator $aggregator,
    ) {
    }

    /** A finite amount of zero or more, else the package's InvalidArgumentException; null attributes are the empty set. */
    public function add(int|float $amount, ?Attributes $attributes = null): void
    {
        $this->aggregator->record($amount, $attributes ?? Attributes::create());
    }
}
