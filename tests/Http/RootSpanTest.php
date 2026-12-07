<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Who asked, on the root span, as docs/root-span.md (Who asked) states it, and what each server really hands PHP. Found
 * on the suite's images (2026-12-01), not assumed: both join a header sent twice into one value ("first, second"), drop a
 * header whose name holds an underscore, and pass Content-Type, Content-Length and a Basic Authorization header to PHP.
 * The Apache image of the official WordPress images enables mod_remoteip with X-Forwarded-For and every private range as an internal
 * proxy: a request from the Docker network gets the header's last address as REMOTE_ADDR, and PHP sees the header
 * holding only the entries it did not use (none for one address). nginx with PHP-FPM keeps the peer's address and passes
 * the header as sent.
 */
final class RootSpanTest extends WebTestCase
{
    private const string SECRET = 'planted-secret-4f7a';

    private const string FORWARDED = '198.51.100.1';

    /** @return array<string, string> */
    private function visitorHeaders(): array
    {
        return [
            'User-Agent' => 'wpobs-http/1.0 (+https://example.org/bot)',
            // Two lines: the client's keys are case-sensitive, the server's are not.
            'X-Wpobs-Repeat' => 'first',
            'x-wpobs-repeat' => 'second',
            'X_Wpobs_Under' => 'under',
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Authorization' => 'Basic ' . \base64_encode('alice:' . self::SECRET),
            'Referer' => 'https://shop.test/cart/?coupon=' . self::SECRET,
            'X-Forwarded-For' => self::FORWARDED,
        ];
    }

    /**
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    private function headerAttributes(array $attributes): array
    {
        return \array_filter($attributes, static fn (string $key): bool => \str_starts_with($key, 'http.request.header.'), \ARRAY_FILTER_USE_KEY);
    }

    #[Test]
    #[DataProvider('servers')]
    public function theRootCarriesWhoAskedAsTheServerHandsIt(string $server): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'POST', '/', ['client-address', 'capture-headers'], $parent, $this->visitorHeaders(), 'a=1');

        $this->assertSame(200, $response->getStatusCode());
        $requests = $this->waitFor($parent);
        $attributes = self::attributes(self::root(self::spans($requests), $parent));
        $this->assertSame('wpobs-http/1.0 (+https://example.org/bot)', $attributes['user_agent.original'] ?? null);
        $address = $attributes['client.address'] ?? null;
        $this->assertIsString($address);
        $this->assertNotFalse(\filter_var($address, \FILTER_VALIDATE_IP), 'an address of the Docker network, or the restored one');
        $headers = [
            'http.request.header.x-wpobs-repeat' => ['first, second'],
            'http.request.header.content-type' => ['application/x-www-form-urlencoded'],
            'http.request.header.content-length' => ['3'],
            'http.request.header.authorization' => ['REDACTED'],
            'http.request.header.referer' => ['https://shop.test/cart/?coupon=REDACTED'],
        ];
        // Apache: mod_remoteip restored the header's address and consumed the header. nginx: the peer, and the header.
        $isRestored = $server === 'apache';
        $this->assertSame($isRestored, $address === self::FORWARDED);
        if (!$isRestored) {
            $headers['http.request.header.x-forwarded-for'] = [self::FORWARDED];
        }
        $this->assertSame($headers, $this->headerAttributes($attributes), 'x-wpobs-under never reaches PHP');
        $this->assertStringNotContainsString(self::SECRET, (string) \json_encode($requests));
        $this->assertStringNotContainsString(\base64_encode('alice:' . self::SECRET), (string) \json_encode($requests));
    }

    #[Test]
    #[DataProvider('servers')]
    public function aForwardedChainOfTwoAddresses(string $server): void
    {
        $parent = self::createSpanContext();

        $this->request($server, 'GET', '/', ['client-address', 'capture-headers'], $parent, ['X-Forwarded-For' => '203.0.113.9, ' . self::FORWARDED]);

        $attributes = self::attributes(self::root(self::spans($this->waitFor($parent)), $parent));
        $address = $attributes['client.address'] ?? null;
        $header = $attributes['http.request.header.x-forwarded-for'] ?? null;
        // Found on the Apache image: mod_remoteip takes the last entry, which no trusted proxy vouches for either, and
        // leaves PHP the entries it did not use. nginx: the peer, and the chain as sent.
        $expected = [
            'apache' => [self::FORWARDED, ['203.0.113.9']],
            'nginx' => ['the peer', ['203.0.113.9, ' . self::FORWARDED]],
        ];
        $isPeer = \is_string($address) && \filter_var($address, \FILTER_VALIDATE_IP) !== false && !\in_array($address, ['203.0.113.9', self::FORWARDED], true);
        $this->assertSame($expected[$server], [$isPeer ? 'the peer' : $address, $header]);
    }

    #[Test]
    #[DataProvider('servers')]
    public function withoutTheOptionsOnlyTheUserAgentIsWritten(string $server): void
    {
        $parent = self::createSpanContext();

        $this->request($server, 'POST', '/', [], $parent, $this->visitorHeaders(), 'a=1');

        $attributes = self::attributes(self::root(self::spans($this->waitFor($parent)), $parent));
        $this->assertSame('wpobs-http/1.0 (+https://example.org/bot)', $attributes['user_agent.original'] ?? null);
        $this->assertArrayNotHasKey('client.address', $attributes);
        $this->assertSame([], $this->headerAttributes($attributes));
    }

    #[Test]
    #[DataProvider('servers')]
    public function aPageCacheHitCarriesThem(string $server): void
    {
        // A URI of its own, which WordPress ignores: no other test or run meets this entry.
        $uri = '/?wpobs-cache=' . \bin2hex(\random_bytes(8));
        $flags = ['cache', 'client-address', 'capture-headers'];
        $this->request($server, 'GET', $uri, $flags, null, ['Referer' => 'https://shop.test/']);
        $parent = self::createSpanContext();

        $hit = $this->request($server, 'GET', $uri, $flags, $parent, ['Referer' => 'https://shop.test/', 'User-Agent' => 'wpobs-http/1.0']);

        $this->assertSame(['hit'], $hit->getHeader('X-Wpobs-Cache'));
        $attributes = self::attributes(self::root(self::spans($this->waitFor($parent)), $parent));
        $this->assertSame('wpobs-http/1.0', $attributes['user_agent.original'] ?? null);
        $this->assertIsString($attributes['client.address'] ?? null);
        $this->assertSame(['https://shop.test/'], $attributes['http.request.header.referer'] ?? null);
    }

    #[Test]
    public function aWpCliRunCarriesNoneOfThem(): void
    {
        $parent = self::createSpanContext();

        // Under the CLI the environment is $_SERVER: the forwarded header is there for the package to ignore.
        [$exitCode, , $errors] = self::getCompose()->exec('wpcli', ['wp', 'option', 'get', 'blogname'], [
            'TRACEPARENT' => $parent->toTraceparent(),
            'WPOBS_FLAGS' => 'client-address,capture-headers',
            'HTTP_X_FORWARDED_FOR' => self::FORWARDED,
        ]);

        $this->assertSame(0, $exitCode, $errors);
        $attributes = self::attributes(self::root(self::spans($this->waitFor($parent)), $parent));
        $this->assertSame('wpcli', $attributes['wp.context'] ?? null);
        $this->assertArrayNotHasKey('client.address', $attributes);
        $this->assertArrayNotHasKey('user_agent.original', $attributes);
        $this->assertSame([], $this->headerAttributes($attributes));
    }
}
