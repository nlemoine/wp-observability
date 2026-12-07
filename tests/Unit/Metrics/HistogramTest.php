<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Metrics;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Metrics\Data\Histogram as HistogramData;
use n5s\WpObservability\Metrics\Data\HistogramDataPoint;
use n5s\WpObservability\Metrics\Data\Temporality;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\Trace\Attributes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class HistogramTest extends TestCase
{
    private const array BOUNDARIES = [0.005, 0.01, 0.025, 0.05, 0.075, 0.1, 0.25, 0.5, 0.75, 1, 2.5, 5, 7.5, 10];

    /** @param list<int|float> $boundaries */
    private function histogram(array $boundaries, int|float ...$amounts): HistogramData
    {
        $meter = new Meter(new TestClock(1));
        $histogram = $meter->createHistogram('h', $boundaries, 's');
        foreach ($amounts as $amount) {
            $histogram->record($amount);
        }
        $metrics = $meter->collect();
        $this->assertCount(1, $metrics);
        $this->assertInstanceOf(HistogramData::class, $metrics[0]->data);

        return $metrics[0]->data;
    }

    private function point(int|float ...$amounts): HistogramDataPoint
    {
        $data = $this->histogram(self::BOUNDARIES, ...$amounts);
        $this->assertCount(1, $data->dataPoints);

        return $data->dataPoints[0];
    }

    /** @return iterable<string, array{int|float, int}> */
    public static function buckets(): iterable
    {
        yield 'zero' => [0, 0];
        yield 'below the first boundary' => [0.001, 0];
        yield 'on the first boundary' => [0.005, 0];
        yield 'just above the first boundary' => [0.0050001, 1];
        yield 'between two' => [0.183, 6];
        yield 'on a boundary in the middle' => [0.25, 6];
        yield 'on an integer boundary, as an integer' => [1, 9];
        yield 'on an integer boundary, as a float' => [1.0, 9];
        yield 'on the last boundary' => [10, 13];
        yield 'above the last boundary: the overflow bucket' => [10.000001, 14];
        yield 'far above' => [\PHP_FLOAT_MAX, 14];
    }

    #[Test]
    #[DataProvider('buckets')]
    public function aValueGoesIntoTheFirstBucketWhoseBoundaryIsNotBelowIt(int|float $amount, int $bucket): void
    {
        $expected = \array_fill(0, 15, 0);
        $expected[$bucket] = 1;

        $point = $this->point($amount);

        $this->assertSame($expected, $point->bucketCounts);
    }

    #[Test]
    public function withAnEmptyListOfBoundariesEveryValueIsInTheOneBucket(): void
    {
        $data = $this->histogram([], 0, 3, 0.5);

        $this->assertSame([3], $data->dataPoints[0]->bucketCounts);
        $this->assertSame([], $data->dataPoints[0]->explicitBounds);
    }

    #[Test]
    public function aSingleBoundaryMakesTwoBuckets(): void
    {
        $this->assertSame([2, 1], $this->histogram([1], 1, 0, 2)->dataPoints[0]->bucketCounts);
    }

    #[Test]
    public function countSumMinimumAndMaximumOverSeveralValues(): void
    {
        $point = $this->point(0.5, 0.25, 4.0, 0.25);

        // In a list, so the type is compared too: a float equal to an int would not do.
        $this->assertSame([4, 5.0, 0.25, 4.0], [$point->count, $point->sum, $point->min, $point->max]);
        $this->assertSame([0, 0, 0, 0, 0, 0, 2, 1, 0, 0, 0, 1, 0, 0, 0], $point->bucketCounts);
        $this->assertSame(4, \array_sum($point->bucketCounts));
    }

    #[Test]
    public function theExtremesAreTheValuesRecordedInTheirType(): void
    {
        $point = $this->point(3, 0.5, 7);

        $this->assertSame([0.5, 7, 10.5], [$point->min, $point->max, $point->sum]);
    }

    #[Test]
    public function aSingleValueIsItsOwnMinimumMaximumAndSum(): void
    {
        $point = $this->point(0.183);

        $this->assertSame([1, 0.183, 0.183, 0.183], [$point->count, $point->sum, $point->min, $point->max]);
    }

    #[Test]
    public function theCountsAreOneLongerThanTheBoundariesWhichThePointCarriesAsGiven(): void
    {
        $point = $this->point(1);

        $this->assertCount(15, $point->bucketCounts);
        $this->assertSame(self::BOUNDARIES, $point->explicitBounds);
    }

    #[Test]
    public function aSumOfIntegerValuesIsAnInteger(): void
    {
        $this->assertSame(6, $this->point(1, 2, 3)->sum);
    }

    #[Test]
    public function aSumOfMixedValuesIsAFloat(): void
    {
        $this->assertSame([3.5], [$this->point(1, 2.5)->sum]);
    }

    #[Test]
    public function eachSeriesHasItsOwnPoint(): void
    {
        $meter = new Meter(new TestClock(1));
        $histogram = $meter->createHistogram('h', [1]);
        $histogram->record(0.5, Attributes::create(['k' => 'a']));
        $histogram->record(5, Attributes::create(['k' => 'b']));
        $histogram->record(2, Attributes::create(['k' => 'a']));

        $data = $meter->collect()[0]->data;

        $this->assertInstanceOf(HistogramData::class, $data);
        $this->assertSame([[2, 2.5, 0.5, 2, [1, 1]], [1, 5, 5, 5, [0, 1]]], \array_map(
            static fn (HistogramDataPoint $point): array => [$point->count, $point->sum, $point->min, $point->max, $point->bucketCounts],
            $data->dataPoints,
        ));
    }

    /** @return iterable<string, array{int|float}> */
    public static function refused(): iterable
    {
        yield 'negative' => [-0.001];
        yield 'NAN' => [\NAN];
        yield 'INF' => [\INF];
        yield '-INF' => [-\INF];
    }

    #[Test]
    #[DataProvider('refused')]
    public function aRefusedAmountRecordsNothing(int|float $amount): void
    {
        $meter = new Meter(new TestClock(1));
        $histogram = $meter->createHistogram('h', [1]);
        try {
            $histogram->record($amount);
            $this->fail('the amount was taken');
        } catch (InvalidArgumentException) {
        }

        $this->assertSame([], $meter->collect());
    }

    #[Test]
    public function aHistogramIsDelta(): void
    {
        $this->assertSame(Temporality::Delta, $this->histogram([1], 1)->temporality);
    }
}
