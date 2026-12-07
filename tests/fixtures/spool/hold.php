<?php

declare(strict_types=1);

/**
 * A writer of FileSpoolTest's child processes that holds a window's lock past the window's end: it pushes <payload>
 * into the traces file of the window holding the Unix time <time> in the spool at <directory>, whose file exists
 * already, so its clock is read twice, for the window, then under the file's lock. At that second read it prints
 * "locked", sleeps <milliseconds> while it holds the lock, and says the window is not over: the entry is then
 * appended to that window, after a drain in another process may have taken it.
 *
 * php hold.php <directory> <time> <payload> <milliseconds>
 */

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Spool\FileSpool;

require \dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $directory, $time, $payload, $milliseconds] = $argv;
$clock = new class ((int) $time * 1_000_000_000, (int) $milliseconds) implements ClockInterface {
    private int $reads = 0;

    public function __construct(private readonly int $now, private readonly int $milliseconds)
    {
    }

    public function now(): int
    {
        if (++$this->reads === 2) {
            echo "locked\n";
            \usleep($this->milliseconds * 1000);
        }

        return $this->now;
    }
};
(new FileSpool($directory, clock: $clock))->push(Signal::Traces, $payload);
