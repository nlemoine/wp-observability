<?php

/**
 * Child process of SqlCollectorTest::theDefaultReaderAsksMysqli(): mysqli keeps the last connection error for the
 * process, so the refused connection the default reader reads is made here, where no later test runs. No WordPress:
 * under the Mantle bootstrap a child of PHPUnit's own would load it again, and its deprecations on stderr would fail
 * the test. Prints one JSON line: the db channel's records, each as its error.type and body.
 *
 * Argument: the Composer autoloader.
 */

declare(strict_types=1);

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\SqlCollector;
use n5s\WpObservability\Logs\ChannelLogger;
use n5s\WpObservability\Logs\Logger;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Tests\Support\RecordingLogRecordProcessor;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;

require $argv[1];

$clock = new TestClock(10_000_000_000);
$tracer = new Tracer($clock, TraceId::generate(), true);
$tracer->startSpan('GET', SpanKind::Server, 9_000_000_000);
$logger = new Logger();
$processor = new RecordingLogRecordProcessor();
$logger->addLogRecordProcessor($processor);
$channels = new ChannelLogger(new Rescue(), $clock, $logger, $tracer);
$collector = new SqlCollector(new RecordingHooks(), $clock, null, new BacktraceFactory(), logger: $channels);
$collector->register($tracer);

// A connection refused at once, as wpdb makes it: nothing listens on port 1.
mysqli_report(MYSQLI_REPORT_OFF);
$handle = mysqli_init();
if (!$handle instanceof mysqli) {
    fwrite(STDERR, 'mysqli_init() failed');
    exit(1);
}
// The warning of a refused connection: its number is what is read, not the warning.
set_error_handler(static fn (): bool => true);
try {
    mysqli_real_connect($handle, '127.0.0.1', 'user', 'password', null, 1);
} finally {
    restore_error_handler();
}

$collector->end();
$channels->end();

echo json_encode(array_map(
    static fn ($record): array => [$record->attributes->get('error.type'), $record->body],
    $processor->records,
), JSON_THROW_ON_ERROR), "\n";
