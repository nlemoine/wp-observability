<?php

declare(strict_types=1);

namespace n5s\WpObservability\Trace;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Exception\LogicException;

/**
 * A span still in flight. Collectors mutate it; consumers only ever see the SpanData end() produces.
 * Created by Tracer::startSpan(), never directly by application code.
 */
final class Span
{
    /** @var list<SpanEvent> */
    private array $events = [];

    private StatusData $status;

    private bool $ended = false;

    /**
     * @internal Created by Tracer::startSpan().
     *
     * @param \Closure(self, SpanData): void $onEnd
     */
    public function __construct(
        private readonly ClockInterface $clock,
        private readonly TraceId $traceId,
        private readonly SpanId $spanId,
        private readonly ?SpanId $parentSpanId,
        private string $name,
        private readonly SpanKind $kind,
        private readonly int $startEpochNanos,
        private Attributes $attributes,
        private readonly \Closure $onEnd,
    ) {

        $this->checkName($name);
        $this->status = StatusData::unset();
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function updateName(string $name): void
    {
        $this->checkRecording();
        $this->checkName($name);
        $this->name = $name;
    }

    public function getAttributes(): Attributes
    {
        return $this->attributes;
    }

    public function setAttribute(string $key, mixed $value): void
    {
        $this->checkRecording();
        $this->attributes = $this->attributes->with($key, $value);
    }

    public function setAttributes(Attributes $attributes): void
    {
        $this->checkRecording();
        $this->attributes = $this->attributes->merge($attributes);
    }

    public function addEvent(string $name, ?Attributes $attributes = null, ?int $epochNanos = null): void
    {
        $this->checkRecording();
        $this->events[] = new SpanEvent($name, $epochNanos ?? $this->clock->now(), $attributes ?? Attributes::create());
    }

    /**
     * The exception event of a captured error: named exception, carrying the ExceptionData. No status: whether the
     * error failed the span is the caller's to say. After the OTel API's SpanInterface::recordException().
     */
    public function recordException(ExceptionData $exception, ?int $epochNanos = null): void
    {
        $this->checkRecording();
        $this->events[] = new SpanEvent(SpanEvent::EXCEPTION_EVENT_NAME, $epochNanos ?? $this->clock->now(), Attributes::create(), $exception);
    }

    public function setStatus(StatusData $status): void
    {
        $this->checkRecording();
        $this->status = $status;
    }

    public function getStatus(): StatusData
    {
        return $this->status;
    }

    public function getKind(): SpanKind
    {
        return $this->kind;
    }

    public function getTraceId(): TraceId
    {
        return $this->traceId;
    }

    public function getSpanId(): SpanId
    {
        return $this->spanId;
    }

    public function getParentSpanId(): ?SpanId
    {
        return $this->parentSpanId;
    }

    public function getStartEpochNanos(): int
    {
        return $this->startEpochNanos;
    }

    public function isRecording(): bool
    {
        return !$this->ended;
    }

    /**
     * Builds the SpanData first (it may reject the end timestamp, leaving the span recording), then marks
     * the span ended, then dispatches: a span is never left ended but never dispatched.
     */
    public function end(?int $endEpochNanos = null): SpanData
    {
        $this->checkRecording();
        $data = new SpanData(
            $this->traceId,
            $this->spanId,
            $this->parentSpanId,
            $this->name,
            $this->kind,
            $this->startEpochNanos,
            $endEpochNanos ?? $this->clock->now(),
            $this->attributes,
            $this->events,
            $this->status,
        );
        $this->ended = true;
        ($this->onEnd)($this, $data);

        return $data;
    }

    private function checkRecording(): void
    {
        if ($this->ended) {
            throw new LogicException(\sprintf('Span "%s" has already ended.', $this->name));
        }
    }

    private function checkName(string $name): void
    {
        if ($name === '') {
            throw new InvalidArgumentException('A span needs a name.');
        }
    }
}
