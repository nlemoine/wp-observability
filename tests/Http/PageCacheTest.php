<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

/**
 * A page served by an advanced-cache.php hit, the suite's own drop-in, as docs/browser.md (Page caches) and
 * docs/phases.md state it: PHP runs with a trace of its own, so the header is fresh, while the metas are frozen with
 * the page; the hit's trace is the root, wp.bootstrap and the drop-in's load.
 */
final class PageCacheTest extends WebTestCase
{
    #[Test]
    #[DataProvider('servers')]
    public function aHitHasAFreshHeaderAndTheMetasOfTheMiss(string $server): void
    {
        // A URI of its own, which WordPress ignores: no other test or run meets this entry.
        $uri = '/?wpobs-cache=' . \bin2hex(\random_bytes(8));
        $missParent = self::createSpanContext();
        $hitParent = self::createSpanContext();

        $miss = $this->request($server, 'GET', $uri, ['cache', 'meta'], $missParent);
        $hit = $this->request($server, 'GET', $uri, ['cache', 'meta'], $hitParent);

        $this->assertSame(200, $miss->getStatusCode());
        $this->assertSame(['miss'], $miss->getHeader('X-Wpobs-Cache'));
        $this->assertSame(200, $hit->getStatusCode());
        $this->assertSame(['hit'], $hit->getHeader('X-Wpobs-Cache'));

        // The header comes from the hit's own boot.
        $spans = self::spans($this->waitFor($hitParent));
        $root = self::root($spans, $hitParent);
        $this->assertSame(
            [\sprintf('traceparent;desc="00-%s-%s-01"', $hitParent->traceId->toString(), $root['spanId'] ?? '')],
            $hit->getHeader('Server-Timing'),
        );

        // The metas are the page's, printed by the miss.
        $this->assertSame((string) $miss->getBody(), (string) $hit->getBody(), 'the stored page');
        $this->assertSame(self::getTraceparent($miss), $this->getMeta($hit, 'traceparent'), "the miss's context");
        $this->assertStringContainsString($missParent->traceId->toString(), (string) $this->getMeta($hit, 'traceparent'));
        $this->assertSame('frontpage', $this->getMeta($hit, 'transaction-name'), "the page's name");

        // The root named after the method alone, then wp.bootstrap with the drop-in's load inside it, and nothing else.
        $this->assertSame('GET', $root['name'] ?? null);
        $this->assertSame(200, self::attributes($root)['http.response.status_code'] ?? null);
        $byName = \array_column($spans, null, 'name');
        $names = \array_keys($byName);
        \sort($names);
        $this->assertSame(['GET', 'advanced-cache.php', 'wp.bootstrap'], $names);
        $this->assertCount(3, $spans);
        $this->assertSame($root['spanId'], $byName['wp.bootstrap']['parentSpanId'] ?? null);
        $this->assertSame($byName['wp.bootstrap']['spanId'] ?? null, $byName['advanced-cache.php']['parentSpanId'] ?? null);
        // wp.bootstrap starts with the root and is closed by the package's end of the request, just before the root.
        $this->assertSame($root['startTimeUnixNano'] ?? null, $byName['wp.bootstrap']['startTimeUnixNano'] ?? null);
        $this->assertGreaterThanOrEqual((int) ($byName['advanced-cache.php']['endTimeUnixNano'] ?? null), (int) ($byName['wp.bootstrap']['endTimeUnixNano'] ?? null));
        $this->assertLessThanOrEqual((int) ($root['endTimeUnixNano'] ?? null), (int) ($byName['wp.bootstrap']['endTimeUnixNano'] ?? null));
    }

    /** The content of the page's one meta named $name; null without one. */
    private function getMeta(ResponseInterface $response, string $name): ?string
    {
        $count = \preg_match_all(\sprintf('/<meta name="%s" content="([^"]*)">/', \preg_quote($name, '/')), (string) $response->getBody(), $matches);
        $this->assertLessThan(2, $count, 'one meta ' . $name . ' at most');

        return $matches[1][0] ?? null;
    }
}
