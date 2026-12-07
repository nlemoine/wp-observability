<?php

declare(strict_types=1);

namespace n5s\WpObservability\Export\Otlp;

use n5s\WpObservability\Exception\TransportException;
use n5s\WpObservability\Metrics\MetricExporterInterface;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Trace\InstrumentationScope;
use n5s\WpObservability\Trace\ResourceInfo;

/**
 * Sends each batch it is given in one OTLP/JSON request through its transport, with the resource read at the send, as
 * SpanExporter and LogRecordExporter read theirs: the final step has it as wp-config.php left it. It keeps nothing: a
 * batch that did not go through, or that a receiver partly rejected, is never sent again. Its ExportReport counts it,
 * logs the first of each kind at once, and says the totals at reportDropped() when there is more to say. After the OTel
 * PHP SDK's OTLP MetricExporter, without its buffer: a collection is one body.
 */
final readonly class MetricExporter implements MetricExporterInterface
{
    private ExportReport $report;

    /** @param \Closure(): ResourceInfo $resource */
    public function __construct(
        private TransportInterface $transport,
        private MetricConverter $converter,
        private \Closure $resource,
        private InstrumentationScope $scope,
        Rescue $rescue,
    ) {

        $this->report = new ExportReport(Signal::Metrics, $rescue);
    }

    /**
     * The batch is taken into a list first: it may be a generator, read once. A batch without a data point sends
     * nothing and reads no resource. Only a TransportException is caught; anything else, the resource closure's failure
     * or the body's included, is thrown to the caller, which contains it, once the data points are counted as lost.
     */
    public function export(iterable $batch): void
    {
        $metrics = \iterator_to_array($batch, false);
        $count = 0;
        foreach ($metrics as $metric) {
            $count += \count($metric->data->dataPoints);
        }
        if ($count === 0) {
            return;
        }
        try {
            $response = $this->transport->send($this->converter->toJson($this->converter->convert(($this->resource)(), $this->scope, $metrics)), MetricConverter::CONTENT_TYPE);
        } catch (TransportException $exception) {
            $this->report->reportFailure($exception, $count);

            return;
        } catch (\Throwable $exception) {
            $this->report->drop($count);

            throw $exception;
        }
        $this->report->readResponse($response, $count);
    }

    /** One line with the totals of the process, once, when the first lines did not say everything. */
    public function reportDropped(): void
    {
        $this->report->reportDropped();
    }
}
