<?php

declare(strict_types=1);

namespace n5s\WpObservability\Configuration;

/** OTEL_EXPORTER_OTLP_COMPRESSION values the package supports (the SDK also takes deflate and brotli). */
enum Compression: string
{
    case None = 'none';
    case Gzip = 'gzip';
}
