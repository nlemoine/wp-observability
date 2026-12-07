<?php

/**
 * Child process of BootstrapHeadersTest, run by php-cgi, which writes the response headers to stdout (the CLI drops
 * them). Boots the way wp-config.php does, through fromEnvironment(): the default environment reader and PHP's own
 * headers_sent() and header(). WPOBS_AUTOLOAD is the Composer autoloader; WPOBS_OUTPUT_FIRST=1 starts the output before
 * the boot, as a plugin echoing too early would. Prints the trace id and the root span id as one JSON line.
 */

declare(strict_types=1);

use n5s\WpObservability\Bootstrap;

require (string) \getenv('WPOBS_AUTOLOAD');

if (\getenv('WPOBS_OUTPUT_FIRST') === '1') {
    echo "output before the boot\n";
}

$tracer = Bootstrap::fromEnvironment()->boot();

echo \json_encode([
    'trace_id' => $tracer?->getTraceId()->toString(),
    'span_id' => $tracer?->getRootSpan()->getSpanId()->toString(),
]), "\n";
