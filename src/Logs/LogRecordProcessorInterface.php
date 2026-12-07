<?php

declare(strict_types=1);

namespace n5s\WpObservability\Logs;

/**
 * Receives every record a Logger emits, sampled trace or not, and flushes at the end of the request: the log record's
 * counterpart of SpanProcessorInterface. After the OTel SDK's LogRecordProcessorInterface.
 */
interface LogRecordProcessorInterface
{
    public function onEmit(LogRecord $record): void;

    /** Called once the response has gone, before the span processors flush. */
    public function forceFlush(): void;
}
