<?php

declare(strict_types=1);

namespace OpenTelemetry\API\Trace;

use OpenTelemetry\Context\ContextInterface;

/** open-telemetry/api's interface grown by one parameter. */
interface SpanBuilderInterface
{
    public function setParent(ContextInterface|false|null $context): SpanBuilderInterface;

    public function addLink(SpanContextInterface $context, iterable $attributes = []): SpanBuilderInterface;

    public function setAttribute(string $key, mixed $value): SpanBuilderInterface;

    public function setAttributes(iterable $attributes): SpanBuilderInterface;

    public function setStartTimestamp(int $timestampNanos): SpanBuilderInterface;

    public function setSpanKind(int $spanKind, array $options = []): SpanBuilderInterface;

    public function startSpan(): SpanInterface;
}
