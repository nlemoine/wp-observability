<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

use n5s\WpObservability\Metrics\Data\Metric;
use n5s\WpObservability\Metrics\MetricExporterInterface;

/** Keeps every batch it is given, each as a list in the order given: RecordingProcessor's counterpart for metrics. */
final class RecordingMetricExporter implements MetricExporterInterface
{
    /** @var list<list<Metric>> */
    public array $batches = [];

    public function export(iterable $batch): void
    {
        $this->batches[] = \iterator_to_array($batch, false);
    }
}
