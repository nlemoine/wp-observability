<?php

declare(strict_types=1);

namespace n5s\WpObservability\Metrics\Data;

/**
 * What a data point's window is: delta, what happened since the previous point; cumulative, the running total since a
 * fixed start. The values are OTLP's AggregationTemporality integers, as SpanKind's are the protobuf's.
 */
enum Temporality: int
{
    case Delta = 1;
    case Cumulative = 2;
}
