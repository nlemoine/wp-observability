<?php

declare(strict_types=1);

use n5s\WpHookKit\Hook;
use n5s\WpObservability\Bootstrap;
use n5s\WpObservability\Clock\SystemClock;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Tests\Support\ProcessTracer;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Trace\Tracer;

use function Mantle\Testing\manager;

require_once __DIR__ . '/../vendor/autoload.php';

$rootDir = realpath(__DIR__ . '/..');

// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv
putenv("WP_CORE_DIR=$rootDir/tmp/wordpress");
putenv('WP_TESTS_USE_HTTPS=1');
// phpcs:enable

manager()
    ->before(static function (): void {
        // Calibrated right before the package's own SystemClock: two clocks calibrated far apart may disagree by tens of
        // microseconds while the wall clock is slewed. Registered before the boot, so the callback runs before the
        // package's own at the same priority, which is where wp.bootstrap would end without a candidate.
        $clock = new SystemClock();
        Hook::addAction('muplugins_loaded', static function () use ($clock): void {
            ProcessTracer::$muPluginsLoaded = $clock->now();
        }, \PHP_INT_MIN, 0);
        // No environment: defaults, no exporter. Equivalent of the wp-config.php call.
        // Without the handlers: PHPUnit pushes and pops its own around each test, and would pop one above it in its place.
        $bootstrap = Bootstrap::fromEnvironment(static fn (string $name): ?string => null)->withRethrow()->withErrorHandler(false);
        $tracer = $bootstrap->boot();
        if ($tracer instanceof Tracer) {
            $processor = new RecordingProcessor();
            $tracer->addSpanProcessor($processor);
            ProcessTracer::$bootstrap = $bootstrap;
            ProcessTracer::$tracer = $tracer;
            ProcessTracer::$processor = $processor;
            $context = $tracer->getRootSpan()->getAttributes()->get(RequestContext::ATTRIBUTE);
            ProcessTracer::$bootContext = \is_string($context) ? $context : null;
        }
    })
    // The integration tests assert Twenty Twenty-Five's templates and parts by name; WordPress's default theme changes
    // with its version.
    ->theme('twentytwentyfive')
    ->with_sqlite()
    ->install();
