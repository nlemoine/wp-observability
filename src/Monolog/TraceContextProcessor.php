<?php

declare(strict_types=1);

namespace n5s\WpObservability\Monolog;

use Monolog\LogRecord;
use n5s\WpObservability\Observability;
use n5s\WpObservability\Trace\SpanContext;

/**
 * A Monolog processor that writes the trace context of the moment into a record's extra: trace_id (32 hex digits),
 * span_id (16) and trace_flags (01 sampled, 00 not), the names of the OpenTelemetry specification for logs outside
 * OTLP. It reads Observability::get() at each record, so a processor pushed before the boot works after it; an
 * Observability given here replaces the accessor. Nothing is added without a span context (before a boot, on a disabled
 * site), and an extra the record already had is kept. It implements no Monolog interface: a processor is a callable in
 * Monolog 2 and 3, so loading this class loads nothing of Monolog. After Traceway's TraceContextProcessor.
 */
final readonly class TraceContextProcessor
{
    public function __construct(private ?Observability $observability = null)
    {
    }

    /**
     * A Monolog 2 record is an array, a Monolog 3 one a LogRecord whose array access writes extra, so one write serves
     * both, and the record given is the record returned, of the same type. Monolog 2.4+ declares LogRecord as an
     * ArrayAccess interface for that union.
     *
     * @param array<mixed>|LogRecord $record
     * @return array<mixed>|LogRecord
     */
    public function __invoke(array|LogRecord $record): array|LogRecord
    {
        $context = ($this->observability ?? Observability::get())->getSpanContext();
        if (!$context instanceof SpanContext) {
            return $record;
        }
        $extra = $record['extra'] ?? [];
        $record['extra'] = [
            ...\is_array($extra) ? $extra : [],
            'trace_id' => $context->traceId->toString(),
            'span_id' => $context->spanId->toString(),
            'trace_flags' => $context->sampled ? '01' : '00',
        ];

        return $record;
    }
}
