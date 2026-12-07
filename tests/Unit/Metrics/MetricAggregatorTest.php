<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Metrics;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Metrics\Data;
use n5s\WpObservability\Metrics\Data\Histogram as HistogramData;
use n5s\WpObservability\Metrics\Data\NumberDataPoint;
use n5s\WpObservability\Metrics\Data\Sum;
use n5s\WpObservability\Metrics\Instrument;
use n5s\WpObservability\Metrics\InstrumentType;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\Metrics\MetricAggregator;
use n5s\WpObservability\Metrics\MetricLimits;
use n5s\WpObservability\Trace\Attributes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MetricAggregatorTest extends TestCase
{
    private function counter(): MetricAggregator
    {
        return new MetricAggregator(new Instrument(InstrumentType::Counter, 'c'));
    }

    /** @return list<Data\NumberDataPoint> */
    private function sumPoints(MetricAggregator $aggregator, ?int $start = 1, int $end = 2): array
    {
        $data = $aggregator->collect($start, $end);
        $this->assertInstanceOf(Sum::class, $data);

        return $data->dataPoints;
    }

    #[Test]
    public function eachAttributeSetIsASeriesInTheOrderOfItsFirstMeasurement(): void
    {
        $aggregator = $this->counter();
        $aggregator->record(1, Attributes::create(['wp.context' => 'front']));
        $aggregator->record(2, Attributes::create(['wp.context' => 'admin']));
        $aggregator->record(3, Attributes::create(['wp.context' => 'front']));
        $aggregator->record(4, Attributes::create());

        $points = $this->sumPoints($aggregator);

        $this->assertSame([4, 2, 4], \array_map(static fn (NumberDataPoint $point): int|float => $point->value, $points));
        $this->assertSame([['wp.context' => 'front'], ['wp.context' => 'admin'], []], \array_map(static fn (NumberDataPoint $point): array => $point->attributes->toArray(), $points));
    }

    #[Test]
    public function theSameSetInAnotherKeyOrderIsTheSameSeriesAndKeepsTheFirstMeasurementsAttributes(): void
    {
        $aggregator = $this->counter();
        $first = Attributes::create(['b' => 1, 'a' => 'x']);
        $aggregator->record(1, $first);
        $aggregator->record(1, Attributes::create(['a' => 'x', 'b' => 1]));

        $points = $this->sumPoints($aggregator);

        $this->assertCount(1, $points);
        $this->assertSame(2, $points[0]->value);
        $this->assertSame($first, $points[0]->attributes, 'the point carries the first measurement\'s attributes');
    }

    #[Test]
    public function keysAreOrderedByTheirBytesNotAsNumbers(): void
    {
        // "1.5" and "1.50" compare equal as numbers: a numeric sort would keep each input's order and make two keys.
        $aggregator = $this->counter();
        $aggregator->record(1, Attributes::create(['1.5' => 'a', '1.50' => 'b', 'B' => 1, 'a' => 2]));
        $aggregator->record(1, Attributes::create(['a' => 2, '1.50' => 'b', 'B' => 1, '1.5' => 'a']));

        $this->assertCount(1, $this->sumPoints($aggregator));
    }

    /** @return iterable<string, array{mixed, mixed}> */
    public static function distinctValues(): iterable
    {
        yield 'an integer and a float' => [1, 1.0];
        yield 'an integer and a string' => [1, '1'];
        yield 'a float and a string' => [1.0, '1'];
        yield 'true and the integer one' => [true, 1];
        yield 'false and the empty string' => [false, ''];
        yield 'zero and negative zero' => [0.0, -0.0];
        yield 'a list in another order' => [['a', 'b'], ['b', 'a']];
        yield 'a list and its first item' => [['a'], 'a'];
        yield 'two floats a rounding apart' => [0.1, 0.1 + 1e-17 * 10];
    }

    #[Test]
    #[DataProvider('distinctValues')]
    public function valuesOtlpKeepsApartAreTwoSeries(mixed $first, mixed $second): void
    {
        $aggregator = $this->counter();
        $aggregator->record(1, Attributes::create(['k' => $first]));
        $aggregator->record(1, Attributes::create(['k' => $second]));

        $points = $this->sumPoints($aggregator);

        $this->assertCount(2, $points);
        $this->assertSame([$first], \array_values($points[0]->attributes->toArray()));
        $this->assertSame([$second], \array_values($points[1]->attributes->toArray()));
    }

    #[Test]
    public function oneOneDotZeroAndAStringOneAreThreeSeries(): void
    {
        $aggregator = $this->counter();
        foreach ([1, 1.0, '1', 1, 1.0, '1'] as $value) {
            $aggregator->record(1, Attributes::create(['k' => $value]));
        }

        $this->assertSame([2, 2, 2], \array_map(static fn (NumberDataPoint $point): int|float => $point->value, $this->sumPoints($aggregator)));
    }

    #[Test]
    public function aValueThatIsNotUtf8IsAKeyLikeAnyOther(): void
    {
        $aggregator = $this->counter();
        $aggregator->record(1, Attributes::create(['k' => "\xff\xfe"]));
        $aggregator->record(1, Attributes::create(['k' => "\xff\xfe"]));
        $aggregator->record(1, Attributes::create(['k' => "\xff"]));

        $points = $this->sumPoints($aggregator);

        $this->assertSame([2, 1], [$points[0]->value, $points[1]->value]);
        $this->assertSame("\xff\xfe", $points[0]->attributes->get('k'));
    }

    #[Test]
    public function aThousandSeriesInOneCollection(): void
    {
        // Under the limit on attribute sets: every series comes back.
        $aggregator = $this->counter();
        for ($i = 0; $i < 1000; ++$i) {
            $aggregator->record(1, Attributes::create(['k' => $i]));
            $aggregator->record(2, Attributes::create(['k' => $i]));
        }

        $points = $this->sumPoints($aggregator);

        $this->assertCount(1000, $points);
        $this->assertSame(999, $points[999]->attributes->get('k'));
        $this->assertSame([3], \array_values(\array_unique(\array_map(static fn (NumberDataPoint $point): int|float => $point->value, $points))));
    }

    #[Test]
    public function nothingRecordedIsNull(): void
    {
        $this->assertNull($this->counter()->collect(null, 1));
        $this->assertNull((new MetricAggregator(new Instrument(InstrumentType::Histogram, 'h', null, null, [1])))->collect(null, 1));
    }

    #[Test]
    public function aCollectionForgetsEverything(): void
    {
        $aggregator = $this->counter();
        $aggregator->record(5, Attributes::create(['k' => 'a']));
        $this->sumPoints($aggregator);

        $this->assertNull($aggregator->collect(2, 3), 'collected twice in a row');

        $aggregator->record(1, Attributes::create(['k' => 'b']));
        $aggregator->record(2, Attributes::create(['k' => 'a']));
        $points = $this->sumPoints($aggregator);

        $this->assertSame([1, 2], [$points[0]->value, $points[1]->value], 'a point of its own, not a running total, in a new order');
        $this->assertSame('b', $points[0]->attributes->get('k'));
    }

    #[Test]
    public function aHistogramCollectionForgetsItsBucketsAndItsExtremes(): void
    {
        $aggregator = new MetricAggregator(new Instrument(InstrumentType::Histogram, 'h', null, null, [1]));
        $aggregator->record(0, Attributes::create());
        $aggregator->record(9, Attributes::create());
        $aggregator->collect(null, 1);

        $aggregator->record(0.5, Attributes::create());
        $data = $aggregator->collect(1, 2);

        $this->assertInstanceOf(HistogramData::class, $data);
        $point = $data->dataPoints[0];
        $this->assertSame([1, 0.5, 0.5, 0.5, [1, 0]], [$point->count, $point->sum, $point->min, $point->max, $point->bucketCounts]);
    }

    /** @return iterable<string, array{?int, int}> */
    public static function times(): iterable
    {
        yield 'no start' => [null, 1_795_000_000_184_000_000];
        yield 'a start' => [1_795_000_000_000_000_000, 1_795_000_000_184_000_000];
        yield 'a start equal to the end' => [7, 7];
    }

    #[Test]
    #[DataProvider('times')]
    public function theTimesGivenAreTheTimesCarried(?int $start, int $end): void
    {
        $counter = $this->counter();
        $counter->record(1, Attributes::create(['k' => 1]));
        $counter->record(1, Attributes::create(['k' => 2]));
        $histogram = new MetricAggregator(new Instrument(InstrumentType::Histogram, 'h', null, null, [1]));
        $histogram->record(1, Attributes::create());

        $points = $this->sumPoints($counter, $start, $end);
        $data = $histogram->collect($start, $end);
        $this->assertInstanceOf(HistogramData::class, $data);

        foreach ([...$points, ...$data->dataPoints] as $point) {
            $this->assertSame($start, $point->startEpochNanos);
            $this->assertSame($end, $point->epochNanos);
        }
    }

    /** @return iterable<string, array{int|float}> */
    public static function refusedAmounts(): iterable
    {
        yield 'a negative integer' => [-1];
        yield 'a negative float' => [-0.5];
        yield 'the smallest negative float' => [-\PHP_FLOAT_MIN];
        yield 'NAN' => [\NAN];
        yield 'INF' => [\INF];
        yield '-INF' => [-\INF];
        yield 'PHP_INT_MIN' => [\PHP_INT_MIN];
    }

    #[Test]
    #[DataProvider('refusedAmounts')]
    public function aRefusedAmountWritesNothing(int|float $amount): void
    {
        foreach ([$this->counter(), new MetricAggregator(new Instrument(InstrumentType::Histogram, 'h', null, null, [1]))] as $aggregator) {
            try {
                $aggregator->record($amount, Attributes::create());
                $this->fail('the amount was taken');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringStartsWith('An amount is a finite number, zero or more: ', $exception->getMessage());
            }
            $this->assertNull($aggregator->collect(null, 1), 'nothing recorded, not even the series');
        }
    }

    #[Test]
    public function theRefusalNamesTheInstrumentAndTheAmount(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An amount is a finite number, zero or more: "wp.db.queries" was given -2.');

        (new MetricAggregator(new Instrument(InstrumentType::Counter, 'wp.db.queries')))->record(-2, Attributes::create());
    }

    /** @return iterable<string, array{int|float, string}> */
    public static function refusalMessages(): iterable
    {
        yield 'NAN' => [\NAN, 'NAN'];
        yield 'INF' => [\INF, 'INF'];
        yield '-INF' => [-\INF, '-INF'];
        yield 'a negative float' => [-0.5, '-0.5'];
    }

    #[Test]
    #[DataProvider('refusalMessages')]
    public function theRefusalSpellsOutTheAmount(int|float $amount, string $spelled): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"c" was given ' . $spelled . '.');

        $this->counter()->record($amount, Attributes::create());
    }

    #[Test]
    public function onATieTheExtremeRecordedFirstStays(): void
    {
        $aggregator = new MetricAggregator(new Instrument(InstrumentType::Histogram, 'h', null, null, [1]));
        $aggregator->record(2, Attributes::create());
        $aggregator->record(2.0, Attributes::create());
        $aggregator->record(3, Attributes::create());
        $aggregator->record(3.0, Attributes::create());

        $data = $aggregator->collect(null, 1);

        $this->assertInstanceOf(HistogramData::class, $data);
        $this->assertSame([2, 3], [$data->dataPoints[0]->min, $data->dataPoints[0]->max]);
    }

    /** The sign told by fdiv(): INF for 0.0, -INF for -0.0, which assertSame() takes for equal. */
    #[Test]
    public function negativeZeroIsZero(): void
    {
        $aggregator = $this->counter();
        $aggregator->record(-0.0, Attributes::create());

        $points = $this->sumPoints($aggregator);

        $this->assertCount(1, $points);
        $this->assertSame(\INF, \fdiv(1, $points[0]->value));
    }

    #[Test]
    public function theCardinalityLimitIsTheSpecificationsDefault(): void
    {
        $this->assertSame(2000, MetricAggregator::CARDINALITY_LIMIT);
    }

    /** @return iterable<string, array{int, int, bool}> distinct sets recorded, points collected, an overflow point */
    public static function distinctSetCounts(): iterable
    {
        $limit = MetricAggregator::CARDINALITY_LIMIT;

        yield 'two below the limit' => [$limit - 2, $limit - 2, false];
        yield 'one below the limit' => [$limit - 1, $limit - 1, false];
        yield 'the limit' => [$limit, $limit, true];
        yield 'one past the limit' => [$limit + 1, $limit, true];
        yield 'far past the limit' => [$limit + 500, $limit, true];
    }

    /** The limit minus one sets, then the overflow point: the Go and Java SDKs' reading of the specification. */
    #[Test]
    #[DataProvider('distinctSetCounts')]
    public function theSetPastTheLimitMinusOneGoesToTheOverflowPoint(int $sets, int $expectedPoints, bool $hasOverflow): void
    {
        $aggregator = $this->counter();
        for ($i = 0; $i < $sets; ++$i) {
            $aggregator->record(1, Attributes::create(['k' => $i]));
        }

        $points = $this->sumPoints($aggregator);

        $this->assertCount($expectedPoints, $points);
        $last = $points[$expectedPoints - 1];
        if (!$hasOverflow) {
            $this->assertSame(['k' => $sets - 1], $last->attributes->toArray());

            return;
        }
        $this->assertSame(['otel.metric.overflow' => true], $last->attributes->toArray(), 'the overflow attribute alone, a boolean');
        $this->assertSame($sets - MetricAggregator::CARDINALITY_LIMIT + 1, $last->value, 'every set past the limit minus one');
        $this->assertSame(['k' => MetricAggregator::CARDINALITY_LIMIT - 2], $points[$expectedPoints - 2]->attributes->toArray());
    }

    #[Test]
    public function aSetSeenBeforeTheLimitKeepsItsSeriesAfterTheOverflowBegan(): void
    {
        $aggregator = $this->counter();
        for ($i = 0; $i < MetricAggregator::CARDINALITY_LIMIT + 3; ++$i) {
            $aggregator->record(1, Attributes::create(['k' => $i]));
        }
        $aggregator->record(5, Attributes::create(['k' => 0]));
        $aggregator->record(7, Attributes::create(['k' => MetricAggregator::CARDINALITY_LIMIT - 2]));
        $aggregator->record(11, Attributes::create(['k' => MetricAggregator::CARDINALITY_LIMIT - 1]));

        $points = $this->sumPoints($aggregator);

        $this->assertCount(MetricAggregator::CARDINALITY_LIMIT, $points);
        $this->assertSame([6, 8], [$points[0]->value, $points[MetricAggregator::CARDINALITY_LIMIT - 2]->value]);
        $this->assertSame(4 + 11, $points[MetricAggregator::CARDINALITY_LIMIT - 1]->value, 'a set first seen past the limit stays in the overflow point');
    }

    #[Test]
    public function aCounterCountsEveryMeasurementOnceAndItsOverflowSumStaysAnInteger(): void
    {
        $aggregator = $this->counter();
        $recorded = 0;
        for ($i = 0; $i < MetricAggregator::CARDINALITY_LIMIT + 10; ++$i) {
            $aggregator->record($i, Attributes::create(['k' => $i % (MetricAggregator::CARDINALITY_LIMIT + 5)]));
            $recorded += $i;
        }

        $points = $this->sumPoints($aggregator);

        $this->assertSame($recorded, \array_sum(\array_map(static fn (NumberDataPoint $point): int|float => $point->value, $points)));
        $overflow = $points[MetricAggregator::CARDINALITY_LIMIT - 1];
        $this->assertSame(['otel.metric.overflow' => true], $overflow->attributes->toArray());
        // Sets 1,999 to 2,004 overflow, then 2,005 to 2,009 come back as the sets 0 to 4, which hold their own series.
        $this->assertSame(1999 + 2000 + 2001 + 2002 + 2003 + 2004, $overflow->value);
        $this->assertIsInt($overflow->value);
        $this->assertSame(2005, $points[0]->value, 'the set 0 recorded 0 then 2,005');
    }

    #[Test]
    public function aHistogramCountsEveryMeasurementOnceInItsOverflowPoint(): void
    {
        $aggregator = new MetricAggregator(new Instrument(InstrumentType::Histogram, 'h', null, null, [1, 2]));
        for ($i = 0; $i < MetricAggregator::CARDINALITY_LIMIT - 1; ++$i) {
            $aggregator->record(1, Attributes::create(['k' => $i]));
        }
        $aggregator->record(1.5, Attributes::create(['k' => 'a']));
        $aggregator->record(0.25, Attributes::create(['k' => 'b']));
        $aggregator->record(3, Attributes::create(['k' => 'c']));
        $aggregator->record(1.5, Attributes::create(['k' => 'a']));

        $data = $aggregator->collect(null, 1);

        $this->assertInstanceOf(HistogramData::class, $data);
        $this->assertCount(MetricAggregator::CARDINALITY_LIMIT, $data->dataPoints);
        $overflow = $data->dataPoints[MetricAggregator::CARDINALITY_LIMIT - 1];
        $this->assertSame(['otel.metric.overflow' => true], $overflow->attributes->toArray());
        $this->assertSame([4, 6.25, 0.25, 3, [1, 2, 1]], [$overflow->count, $overflow->sum, $overflow->min, $overflow->max, $overflow->bucketCounts]);
        $this->assertSame([1, 2], $overflow->explicitBounds);
        $count = 0;
        $sum = 0;
        $buckets = [0, 0, 0];
        foreach ($data->dataPoints as $point) {
            $count += $point->count;
            $sum += $point->sum;
            foreach ($point->bucketCounts as $index => $bucketCount) {
                $buckets[$index] += $bucketCount;
            }
        }
        $this->assertSame([MetricAggregator::CARDINALITY_LIMIT + 3, MetricAggregator::CARDINALITY_LIMIT - 1 + 6.25, [MetricAggregator::CARDINALITY_LIMIT - 1 + 1, 2, 1]], [$count, $sum, $buckets]);
    }

    #[Test]
    public function theLimitIsPerInstrument(): void
    {
        $meter = new Meter(new TestClock(5));
        $first = $meter->createCounter('first');
        $second = $meter->createHistogram('second', [1]);
        for ($i = 0; $i < MetricAggregator::CARDINALITY_LIMIT - 1; ++$i) {
            $first->add(1, Attributes::create(['k' => $i]));
            $second->record(1, Attributes::create(['k' => -$i - 1]));
        }

        $metrics = $meter->collect();

        $this->assertCount(2, $metrics);
        foreach ($metrics as $metric) {
            $points = $metric->data->dataPoints;
            $this->assertCount(MetricAggregator::CARDINALITY_LIMIT - 1, $points, $metric->name);
            $this->assertFalse(\end($points)->attributes->has('otel.metric.overflow'), $metric->name);
        }
    }

    #[Test]
    public function aNewCollectionStartsFromZero(): void
    {
        $aggregator = $this->counter();
        for ($i = 0; $i < MetricAggregator::CARDINALITY_LIMIT + 1; ++$i) {
            $aggregator->record(1, Attributes::create(['k' => $i]));
        }
        $this->sumPoints($aggregator);

        for ($i = 0; $i < MetricAggregator::CARDINALITY_LIMIT - 1; ++$i) {
            $aggregator->record(1, Attributes::create(['k' => 'n' . $i]));
        }
        $points = $this->sumPoints($aggregator, 2, 3);

        $this->assertCount(MetricAggregator::CARDINALITY_LIMIT - 1, $points);
        $this->assertSame([], \array_filter($points, static fn (NumberDataPoint $point): bool => $point->attributes->has('otel.metric.overflow')), 'no overflow point comes back by itself');
        $this->assertSame(['k' => 'n' . (MetricAggregator::CARDINALITY_LIMIT - 2)], \end($points)->attributes->toArray());
    }

    #[Test]
    public function theOverflowPointSitsWhereItsFirstMeasurementPutsItWithTheCollectionsTimes(): void
    {
        $aggregator = $this->counter();
        for ($i = 0; $i < MetricAggregator::CARDINALITY_LIMIT - 1; ++$i) {
            $aggregator->record(1, Attributes::create(['k' => $i]));
        }
        $aggregator->record(1, Attributes::create(['k' => 'past']));
        $aggregator->record(1, Attributes::create(['k' => 0]));

        $points = $this->sumPoints($aggregator, 40, 50);

        $overflow = $points[MetricAggregator::CARDINALITY_LIMIT - 1];
        $this->assertSame(['otel.metric.overflow' => true], $overflow->attributes->toArray());
        $this->assertSame([40, 50], [$overflow->startEpochNanos, $overflow->epochNanos]);
        $this->assertSame(['k' => 0], $points[0]->attributes->toArray());
    }

    #[Test]
    public function aCallerRecordingTheOverflowSetItselfSharesThatSeries(): void
    {
        $aggregator = $this->counter();
        $own = Attributes::create(['otel.metric.overflow' => true]);
        $aggregator->record(100, $own);
        for ($i = 0; $i < MetricAggregator::CARDINALITY_LIMIT; ++$i) {
            $aggregator->record(1, Attributes::create(['k' => $i]));
        }

        $points = $this->sumPoints($aggregator);

        // The overflow series is not one of the limit minus one, whoever wrote it first: sets 0 to 1,998 fit, 1,999
        // overflows into it, as the drain's merge of a window counts them.
        $this->assertCount(MetricAggregator::CARDINALITY_LIMIT, $points);
        $this->assertSame($own, $points[0]->attributes, 'the series keeps its first measurement\'s attributes');
        $this->assertSame(101, $points[0]->value);
        $this->assertSame(['k' => MetricAggregator::CARDINALITY_LIMIT - 2], \end($points)->attributes->toArray());
    }

    #[Test]
    public function aSetHoldingTheOverflowAttributeBesideAnotherIsAnOrdinarySet(): void
    {
        $aggregator = $this->counter();
        for ($i = 0; $i < MetricAggregator::CARDINALITY_LIMIT - 1; ++$i) {
            $aggregator->record(1, Attributes::create(['k' => $i, 'otel.metric.overflow' => true]));
        }
        $aggregator->record(1, Attributes::create(['otel.metric.overflow' => false]));

        $points = $this->sumPoints($aggregator);

        $this->assertCount(MetricAggregator::CARDINALITY_LIMIT, $points);
        $this->assertSame(['k' => 0, 'otel.metric.overflow' => true], $points[0]->attributes->toArray());
        $this->assertSame(['otel.metric.overflow' => true], \end($points)->attributes->toArray(), 'false is a set of its own, past the limit');
    }

    #[Test]
    public function aSetThatIsNotUtf8PastTheLimitGoesToTheOverflowPoint(): void
    {
        $aggregator = $this->counter();
        for ($i = 0; $i < MetricAggregator::CARDINALITY_LIMIT - 1; ++$i) {
            $aggregator->record(1, Attributes::create(['k' => $i]));
        }
        $aggregator->record(1, Attributes::create(["\xff" => "\xfe"]));

        $points = $this->sumPoints($aggregator);

        $this->assertSame(['otel.metric.overflow' => true], \end($points)->attributes->toArray());
    }

    #[Test]
    public function aRefusedAmountCreatesNoSeriesAndDoesNotCountTowardsTheLimit(): void
    {
        $aggregator = $this->counter();
        for ($i = 0; $i < MetricAggregator::CARDINALITY_LIMIT - 2; ++$i) {
            $aggregator->record(1, Attributes::create(['k' => $i]));
        }
        try {
            $aggregator->record(-1, Attributes::create(['k' => 'refused']));
            $this->fail('the amount was taken');
        } catch (InvalidArgumentException) {
        }
        $aggregator->record(1, Attributes::create(['k' => 'last']));

        $points = $this->sumPoints($aggregator);

        $this->assertCount(MetricAggregator::CARDINALITY_LIMIT - 1, $points);
        $this->assertSame(['k' => 'last'], \end($points)->attributes->toArray());
    }

    #[Test]
    public function aSeriesPastTheBudgetGoesToTheOverflowPointAndIsCounted(): void
    {
        $first = Attributes::create(['k' => 'first']);
        // Room for the first series alone.
        $limits = new MetricLimits((new MetricLimits())->size($first, null));
        $aggregator = new MetricAggregator(new Instrument(InstrumentType::Counter, 'c'), $limits);
        $aggregator->record(1, $first);
        $aggregator->record(2, Attributes::create(['k' => 'second']));
        $aggregator->record(3, Attributes::create(['k' => 'third']));
        $aggregator->record(4, $first);

        $points = $this->sumPoints($aggregator);

        $this->assertSame([['k' => 'first'], ['otel.metric.overflow' => true]], \array_map(static fn (NumberDataPoint $point): array => $point->attributes->toArray(), $points));
        $this->assertSame([5, 5], \array_map(static fn (NumberDataPoint $point): int|float => $point->value, $points), 'every measurement counted once');
        $this->assertTrue($limits->isFull(1), 'the overflow series took nothing');
    }

    #[Test]
    public function aSeriesThatFitsExactlyTakesTheLastByte(): void
    {
        $attributes = Attributes::create(['k' => 'v']);
        $limits = new MetricLimits((new MetricLimits())->size($attributes, [1, 2]));
        $aggregator = new MetricAggregator(new Instrument(InstrumentType::Histogram, 'h', null, null, [1, 2]), $limits);

        $aggregator->record(1, $attributes);

        $this->assertTrue($limits->isFull(1));
        $this->assertFalse($limits->isFull(0));
        $data = $aggregator->collect(null, 1);
        $this->assertInstanceOf(HistogramData::class, $data);
        $this->assertSame(['k' => 'v'], $data->dataPoints[0]->attributes->toArray(), 'its own series, not the overflow');
    }

    #[Test]
    public function aHistogramSeriesCountsItsBuckets(): void
    {
        $attributes = Attributes::create(['k' => 'v']);
        $limits = new MetricLimits();
        $aggregator = new MetricAggregator(new Instrument(InstrumentType::Histogram, 'h', null, null, [1, 2, 3]), $limits);

        $aggregator->record(1, $attributes);

        $expected = MetricLimits::POINT_SIZE + 2 * $attributes->getSize() + 4 * Attributes::VALUE_SIZE;
        $this->assertFalse($limits->isFull(MetricLimits::SIZE_LIMIT - $expected));
        $this->assertTrue($limits->isFull(MetricLimits::SIZE_LIMIT - $expected + 1));
    }

    #[Test]
    public function aSeriesAlreadyHeldTakesNothingMore(): void
    {
        $limits = new MetricLimits();
        $aggregator = new MetricAggregator(new Instrument(InstrumentType::Counter, 'c'), $limits);
        $attributes = Attributes::create(['k' => 'v']);
        $aggregator->record(1, $attributes);
        $left = MetricLimits::SIZE_LIMIT - $limits->size($attributes, null);

        $aggregator->record(1, Attributes::create(['k' => 'v']));

        $this->assertFalse($limits->isFull($left));
    }

    #[Test]
    public function theBudgetCountsWhatTheSetHolds(): void
    {
        // A set of 2,000-byte texts takes its bytes: 2 MiB of budget holds fewer than 1,000 such series.
        $limits = new MetricLimits(2 * 1024 * 1024);
        $aggregator = new MetricAggregator(new Instrument(InstrumentType::Counter, 'c'), $limits);
        for ($i = 0; $i < 1500; ++$i) {
            $aggregator->record(1, Attributes::create(['k' => \str_pad((string) $i, 2000, '-')]));
        }

        $points = $this->sumPoints($aggregator);

        $overflow = \end($points);
        $this->assertSame(['otel.metric.overflow' => true], $overflow->attributes->toArray());
        $this->assertSame(1500, \array_sum(\array_map(static fn (NumberDataPoint $point): int|float => $point->value, $points)));
        $this->assertLessThan(1000, \count($points));
    }

    #[Test]
    public function theRoomOfTheOverflowPointIsPartOfTheInstrumentsSize(): void
    {
        $counter = new Instrument(InstrumentType::Counter, 'c');
        $histogram = new Instrument(InstrumentType::Histogram, 'h', 's', null, [1, 2]);
        $limits = new MetricLimits();
        $overflow = Attributes::create(['otel.metric.overflow' => true]);

        $this->assertSame($counter->getSize() + $limits->size($overflow, null), (new MetricAggregator($counter))->getSize());
        $this->assertSame($histogram->getSize() + $limits->size($overflow, [1, 2]), (new MetricAggregator($histogram))->getSize());
    }

    /** A histogram given -0.0 alone: its sum, min and max are 0.0, never written "-0". */
    #[Test]
    public function negativeZeroIsZeroInAHistogram(): void
    {
        $aggregator = new MetricAggregator(new Instrument(InstrumentType::Histogram, 'h', null, null, [1]));
        $aggregator->record(-0.0, Attributes::create());

        $data = $aggregator->collect(null, 1);

        $this->assertInstanceOf(HistogramData::class, $data);
        $point = $data->dataPoints[0];
        $this->assertSame([\INF, \INF, \INF], [\fdiv(1, $point->sum), \fdiv(1, $point->min), \fdiv(1, $point->max)]);
        $this->assertSame([1, 0], $point->bucketCounts);
    }
}
