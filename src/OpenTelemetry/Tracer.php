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
use n5s\WpObservability\Trace\InstrumentationScope;
use OpenTelemetry\API\Trace as API;

/**
 * A tracer of the bridge, for one instrumentation scope: each span it starts carries the scope, its name and version,
 * and is exported under it, apart from the package's own spans. Never a NoopTracer, which callers such as Object Cache
 * Pro take for "no tracing".
 *
 * @internal the bridge is reached through open-telemetry/api, never by name
 */
final readonly class Tracer implements API\TracerInterface
{
    private InstrumentationScope $instrumentationScope;

    public function __construct(
        private Trace\Tracer $tracer,
        private CustomCollector $collector,
        private ClockInterface $clock,
        private Rescue $rescue,
        private ExceptionDataFactory $exceptions,
        private AttributesFactory $attributesFactory,
        private ExceptionMessageSanitizer $sanitizer,
        string $name,
        ?string $version,
    ) {

        $this->instrumentationScope = new InstrumentationScope($name, $version);
    }

    /** @param mixed $spanName the span's name; a span without a name is never recorded */
    public function spanBuilder(mixed $spanName = null): API\SpanBuilderInterface
    {
        return new SpanBuilder($this->tracer, $this->tracer->getTraceId(), $this->collector, $this->clock, $this->rescue, $this->exceptions, $this->attributesFactory, $this->sanitizer, \is_string($spanName) ? $spanName : '', $this->instrumentationScope);
    }

    /**
     * Whether a span started now can be recorded: not once the package's tracer has ended or its root has stopped
     * recording, where the collector refuses every span.
     */
    public function isEnabled(): bool
    {
        try {
            return !$this->tracer->hasEnded() && $this->tracer->getRootSpan()->isRecording();
        } catch (\Throwable $throwable) {
            try {
                $this->rescue->run(static fn (): never => throw $throwable);
            } catch (\Throwable) {
                // Rethrown by Rescue under withRethrow(), once logged: the API promises its callers no exception.
            }

            return false;
        }
    }
}
