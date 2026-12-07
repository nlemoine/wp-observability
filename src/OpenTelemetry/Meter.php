<?php

declare(strict_types=1);

namespace n5s\WpObservability\OpenTelemetry;

use n5s\WpObservability\Metrics\CustomCounter;
use n5s\WpObservability\Metrics\CustomHistogram;
use n5s\WpObservability\Metrics\CustomMeter;
use n5s\WpObservability\Trace\AttributesFactory;
use n5s\WpObservability\Trace\InstrumentationScope;
use OpenTelemetry\API\Metrics as API;
use OpenTelemetry\API\Metrics\Noop\NoopGauge;
use OpenTelemetry\API\Metrics\Noop\NoopObservableCallback;
use OpenTelemetry\API\Metrics\Noop\NoopObservableCounter;
use OpenTelemetry\API\Metrics\Noop\NoopObservableGauge;
use OpenTelemetry\API\Metrics\Noop\NoopObservableUpDownCounter;
use OpenTelemetry\API\Metrics\Noop\NoopUpDownCounter;

/**
 * A meter of the bridge, for one instrumentation scope: its counters and histograms are created in the site's meter
 * through CustomMeter with its rules, under the scope, and exported under it; no attribute is added to the points. A
 * name is an instrument of this scope, one the package uses included, and the first definition is kept inside the
 * scope. A histogram reads its boundaries from the ExplicitBucketBoundaries advisory, else gets CustomMeter's default.
 * The other kinds (up-down counters, gauges, the observable instruments) and batchObserve() are the API's own no-ops,
 * as NoopMeter answers them: a PHP request cannot add up the changes of an up-down counter, and no third-party
 * callback ever runs in the final step. No method throws, withRethrow() included: a refusal is logged by CustomMeter
 * and leaves an inert instrument.
 *
 * @internal the bridge is reached through open-telemetry/api, never by name
 */
final readonly class Meter implements API\MeterInterface
{
    /** @param InstrumentationScope $instrumentationScope built by MeterProvider::getMeter(), handed to each creation */
    public function __construct(
        private CustomMeter $meter,
        private InstrumentationScope $instrumentationScope,
    ) {
    }

    /**
     * The attributes of a measurement: the first ATTRIBUTE_COUNT_LIMIT entries of the caller's iterable, read in order,
     * a null value standing for no value as the API reads it, a key that is no string left out. The rule of what may be
     * exported is AttributesFactory::create()'s, which CustomMeter applies. An iterable that throws midway gives no
     * attribute, as the bridge's attribute builder gives nothing then. After CustomCollector's createAttributes().
     *
     * @internal for the bridge's instruments
     * @return array<mixed>
     */
    public static function createAttributes(mixed $attributes): array
    {
        if (!\is_iterable($attributes)) {
            return [];
        }
        $values = [];
        $read = 0;
        $limit = AttributesFactory::ATTRIBUTE_COUNT_LIMIT;
        try {
            foreach ($attributes as $key => $value) {
                if (++$read > $limit) {
                    break;
                }
                if (\is_string($key) && $value !== null) {
                    $values[$key] = $value;
                }
            }
        } catch (\Throwable) {
            return [];
        }

        return $values;
    }

    /**
     * @param mixed $callback never called
     * @param mixed $instrument ignored
     * @param mixed ...$instruments ignored
     */
    public function batchObserve(mixed $callback = null, mixed $instrument = null, mixed ...$instruments): API\ObservableCallbackInterface
    {
        return new NoopObservableCallback();
    }

    /** @param mixed $advisory ignored: a counter takes no advice */
    public function createCounter(mixed $name = null, mixed $unit = null, mixed $description = null, mixed $advisory = []): API\CounterInterface
    {
        try {
            $counter = $this->meter->createCounter(\is_string($name) ? $name : '', \is_string($unit) ? $unit : null, \is_string($description) ? $description : null, $this->instrumentationScope);
        } catch (\Throwable) {
            // Logged by CustomMeter's Rescue, which rethrows it under withRethrow(): the API promises no exception.
            $counter = new CustomCounter();
        }

        return new Counter($counter);
    }

    /**
     * @param mixed $advisory ignored
     * @param mixed ...$callbacks never called
     */
    public function createObservableCounter(mixed $name = null, mixed $unit = null, mixed $description = null, mixed $advisory = [], mixed ...$callbacks): API\ObservableCounterInterface
    {
        return new NoopObservableCounter();
    }

    /** @param mixed $advisory ExplicitBucketBoundaries, a list of finite numbers in strictly increasing order, is read */
    public function createHistogram(mixed $name = null, mixed $unit = null, mixed $description = null, mixed $advisory = []): API\HistogramInterface
    {
        $boundaries = \is_array($advisory) && \is_array($advisory['ExplicitBucketBoundaries'] ?? null) ? $advisory['ExplicitBucketBoundaries'] : null;
        try {
            $histogram = $this->meter->createHistogram(\is_string($name) ? $name : '', \is_string($unit) ? $unit : null, \is_string($description) ? $description : null, $boundaries, $this->instrumentationScope);
        } catch (\Throwable) {
            // Logged by CustomMeter's Rescue, which rethrows it under withRethrow(): the API promises no exception.
            $histogram = new CustomHistogram();
        }

        return new Histogram($histogram);
    }

    /**
     * @param mixed $advisory ignored
     */
    public function createGauge(mixed $name = null, mixed $unit = null, mixed $description = null, mixed $advisory = []): API\GaugeInterface
    {
        return new NoopGauge();
    }

    /**
     * @param mixed $advisory ignored
     * @param mixed ...$callbacks never called
     */
    public function createObservableGauge(mixed $name = null, mixed $unit = null, mixed $description = null, mixed $advisory = [], mixed ...$callbacks): API\ObservableGaugeInterface
    {
        return new NoopObservableGauge();
    }

    /**
     * @param mixed $advisory ignored
     */
    public function createUpDownCounter(mixed $name = null, mixed $unit = null, mixed $description = null, mixed $advisory = []): API\UpDownCounterInterface
    {
        return new NoopUpDownCounter();
    }

    /**
     * @param mixed $advisory ignored
     * @param mixed ...$callbacks never called
     */
    public function createObservableUpDownCounter(mixed $name = null, mixed $unit = null, mixed $description = null, mixed $advisory = [], mixed ...$callbacks): API\ObservableUpDownCounterInterface
    {
        return new NoopObservableUpDownCounter();
    }
}
