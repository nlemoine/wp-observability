<?php

declare(strict_types=1);

namespace n5s\WpObservability\Metrics;

/**
 * The export point of the metrics: receives what a Meter::collect() returned. After the OTel PHP SDK's
 * MetricExporterInterface, without its bool result, shutdown() and forceFlush(): nothing reads them here.
 *
 * - The batch holds delta points, each covering what was recorded since the previous collection: once at the end of a
 *   request, possibly several times in a long process.
 * - The batch is immutable data and belongs to the caller: an implementation may keep it, encode it, add it to
 *   something or send it, and must not expect to be given the same points again.
 * - A delivery that failed is no throw: the implementation tells its own failure (the package's through Rescue). A
 *   throw is contained by the caller and costs the other exporters nothing.
 * - Nothing here says HTTP, the resource, or when the data leaves the host.
 */
interface MetricExporterInterface
{
    /**
     * @param iterable<Data\Metric> $batch
     */
    public function export(iterable $batch): void;
}
