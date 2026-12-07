<?php

declare(strict_types=1);

namespace n5s\WpObservability\OpenTelemetry;

use n5s\WpObservability\Metrics\CustomMeter;
use n5s\WpObservability\Trace\InstrumentationScope;
use OpenTelemetry\API\Metrics as API;

/**
 * What Globals::meterProvider() returns while the bridge is installed on a boot that exports metrics, sampled trace or
 * not: a provider whose meters record into the site's meter, Observability::getMeter()'s. Its parameters are as wide as
 * the interface allows, each with a default, as the tracer provider's.
 *
 * @internal the bridge is reached through open-telemetry/api, never by name
 */
final readonly class MeterProvider implements API\MeterProviderInterface
{
    public function __construct(private CustomMeter $meter)
    {
    }

    /**
     * @param mixed $name the instrumentation scope's name, the meter's instruments exported under it; '' when it is no
     *                    string, as a tracer asked without a valid name
     * @param mixed $version the instrumentation scope's version when it is a string; none otherwise
     * @param mixed $schemaUrl ignored: the model has no schema URL
     * @param mixed $attributes ignored: the model has no scope attributes
     */
    public function getMeter(mixed $name = null, mixed $version = null, mixed $schemaUrl = null, mixed $attributes = []): API\MeterInterface
    {
        return new Meter($this->meter, new InstrumentationScope(\is_string($name) ? $name : '', \is_string($version) ? $version : null));
    }
}
