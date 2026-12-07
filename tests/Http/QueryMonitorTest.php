<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Query Monitor beside the package, active for one request and shown to an administrator: its output stays where it
 * is without the package, after the page and before the shutdown action's last callback and a plugin's shutdown
 * function, after which the package finishes the request; the request is still exported, with Query Monitor's load.
 * Query Monitor runs without its db.php drop-in (the flag activates it as a plugin for the request). With the SQL metric
 * on, both read the queries WordPress keeps, and neither takes them from the other.
 */
final class QueryMonitorTest extends WebTestCase
{
    private const string CONTAINER = '<div id="query-monitor-container"';

    #[Test]
    #[DataProvider('servers')]
    public function itsOutputComesBeforeTheShutdownMarkersWithAndWithoutThePackage(string $server): void
    {
        $cookie = $this->loginUser($server);
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', ['query-monitor', 'shutdown'], $parent, ['Cookie' => $cookie]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotNull(self::getTraceparent($response), 'the package booted');
        $this->assertOutputOrder((string) $response->getBody());
        $spans = self::spans($this->waitFor($parent));
        $root = self::root($spans, $parent);
        $this->assertContains('wp.shutdown', self::names(self::children($spans, $root)));
        $this->assertContains('query-monitor/query-monitor.php', self::names($spans), "Query Monitor's load span");

        $withoutPackage = $this->request($server, 'GET', '/', ['query-monitor', 'shutdown', 'no-package'], headers: ['Cookie' => $cookie]);

        $this->assertSame(200, $withoutPackage->getStatusCode());
        $this->assertSame([], $withoutPackage->getHeader('Server-Timing'), 'the package did not boot');
        $this->assertOutputOrder((string) $withoutPackage->getBody());
    }

    /**
     * A warning beside Query Monitor's error handler, which loads with the plugins: the package's handler is back on
     * top at the end of plugins_loaded, captures the warning and hands it on. The record is exported before the spans,
     * as without Query Monitor, and Query Monitor still lists the warning.
     */
    #[Test]
    #[DataProvider('servers')]
    public function aRecordIsExportedBesideQueryMonitor(string $server): void
    {
        $cookie = $this->loginUser($server);
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', ['query-monitor', 'warning'], $parent, ['Cookie' => $cookie]);

        $this->assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        $html = \strpos($body, '</html>');
        $this->assertNotFalse($html, 'the page is complete');
        $this->assertStringContainsString(self::CONTAINER, $body, "Query Monitor's output is in the body");
        // Query Monitor's data, printed after the page for its panel.
        $this->assertStringContainsString('"message":"wpobs-flags warning"', \substr($body, $html), 'Query Monitor lists the warning');
        $requests = $this->waitFor($parent);
        $this->assertSame(['logs', 'traces'], \array_column($requests, 'signal'), 'one logs request, then one traces request');
        $records = self::records($requests);
        $this->assertCount(1, $records);
        $this->assertSame(['stringValue' => 'Warning: wpobs-flags warning'], $records[0]['body'] ?? null);
        $this->assertSame($parent->traceId->toString(), $records[0]['traceId'] ?? null);
    }

    /**
     * The SQL metric beside Query Monitor, which defines SAVEQUERIES itself when it is undefined and lists the queries
     * WordPress keeps: the package armed it first, Query Monitor's define() raises no warning (no log record, nothing
     * logged: the end-of-class check), its panel lists its queries, and the histogram counts every query of the
     * request, those Query Monitor runs after listing the others included.
     */
    #[Test]
    #[DataProvider('servers')]
    public function theSqlMetricCountsEveryQueryBesideQueryMonitor(string $server): void
    {
        $cookie = $this->loginUser($server);
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', ['query-monitor', 'metrics', 'sql-metrics'], $parent, ['Cookie' => $cookie]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['true'], $response->getHeader('X-Wpobs-Savequeries'), 'defined before Query Monitor loads');
        $body = (string) $response->getBody();
        $html = \strpos($body, '</html>');
        $this->assertNotFalse($html, 'the page is complete');
        $this->assertStringContainsString(self::CONTAINER, $body, "Query Monitor's output is in the body");
        // Query Monitor's data, printed after the page for its panel: the queries it read from $wpdb->queries.
        $data = \substr($body, $html);
        $this->assertSame(1, \preg_match('/"db_queries":\{"enabled":true,"data":\{.*?"total_qs":(\d+)/', $data, $matches), "Query Monitor's queries panel");
        $listed = (int) $matches[1];
        $this->assertGreaterThan(0, $listed);
        $this->assertSame($listed, \substr_count($data, '"sql":'), 'one row per query it counted');
        $requests = $this->waitFor($parent, static fn (array $requests): bool => \array_filter(self::filter($requests, 'metrics'), static fn (array $request): bool => $request['answered_at'] !== null) !== []);
        $this->assertSame(['traces', 'metrics'], \array_column($requests, 'signal'), 'no log record');
        $measured = 0;
        $queries = 0;
        foreach (self::metrics($requests) as $metric) {
            $measured += $metric['name'] === 'db.client.operation.duration' ? \array_sum(\array_column((array) ($metric['histogram']['dataPoints'] ?? []), 'count')) : 0;
            $queries += $metric['name'] === 'wp.db.queries' ? (int) ($metric['sum']['dataPoints'][0]['asInt'] ?? 0) : 0;
        }
        $this->assertSame($queries, $measured, 'every query the request counted');
        $this->assertGreaterThanOrEqual($listed, $measured, 'what Query Monitor lists, and what runs after it');
    }

    /** The page, then Query Monitor's container, then the two shutdown markers ending the body. */
    private function assertOutputOrder(string $body): void
    {
        $html = \strpos($body, '</html>');
        $container = \strpos($body, self::CONTAINER);
        $this->assertNotFalse($html, 'the page is complete');
        $this->assertNotFalse($container, "Query Monitor's output is in the body");
        $this->assertSame(1, \substr_count($body, self::CONTAINER), "Query Monitor's output once");
        $this->assertGreaterThan($html, $container, "Query Monitor's output follows the page");
        $this->assertStringEndsWith(self::SHUTDOWN_MARKERS, $body, 'the shutdown markers end the body');
        $this->assertLessThan(\strlen($body) - \strlen(self::SHUTDOWN_MARKERS), $container, "Query Monitor's output comes before the markers");
    }
}
