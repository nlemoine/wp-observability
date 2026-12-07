<?php

declare(strict_types=1);

namespace OpenTelemetry\API\Trace;

use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\ImplicitContextKeyedInterface;
use Throwable;

/** A copy of open-telemetry/api 1.11.0's interface, for the guard's child process (ConfiguratorTest). */
interface SpanInterface extends ImplicitContextKeyedInterface
{
    public static function fromContext(ContextInterface $context): SpanInterface;

    public static function getCurrent(): SpanInterface;

    public static function getInvalid(): SpanInterface;

    public static function wrap(SpanContextInterface $spanContext): SpanInterface;

    public function getContext(): SpanContextInterface;

    public function isRecording(): bool;

    public function setAttribute(string $key, bool|int|float|string|array|null $value): SpanInterface;

    public function setAttributes(iterable $attributes): SpanInterface;

    public function addLink(SpanContextInterface $context, iterable $attributes = []): SpanInterface;

    public function addEvent(string $name, iterable $attributes = [], ?int $timestamp = null): SpanInterface;

    public function recordException(Throwable $exception, iterable $attributes = []): SpanInterface;

    public function updateName(string $name): SpanInterface;

    public function setStatus(string $code, ?string $description = null): SpanInterface;

    public function end(?int $endEpochNanos = null): void;
}
