<?php

declare(strict_types=1);

namespace OpenTelemetry\API\Trace;

use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\ScopeInterface;

/**
 * open-telemetry/api's abstract Span grown by one abstract method, its bodies left out: for the guard's child process
 * (ConfiguratorTest), where nothing calls them.
 */
abstract class Span implements SpanInterface
{
    final public static function fromContext(ContextInterface $context): SpanInterface
    {
        throw new \LogicException('Not called.');
    }

    final public static function getCurrent(): SpanInterface
    {
        throw new \LogicException('Not called.');
    }

    final public static function getInvalid(): SpanInterface
    {
        throw new \LogicException('Not called.');
    }

    final public static function wrap(SpanContextInterface $spanContext): SpanInterface
    {
        throw new \LogicException('Not called.');
    }

    final public function activate(): ScopeInterface
    {
        throw new \LogicException('Not called.');
    }

    public function storeInContext(ContextInterface $context): ContextInterface
    {
        throw new \LogicException('Not called.');
    }

    abstract public function getAttribute(string $key): mixed;
}
