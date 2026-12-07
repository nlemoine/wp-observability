<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Hook\HooksInterface;
use n5s\WpObservability\Trace\Tracer;

/**
 * The hook channel, for code that cannot depend on the package: do_action('wp_observability/start', $name, $attributes)
 * and do_action('wp_observability/stop', $name, $attributes) give one custom span, recorded through CustomCollector at
 * the stop. Without the package the actions have no listener. A timer is its name: timers of different names overlap
 * freely, a second start of an open name replaces it, a stop without a start and a start never stopped record nothing.
 * The start is read last on its action and the stop first, so the span holds the caller's code and not the other
 * listeners. The arguments of an action are untyped, and a plugin's mistake must not fill the site's log: a name that is
 * not a non-empty string makes the call do nothing, without a log; attributes that are not an array count as none, so
 * an attribute mistake does not cost the span. Named after
 * Symfony's Stopwatch, whose events are started and stopped by name.
 */
final class StopwatchCollector implements CollectorInterface
{
    /**
     * Open timers kept at most: past it the oldest goes, as the other collectors' open entries.
     *
     * @internal
     */
    public const int TIMER_COUNT_LIMIT = 64;

    /**
     * The open timers by name, the oldest first: a restarted timer moves to the end. A numeric name is an integer key
     * for PHP, so nothing here renumbers the keys.
     *
     * @var array<array-key, array{attributes: array<mixed>, start: int}>
     */
    private array $timers = [];

    public function __construct(
        private readonly HooksInterface $hooks,
        private readonly ClockInterface $clock,
        private readonly CustomCollector $custom,
    ) {
    }

    /**
     * The tracer is CustomCollector's, which records nothing once it has ended: a timer started before its end and
     * stopped after it, or started after it, gives no span.
     */
    public function register(Tracer $tracer): void
    {
        $this->hooks->addActionLast('wp_observability/start', function (mixed $name = null, mixed $attributes = []): void {
            $this->start($name, $attributes);
        }, 2);
        $this->hooks->addAction('wp_observability/stop', function (mixed $name = null, mixed $attributes = []): void {
            $this->stop($name, $attributes);
        }, \PHP_INT_MIN, 2);
    }

    private function start(mixed $name, mixed $attributes): void
    {
        if (!\is_string($name) || $name === '') {
            return;
        }
        unset($this->timers[$name]);
        if (\count($this->timers) === self::TIMER_COUNT_LIMIT) {
            unset($this->timers[\array_key_first($this->timers)]);
        }
        // The clock last, as the stop reads it first: the span leaves out the collector's own work.
        $this->timers[$name] = ['attributes' => \is_array($attributes) ? $attributes : [], 'start' => $this->clock->now()];
    }

    /**
     * The frames are read by CustomCollector::record() where the stop fires, once the span has its place: a span under
     * the custom minimum reads none.
     */
    private function stop(mixed $name, mixed $attributes): void
    {
        $end = $this->clock->now();
        if (!\is_string($name) || $name === '' || !isset($this->timers[$name])) {
            return;
        }
        $timer = $this->timers[$name];
        unset($this->timers[$name]);
        $this->custom->record('custom', $name, $timer['start'], $end, attributes: $this->merge($timer['attributes'], \is_array($attributes) ? $attributes : []));
    }

    /**
     * The start's attributes, then the stop's, which win on a shared key. One side passes untouched when the other is
     * empty, the usual case: a span the limit refuses then costs no array work. An integer key, which the spread
     * renumbers, is one the model refuses anyway.
     *
     * @param array<mixed> $start
     * @param array<mixed> $stop
     * @return array<mixed>
     */
    private function merge(array $start, array $stop): array
    {
        if ($stop === []) {
            return $start;
        }
        if ($start === []) {
            return $stop;
        }

        return [...$start, ...$stop];
    }
}
