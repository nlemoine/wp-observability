<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Metrics;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Metrics\Counter;
use n5s\WpObservability\Metrics\Data\NumberDataPoint;
use n5s\WpObservability\Metrics\Data\Sum;
use n5s\WpObservability\Metrics\Data\Temporality;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\Trace\Attributes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CounterTest extends TestCase
{
    private Meter $meter;

    private Counter $counter;

    protected function setUp(): void
    {
        $this->meter = new Meter(new TestClock(1));
        $this->counter = $this->meter->createCounter('c');
    }

    private function sum(): Sum
    {
        $metrics = $this->meter->collect();
        $this->assertCount(1, $metrics);
        $this->assertInstanceOf(Sum::class, $metrics[0]->data);

        return $metrics[0]->data;
    }

    /** @return list<int|float> */
    private function values(): array
    {
        return \array_map(static fn (NumberDataPoint $point): int|float => $point->value, $this->sum()->dataPoints);
    }

    #[Test]
    public function amountsAddUpPerSeries(): void
    {
        $this->counter->add(2, Attributes::create(['wp.context' => 'front']));
        $this->counter->add(3, Attributes::create(['wp.context' => 'admin']));
        $this->counter->add(5, Attributes::create(['wp.context' => 'front']));

        $this->assertSame([7, 3], $this->values());
    }

    #[Test]
    public function aSumOfIntegersIsAnInteger(): void
    {
        $this->counter->add(1);
        $this->counter->add(2);

        $this->assertSame([3], $this->values());
    }

    #[Test]
    public function oneFloatAmountMakesTheSumAFloat(): void
    {
        $this->counter->add(1);
        $this->counter->add(0.5);
        $this->counter->add(1);

        $this->assertSame([2.5], $this->values());
    }

    #[Test]
    public function aWholeFloatKeepsTheSumAFloat(): void
    {
        $this->counter->add(1.0);

        $this->assertSame([1.0], $this->values());
    }

    #[Test]
    public function anIntegerSumPastPhpIntMaxIsAFloat(): void
    {
        $this->counter->add(\PHP_INT_MAX);
        $this->counter->add(1);

        $this->assertSame([(float) \PHP_INT_MAX + 1], $this->values());
    }

    #[Test]
    public function zeroIsRecordedAsAPointOfValueZero(): void
    {
        // The model's rule: the processor is what leaves zeros out.
        $this->counter->add(0);

        $this->assertSame([0], $this->values());
    }

    /** @return iterable<string, array{int|float}> */
    public static function refused(): iterable
    {
        yield 'negative' => [-1];
        yield 'NAN' => [\NAN];
        yield 'INF' => [\INF];
    }

    #[Test]
    #[DataProvider('refused')]
    public function aRefusedAmountRecordsNothing(int|float $amount): void
    {
        try {
            $this->counter->add($amount, Attributes::create(['k' => 'v']));
            $this->fail('the amount was taken');
        } catch (InvalidArgumentException) {
        }

        $this->assertSame([], $this->meter->collect());
    }

    #[Test]
    public function aRefusedAmountLeavesTheSeriesAsItWas(): void
    {
        $this->counter->add(1);
        try {
            $this->counter->add(-1);
        } catch (InvalidArgumentException) {
        }

        $this->assertSame([1], $this->values());
    }

    #[Test]
    public function nullAttributesAreTheEmptySet(): void
    {
        $this->counter->add(1);
        $this->counter->add(1, Attributes::create());

        $points = $this->sum()->dataPoints;

        $this->assertCount(1, $points);
        $this->assertSame([], $points[0]->attributes->toArray());
    }

    #[Test]
    public function aSumIsDeltaAndMonotonic(): void
    {
        $this->counter->add(1);

        $sum = $this->sum();

        $this->assertSame(Temporality::Delta, $sum->temporality);
        $this->assertTrue($sum->monotonic);
    }
}
