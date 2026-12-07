<?php

/**
 * Child process of TraceContextProcessorTest: the processor where Monolog is missing. The autoloader serves the
 * package's src/ and psr/log only, so a load of anything of Monolog would be a fatal error. Prints one JSON line: the
 * array the processor returned before a boot, the one it returned with a trace, and the Monolog classes loaded.
 *
 * Argument: the repository's root.
 */

declare(strict_types=1);

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\Collectors;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Monolog\TraceContextProcessor;
use n5s\WpObservability\Observability;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;

$root = $argv[1];
$directories = [
    'n5s\\WpObservability\\' => $root . '/src/',
    'Psr\\Log\\' => $root . '/vendor/psr/log/src/',
];
spl_autoload_register(static function (string $class) use ($directories): void {
    foreach ($directories as $prefix => $path) {
        if (str_starts_with($class, $prefix)) {
            $file = $path . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
        }
    }
});

$record = ['message' => 'Order paid', 'context' => [], 'extra' => ['order' => 12]];
$before = (new TraceContextProcessor())($record);

$clock = new TestClock(1_000_000_000);
$tracer = new Tracer($clock, TraceId::fromString('0af7651916cd43dd8448eb211c80319c'), true);
$tracer->startSpan('GET');
$rescue = new Rescue();
$observability = new Observability($rescue, $clock, new Collectors(), new WpHookKitHooks($rescue), $tracer);
$after = (new TraceContextProcessor($observability))($record);

$monolog = array_values(array_filter(
    [...get_declared_classes(), ...get_declared_interfaces()],
    static fn (string $class): bool => str_starts_with($class, 'Monolog\\'),
));
echo json_encode(['before' => $before, 'after' => $after, 'monolog' => $monolog], \JSON_THROW_ON_ERROR), "\n";
