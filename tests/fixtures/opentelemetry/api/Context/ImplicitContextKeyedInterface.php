<?php

declare(strict_types=1);

namespace OpenTelemetry\Context;

/** A copy of open-telemetry/context's interface, for the guard's child process (ConfiguratorTest). */
interface ImplicitContextKeyedInterface
{
    public function activate(): ScopeInterface;

    public function storeInContext(ContextInterface $context): ContextInterface;
}
