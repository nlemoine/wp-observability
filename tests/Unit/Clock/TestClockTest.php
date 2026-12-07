<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Clock;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Clock\TestClock;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TestClockTest extends TestCase
{
    #[Test]
    public function itReturnsTheTimeItWasGiven(): void
    {
        $clock = new TestClock(1_700_000_000_000_000_000);

        $this->assertInstanceOf(ClockInterface::class, $clock);
        $this->assertSame(1_700_000_000_000_000_000, $clock->now());
    }

    #[Test]
    public function itAdvancesByNanoseconds(): void
    {
        $clock = new TestClock(1_000);
        $clock->advance(500);

        $this->assertSame(1_500, $clock->now());
    }
}
