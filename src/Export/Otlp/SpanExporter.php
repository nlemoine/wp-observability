<?php

declare(strict_types=1);

namespace n5s\WpObservability\Export\Otlp;

use n5s\WpObservability\Exception\TransportException;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Trace\InstrumentationScope;
use n5s\WpObservability\Trace\ResourceInfo;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanProcessorInterface;

/**
 * Buffers the request's spans and exports them at forceFlush(), only when the request is sampled: in batches of at most
 * $maxExportBatchSize spans (OTEL_BSP_MAX_EXPORT_BATCH_SIZE), one OTLP/JSON request each, sent one after the other. Not
 * sampled means nothing is buffered and nothing leaves the host; the trace id still exists for correlation. The
 * resource is read at the flush, as LogRecordExporter reads it: wp-config.php may define WP_ENVIRONMENT_TYPE after the
 * boot. A batch that did not go through, or that a receiver partly rejected, is never sent again: its ExportReport
 * counts it, logs the first of each kind at once, and says the totals at reportDropped() when there is more to say.
 */
final class SpanExporter implements SpanProcessorInterface
{
    /** @var list<SpanData> */
    private array $buffer = [];

    private readonly ExportReport $report;

    /** @param \Closure(): ResourceInfo $resource */
    public function __construct(
        private readonly TransportInterface $transport,
        private readonly SpanConverter $converter,
        private readonly \Closure $resource,
        private readonly InstrumentationScope $scope,
        private readonly bool $sampled,
        private readonly int $maxExportBatchSize,
        Rescue $rescue,
    ) {

        $this->report = new ExportReport(Signal::Traces, $rescue, $maxExportBatchSize);
    }

    public function onEnd(SpanData $span): void
    {
        if (!$this->sampled) {
            return;
        }
        $this->buffer[] = $span;
    }

    /**
     * The buffer is taken before anything else: a span ended during a send waits for the next flush, and a failed
     * flush never sends the same spans twice. Only a TransportException is caught, batch by batch; after one that
     * isRetryable(), the rest of the flush is not attempted. Anything else is thrown to the caller, which contains it,
     * once the spans no send carried are counted as lost.
     */
    public function forceFlush(): void
    {
        if ($this->buffer === []) {
            return;
        }
        $spans = $this->buffer;
        $this->buffer = [];
        $count = \count($spans);
        // The spans a send carried or counted: those after them are lost to a throwable that is no TransportException.
        $settled = 0;
        try {
            $resource = ($this->resource)();
            $offset = 0;
            while ($offset < $count) {
                // No sum of the batch size: it may be PHP_INT_MAX.
                $end = $offset + \min($this->maxExportBatchSize, $count - $offset);
                $batch = [];
                for (; $offset < $end; ++$offset) {
                    $batch[] = $spans[$offset];
                    // Let go of a span once it is in its batch, and of the batch once it is sent: one batch in memory.
                    unset($spans[$offset]);
                }
                try {
                    $response = $this->transport->send($this->converter->serialize($resource, $this->scope, $batch), SpanConverter::CONTENT_TYPE);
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
}
