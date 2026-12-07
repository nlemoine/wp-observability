<?php

declare(strict_types=1);

namespace n5s\WpObservability\Clock;

/**
 * Current time as Unix nanoseconds, the OTLP unit. Swap point for Time\Clock when it lands.
 */
interface ClockInterface
{
    public function now(): int;
}
