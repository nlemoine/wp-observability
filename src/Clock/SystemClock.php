<?php

declare(strict_types=1);

namespace n5s\WpObservability\Clock;

/**
 * Monotonic clock calibrated once on the wall clock, so durations inside a request
 * are immune to wall-clock corrections.
 */
final readonly class SystemClock implements ClockInterface
{
    private int $offset;

    public function __construct()
    {
        $this->offset = (int) \round(\microtime(true) * 1e9) - \hrtime(true);
    }

    public function now(): int
    {
        return \hrtime(true) + $this->offset;
    }
}
