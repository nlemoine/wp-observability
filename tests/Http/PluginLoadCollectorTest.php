<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Plugin load spans on a real install, as docs/detail-spans.md states them: one span per load, named after the plugin
 * file, under wp.plugins. The site has one must-use plugin (the flags' reader) and, with the query-monitor flag, Query
 * Monitor active for the request.
 */
final class PluginLoadCollectorTest extends WebTestCase
{
    #[Test]
    #[DataProvider('servers')]
    public function eachPluginLoadIsASpanUnderPlugins(string $server): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', ['query-monitor'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $spans = self::spans($this->waitFor($parent));
        $root = self::root($spans, $parent);
        $plugins = self::span(self::children($spans, $root), 'wp.plugins');
        $expected = [
            'wpobs-flags.php' => ['wp.component.type' => 'mu-plugin', 'wp.component.name' => 'wpobs-flags.php'],
            'query-monitor/query-monitor.php' => ['wp.component.type' => 'plugin', 'wp.component.name' => 'query-monitor'],
        ];
        $loads = [];
        foreach ($expected as $name => $attributes) {
            $load = self::span($spans, $name);
            $this->assertSame($attributes, self::attributes($load), $name);
            $this->assertSame($plugins['spanId'], $load['parentSpanId'] ?? null, $name . ' is under wp.plugins');
            $this->assertGreaterThanOrEqual((int) $plugins['startTimeUnixNano'], (int) $load['startTimeUnixNano'], $name . ' starts inside wp.plugins');
            $this->assertLessThanOrEqual((int) $plugins['endTimeUnixNano'], (int) $load['endTimeUnixNano'], $name . ' ends inside wp.plugins');
            $loads[] = $load;
        }
        $this->assertLessThanOrEqual((int) $loads[1]['startTimeUnixNano'], (int) $loads[0]['endTimeUnixNano'], 'the must-use plugin loads before the plugins');
    }
}
