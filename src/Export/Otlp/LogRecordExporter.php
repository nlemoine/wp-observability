<?php

declare(strict_types=1);

namespace n5s\WpObservability\Export\Otlp;

use n5s\WpObservability\Exception\TransportException;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\LogRecordProcessorInterface;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\InstrumentationScope;
use n5s\WpObservability\Trace\ResourceInfo;

/**
 * Buffers the request's log records and exports them at forceFlush(), in batches of at most $maxExportBatchSize records
 * (OTEL_BLRP_MAX_EXPORT_BATCH_SIZE), one OTLP/JSON request each, sent one after the other. Every record is kept,
 * whatever the trace's sampling decision: a logger does not sample (OpenTelemetry's trace_based is off by default). The
 * resource and the request's attributes are read once per flush: in the final step wp-config.php has defined what it
 * defines and the root has its final name, while a flush a WP-CLI run makes before the end (LogRecordLimits) gives its
 * records the name the root has then. The request's attributes go on every record, under the record's own, but for
 * HTTP_REQUEST_KEYS, which a record with an http.request.method of its own gets none of. A
 * batch that did not go through, or that a receiver partly rejected, is never sent again: its ExportReport counts it,
 * logs the first of each kind at once, and says the totals at reportDropped() when there is more to say. After the
 * OTel SDK's LogRecordExporterInterface, beside SpanExporter.
 */
final class LogRecordExporter implements LogRecordProcessorInterface
{
    /**
     * The request's HTTP attributes, which go on a record as a group or not at all: a record that has an
     * http.request.method of its own (the outgoing call of an http record, the dispatch of a rest record) describes
     * another HTTP operation, and the request's method, path and route beside it would be taken for its own.
     */
    public const array HTTP_REQUEST_KEYS = ['http.request.method' => true, 'url.path' => true, 'http.route' => true];

    /** @var list<LogRecord> */
    private array $buffer = [];

    private readonly ExportReport $report;

    /**
     * @param \Closure(): ResourceInfo $resource
     * @param ?\Closure(): Attributes $requestAttributes
     */
    public function __construct(
        private readonly TransportInterface $transport,
        private readonly LogsConverter $converter,
        private readonly \Closure $resource,
        private readonly InstrumentationScope $scope,
        private readonly int $maxExportBatchSize,
        Rescue $rescue,
        private readonly ?\Closure $requestAttributes = null,
    ) {

        $this->report = new ExportReport(Signal::Logs, $rescue, $maxExportBatchSize);
    }

    public function onEmit(LogRecord $record): void
    {
        $this->buffer[] = $record;
    }

    /**
     * The buffer is taken before anything else: a record emitted during a send waits for the next flush, and a failed
     * flush never sends the same records twice. Only a TransportException is caught, batch by batch; after one that
     * isRetryable(), the rest of the flush is not attempted. Anything else, a closure's failure included, is thrown to
     * the caller, which contains it, once the records no send carried are counted as lost.
     */
    public function forceFlush(): void
    {
        if ($this->buffer === []) {
            return;
        }
        $records = $this->buffer;
        $this->buffer = [];
        $count = \count($records);
        // The records a send carried or counted: those after them are lost to a throwable that is no TransportException.
        $settled = 0;
        try {
            $resource = ($this->resource)();
            $attributes = $this->requestAttributes instanceof \Closure ? ($this->requestAttributes)() : null;
            $offset = 0;
            while ($offset < $count) {
                // No sum of the batch size: it may be PHP_INT_MAX.
                $end = $offset + \min($this->maxExportBatchSize, $count - $offset);
                $batch = [];
                for (; $offset < $end; ++$offset) {
                    $batch[] = $records[$offset];
                    // Let go of a record once it is in its batch, and of the batch once it is sent: one batch in memory.
                    unset($records[$offset]);
                }
                // Copied onto this batch's records only.
                $batch = $this->withAttributes($batch, $attributes);
                try {
                    $response = $this->transport->send($this->converter->serialize($resource, $this->scope, $batch), LogsConverter::CONTENT_TYPE);
                } catch (TransportException $exception) {
                    $this->report->reportFailure($exception, \count($batch), $exception->isRetryable() ? $count - $end : 0);
                    if ($exception->isRetryable()) {
                        return;
                    }
                    $settled = $end;

                    continue;
                }
                $settled = $end;
                $this->report->readResponse($response, \count($batch));
            }
        } catch (\Throwable $exception) {
            $this->report->drop($count - $settled);

            throw $exception;
        }
    }

    /** One line with the totals of the process, once, when the first lines did not say everything. */
    public function reportDropped(): void
    {
        $this->report->reportDropped();
    }

    /**
     * @param list<LogRecord> $records
     * @param ?Attributes     $attributes the request's, null without the closure
     * @return list<LogRecord>
     */
    private function withAttributes(array $records, ?Attributes $attributes): array
    {
        if (!$attributes instanceof Attributes) {
            return $records;
        }
        $withoutHttp = Attributes::create(\array_diff_key($attributes->toArray(), self::HTTP_REQUEST_KEYS));

        return \array_map(static fn (LogRecord $record): LogRecord => new LogRecord(
            $record->epochNanos,
            $record->severity,
            $record->severityText,
            $record->body,
            ($record->attributes->has('http.request.method') ? $withoutHttp : $attributes)->merge($record->attributes),
            $record->traceId,
            $record->spanId,
            $record->sampled,
            $record->eventName,
            $record->exception,
            $record->scopeName,
        ), $records);
    }
}
