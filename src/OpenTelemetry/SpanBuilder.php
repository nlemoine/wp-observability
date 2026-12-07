<?php

declare(strict_types=1);

namespace n5s\WpObservability\OpenTelemetry;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Collector\CustomCollector;
use n5s\WpObservability\Collector\ExceptionDataFactory;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Trace\AttributesFactory;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use n5s\WpObservability\Trace\InstrumentationScope;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer as ModelTracer;
use OpenTelemetry\API\Trace as API;

/**
 * Collects what a span starts with. The parent is not one of them: a bridge span is placed by its time window, as every
 * span third-party code asks for, and in synchronous PHP the current span contains the new one in time; a parent given
 * explicitly would keep it from adopting what ran inside it. Links are dropped: the model has none. The setters only
 * store; startSpan() returns a non-recording span carrying the current span's ids, as the API's own no-op builder does,
 * once the package's tracer has ended or its root stopped recording, and when it fails.
 *
 * @internal the bridge is reached through open-telemetry/api, never by name
 */
final class SpanBuilder implements API\SpanBuilderInterface
{
    private SpanKind $kind = SpanKind::Internal;

    private readonly AttributesBuilder $attributes;

    private ?int $startEpochNanos = null;

    /** @param InstrumentationScope $instrumentationScope the scope of the tracer, handed to each span it starts */
    public function __construct(
        private readonly ModelTracer $tracer,
        private readonly TraceId $traceId,
        private readonly CustomCollector $collector,
        private readonly ClockInterface $clock,
        private readonly Rescue $rescue,
        private readonly ExceptionDataFactory $exceptions,
        private readonly AttributesFactory $attributesFactory,
        private readonly ExceptionMessageSanitizer $sanitizer,
        private readonly string $name,
        private readonly InstrumentationScope $instrumentationScope,
    ) {

        $this->attributes = new AttributesBuilder();
    }

    /** @param mixed $context ignored: a bridge span is placed by its time window */
    public function setParent(mixed $context = null): API\SpanBuilderInterface
    {
        return $this;
    }

    /**
     * @param mixed $context ignored: the model has no links
     * @param mixed $attributes ignored with the link
     */
    public function addLink(mixed $context = null, mixed $attributes = []): API\SpanBuilderInterface
    {
        return $this;
    }

    /**
     * @param mixed $key a string; anything else is ignored
     * @param mixed $value null removes the key; a value the model refuses is dropped when the span is recorded
     */
    public function setAttribute(mixed $key = null, mixed $value = null): API\SpanBuilderInterface
    {
        $this->attributes->offsetSet($key, $value);

        return $this;
    }

    /** @param mixed $attributes an iterable of keys and values, each as setAttribute() takes them */
    public function setAttributes(mixed $attributes = []): API\SpanBuilderInterface
    {
        $this->attributes->merge($attributes);

        return $this;
    }

    /** @param mixed $timestampNanos Unix nanoseconds as an integer, honoured as given; anything else is ignored */
    public function setStartTimestamp(mixed $timestampNanos = null): API\SpanBuilderInterface
    {
        if (\is_int($timestampNanos)) {
            $this->startEpochNanos = $timestampNanos;
        }

        return $this;
    }

    /**
     * The API's kinds are 0 to 4 (internal, client, server, producer, consumer), not the OTLP values of the model's.
     *
     * @param mixed $spanKind one of the API's SpanKind::KIND_* constants; anything else is ignored
     */
    public function setSpanKind(mixed $spanKind = null): API\SpanBuilderInterface
    {
        $this->kind = match ($spanKind) {
            API\SpanKind::KIND_INTERNAL => SpanKind::Internal,
            API\SpanKind::KIND_CLIENT => SpanKind::Client,
            API\SpanKind::KIND_SERVER => SpanKind::Server,
            API\SpanKind::KIND_PRODUCER => SpanKind::Producer,
            API\SpanKind::KIND_CONSUMER => SpanKind::Consumer,
            default => $this->kind,
        };

        return $this;
    }

    /** The span starts with a copy of the attributes: a later write to the builder does not reach it. */
    public function startSpan(): API\SpanInterface
    {
        try {
            if ($this->tracer->hasEnded() || !$this->tracer->getRootSpan()->isRecording()) {
                return $this->nonRecording();
            }
            $attributes = clone $this->attributes;

            return new Span(
                $this->traceId,
                $this->collector,
                $this->clock,
                $this->rescue,
                $this->exceptions,
                $this->attributesFactory,
                $this->sanitizer,
                $this->name,
                $this->kind,
                $this->instrumentationScope,
                $attributes,
                $this->startEpochNanos ?? $this->clock->now(),
            );
        } catch (\Throwable $throwable) {
            try {
                $this->rescue->run(static fn (): never => throw $throwable);
            } catch (\Throwable) {
                // Rethrown by Rescue under withRethrow(), once logged: the API promises its callers no exception.
            }

            return $this->nonRecording();
        }
    }

    /** What the API's NoopSpanBuilder returns: the current span's ids, so that activating it keeps the trace id. */
    private function nonRecording(): API\SpanInterface
    {
        try {
            return API\Span::wrap(API\Span::getCurrent()->getContext());
        } catch (\Throwable) {
            return API\Span::getInvalid();
        }
    }
}
