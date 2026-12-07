<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use Mantle\Testkit\TestCase;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\PluginLoadCollector;
use n5s\WpObservability\Phase\Mark;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\Test;

/**
 * The default naming, core's plugin_basename(), on the real plugin directories. The loop itself is unit-tested: the
 * test install has loaded its plugins before any test runs, so the hooks are fired by hand through the recording fake.
 */
final class PluginLoadCollectorTest extends TestCase
{
    #[Test]
    public function pluginsAndMuPluginsAreNamedAfterTheirFileRelativeToTheirDirectory(): void
    {
        $hooks = new RecordingHooks();
        $marks = new Marks();
        $clock = new TestClock(10_000_000_000);
        $processor = new RecordingProcessor();
        $tracer = new Tracer($clock, TraceId::generate(), true);
        $tracer->addSpanProcessor($processor);
        $tracer->startSpan('GET', SpanKind::Server, 9_000_000_000);
        (new PluginLoadCollector($hooks, $marks, $clock, new SpansLimit()))->register($tracer);

        foreach (['first.php', 'acme/acme.php'] as $file) {
            $clock->advance(1_000_000);
            $hooks->fire('mu_plugin_loaded', null, \WPMU_PLUGIN_DIR . '/' . $file);
        }
        $marks->record(Mark::end('muplugins_loaded')->name, $clock->now());
        // The second with backslashes, as a Windows install has them.
        foreach ([\WP_PLUGIN_DIR . '/hello.php', \str_replace('/', '\\', \WP_PLUGIN_DIR . '/woocommerce/woocommerce.php')] as $file) {
            $clock->advance(1_000_000);
            $hooks->fire('extra_plugin_headers', null, []);
            $clock->advance(1_000_000);
            $hooks->fire('plugin_loaded', null, $file);
        }
        $tracer->end();

        $components = [];
        foreach ($processor->spans as $span) {
            if ($span->name !== 'GET') {
                $components[$span->name] = $span->attributes->toArray();
            }
        }
        $this->assertSame([
            'acme/acme.php' => ['wp.component.type' => 'mu-plugin', 'wp.component.name' => 'acme'],
            'hello.php' => ['wp.component.type' => 'plugin', 'wp.component.name' => 'hello.php'],
            'woocommerce/woocommerce.php' => ['wp.component.type' => 'plugin', 'wp.component.name' => 'woocommerce'],
        ], $components);
    }
}
