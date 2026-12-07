<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use Mantle\Testkit\TestCase;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\OverviewCollector;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\Test;

/**
 * The root counters against what the real WordPress keeps: wpdb's query count and WP_Object_Cache's hits and misses,
 * and the CPU time against the real getrusage().
 */
final class OverviewCollectorTest extends TestCase
{
    #[Test]
    public function theRootCountsWhatWordPressCounted(): void
    {
        $hooks = new RecordingHooks();
        $tracer = new Tracer(new TestClock(10_000_000_000), TraceId::generate(), false);
        $root = $tracer->startSpan('GET', SpanKind::Server);
        (new OverviewCollector($hooks, new SpansLimit(), \getrusage(...), \getrusage()))->register($tracer);

        $hooks->fire('shutdown');
        $cpuTime = $root->getAttributes()->get('php.cpu.time_ms');
        $this->assertIsFloat($cpuTime);
        $hits = $root->getAttributes()->get('wp.object_cache.hits');
        $misses = $root->getAttributes()->get('wp.object_cache.misses');
        $queries = $root->getAttributes()->get('wp.db.num_queries');
        $this->assertIsInt($hits);
        $this->assertIsInt($misses);
        $this->assertIsInt($queries);

        \wp_cache_set('wp_observability_key', 'value', 'wp_observability');
        $this->assertSame('value', \wp_cache_get('wp_observability_key', 'wp_observability'));
        $this->assertSame('value', \wp_cache_get('wp_observability_key', 'wp_observability'));
        $this->assertFalse(\wp_cache_get('wp_observability_missing', 'wp_observability'));
        $GLOBALS['wpdb']->get_var('SELECT 1');
        // Work the process does between the two firings counts in the second.
        for ($i = 0, $hash = ''; $i < 20_000; ++$i) {
            $hash = \md5($hash);
        }
        $hooks->fire('shutdown');

        $this->assertSame($hits + 2, $root->getAttributes()->get('wp.object_cache.hits'));
        $this->assertSame($misses + 1, $root->getAttributes()->get('wp.object_cache.misses'));
        $this->assertSame($queries + 1, $root->getAttributes()->get('wp.db.num_queries'));
        $this->assertGreaterThan($cpuTime, $root->getAttributes()->get('php.cpu.time_ms'));
    }
}
