<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

/**
 * WordPress's $timestart, which timer_start() sets at the start of wp-settings.php, read the one way PhaseCollector,
 * CoreCollector and DropinCollector share: anything but a positive number counts as unset. Unset at register(), the
 * package booted before wp-settings.php; set there, it is a late boot (from a plugin), which no phase chain, bootstrap
 * marker or drop-in span can follow. Reading it in register() is a documented exception to "register() stays pure",
 * as placing the bootstrap marker is. Named after the global.
 */
final readonly class Timestart
{
    /** @var \Closure(): mixed */
    private \Closure $reader;

    /** @param ?callable(): mixed $reader float seconds, as timer_start() sets them; defaults to the global */
    public function __construct(?callable $reader = null)
    {
        $this->reader = $reader === null ? static fn (): mixed => $GLOBALS['timestart'] ?? null : $reader(...);
    }

    /** Unix nanoseconds, null when unset or not a positive number. */
    public function get(): ?int
    {
        $timestart = ($this->reader)();
        if ((\is_float($timestart) || \is_int($timestart)) && $timestart > 0) {
            return (int) \round($timestart * 1e9);
        }

        return null;
    }
}
