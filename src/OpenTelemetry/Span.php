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
use n5s\WpObservability\Trace\SpanEvent;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\StatusCode;
use n5s\WpObservability\Trace\StatusData;
use n5s\WpObservability\Trace\TraceId;
use OpenTelemetry\API\Instrumentation\WithSpanHandler;
use OpenTelemetry\API\Trace as API;

/**
 * A span of the bridge, pending from startSpan() to end(): it holds its window, name, kind, attributes, events and
 * status, and end() records one otel span through CustomCollector under its tracer's instrumentation scope, attributed
 * to the code that called end() (through the API's trace() helper or its WithSpanHandler, to the code that called
 * them). Never ended, never recorded; a second end() is ignored, and so is every setter once the span ended; a clone
 * never records. Its id is generated when first needed, a context read or the end, and the id a context read returns is
 * the recorded span's, before the end as after it. A span whose context was read is kept whatever its duration: a log
 * or an outgoing request may carry that id.
 *
 * Declares no method but what the API's abstract Span asks for, a constructor and __clone(), and its helpers live
 * elsewhere (AttributesBuilder, the reports inlined): a method the API adds later under one of its names would be a
 * fatal error at class load, which the guard does not see for what it does not know. It overrides no concrete method of
 * the API's Span (storeInContext() is final in open-telemetry/api 1.1.0).
 *
 * No method throws, with or without the rethrow option: the API promises that to its callers, and a rethrow from end()
 * in a caller's finally block would replace the caller's own result. The setters only store; what can fail is caught
 * and reported through Rescue. An exception's message and an error status's description go through the package's
 * message rule (none with withExceptionMessages(false)); a stack trace the caller rendered holds arguments and is never
 * recorded. What third-party attributes may not export is dropped or redacted by AttributesFactory::create().
 *
 * @internal the bridge is reached through open-telemetry/api, never by name
 */
final class Span extends API\Span
{
    /** The API's own code that ends a span for its caller: never the caller. As HttpCollector names its own. */
    private const array INFRASTRUCTURE_CLASSES = [WithSpanHandler::class];

    private const array INFRASTRUCTURE_FUNCTIONS = ['OpenTelemetry\API\Trace\trace'];

    private ?SpanId $spanId = null;

    private ?API\SpanContextInterface $context = null;

    private bool $isKept = false;

    private bool $hasEnded = false;

    private ?StatusData $status = null;

    /** @var list<SpanEvent> */
    private array $events = [];

    /**
     * The estimated bytes of the events kept, at most SpansLimit::SIZE_LIMIT: what a pending span holds of the package's
     * own copies (their attributes are cut) is bounded so. It is no promise the span is recorded: its name and its
     * attributes count too when it ends.
     */
    private int $eventsSize = 0;

    /** @param InstrumentationScope $instrumentationScope the scope of the tracer that started it, recorded with it */
    public function __construct(
        private readonly TraceId $traceId,
        private readonly CustomCollector $collector,
        private readonly ClockInterface $clock,
        private readonly Rescue $rescue,
        private readonly ExceptionDataFactory $exceptions,
        private readonly AttributesFactory $attributesFactory,
        private readonly ExceptionMessageSanitizer $sanitizer,
        private string $name,
        private readonly SpanKind $kind,
        private readonly InstrumentationScope $instrumentationScope,
        private AttributesBuilder $attributes,
        private readonly int $startEpochNanos,
    ) {
    }

    /** A copy shares the original's id: it never records, so the trace never holds two spans under one id. */
    public function __clone()
    {
        $this->hasEnded = true;
    }

    /**
     * Valid and sampled: a bridge span only exists on a trace that is exported. Reading it marks the span, which is then
     * kept whatever its duration. Invalid in the one case nothing could be generated.
     */
    public function getContext(): API\SpanContextInterface
    {
        if ($this->context instanceof API\SpanContextInterface) {
            $this->isKept = true;

            return $this->context;
        }
        try {
            $this->spanId ??= SpanId::generate();
        } catch (\Throwable $throwable) {
            try {
                $this->rescue->run(static fn (): never => throw $throwable);
            } catch (\Throwable) {
                // Rethrown by Rescue under withRethrow(), once logged: the API promises its callers no exception.
            }

            return API\SpanContext::getInvalid();
        }
        $this->isKept = true;

        return $this->context = API\SpanContext::create($this->traceId->toString(), $this->spanId->toString(), API\TraceFlags::SAMPLED);
    }

    public function isRecording(): bool
    {
        return !$this->hasEnded;
    }

    /**
     * @param mixed $key a string; anything else is ignored
     * @param mixed $value null removes the key; a value the model refuses is dropped when the span is recorded
     */
    public function setAttribute(mixed $key = null, mixed $value = null): API\SpanInterface
    {
        if (!$this->hasEnded) {
            $this->attributes->offsetSet($key, $value);
        }

        return $this;
    }

    /** @param mixed $attributes an iterable of keys and values, each as setAttribute() takes them */
    public function setAttributes(mixed $attributes = []): API\SpanInterface
    {
        if (!$this->hasEnded) {
            $this->attributes->merge($attributes);
        }

        return $this;
    }

    /**
     * @param mixed $context ignored: the model has no links
     * @param mixed $attributes ignored with the link
     */
    public function addLink(mixed $context = null, mixed $attributes = []): API\SpanInterface
    {
        return $this;
    }

    /**
     * @param mixed $name the event's name; an event without a name is ignored
     * @param mixed $attributes filtered and cut now, as a span's: the first AttributesFactory::ATTRIBUTE_COUNT_LIMIT the
     *                         model supports. An event that would bring the events' estimated size past
     *                         SpansLimit::SIZE_LIMIT is not kept: they are held until end(), and the span could never be
     *                         recorded with it
     * @param mixed $timestamp Unix nanoseconds as an integer, honoured as given from the span's start on; now otherwise:
     *                        a value from another clock (hrtime(), seconds) or negative
     */
    public function addEvent(mixed $name = null, mixed $attributes = [], mixed $timestamp = null): API\SpanInterface
    {
        if (!\is_string($name) || $name === '' || $this->hasEnded || \count($this->events) >= CustomCollector::EVENT_COUNT_LIMIT) {
            return $this;
        }
        $values = new AttributesBuilder();
        $values->merge($attributes);
        try {
            $event = new SpanEvent($name, \is_int($timestamp) && $timestamp >= $this->startEpochNanos ? $timestamp : $this->clock->now(), $this->attributesFactory->create($values->build()));
            $size = $event->getSize();
            if ($size <= SpansLimit::SIZE_LIMIT - $this->eventsSize) {
                $this->events[] = $event;
                $this->eventsSize += $size;
            }
        } catch (\Throwable $throwable) {
            try {
                $this->rescue->run(static fn (): never => throw $throwable);
            } catch (\Throwable) {
                // Rethrown by Rescue under withRethrow(), once logged: the API promises its callers no exception.
            }
        }

        return $this;
    }

    /**
     * An exception event carrying the throwable's type and its message as the message rule leaves it, without a frame,
     * beside the caller's attributes. The span is then kept whatever its duration, past the events a span holds too,
     * in count or in size (addEvent()), where the event itself is not kept.
     *
     * @param mixed $exception a Throwable; anything else is ignored
     * @param mixed $attributes filtered now, as an event's
     */
    public function recordException(mixed $exception = null, mixed $attributes = []): API\SpanInterface
    {
        if (!$exception instanceof \Throwable || $this->hasEnded) {
            return $this;
        }
        $this->isKept = true;
        // The cap applies when an event is added.
        if (\count($this->events) >= CustomCollector::EVENT_COUNT_LIMIT) {
            return $this;
        }
        try {
            $values = new AttributesBuilder();
            $values->merge($attributes);
            $event = new SpanEvent(SpanEvent::EXCEPTION_EVENT_NAME, $this->clock->now(), $this->attributesFactory->create($values->build()), $this->exceptions->createFromThrowable($exception, 0));
            $size = $event->getSize();
            if ($size <= SpansLimit::SIZE_LIMIT - $this->eventsSize) {
                $this->events[] = $event;
                $this->eventsSize += $size;
            }
        } catch (\Throwable $throwable) {
            try {
                $this->rescue->run(static fn (): never => throw $throwable);
            } catch (\Throwable) {
                // Rethrown by Rescue under withRethrow(), once logged: the API promises its callers no exception.
            }
        }

        return $this;
    }

    /** @param mixed $name the span's new name; anything but a non-empty string is ignored */
    public function updateName(mixed $name = null): API\SpanInterface
    {
        if (!$this->hasEnded && \is_string($name) && $name !== '') {
            $this->name = $name;
        }

        return $this;
    }

    /**
     * After the OTel rules: Ok is final, Unset is ignored. An error's description is kept as the message rule leaves it
     * (setStatus(ERROR, $e->getMessage()) is the contrib idiom), none with messages off.
     *
     * @param mixed $code one of the API's StatusCode::STATUS_* constants; anything else is ignored
     * @param mixed $description a string, for an error; anything else is no description
     */
    public function setStatus(mixed $code = null, mixed $description = null): API\SpanInterface
    {
        if ($this->hasEnded || $this->status?->code === StatusCode::Ok) {
            return $this;
        }
        $this->status = match ($code) {
            API\StatusCode::STATUS_OK => StatusData::ok(),
            API\StatusCode::STATUS_ERROR => StatusData::error(\is_string($description) ? $this->sanitizer->sanitize($description) : ''),
            default => $this->status,
        };

        return $this;
    }

    /**
     * Records the span, under the id a context read returned, or one generated now that a later read returns. Its
     * attributes and its events are released then, recorded or not: a caller keeping ended spans keeps none of them.
     *
     * @param mixed $endEpochNanos Unix nanoseconds as an integer, honoured as given; now otherwise
     */
    public function end(mixed $endEpochNanos = null): void
    {
        if ($this->hasEnded) {
            return;
        }
        $this->hasEnded = true;
        try {
            $this->spanId ??= SpanId::generate();
            $this->collector->record(
                'otel',
                $this->name,
                $this->startEpochNanos,
                \is_int($endEpochNanos) ? $endEpochNanos : $this->clock->now(),
                $this->kind,
                $this->attributes->build(),
                $this->status,
                $this->events,
                $this->spanId,
                $this->isKept,
                classes: self::INFRASTRUCTURE_CLASSES,
                functions: self::INFRASTRUCTURE_FUNCTIONS,
                instrumentationScope: $this->instrumentationScope,
            );
        } catch (\Throwable $throwable) {
            try {
                $this->rescue->run(static fn (): never => throw $throwable);
            } catch (\Throwable) {
                // Rethrown by Rescue under withRethrow(), once logged: the API promises its callers no exception.
            }
        }
        // Nothing above rethrows: released whether the span was recorded, refused or failed.
        $this->attributes = new AttributesBuilder();
        $this->events = [];
    }
}
