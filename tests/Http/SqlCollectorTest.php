<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Http;

use n5s\WpObservability\Trace\SpanKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * SQL spans on MySQL, as docs/detail-spans.md states them: on a request drawn for the SQL detail (the sql flag sets the
 * rate to 1), one Client span per query with the connection's attributes and a text whose literals are replaced, as
 * many as the root's query count. With the SQL metric on (metrics and sql-metrics), the same spans, and each query also
 * measured as db.client.operation.duration, whose request carries no literal either.
 */
final class SqlCollectorTest extends WebTestCase
{
    /**
     * Each server without the SQL metric and with it, which reads the same queries: the server, then the flags.
     *
     * @return iterable<string, array{string, list<string>}>
     */
    public static function serversWithAndWithoutMetrics(): iterable
    {
        foreach (self::servers() as $label => [$server]) {
            yield $label => [$server, ['sql']];
            yield $label . ', metrics' => [$server, ['sql', 'metrics', 'sql-metrics']];
        }
    }

    /** @param list<string> $flags */
    #[Test]
    #[DataProvider('serversWithAndWithoutMetrics')]
    public function eachQueryIsAClientSpanWithASanitizedText(string $server, array $flags): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', $flags, $parent);

        $this->assertSame(200, $response->getStatusCode());
        $isMetrics = \in_array('metrics', $flags, true);
        // With metrics, until the metrics request is answered too: its body is checked below.
        $requests = $this->waitFor($parent, static fn (array $requests): bool => \array_filter(
            self::filter($requests, $isMetrics ? 'metrics' : 'traces'),
            static fn (array $request): bool => $request['answered_at'] !== null,
        ) !== []);
        $spans = self::spans($requests);
        $root = self::root($spans, $parent);
        $queries = \array_values(\array_filter($spans, static fn (array $span): bool => \array_key_exists('db.system.name', self::attributes($span))));
        $this->assertNotSame([], $queries, 'the request ran queries');
        $count = self::attributes($root)['wp.db.num_queries'] ?? null;
        $this->assertIsInt($count, "the root's query count");
        $this->assertCount($count, $queries, 'one span per query the root counted');
        $texts = [];
        foreach ($queries as $query) {
            $attributes = self::attributes($query);
            $text = $attributes['db.query.text'] ?? null;
            $this->assertIsString($text);
            $this->assertSame(SpanKind::Client->value, $query['kind'] ?? null, $text);
            $this->assertSame(
                ['db.system.name' => 'mysql', 'db.namespace' => 'wordpress', 'server.address' => 'database'],
                [
                    'db.system.name' => $attributes['db.system.name'] ?? null,
                    'db.namespace' => $attributes['db.namespace'] ?? null,
                    'server.address' => $attributes['server.address'] ?? null,
                ],
                $text,
            );
            $this->assertSame($attributes['db.query.summary'] ?? null, $query['name'] ?? null, 'the span is named after its summary');
            // A string literal leaves a quote, a numeric one a number standing alone (wp_2_posts is one word).
            $this->assertDoesNotMatchRegularExpression('/[\'"]|\b\d+\b/', $text, 'no literal is exported');
            $texts[] = $text;
        }
        // The main query compares its post status with a literal: the placeholder stands in its place.
        $this->assertNotSame([], \preg_grep('/wp_posts\.post_status = \?/', $texts), 'the main query is exported with its placeholders');
        // Without the metric, no absence is read here: under PHP-FPM a metrics request would leave after the traces
        // answer. MetricsTest reads it where the response's end is PHP's.
        if ($isMetrics) {
            $this->assertSame(['traces', 'metrics'], \array_column($requests, 'signal'));
            $measured = 0;
            foreach (self::metrics($requests) as $metric) {
                if ($metric['name'] === 'db.client.operation.duration') {
                    $measured += \array_sum(\array_column((array) ($metric['histogram']['dataPoints'] ?? []), 'count'));
                }
            }
            $this->assertSame($count, $measured, 'each query measured once');
            // The text and the server stay on the spans: neither key is anywhere in the metrics request (no outgoing call
            // here, whose point would carry server.address).
            $metrics = (string) \json_encode(self::filter($requests, 'metrics')[0]['body']);
            $this->assertStringNotContainsString('db.query.text', $metrics);
            $this->assertStringNotContainsString('server.address', $metrics);
        }
    }
}
