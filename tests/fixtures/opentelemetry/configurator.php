<?php

/**
 * Child process of ConfiguratorTest: activates the bridge where open-telemetry/api is missing, or replaced by the copies
 * of its types in this directory, grown one way. The autoloader serves the package's src/ and psr/log only, then the
 * copies: a guard that loaded a class of the bridge there would be a fatal error, and the child would die. Prints each
 * log record, then the classes of the bridge that were loaded, as JSON lines.
 *
 * Arguments: the repository's root; "" for no API, else a directory of grown types here ("grown-method",
 * "grown-parameter", "grown-abstract"), its other types taken from api/; optionally "load" to load the bridge's Span
 * after the activation, which the grown abstract Span makes a fatal error (the control of the test).
 *
 * "grown-meter" is the installed API (vendor/open-telemetry) with its MeterInterface grown by one method, and a boot
 * that exports metrics: the child then also prints the class of each provider Globals answers with; "load" loads the
 * bridge's Meter there. "installed" is the installed API on a boot without metrics, "installed-meter" the same with
 * metrics: both print the providers too.
 */

declare(strict_types=1);

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\CustomCollector;
use n5s\WpObservability\Metrics\CustomMeter;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\OpenTelemetry\Counter;
use n5s\WpObservability\OpenTelemetry\Histogram;
use n5s\WpObservability\OpenTelemetry\Meter as BridgeMeter;
use n5s\WpObservability\OpenTelemetry\MeterProvider;
use n5s\WpObservability\OpenTelemetry\Configurator;
use n5s\WpObservability\OpenTelemetry\Span;
use n5s\WpObservability\OpenTelemetry\SpanBuilder;
use n5s\WpObservability\OpenTelemetry\Tracer as BridgeTracer;
use n5s\WpObservability\OpenTelemetry\TracerProvider;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Trace\AttributesFactory;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use OpenTelemetry\API\Globals;
use Psr\Log\AbstractLogger;

$root = $argv[1];
$api = $argv[2] ?? '';
$directories = [
    'n5s\\WpObservability\\' => [$root . '/src/'],
    'Psr\\Log\\' => [$root . '/vendor/psr/log/src/'],
];
$isInstalled = in_array($api, ['grown-meter', 'installed', 'installed-meter'], true);
if ($isInstalled) {
    $directories['OpenTelemetry\\API\\'] = [__DIR__ . '/' . ($api === 'grown-meter' ? 'grown-meter' : 'api-none') . '/API/', $root . '/vendor/open-telemetry/api/'];
    $directories['OpenTelemetry\\Context\\'] = [$root . '/vendor/open-telemetry/context/'];
} elseif ($api !== '') {
    $directories['OpenTelemetry\\'] = [__DIR__ . '/' . $api . '/', __DIR__ . '/api/'];
}
spl_autoload_register(static function (string $class) use ($directories): void {
    foreach ($directories as $prefix => $paths) {
        if (!str_starts_with($class, $prefix)) {
            continue;
        }
        foreach ($paths as $path) {
            $file = $path . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;

                return;
            }
        }
    }
});

$clock = new TestClock(1_000_000_000);
$tracer = new Tracer($clock, TraceId::generate(), true);
$tracer->startSpan('GET');
$collector = new CustomCollector(new Marks(), $clock, new SpansLimit(), new BacktraceFactory());
$collector->register($tracer);
$logger = new class extends AbstractLogger {
    /** @param array<mixed> $context */
    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        echo json_encode(['event' => 'log', 'level' => $level, 'message' => (string) $message]), "\n";
    }
};

$rescue = new Rescue($logger, true);
$meter = in_array($api, ['grown-meter', 'installed-meter'], true) ? new CustomMeter(new Meter($clock), new AttributesFactory(), $rescue) : null;
(new Configurator($tracer, $collector, $clock, $rescue, $logger, meter: $meter))->activate();

$bridge = [TracerProvider::class, BridgeTracer::class, SpanBuilder::class, Span::class, MeterProvider::class, BridgeMeter::class, Counter::class, Histogram::class];
echo json_encode(['event' => 'activated', 'loaded' => array_values(array_filter($bridge, static fn (string $class): bool => class_exists($class, false)))]), "\n";
if ($isInstalled) {
    echo json_encode(['event' => 'providers', 'tracer' => Globals::tracerProvider()::class, 'meter' => Globals::meterProvider()::class]), "\n";
}

if (($argv[3] ?? '') === 'load') {
    class_exists($api === 'grown-meter' ? BridgeMeter::class : Span::class);
    echo json_encode(['event' => 'loaded']), "\n";
}
