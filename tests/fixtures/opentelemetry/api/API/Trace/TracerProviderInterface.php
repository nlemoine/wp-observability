<?php

declare(strict_types=1);

namespace OpenTelemetry\API\Trace;

/** A copy of open-telemetry/api 1.11.0's interface, for the guard's child process (ConfiguratorTest). */
interface TracerProviderInterface
{
    public function getTracer(
        string $name,
        ?string $version = null,
        ?string $schemaUrl = null,
        iterable $attributes = [],
    ): TracerInterface;
}
