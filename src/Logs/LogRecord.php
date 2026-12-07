<?php

declare(strict_types=1);

namespace n5s\WpObservability\Logs;

use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\ExceptionData;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\TraceId;

/**
 * One log record, a standalone object: exportable whether or not its trace is. Its time is Unix nanoseconds, observed
 * when it happened (the converters write it as both times). The trace context is the one of the moment, a span id and
 * the sampled flag only with a trace id: a record without one stands alone, as OTLP allows. The event name is null for
 * a record the site logged, "exception" for a captured error. An empty body is legal. The scope name is the
 * instrumentation scope the record is exported under, a Monolog channel; null for the exporter's own scope, the
 * package's name and version. After the OTLP LogRecord message and the OTel PHP API's class.
 */
final readonly class LogRecord
{
    /**
     * @param ?string $scopeName never cut: counted whole in the record's size (LogRecordLimits::size())
     */
    public function __construct(
        public int $epochNanos,
        public Severity $severity,
        public string $severityText,
        public string $body,
        public Attributes $attributes,
        public ?TraceId $traceId = null,
        public ?SpanId $spanId = null,
        public bool $sampled = false,
        public ?string $eventName = null,
        public ?ExceptionData $exception = null,
        public ?string $scopeName = null,
    ) {

        if ($epochNanos < 0) {
            throw new InvalidArgumentException(\sprintf('A log record cannot happen before the epoch (%d).', $epochNanos));
        }
        if ($eventName === '') {
            throw new InvalidArgumentException('An event name is not empty: null gives the record none.');
        }
        if ($scopeName === '') {
            throw new InvalidArgumentException('A scope name is not empty: null gives the record the exporter\'s scope.');
        }
        if (!$traceId instanceof TraceId && ($spanId instanceof SpanId || $sampled)) {
            throw new InvalidArgumentException('A span id or the sampled flag needs a trace id.');
        }
    }
}
