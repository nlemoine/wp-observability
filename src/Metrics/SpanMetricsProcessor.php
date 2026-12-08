<?php

declare(strict_types=1);

namespace n5s\WpObservability\Metrics;

use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanProcessorInterface;

/**
 * Records the request's measurements when its root span ends: a second reading of the ended root, as Server-Timing is
 * one of the phases, so a point and the root it mirrors cannot disagree and nothing is measured twice. After the
 * Collector's span-metrics connector and Tempo's span-metrics processor, on the root alone.
 *
 * - Only the span with the root's id counts, and only when it carries http.request.method: a WP-CLI run and a PHP
 *   script run from the command line record nothing, the counters included.
 * - http.server.request.duration, the convention's histogram in seconds: the root's end minus its start, with the
 *   bounded attributes the root carries (method, scheme, status code, route, error.type, wp.context) and its name as
 *   wp.transaction.name. error.type is the root's, else the status code as a string from 500 up. Nothing else of the
 *   root becomes an attribute, url.path above all, and each of these only with the type the package writes (a string,
 *   the status code an integer): site code may set any value on the root, and nothing unbounded reaches a point.
 * - php.memory.peak, a histogram in bytes of the php.memory.peak_bytes OverviewCollector wrote on the root, only for an
 *   integer above zero, with wp.context and wp.transaction.name: which page is heavy, without repeating every series
 *   of the duration for a figure that does not depend on the status.
 * - php.cpu.time, a histogram in seconds of the php.cpu.time_ms OverviewCollector wrote on the root, only for a
 *   finite float above zero, with the attributes of php.memory.peak and the duration's boundaries: CPU time on one
 *   thread is at most the wall time, so both read on one scale.
 * - Three counters from what OverviewCollector wrote on the root, each only for an integer above zero, with the
 *   attributes of php.memory.peak: which page queries the database or reads the cache most, at one series each per
 *   context and name.
 * - onEnd() never throws: every read is guarded, and the model is given only values that passed the guard.
 */
final readonly class SpanMetricsProcessor implements SpanProcessorInterface
{
    /** The convention's boundaries for http.server.request.duration, in seconds. */
    public const array EXPLICIT_BUCKET_BOUNDARIES = [0.005, 0.01, 0.025, 0.05, 0.075, 0.1, 0.25, 0.5, 0.75, 1, 2.5, 5, 7.5, 10];

    /** The boundaries for php.memory.peak, in bytes: powers of two from 4 MiB to 1 GiB, cboxdk's MEMORY_BUCKETS. */
    public const array MEMORY_EXPLICIT_BUCKET_BOUNDARIES = [4_194_304, 8_388_608, 16_777_216, 33_554_432, 67_108_864, 134_217_728, 268_435_456, 536_870_912, 1_073_741_824];

    /**
     * The root attributes copied onto the histogram's point when present with the type the package writes, in the order
     * of the convention's table, by the get_debug_type() of that type.
     */
    private const array ATTRIBUTES = ['http.request.method' => 'string', 'url.scheme' => 'string', 'http.response.status_code' => 'int', 'http.route' => 'string'];

    /** Read by its literal key: Metrics may not depend on Request\RequestContext. */
    private const string CONTEXT = 'wp.context';

    private Histogram $duration;

    private Histogram $memory;

    private Histogram $cpuTime;

    /** @var array<string, Counter> by the root attribute each one reads */
    private array $counters;

    public function __construct(
        private Meter $meter,
        private SpanId $rootSpanId,
    ) {

        $this->duration = $this->meter->createHistogram('http.server.request.duration', self::EXPLICIT_BUCKET_BOUNDARIES, 's', 'Duration of HTTP server requests.');
        $this->memory = $this->meter->createHistogram('php.memory.peak', self::MEMORY_EXPLICIT_BUCKET_BOUNDARIES, 'By', 'Peak memory PHP allocated for the request.');
        $this->cpuTime = $this->meter->createHistogram('php.cpu.time', self::EXPLICIT_BUCKET_BOUNDARIES, 's', 'CPU time PHP used for the request, user and system.');
        $this->counters = [
            'wp.object_cache.hits' => $this->meter->createCounter('wp.object_cache.hits', '{hit}', 'Object cache lookups that found their value, as WordPress counts them.'),
            'wp.object_cache.misses' => $this->meter->createCounter('wp.object_cache.misses', '{miss}', 'Object cache lookups that did not find their value, as WordPress counts them.'),
            'wp.db.num_queries' => $this->meter->createCounter('wp.db.queries', '{query}', 'Database queries run through wpdb.'),
        ];
    }

    public function onEnd(SpanData $span): void
    {
        if (!$span->spanId->equals($this->rootSpanId) || !\is_string($span->attributes->get('http.request.method'))) {
            return;
        }
        $root = $span->attributes;
        $context = $root->get(self::CONTEXT);
        $context = \is_string($context) ? [self::CONTEXT => $context] : [];
        $request = [...$context, 'wp.transaction.name' => $span->name];
        // Integers subtract exactly; past PHP_INT_MAX the difference is a float, still finite and positive.
        $this->duration->record(($span->endEpochNanos - $span->startEpochNanos) / 1e9, $this->createAttributes($root, $request));
        $attributes = Attributes::create($request);
        $memory = $root->get('php.memory.peak_bytes');
        if (\is_int($memory) && $memory > 0) {
            $this->memory->record($memory, $attributes);
        }
        $cpuTime = $root->get('php.cpu.time_ms');
        if (\is_float($cpuTime) && $cpuTime > 0 && \is_finite($cpuTime)) {
            $this->cpuTime->record($cpuTime / 1e3, $attributes);
        }
        foreach ($this->counters as $key => $counter) {
            $count = $root->get($key);
            if (\is_int($count) && $count > 0) {
                $counter->add($count, $attributes);
            }
        }
    }

    /**
     * The duration's attributes: the root's bounded ones with the type the package writes, error.type, then $request
     * (wp.context and wp.transaction.name).
     *
     * @param array<string, string> $request
     */
    private function createAttributes(Attributes $root, array $request): Attributes
    {
        $attributes = [];
        foreach (self::ATTRIBUTES as $key => $type) {
            $value = $root->get($key);
            if (\get_debug_type($value) === $type) {
                $attributes[$key] = $value;
            }
        }
        $status = $attributes['http.response.status_code'] ?? null;
        $errorType = $root->get('error.type');
        if (!\is_string($errorType)) {
            $errorType = \is_int($status) && $status >= 500 ? (string) $status : null;
        }
        if ($errorType !== null) {
            $attributes['error.type'] = $errorType;
        }

        return Attributes::create([...$attributes, ...$request]);
    }

    /** Nothing to flush: the final step collects the meter after the processors' flush. */
    public function forceFlush(): void
    {
    }
}
