<?php

declare(strict_types=1);

namespace n5s\WpObservability\OpenTelemetry;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Collector\CustomCollector;
use n5s\WpObservability\Collector\ExceptionDataFactory;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Trace;
use n5s\WpObservability\Trace\AttributesFactory;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use OpenTelemetry\API\Trace as API;

/**
 * What Globals::tracerProvider() returns while the bridge is installed on an exported trace: a provider whose tracers
 * record otel spans into the package's trace. Its parameters are as wide as the interface allows, each with a default
 * and without a variadic tail: a parameter type the API widens later, or a parameter it makes optional, stays
 * compatible.
 *
 * @internal the bridge is reached through open-telemetry/api, never by name
 */
final readonly class TracerProvider implements API\TracerProviderInterface
{
    public function __construct(
        private Trace\Tracer $tracer,
        private CustomCollector $collector,
        private ClockInterface $clock,
        private Rescue $rescue,
        private ExceptionDataFactory $exceptions,
        private AttributesFactory $attributesFactory,
        private ExceptionMessageSanitizer $sanitizer,
    ) {
    }

    /**
     * @param mixed $name the instrumentation scope's name, the spans of the tracer exported under it; '' when it is no
     *                    string, as the OTel SDK and the specification give a tracer asked without a valid name
     * @param mixed $version the instrumentation scope's version when it is a string; none otherwise
     * @param mixed $schemaUrl ignored: the model has no schema URL
     * @param mixed $attributes ignored: the model has no scope attributes
     */
    public function getTracer(mixed $name = null, mixed $version = null, mixed $schemaUrl = null, mixed $attributes = []): API\TracerInterface
    {
        return new Tracer($this->tracer, $this->collector, $this->clock, $this->rescue, $this->exceptions, $this->attributesFactory, $this->sanitizer, \is_string($name) ? $name : '', \is_string($version) ? $version : null);
    }
}
