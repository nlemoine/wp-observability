<?php

/**
 * Child process of the bridge's BootstrapShutdownTest: boots with the OpenTelemetry bridge the way wp-config.php does,
 * under PHP assertions, then prints, as JSON lines, what OpenTelemetry's context holds after the boot and after
 * ShutdownHandler::handleShutdown(), and every log record. The test reads stderr for notices.
 *
 * Arguments: the Composer autoloader; "end" for a request that ends normally, "leave" for a third party attaching a
 * scope and leaving it attached (the contrib pattern without its post hook), "exit" for the same followed by exit(),
 * "off" for a boot without the option and without metrics, which prints the classes of the bridge and of the API the boot
 * loaded, then those of the site's meter before and after Observability::getMeter(), and stops.
 */

declare(strict_types=1);

use n5s\WpObservability\Bootstrap;
use n5s\WpObservability\Observability;
use n5s\WpObservability\OpenTelemetry\TracerProvider;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanProcessorInterface;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\Context\Context;
use Psr\Log\AbstractLogger;

require $argv[1];
// What Composer's autoload files load whenever the API is installed (the context's fiber handler) is not the boot's.
$before = [...get_declared_classes(), ...get_declared_interfaces()];

$tracer = Bootstrap::fromEnvironment(static fn (string $name): ?string => null)
    ->withLogger(new class extends AbstractLogger {
        /** @param array<mixed> $context */
        public function log(mixed $level, string|\Stringable $message, array $context = []): void
        {
            echo \json_encode(['event' => 'log', 'level' => $level, 'message' => (string) $message]), "\n";
        }
    })
    ->withFastcgiFinishRequest(false)
    ->withOpenTelemetry($argv[2] !== 'off')
    ->boot();
if ($tracer === null) {
    exit(1);
}
if ($argv[2] === 'off') {
    $loaded = array_filter(
        array_diff([...get_declared_classes(), ...get_declared_interfaces()], $before),
        static fn (string $class): bool => str_starts_with($class, 'OpenTelemetry\\') || str_starts_with($class, 'n5s\\WpObservability\\OpenTelemetry\\'),
    );
    echo \json_encode(['event' => 'off', 'loaded' => array_values($loaded)]), "\n";
    // The classes of the site's meter, its collector and the bridge's meter side.
    $meter = [
        'n5s\\WpObservability\\Metrics\\CustomMeter',
        'n5s\\WpObservability\\Metrics\\CustomCounter',
        'n5s\\WpObservability\\Metrics\\CustomHistogram',
        'n5s\\WpObservability\\Metrics\\MetricLimits',
        'n5s\\WpObservability\\Collector\\MetricCollector',
        'n5s\\WpObservability\\OpenTelemetry\\MeterProvider',
        'n5s\\WpObservability\\OpenTelemetry\\Meter',
        'n5s\\WpObservability\\OpenTelemetry\\Counter',
        'n5s\\WpObservability\\OpenTelemetry\\Histogram',
    ];
    $declared = static fn (): array => array_values(array_filter($meter, static fn (string $class): bool => class_exists($class, false)));
    echo \json_encode(['event' => 'meter', 'before' => $declared()]), "\n";
    Observability::get()->getMeter();
    echo \json_encode(['event' => 'meter', 'after' => $declared()]), "\n";

    return;
}

// What OpenTelemetry's context holds while the tracer ends: the bridge is detached after it.
$tracer->addSpanProcessor(new class implements SpanProcessorInterface {
    public function onEnd(SpanData $span): void
    {
        if ($span->parentSpanId === null) {
            echo \json_encode(['event' => 'root-ended', 'valid' => Span::getCurrent()->getContext()->isValid()]), "\n";
        }
    }

    public function forceFlush(): void
    {
    }
});

$context = Span::getCurrent()->getContext();
echo \json_encode([
    'event' => 'booted',
    'trace' => $context->getTraceId() === $tracer->getTraceId()->toString(),
    'root' => $context->getSpanId() === $tracer->getRootSpan()->getSpanId()->toString(),
    'provider' => Globals::tracerProvider() instanceof TracerProvider,
]), "\n";

// Registered after the boot, each level one step later than Bootstrap's: the inner function runs after handleShutdown().
\register_shutdown_function(static function (): void {
    \register_shutdown_function(static function (): void {
        // A scope a third party left attached is detached first: what remains is what handleShutdown() left.
        $left = Context::storage()->scope();
        $left?->detach();
        echo \json_encode([
            'event' => 'finished',
            'left' => $left !== null,
            'valid' => Span::getCurrent()->getContext()->isValid(),
            'provider' => Globals::tracerProvider() instanceof TracerProvider,
        ]), "\n";
    });
});

if ($argv[2] === 'end') {
    return;
}
$span = Globals::tracerProvider()->getTracer('contrib')->spanBuilder('left')->startSpan();
Context::storage()->attach($span->storeInContext(Context::getCurrent()));
if ($argv[2] === 'exit') {
    exit(0);
}
