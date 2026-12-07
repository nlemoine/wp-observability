<?php

declare(strict_types=1);

/**
 * A process of FileSpoolTest run with open_basedir, where the spool at <directory> is out of reach: it calls push(),
 * acquire() and getSegments() and prints one JSON line per call, what it returned or threw, and the PHP warnings that
 * reached the process's own error handler.
 *
 * php -d open_basedir=<allowed> basedir.php <directory>
 */

use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Spool\FileSpool;

require \dirname(__DIR__, 3) . '/vendor/autoload.php';

$warnings = [];
\set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
    $warnings[] = $message;

    return true;
});
$spool = new FileSpool($argv[1]);
$calls = [
    'push' => static fn (): mixed => $spool->push(Signal::Traces, '{}'),
    'acquire' => static fn (): mixed => $spool->acquire(),
    'getSegments' => static fn (): mixed => $spool->getSegments(Signal::Traces),
];
foreach ($calls as $name => $call) {
    try {
        $result = ['returned' => $call()];
    } catch (\Throwable $exception) {
        $result = ['threw' => $exception::class, 'message' => $exception->getMessage()];
    }
    echo \json_encode(['call' => $name, ...$result, 'warnings' => $warnings], \JSON_UNESCAPED_SLASHES), "\n";
    $warnings = [];
}
