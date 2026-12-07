<?php

declare(strict_types=1);

namespace n5s\WpObservability\Clock;

final class TestClock implements ClockInterface
{
    public function __construct(private int $now)
    {
    }

    public function now(): int
    {
        return $this->now;
    }

    public function advance(int $nanoseconds): void
    {
        $this->now += $nanoseconds;
    }
}
