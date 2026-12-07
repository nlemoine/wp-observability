<?php

declare(strict_types=1);

namespace n5s\WpObservability\Metrics;

/** The kinds of instrument the meter creates. After the OTel PHP SDK's InstrumentType, its synchronous sums and histograms. */
enum InstrumentType
{
    case Counter;
    case Histogram;
}
