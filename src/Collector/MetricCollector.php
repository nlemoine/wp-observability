<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Hook\HooksInterface;
use n5s\WpObservability\Metrics\CustomMeter;
use n5s\WpObservability\Trace\Tracer;

/**
 * The site's meter as two actions, for code that cannot depend on the package:
 *
 *     do_action('wp_observability/counter', $name, $amount = 1, $attributes = [], $unit = null);
 *     do_action('wp_observability/histogram', $name, $amount, $attributes = [], $unit = null, $boundaries = null);
 *
 * Each call is one CustomMeter::createCounter()->add() or createHistogram()->record(), with its attribute rule,
 * containment and bounds. Registered only when the boot exports metrics: elsewhere the actions have no listener. Read
 * first on each action, as the stopwatch reads its stop and the log action its call. The arguments of an action are
 * untyped, and a plugin's mistake must not fill the site's log: what a call shows by itself does nothing, without a log
 * and without a throw (a name that is not a non-empty string, an amount that is not an int or a finite float of zero
 * or more); attributes that are not an array count as none; a unit that is not a string and boundaries that are not an
 * array count as not given. What only the meter can refuse (a name outside the syntax, a name taken with another kind,
 * unit or boundaries, boundaries that do not increase) is logged once, as through getMeter(): a refused instrument would
 * otherwise stay invisible for good. No description: a counter asked for by an action has none. After DecaLog's
 * incProdCounter($name, $value = 1) and StatsD's increment.
 */
final readonly class MetricCollector implements CollectorInterface
{
    public function __construct(
        private HooksInterface $hooks,
        private CustomMeter $meter,
    ) {
    }

    public function register(Tracer $tracer): void
    {
        $this->hooks->addAction('wp_observability/counter', function (mixed $name = null, mixed $amount = 1, mixed $attributes = [], mixed $unit = null): void {
            $this->add($name, $amount, $attributes, $unit);
        }, \PHP_INT_MIN, 4);
        $this->hooks->addAction('wp_observability/histogram', function (mixed $name = null, mixed $amount = null, mixed $attributes = [], mixed $unit = null, mixed $boundaries = null): void {
            $this->record($name, $amount, $attributes, $unit, $boundaries);
        }, \PHP_INT_MIN, 5);
    }

    private function add(mixed $name, mixed $amount, mixed $attributes, mixed $unit): void
    {
        if (!\is_string($name) || $name === '' || !$this->isAmount($amount)) {
            return;
        }
        $this->meter->createCounter($name, \is_string($unit) ? $unit : null)->add($amount, \is_array($attributes) ? $attributes : []);
    }

    private function record(mixed $name, mixed $amount, mixed $attributes, mixed $unit, mixed $boundaries): void
    {
        if (!\is_string($name) || $name === '' || !$this->isAmount($amount)) {
            return;
        }
        $this->meter->createHistogram($name, \is_string($unit) ? $unit : null, null, \is_array($boundaries) ? $boundaries : null)->record($amount, \is_array($attributes) ? $attributes : []);
    }

    /**
     * An int, or a finite float, of zero or more: the measurement the model takes. A numeric string is not read.
     *
     * @phpstan-assert-if-true int|float $amount
     */
    private function isAmount(mixed $amount): bool
    {
        return (\is_int($amount) || (\is_float($amount) && \is_finite($amount))) && $amount >= 0;
    }
}
