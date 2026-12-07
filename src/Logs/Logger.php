<?php

declare(strict_types=1);

namespace n5s\WpObservability\Logs;

/**
 * Per-request emitter of log records, one per boot whatever the trace's sampling decision: hands each record to every
 * processor added so far, in order. A record flushes nothing: forceFlush() is asked for, by LogRecordLimits when a
 * WP-CLI run fills a batch; ShutdownHandler::handleShutdown() flushes the processors itself, each in its own Rescue,
 * before the tracer's. One instance per PHP request, built by the bootstrap; never static. After the OTel SDK's Logger,
 * LoggerProviderBuilder::addLogRecordProcessor() and LoggerProvider::forceFlush().
 */
final class Logger
{
    /** @var list<LogRecordProcessorInterface> */
    private array $processors = [];

    /** Every processor receives the record, even after one threw; the first failure is rethrown after the last, as Tracer does. */
    public function emit(LogRecord $record): void
    {
        $failure = null;
        foreach ($this->processors as $processor) {
            try {
                $processor->onEmit($record);
            } catch (\Throwable $throwable) {
                $failure ??= $throwable;
            }
        }
        if ($failure instanceof \Throwable) {
            throw $failure;
        }
    }

    /**
     * Flushes every processor added so far, in order, even after one threw; the first failure is rethrown after the
     * last, as emit() does. The list is the one of the call's start: a processor added meanwhile waits for the next
     * call, and a call made from inside a processor's flush goes through the whole list again.
     */
    public function forceFlush(): void
    {
        $failure = null;
        foreach ($this->processors as $processor) {
            try {
                $processor->forceFlush();
            } catch (\Throwable $throwable) {
                $failure ??= $throwable;
            }
        }
        if ($failure instanceof \Throwable) {
            throw $failure;
        }
    }

    public function addLogRecordProcessor(LogRecordProcessorInterface $processor): void
    {
        $this->processors[] = $processor;
    }

    /** @return list<LogRecordProcessorInterface> every processor added so far, in order of addition */
    public function getLogRecordProcessors(): array
    {
        return $this->processors;
    }
}
