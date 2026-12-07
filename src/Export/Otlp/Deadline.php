<?php

declare(strict_types=1);

namespace n5s\WpObservability\Export\Otlp;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Exception\LogicException;

/**
 * The instant the final step began its exports, and what is left of a timeout counted from it. One per boot, shared by
 * the transports of every signal: each signal's timeout counts from the same instant, so that one budget bounds every
 * send of the final step. A transport whose deadline has not started counts from the start of its own send().
 */
final class Deadline
{
    private ?int $start = null;

    public function __construct(private readonly ClockInterface $clock)
    {
    }

    /** Marks the start on the clock; a second call keeps the first instant. */
    public function start(): void
    {
        $this->start ??= $this->clock->now();
    }

    public function hasStarted(): bool
    {
        return $this->start !== null;
    }

    /**
     * @param int $timeout nanoseconds, counted from the start
     *
     * @return int the nanoseconds left of it, 0 once it is spent
     */
    public function getRemaining(int $timeout): int
    {
        if ($this->start === null) {
            throw new LogicException('Call Deadline::start() before getRemaining().');
        }

        return \max(0, $timeout - ($this->clock->now() - $this->start));
    }
}
