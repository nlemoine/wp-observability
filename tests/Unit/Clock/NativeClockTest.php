<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Clock;

use n5s\WpObservability\Clock\NativeClock;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class NativeClockTest extends TestCase
{
    #[Test]
    public function itReadsTheWallClockToTheMicrosecond(): void
    {
        $clock = new NativeClock();
        $before = \gettimeofday();

        $now = $clock->now();

        $after = \gettimeofday();
        $this->assertGreaterThanOrEqual($before['sec'] * 1_000_000_000 + $before['usec'] * 1000, $now);
        $this->assertLessThanOrEqual($after['sec'] * 1_000_000_000 + $after['usec'] * 1000, $now);
        $this->assertSame(0, $now % 1000, 'whole microseconds, as the system gives them');
    }

    #[Test]
    public function itReadsTheClockAgainAtEachCall(): void
    {
        $clock = new NativeClock();
        $first = $clock->now();
        \usleep(2_000);

        $this->assertGreaterThan($first + 1_000_000, $clock->now());
    }
}
