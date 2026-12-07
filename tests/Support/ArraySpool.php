<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Spool\Segment;
use n5s\WpObservability\Spool\SpoolInterface;

/**
 * The spool in memory, after cboxdk's ArraySpool: windows of $interval seconds on the given clock, as FileSpool cuts
 * them, so that the contract's tests run on both.
 */
final class ArraySpool implements SpoolInterface
{
    private const int NANOSECONDS = 1_000_000_000;

    /** @var array<string, array{Signal, int, list<string>}> signal, window start in seconds and entries, by id */
    private array $segments = [];

    private bool $isAcquired = false;

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly int $interval = 60,
    ) {
    }

    public function push(Signal $signal, string $payload): void
    {
        $now = \intdiv($this->clock->now(), self::NANOSECONDS);
        $start = $now - $now % $this->interval;
        $id = $signal->value . '-' . $start;
        $this->segments[$id] ??= [$signal, $start, []];
        $this->segments[$id][2][] = $payload;
    }

    public function acquire(): bool
    {
        if ($this->isAcquired) {
            return false;
        }
        $this->isAcquired = true;

        return true;
    }

    public function release(): void
    {
        $this->isAcquired = false;
    }

    /** @return list<Segment> */
    public function getSegments(Signal $signal): array
    {
        $now = $this->clock->now();
        $segments = [];
        foreach ($this->segments as $id => [$segmentSignal, $start, $entries]) {
            $end = ($start + $this->interval) * self::NANOSECONDS;
            if ($segmentSignal === $signal && $end <= $now) {
                $segments[] = new Segment($signal, $start * self::NANOSECONDS, $end, $entries, $id);
            }
        }
        \usort($segments, static fn (Segment $a, Segment $b): int => $a->startEpochNanos <=> $b->startEpochNanos);

        return $segments;
    }

    public function delete(Segment $segment): void
    {
        unset($this->segments[$segment->id]);
    }

    public function requeue(Segment $segment, iterable $payloads): void
    {
        if (!isset($this->segments[$segment->id])) {
            return;
        }
        $entries = [];
        foreach ($payloads as $payload) {
            $entries[] = $payload;
        }
        if ($entries === []) {
            unset($this->segments[$segment->id]);

            return;
        }
        $this->segments[$segment->id][2] = $entries;
    }
}
