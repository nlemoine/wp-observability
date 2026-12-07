<?php

/**
 * Types of open-telemetry/api grown the ways a minor version could grow them, under names of their own, for
 * ConfiguratorTest's in-process comparison: required by the test, never autoloaded.
 */

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Fixtures\OpenTelemetry;

use OpenTelemetry\API\Metrics\CounterInterface;
use OpenTelemetry\API\Metrics\MeterInterface;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanBuilderInterface;
use OpenTelemetry\API\Trace\SpanContextInterface;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\TracerInterface;

/** One more method. */
interface GrownTracerInterface extends TracerInterface
{
    public function newMethod(): void;
}

/** A meter with one more method. */
interface GrownMeterInterface extends MeterInterface
{
    public function createExponentialHistogram(string $name): CounterInterface;
}

/** A counter whose add() takes one more parameter. */
interface GrownCounterInterface extends CounterInterface
{
    public function add(float|int $amount, iterable $attributes = [], mixed $context = null, bool $flush = false): void;
}

/** One more parameter. */
interface GrownSpanBuilderInterface extends SpanBuilderInterface
{
    public function setSpanKind(int $spanKind, array $options = []): SpanBuilderInterface;
}

/** One more abstract method. */
abstract class GrownSpan extends Span
{
    abstract public function getAttribute(string $key): mixed;
}

/** A method the bridge implements, made final. */
abstract class FinalSpan extends Span
{
    final public function end(?int $endEpochNanos = null): void
    {
    }
}

/** A method the bridge implements, given a body and one more parameter. */
abstract class WiderSpan extends Span
{
    public function end(?int $endEpochNanos = null, bool $flush = false): void
    {
    }
}

/** A method the bridge implements, made static. */
interface StaticTracerInterface
{
    public function spanBuilder(string $spanName): SpanBuilderInterface;

    public static function isEnabled(): bool;
}

/** A third party's span whose context cannot be read: what the bridge's fallback must survive. */
final class ThrowingSpan extends Span
{
    public function getContext(): SpanContextInterface
    {
        throw new \RuntimeException('context down');
    }

    public function isRecording(): bool
    {
        return true;
    }

    public function setAttribute(string $key, bool|int|float|string|array|null $value): SpanInterface
    {
        return $this;
    }

    public function setAttributes(iterable $attributes): SpanInterface
    {
        return $this;
    }

    public function addLink(SpanContextInterface $context, iterable $attributes = []): SpanInterface
    {
        return $this;
    }

    public function addEvent(string $name, iterable $attributes = [], ?int $timestamp = null): SpanInterface
    {
        return $this;
    }

    public function recordException(\Throwable $exception, iterable $attributes = []): SpanInterface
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

/** Nothing more: what the bridge implements. */
abstract class KnownSpan extends Span
{
}
