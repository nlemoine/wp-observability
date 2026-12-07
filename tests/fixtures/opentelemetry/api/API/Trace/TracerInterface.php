<?php

declare(strict_types=1);

namespace OpenTelemetry\API\Trace;

/** A copy of open-telemetry/api 1.11.0's interface, for the guard's child process (ConfiguratorTest). */
interface TracerInterface
{
    public function spanBuilder(string $spanName): SpanBuilderInterface;

    public function isEnabled(): bool;
}
