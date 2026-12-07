<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\LogRecordProcessorInterface;

/** Keeps every record emitted and counts the flushes: RecordingProcessor's counterpart for log records. */
final class RecordingLogRecordProcessor implements LogRecordProcessorInterface
{
    /** @var list<LogRecord> */
    public array $records = [];

    public int $flushes = 0;

    public function onEmit(LogRecord $record): void
    {
        $this->records[] = $record;
    }

    public function forceFlush(): void
    {
        ++$this->flushes;
    }
}
