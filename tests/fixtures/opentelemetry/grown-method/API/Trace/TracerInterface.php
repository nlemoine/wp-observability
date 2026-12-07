<?php

declare(strict_types=1);

namespace OpenTelemetry\API\Trace;

/** open-telemetry/api's interface grown by one method. */
interface TracerInterface
{
    public function spanBuilder(string $spanName): SpanBuilderInterface;

    public function isEnabled(): bool;

    public function newMethod(): void;
}
