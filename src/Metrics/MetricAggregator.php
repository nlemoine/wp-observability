<?php

declare(strict_types=1);

namespace n5s\WpObservability\Metrics;

use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Metrics\Data\Histogram as HistogramData;
use n5s\WpObservability\Metrics\Data\HistogramDataPoint;
use n5s\WpObservability\Metrics\Data\NumberDataPoint;
use n5s\WpObservability\Metrics\Data\Sum;
use n5s\WpObservability\Metrics\Data\Temporality;
use n5s\WpObservability\Trace\Attributes;

/**
 * The accumulation of one instrument, and the only place that holds a number between a measurement and its export:
 * one aggregate per attribute set, forgotten at each collection. A storage seam, when one is needed, is cut around
 * record() and collect(), below the check of the amount. After the OTel PHP SDK's Stream\MetricAggregator.
 *
 * - A series is an attribute set whatever the order of its keys: its key is the set sorted by key bytes, then
 *   serialize()d, which never fails on bytes that are not UTF-8 and keeps 1, 1.0 and "1" apart, as OTLP does. The
 *   order inside a list value is part of the value. A point carries the attributes of its series' first measurement.
 * - A sum stays an integer while every amount was one; an integer sum past PHP_INT_MAX is a float, as PHP makes it.
 * - A histogram value goes into the first bucket whose boundary is not below it, the proto's rule: a value equal to a
 *   boundary falls in the bucket that boundary closes; above the last boundary, the overflow bucket.
 * - The specification's limit on attribute sets, per instrument and collection, fixed: the aggregator holds
 *   CARDINALITY_LIMIT minus one series of their own, the overflow series not among them, whenever it appeared; a
 *   measurement whose set it does not hold yet then goes into the series whose attributes are otel.metric.overflow =
 *   true alone, so a collection gives CARDINALITY_LIMIT points at most and counts every measurement once. As the Go
 *   and Java SDKs read it, except that they count an overflow series a caller wrote first among the others; the
 *   drain's merge of a window (MetricsMerger) keeps this rule. The overflow series is a series like any other: placed
 *   by its first measurement, shared with a caller that records that exact set, forgotten at the collection. Nothing is
 *   logged: the point is the report.
 * - The meter's budget (MetricLimits): a new series takes its estimate, until the next collection; when it does not fit,
 *   its measurement goes into the overflow series as one past CARDINALITY_LIMIT does. The overflow series takes nothing:
 *   its room is part of getSize(), which the meter takes for good when it creates the instrument, so a measurement is
 *   never refused for want of room.
 */
final class MetricAggregator
{
    /** The specification's default; a PHP collection is one request, so it bounds one request's body. */
    public const int CARDINALITY_LIMIT = 2000;

    /**
     * One aggregate per series key. The bucket counts are keyed from zero in order, a list PHPStan cannot follow
     * through an increment: collect() hands them out through array_values().
     *
     * @var array<string, array{
     *     attributes: Attributes,
     *     count: int,
     *     sum: int|float,
     *     min: int|float,
     *     max: int|float,
     *     bucketCounts: array<int, int>,
     * }>
     */
    private array $series = [];

    /** The set a measurement goes to once its own cannot be held, built once. */
    private readonly Attributes $overflow;

    /** Its series key: the overflow series is not one of the sets of their own the limit counts. */
    private readonly string $overflowKey;

    public function __construct(
        private readonly Instrument $instrument,
        private readonly MetricLimits $limits = new MetricLimits(),
    ) {

        $this->overflow = Attributes::create(['otel.metric.overflow' => true]);
        $this->overflowKey = $this->key($this->overflow);
    }

    /**
     * The estimated bytes the instrument holds for as long as its meter lives: its own (Instrument::getSize()) and the
     * room of its overflow point, which never asks the budget.
     */
    public function getSize(): int
    {
        return $this->instrument->getSize() + $this->limits->size($this->overflow, $this->instrument->explicitBucketBoundaries);
    }

    /** Checked before anything is written: an amount that is not a finite number of zero or more is refused. */
    public function record(int|float $amount, Attributes $attributes): void
    {
        if (!\is_finite($amount) || $amount < 0) {
            // PHP 8.5 warns when NAN becomes a string: it is spelled out.
            throw new InvalidArgumentException(\sprintf('An amount is a finite number, zero or more: "%s" was given %s.', $this->instrument->name, \is_nan($amount) ? 'NAN' : $amount));
        }
        // -0.0 passes the check; adding 0 makes it 0.0, so that a histogram's extremes are never written "-0".
        $amount += 0;
        $boundaries = $this->instrument->explicitBucketBoundaries;
        $key = $this->key($attributes);
        $ownCount = \count($this->series) - (isset($this->series[$this->overflowKey]) ? 1 : 0);
        if (!isset($this->series[$key]) && ($ownCount >= self::CARDINALITY_LIMIT - 1 || !$this->limits->consumeSize($this->limits->size($attributes, $boundaries)))) {
            $attributes = $this->overflow;
            $key = $this->overflowKey;
        }
        $series = $this->series[$key] ?? [
            'attributes' => $attributes,
            'count' => 0,
            'sum' => 0,
            'min' => $amount,
            'max' => $amount,
            'bucketCounts' => $boundaries === null ? [] : \array_fill(0, \count($boundaries) + 1, 0),
        ];
        ++$series['count'];
        $series['sum'] += $amount;
        if ($amount < $series['min']) {
            $series['min'] = $amount;
        }
        if ($amount > $series['max']) {
            $series['max'] = $amount;
        }
        if ($boundaries !== null) {
            ++$series['bucketCounts'][$this->bucket($boundaries, $amount)];
        }
        $this->series[$key] = $series;
    }

    /**
     * What was recorded since the last call, delta, each point over ($startEpochNanos, $epochNanos], the start null
     * when it is unknown; null when nothing was. Forgets everything.
     */
    public function collect(?int $startEpochNanos, int $epochNanos): Sum|HistogramData|null
    {
        if ($this->series === []) {
            return null;
        }
        $series = $this->series;
        $this->series = [];
        $boundaries = $this->instrument->explicitBucketBoundaries;
        if ($boundaries === null) {
            $points = [];
            foreach ($series as $aggregate) {
                $points[] = new NumberDataPoint($aggregate['sum'], $aggregate['attributes'], $startEpochNanos, $epochNanos);
            }

            return new Sum($points, Temporality::Delta, true);
        }
        $points = [];
        foreach ($series as $aggregate) {
            $points[] = new HistogramDataPoint(
                $aggregate['count'],
                $aggregate['sum'],
                $aggregate['min'],
                $aggregate['max'],
                \array_values($aggregate['bucketCounts']),
                $boundaries,
                $aggregate['attributes'],
                $startEpochNanos,
                $epochNanos,
            );
        }

        return new HistogramData($points, Temporality::Delta);
    }

    private function key(Attributes $attributes): string
    {
        $values = $attributes->toArray();
        // By bytes: a numeric comparison takes "1.5" and "1.50" for one key and keeps each input's order between them.
        \ksort($values, \SORT_STRING);

        return \serialize($values);
    }

    /** @param list<int|float> $boundaries */
    private function bucket(array $boundaries, int|float $amount): int
    {
        foreach ($boundaries as $index => $boundary) {
            if ($amount <= $boundary) {
                return $index;
            }
        }

        return \count($boundaries);
    }
}
