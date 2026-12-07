<?php

declare(strict_types=1);

namespace n5s\WpObservability\Spool;

use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Export\Otlp\Signal;

/**
 * The entries of one signal written during one window of time, as a store hands them out once the window is over (the
 * word of Kafka's log segments). Its entries are read when they are iterated, and may be iterated again; its id names it
 * for its own store only.
 */
final readonly class Segment
{
    /**
     * @param int              $startEpochNanos the window's start, Unix nanoseconds
     * @param int              $epochNanos      the window's end, Unix nanoseconds
     * @param iterable<string> $entries         one serialized OTLP request each, in the order they were written
     */
    public function __construct(
        public Signal $signal,
        public int $startEpochNanos,
        public int $epochNanos,
        public iterable $entries,
        public string $id,
    ) {

        if ($startEpochNanos >= $epochNanos) {
            throw new InvalidArgumentException(\sprintf('A segment\'s window must end after it starts, %d to %d given.', $startEpochNanos, $epochNanos));
        }
    }
}
