<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Clock;

use n5s\WpObservability\Clock\SystemClock;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SystemClockTest extends TestCase
{
    #[Test]
    public function itStaysCloseToTheWallClock(): void
    {
        $clock = new SystemClock();
        $wall = (int) \round(\microtime(true) * 1e9);

        // 50 ms: a busy CI runner can pause the process between the two reads.
        $this->assertEqualsWithDelta($wall, $clock->now(), 50_000_000);
    }

    #[Test]
    public function itIsMonotonic(): void
    {
        $clock = new SystemClock();
        $first = $clock->now();
        \usleep(1_000);

        $this->assertGreaterThan($first, $clock->now());
    }
}
