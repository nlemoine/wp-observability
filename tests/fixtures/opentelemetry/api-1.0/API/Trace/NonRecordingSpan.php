<?php

declare(strict_types=1);

namespace OpenTelemetry\API\Trace;

use Throwable;

/** open-telemetry/api 1.0.3's NonRecordingSpan: no addLink(), which SpanInterface gained in 1.1.0. */
final class NonRecordingSpan extends Span
{
    public function __construct(private readonly SpanContextInterface $context)
    {
    }

    public function getContext(): SpanContextInterface
    {
        return $this->context;
    }

    public function isRecording(): bool
    {
        return false;
    }

    public function setAttribute(string $key, $value): SpanInterface
    {
        return $this;
    }

    public function setAttributes(iterable $attributes): SpanInterface
    {
        return $this;
    }

    public function addEvent(string $name, iterable $attributes = [], ?int $timestamp = null): SpanInterface
    {
        return $this;
    }

    public function recordException(Throwable $exception, iterable $attributes = []): SpanInterface
    {
        return $this;
    }

    public function updateName(string $name): SpanInterface
    {
        return $this;
    }

    public function setStatus(string $code, ?string $description = null): SpanInterface
    {
        return $this;
    }

    public function end(?int $endEpochNanos = null): void
    {
    }
}
