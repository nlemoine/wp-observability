<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Hook\HooksInterface;
use n5s\WpObservability\Trace\Span;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\Tracer;

/**
 * Root counters on every request, exported or not: the query count WordPress keeps without SAVEQUERIES, the hits and
 * misses its object cache counts, the peak memory, the CPU time, and the detail spans SpansLimit refused, by type, past
 * the limit or under their type's minimum duration, with the time the refused queries and plugin loads took. Written
 * last on the shutdown action, so queries run during it count; what later shutdown functions do (wp_cache_close(), a
 * plugin's register_shutdown_function()) does not. After Query Monitor's overview collector, which reports memory and
 * time.
 */
final readonly class OverviewCollector implements CollectorInterface
{
    /**
     * The counters WordPress keeps itself, by attribute: the global holding them and its property. Only the two
     * properties of core's WP_Object_Cache are read, the first ones Query Monitor's cache collector reads: its other
     * sources (getStats(), wp_cache_get_stats()) may ask the cache server, which a request must not pay at its end.
     *
     * @var array<string, array{string, string}>
     */
    private const array COUNTERS = [
        'wp.db.num_queries' => ['wpdb', 'num_queries'],
        'wp.object_cache.hits' => ['wp_object_cache', 'cache_hits'],
        'wp.object_cache.misses' => ['wp_object_cache', 'cache_misses'],
    ];

    /**
     * The types whose refused spans are also timed: a query and a plugin load never contain another of their type, so
     * the sum of the refused ones is time the trace does not show. Theme, block and third-party spans nest, and a sum
     * would count a refused container and the refused spans inside it twice.
     */
    private const array TIMED_TYPES = ['db', 'plugin'];

    /** The getrusage() keys of user and system CPU time, by the microseconds one unit of each is worth. */
    private const array USAGE_KEYS = [
        'ru_utime.tv_sec' => 1_000_000,
        'ru_utime.tv_usec' => 1,
        'ru_stime.tv_sec' => 1_000_000,
        'ru_stime.tv_usec' => 1,
    ];

    /**
     * @param ?\Closure(): (array<mixed>|false) $getrusage getrusage(), null where the CPU time of the request cannot be
     *                                                   read: the function missing or disabled, or a thread-safe PHP,
     *                                                   where it counts every thread of the process. Bootstrap decides.
     * @param array<mixed>|false|null $usage what $getrusage returned when the package booted: getrusage() counts from
     *                                       the start of the process, which a PHP-FPM worker keeps for many requests,
     *                                       so the request's CPU time is the difference
     */
    public function __construct(
        private HooksInterface $hooks,
        private SpansLimit $limit,
        private ?\Closure $getrusage = null,
        private array|false|null $usage = null,
    ) {
    }

    public function register(Tracer $tracer): void
    {
        // An action fired again before the root ends writes again: the later values win.
        $this->hooks->addActionLast('shutdown', function () use ($tracer): void {
            $this->write($tracer->getRootSpan());
        }, 0);
    }

    private function write(Span $root): void
    {
        // An integrator may end the root, directly or through Tracer::end(): no misuse to report.
        if (!$root->isRecording()) {
            return;
        }
        $root->setAttribute('php.memory.peak_bytes', \memory_get_peak_usage(true));
        $cpuTime = $this->getCpuTime();
        if ($cpuTime !== null) {
            $root->setAttribute('php.cpu.time_ms', $cpuTime);
        }
        // Non-zero only: SpansLimit counts a type at its first refusal. A count says how many spans of that type the
        // trace hides, whichever the reason: with a minimum duration it no longer means that the trace reached the limit.
        foreach ($this->limit->getDroppedCounts() as $type => $count) {
            $root->setAttribute(\sprintf('wp.%s.dropped_spans_count', $type), $count);
        }
        // In milliseconds with the microseconds, as php.cpu.time_ms.
        $durations = $this->limit->getDroppedDurations();
        foreach (self::TIMED_TYPES as $type) {
            if (isset($durations[$type])) {
                $root->setAttribute(\sprintf('wp.%s.dropped_spans_duration_ms', $type), \intdiv($durations[$type], 1_000) / 1e3);
            }
        }
        // Last, what a drop-in may replace, each after the counters it must not cost: the connection (db.php), then the
        // object cache (object-cache.php). isset() reads a public property, or a proxy's __isset(), and never throws on
        // a hidden one; a value that is not an int gives no attribute.
        foreach (self::COUNTERS as $key => [$global, $property]) {
            $object = $GLOBALS[$global] ?? null;
            $count = \is_object($object) && isset($object->{$property}) ? $object->{$property} : null;
            if (\is_int($count)) {
                $root->setAttribute($key, $count);
            }
        }
    }

    /**
     * The user and system CPU time since the boot's reading, in milliseconds with the microseconds getrusage() gives,
     * after cboxdk's php.cpu.time_ms. Null rather than a wrong number: no reader, a reading that failed or lacks a key,
     * or an end below the start.
     */
    private function getCpuTime(): ?float
    {
        if (!$this->getrusage instanceof \Closure) {
            return null;
        }
        $start = $this->toMicroseconds($this->usage);
        if ($start === null) {
            return null;
        }
        $end = $this->toMicroseconds(($this->getrusage)());
        if ($end === null || $end < $start) {
            return null;
        }

        return ($end - $start) / 1e3;
    }

    /** @param array<mixed>|false|null $usage */
    private function toMicroseconds(array|false|null $usage): ?int
    {
        if (!\is_array($usage)) {
            return null;
        }
        $microseconds = 0;
        foreach (self::USAGE_KEYS as $key => $factor) {
            $value = $usage[$key] ?? null;
            if (!\is_int($value)) {
                return null;
            }
            $microseconds += $value * $factor;
        }

        return $microseconds;
    }
}
