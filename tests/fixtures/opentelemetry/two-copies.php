<?php

/**
 * Child process of ConfiguratorTest: the site's open-telemetry/api (the one Composer installed) and a plugin bundling
 * an unprefixed 1.0.3 copy, whose autoloader is registered after the boot and prepended, as Composer registers its
 * loaders. The plugin's copy is api-1.0/: the API's own implementers of the types the bridge guards, written against
 * the 1.0 interfaces. Boots with the bridge on an unsampled request, asks the API for a tracer and a span during the
 * request and again after ShutdownHandler::handleShutdown(), and prints the classes it got as JSON lines.
 *
 * Arguments: the Composer autoloader.
 */

declare(strict_types=1);

use n5s\WpObservability\Bootstrap;
use OpenTelemetry\API\Globals;

require $argv[1];

$tracer = Bootstrap::fromEnvironment(static fn (string $name): ?string => $name === 'OTEL_TRACES_SAMPLER' ? 'always_off' : null)
    ->withFastcgiFinishRequest(false)
    ->withOpenTelemetry()
    ->boot();
if ($tracer === null) {
    exit(1);
}

spl_autoload_register(static function (string $class): void {
    $file = __DIR__ . '/api-1.0/' . str_replace('\\', '/', substr($class, strlen('OpenTelemetry\\'))) . '.php';
    if (str_starts_with($class, 'OpenTelemetry\\') && is_file($file)) {
        require $file;
    }
}, true, true);

$ask = static function (string $event): void {
    $tracer = Globals::tracerProvider()->getTracer('Redis');
    $span = $tracer->spanBuilder('get')->startSpan();
    $span->end();
    // Which copy each class came from: the site's lives under vendor/, the plugin's here.
    $copy = static fn (object $object): string => str_contains((string) (new \ReflectionClass($object))->getFileName(), '/vendor/') ? 'site' : 'plugin';
    echo json_encode(['event' => $event, 'tracer' => $copy($tracer), 'span' => $copy($span)]), "\n";
};
$ask('request');
register_shutdown_function(static function () use ($ask): void {
    register_shutdown_function(static fn () => $ask('finished'));
});
