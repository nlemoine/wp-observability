<?php

declare(strict_types=1);

namespace n5s\WpObservability\Trace;

use n5s\WpObservability\Exception\InvalidArgumentException;
use Time\Duration;

/**
 * A finished span, the only shape consumers ever see. Timestamps are Unix nanoseconds. A span without an
 * instrumentation scope is the package's own, exported under the exporter's scope; only a span of the OpenTelemetry
 * bridge carries one, its tracer's (the OTel SDK's SpanDataInterface::getInstrumentationScope()).
 */
final readonly class SpanData
{
    /** @param list<SpanEvent> $events */
    public function __construct(
        public TraceId $traceId,
        public SpanId $spanId,
        public ?SpanId $parentSpanId,
        public string $name,
        public SpanKind $kind,
        public int $startEpochNanos,
        public int $endEpochNanos,
        public Attributes $attributes,
        public array $events,
        public StatusData $status,
        public ?InstrumentationScope $instrumentationScope = null,
    ) {

        if ($name === '') {
            throw new InvalidArgumentException('A span needs a name.');
        }
        if ($endEpochNanos < $startEpochNanos) {
            throw new InvalidArgumentException(\sprintf('Span "%s" ends (%d) before it starts (%d).', $name, $endEpochNanos, $startEpochNanos));
        }
    }

    /**
     * Retroactive span from two known timestamps (phases and detail spans, through Tracer::recordSpan()). A work
     * span that opens and closes around a callback goes through Tracer::startSpan().
     *
     * @param list<SpanEvent> $events
     */
    public static function fromTimestamps(
        TraceId $traceId,
        SpanId $spanId,
        ?SpanId $parentSpanId,
        string $name,
        SpanKind $kind,
        int $startEpochNanos,
        int $endEpochNanos,
        Attributes $attributes,
        ?StatusData $status = null,
        array $events = [],
        ?InstrumentationScope $instrumentationScope = null,
    ): self {

        return new self($traceId, $spanId, $parentSpanId, $name, $kind, $startEpochNanos, $endEpochNanos, $attributes, $events, $status ?? StatusData::unset(), $instrumentationScope);
    }

    public function duration(): Duration
    {
        return Duration::fromNanoseconds($this->endEpochNanos - $this->startEpochNanos);
    }
}
