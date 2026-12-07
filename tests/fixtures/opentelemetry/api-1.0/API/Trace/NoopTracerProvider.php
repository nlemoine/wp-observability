<?php

declare(strict_types=1);

namespace OpenTelemetry\API\Trace;

/** open-telemetry/api 1.0.3's NoopTracerProvider, as a plugin bundling that version ships it. */
final class NoopTracerProvider implements TracerProviderInterface
{
    public function getTracer(
        string $name,
        ?string $version = null,
        ?string $schemaUrl = null,
        iterable $attributes = [],
    ): TracerInterface {
        return NoopTracer::getInstance();
    }
}
