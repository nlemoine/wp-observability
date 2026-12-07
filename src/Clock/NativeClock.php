<?php

declare(strict_types=1);

namespace n5s\WpObservability\Clock;

/**
 * The wall clock, read at each call, after Symfony Clock's NativeClock (SystemClock is its MonotonicClock). For times
 * compared between processes, which a clock calibrated once per process cannot give: a correction of the system's
 * time reaches every process at once here. Not for durations: the wall clock may step backwards.
 */
final readonly class NativeClock implements ClockInterface
{
    public function now(): int
    {
        // Two integers, so no float rounds the nanoseconds of a time in the 2020s.
        ['sec' => $seconds, 'usec' => $microseconds] = \gettimeofday();

        return $seconds * 1_000_000_000 + $microseconds * 1000;
    }
}
