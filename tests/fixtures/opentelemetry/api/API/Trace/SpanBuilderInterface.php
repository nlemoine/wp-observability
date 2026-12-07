<?php

declare(strict_types=1);

namespace OpenTelemetry\API\Trace;

use OpenTelemetry\Context\ContextInterface;

/** A copy of open-telemetry/api 1.11.0's interface, for the guard's child process (ConfiguratorTest). */
interface SpanBuilderInterface
{
    public function setParent(ContextInterface|false|null $context): SpanBuilderInterface;

    public function addLink(SpanContextInterface $context, iterable $attributes = []): SpanBuilderInterface;

    public function setAttribute(string $key, mixed $value): SpanBuilderInterface;

    public function setAttributes(iterable $attributes): SpanBuilderInterface;

    public function setStartTimestamp(int $timestampNanos): SpanBuilderInterface;

    public function setSpanKind(int $spanKind): SpanBuilderInterface;

    public function startSpan(): SpanInterface;
}
