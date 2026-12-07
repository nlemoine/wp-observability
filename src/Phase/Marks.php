<?php

declare(strict_types=1);

namespace n5s\WpObservability\Phase;

/**
 * Recorded mark timestamps for one request. The first value wins; listeners fire once, in
 * registration order, when their mark is first recorded. Register listeners before recording:
 * a listener added after its mark was recorded never fires. Listeners are isolated like
 * Tracer::dispatch() isolates processors: all of them run, the first failure is rethrown after
 * the loop, and the mark stays recorded.
 */
final class Marks
{
    /** @var array<string, int> */
    private array $times = [];

    /** @var array<string, list<callable(int): void>> */
    private array $listeners = [];

    /** @return bool true when the mark was newly recorded */
    public function record(string $name, int $epochNanos): bool
    {
        if (isset($this->times[$name])) {
            return false;
        }
        $this->times[$name] = $epochNanos;
        $failure = null;
        foreach ($this->listeners[$name] ?? [] as $listener) {
            try {
                $listener($epochNanos);
            } catch (\Throwable $throwable) {
                $failure ??= $throwable;
            }
        }
        if ($failure instanceof \Throwable) {
            throw $failure;
        }

        return true;
    }

    public function get(string $name): ?int
    {
        return $this->times[$name] ?? null;
    }

    /** @param callable(int): void $listener receives the mark's timestamp */
    public function addListener(string $name, callable $listener): void
    {
        $this->listeners[$name][] = $listener;
    }
}
