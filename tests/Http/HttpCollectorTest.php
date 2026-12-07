<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Http;

use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\StatusCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * An outgoing call through the WordPress HTTP API, as docs/detail-spans.md states it: the must-use plugin's
 * wp_remote_get() to the receiver (the http flag) gives one Client span named after its method, with its status code,
 * its query value redacted, and attributed to the must-use plugin's file. With metrics on, the same span, and the call
 * also measured as http.client.request.duration, whose request carries the query value no more than the spans'.
 */
final class HttpCollectorTest extends WebTestCase
{
    /**
     * Each server without metrics and with them, which measure the same call: the server, then the flags.
     *
     * @return iterable<string, array{string, list<string>}>
     */
    public static function serversWithAndWithoutMetrics(): iterable
    {
        foreach (self::servers() as $label => [$server]) {
            yield $label => [$server, ['http']];
            yield $label . ', metrics' => [$server, ['http', 'metrics']];
        }
    }

    /** @param list<string> $flags */
    #[Test]
    #[DataProvider('serversWithAndWithoutMetrics')]
    public function anOutgoingCallIsAClientSpanWithItsQueryRedacted(string $server, array $flags): void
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
        // Without metrics, no absence is read here: under PHP-FPM a metrics request would leave after the traces answer.
        // MetricsTest reads it where the response's end is PHP's.
        if ($isMetrics) {
            $this->assertSame(['traces', 'metrics'], \array_column($requests, 'signal'));
            $this->assertSame(['http.client.request.duration'], \array_values(\array_intersect(\array_column(self::metrics($requests), 'name'), ['http.client.request.duration'])), 'the call measured');
        }
        $calls = \array_values(\array_filter(self::spans($requests), static fn (array $span): bool => \array_key_exists('url.full', self::attributes($span))));
        $this->assertCount(1, $calls, 'one span for the one call');
        $this->assertSame('GET receiver', $calls[0]['name'] ?? null);
        $this->assertSame(SpanKind::Client->value, $calls[0]['kind'] ?? null);
        $this->assertSame(['code' => StatusCode::Unset->value], $calls[0]['status'] ?? null);
        $attributes = self::attributes($calls[0]);
        $expected = [
            'http.request.method' => 'GET',
            'url.full' => 'http://receiver:4318/ping?token=REDACTED',
            'server.address' => 'receiver',
            'server.port' => 4318,
            'http.response.status_code' => 200,
            'wp.component.type' => 'mu-plugin',
            'wp.component.name' => 'wpobs-flags.php',
            'code.file.path' => 'wp-content/mu-plugins/wpobs-flags.php',
        ];
        $this->assertSame($expected, \array_map(static fn (string $key): mixed => $attributes[$key] ?? null, \array_combine(\array_keys($expected), \array_keys($expected))));
        // The value the plugin sent is nowhere in what left the site, the metrics request included.
        foreach ($requests as $request) {
            $this->assertStringNotContainsString('token=wpobs-flags', (string) \json_encode($request['body']));
        }
    }
}
