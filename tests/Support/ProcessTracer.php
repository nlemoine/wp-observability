<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

use n5s\WpObservability\Bootstrap;
use n5s\WpObservability\Trace\Tracer;

/**
 * Test-side holder for the tracer booted before WordPress loads (manager()->before()). The package
 * itself holds no static state; this static lives in the test suite only.
 */
final class ProcessTracer
{
    public static ?Bootstrap $bootstrap = null;

    public static ?Tracer $tracer = null;

    public static ?RecordingProcessor $processor = null;

    /** wp.context right after boot(): the live root span is corrected later by REST, admin and ajax tests, through boot-time hooks that persist across tests. */
    public static ?string $bootContext = null;

    /** The start of muplugins_loaded, before the package's own callbacks there, on a clock calibrated next to its own. */
    public static ?int $muPluginsLoaded = null;
}
