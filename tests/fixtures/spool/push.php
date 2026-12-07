<?php

declare(strict_types=1);

/**
 * A writer of FileSpoolTest's child processes: pushes <count> traces entries of <min> to <max> bytes into the spool at
 * <directory>, starting at the Unix time <start> so that every writer starts together. Each entry is a JSON object
 * naming its writer and its rank, with a padding and the padding's CRC, so that a damaged line shows.
 *
 * php push.php <directory> <writer> <count> <min> <max> <start>
 */

use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Spool\FileSpool;

require \dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $directory, $writer, $count, $min, $max, $start] = $argv;
$spool = new FileSpool($directory);
\mt_srand((int) $writer);
while (\microtime(true) < (float) $start) {
    \usleep(100);
}
for ($rank = 0; $rank < (int) $count; ++$rank) {
    $padding = \str_repeat(\chr(97 + ($rank % 26)), \mt_rand((int) $min, (int) $max));
    $spool->push(Signal::Traces, (string) \json_encode(['writer' => (int) $writer, 'rank' => $rank, 'crc' => \hash('crc32b', $padding), 'padding' => $padding]));
}
