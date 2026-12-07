<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Metrics;

use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Metrics\MetricLimits;
use n5s\WpObservability\Trace\Attributes;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MetricLimitsTest extends TestCase
{
    #[Test]
    public function theDefaultIsTheBudgetOfTheSpansAndTheRecords(): void
    {
        $limits = new MetricLimits();

        $this->assertFalse($limits->isFull(4 * 1024 * 1024));
        $this->assertTrue($limits->isFull(4 * 1024 * 1024 + 1));
    }

    #[Test]
    public function aSizeIsTakenWhileItFits(): void
    {
        $limits = new MetricLimits(100);

        $this->assertTrue($limits->consumeSize(60));
        $this->assertFalse($limits->isFull(40));
        $this->assertTrue($limits->isFull(41));
        $this->assertFalse($limits->consumeSize(41), 'one byte too many');
        $this->assertTrue($limits->consumeSize(40), 'the refusal took nothing');
        $this->assertTrue($limits->isFull(1));
        $this->assertFalse($limits->isFull(0), 'a size of 0 always fits');
        $this->assertTrue($limits->consumeSize(0));
    }

    #[Test]
    public function aResetGivesBackWhatIsNotKept(): void
    {
        $limits = new MetricLimits(100);
        $this->assertTrue($limits->consumeSize(30, isKept: true));
        $this->assertTrue($limits->consumeSize(50));
        $this->assertTrue($limits->consumeSize(20, true));
        $this->assertTrue($limits->isFull(1));

        $limits->reset();

        $this->assertFalse($limits->isFull(50));
        $this->assertTrue($limits->isFull(51), 'the kept 50 stay');
        $limits->reset();
        $this->assertTrue($limits->isFull(51), 'a second reset changes nothing');
    }

    #[Test]
    public function aRefusedKeptSizeIsNotKept(): void
    {
        $limits = new MetricLimits(10);
        $this->assertFalse($limits->consumeSize(11, true));

        $limits->reset();

        $this->assertFalse($limits->isFull(10));
    }

    #[Test]
    public function aLimitOfZeroTakesOnlyZero(): void
    {
        $limits = new MetricLimits(0);

        $this->assertTrue($limits->consumeSize(0));
        $this->assertFalse($limits->consumeSize(1));
    }

    #[Test]
    public function aNegativeLimitIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The metrics size limit must be 0 or more, -1 given.');

        new MetricLimits(-1);
    }

    #[Test]
    public function thePointSizeCountsTheAttributesAndTheBuckets(): void
    {
        $limits = new MetricLimits();
        $attributes = Attributes::create(['key' => 'value', 'n' => 1]);

        $this->assertSame(MetricLimits::POINT_SIZE, $limits->size(Attributes::create(), null));
        $this->assertSame(MetricLimits::POINT_SIZE + 2 * $attributes->getSize(), $limits->size($attributes, null));
        $this->assertSame(MetricLimits::POINT_SIZE + 2 * $attributes->getSize() + 3 * Attributes::VALUE_SIZE, $limits->size($attributes, [1, 2]));
        $this->assertSame(MetricLimits::POINT_SIZE + Attributes::VALUE_SIZE, $limits->size(Attributes::create(), []), 'an empty list is one bucket');
    }
}
