<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Request;

use n5s\WpObservability\Request\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RequestTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $server;

    protected function setUp(): void
    {
        $this->server = $_SERVER;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
    }

    #[Test]
    public function fromGlobalsReadsAnHttpRequest(): void
    {
        $_SERVER = [
            'REQUEST_METHOD' => 'post',
            'REQUEST_URI' => '/product/shoe/?ref=a&b=2',
            'HTTPS' => 'on',
            'HTTP_HOST' => 'shop.test',
            'SCRIPT_NAME' => '/index.php',
            'HTTP_TRACEPARENT' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            'HTTP_TRACESTATE' => 'rojo=00f067aa0ba902b7, congo=t61rcWkgMzE',
        ];

        $request = Request::createFromGlobals();

        $this->assertSame('POST', $request->method);
        $this->assertSame('post', $request->methodOriginal);
        $this->assertSame('https', $request->scheme);
        $this->assertSame('shop.test', $request->host);
        $this->assertNull($request->port);
        $this->assertSame('/product/shoe/', $request->path);
        $this->assertSame('ref=a&b=2', $request->query);
        $this->assertSame('/index.php', $request->scriptName);
        $this->assertSame('00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01', $request->traceparent);
        $this->assertSame('rojo=00f067aa0ba902b7, congo=t61rcWkgMzE', $request->tracestate, 'as received, unparsed');
        $this->assertSame('a', $request->getQueryParameter('ref'));
        $this->assertNull($request->getQueryParameter('missing'));
    }

    #[Test]
    public function fromGlobalsToleratesTheCli(): void
    {
        $_SERVER = ['SCRIPT_NAME' => 'vendor/bin/phpunit'];

        $request = Request::createFromGlobals();

        $this->assertNull($request->method);
        $this->assertNull($request->methodOriginal);
        $this->assertSame('http', $request->scheme);
        $this->assertSame('', $request->host);
        $this->assertNull($request->port);
        $this->assertSame('/', $request->path);
        $this->assertSame('', $request->query);
        $this->assertNull($request->traceparent);
        $this->assertNull($request->tracestate);
        $this->assertNull($request->clientAddress);
        $this->assertNull($request->userAgent);
        $this->assertSame([], $request->headers);
    }

    /** @return iterable<string, array{mixed, ?string}> */
    public static function remoteAddresses(): iterable
    {
        yield 'IPv4' => ['203.0.113.7', '203.0.113.7'];
        yield 'IPv6' => ['2001:db8::1', '2001:db8::1'];
        yield 'IPv4-mapped IPv6, as PHP gives it' => ['::ffff:203.0.113.7', '::ffff:203.0.113.7'];
        yield 'loopback' => ['127.0.0.1', '127.0.0.1'];
        yield 'empty' => ['', null];
        yield 'a list copied from a forwarded header' => ['203.0.113.7, 10.0.0.1', null];
        yield 'text' => ['localhost', null];
        yield 'a UNIX socket path' => ['/run/php/php-fpm.sock', null];
        yield 'surrounding whitespace' => [' 203.0.113.7', null];
        yield 'an address and a port' => ['203.0.113.7:443', null];
        yield 'an IPv6 zone' => ['fe80::1%eth0', null];
        yield 'an array' => [['203.0.113.7'], null];
        yield 'an int' => [2130706433, null];
    }

    #[Test]
    #[DataProvider('remoteAddresses')]
    public function theClientAddressIsRemoteAddrWhenItIsAnIpAddress(mixed $address, ?string $expected): void
    {
        $_SERVER = ['REMOTE_ADDR' => $address];

        $this->assertSame($expected, Request::createFromGlobals()->clientAddress);
    }

    #[Test]
    public function noForwardedHeaderIsReadForTheClientAddress(): void
    {
        $_SERVER = ['HTTP_X_FORWARDED_FOR' => '198.51.100.1', 'HTTP_CLIENT_IP' => '198.51.100.2', 'HTTP_X_REAL_IP' => '198.51.100.3', 'HTTP_FORWARDED' => 'for=198.51.100.4'];

        $this->assertNull(Request::createFromGlobals()->clientAddress);

        $_SERVER['REMOTE_ADDR'] = '10.0.0.1';
        $this->assertSame('10.0.0.1', Request::createFromGlobals()->clientAddress);
    }

    /** @return iterable<string, array{mixed, ?string}> */
    public static function userAgents(): iterable
    {
        yield 'a browser' => ['Mozilla/5.0 (X11; Linux x86_64) Firefox/133.0', 'Mozilla/5.0 (X11; Linux x86_64) Firefox/133.0'];
        yield 'as received, not trimmed' => [' curl/8.0 ', ' curl/8.0 '];
        yield 'empty' => ['', null];
        yield 'an array' => [['curl/8.0'], null];
        yield 'absent' => [null, null];
    }

    #[Test]
    #[DataProvider('userAgents')]
    public function theUserAgentIsTheHeaderAsReceived(mixed $userAgent, ?string $expected): void
    {
        $_SERVER = $userAgent === null ? [] : ['HTTP_USER_AGENT' => $userAgent];

        $this->assertSame($expected, Request::createFromGlobals()->userAgent);
    }

    #[Test]
    public function aLongUserAgentIsKeptWhole(): void
    {
        $_SERVER = ['HTTP_USER_AGENT' => \str_repeat('a', 10_000)];

        $this->assertSame(\str_repeat('a', 10_000), Request::createFromGlobals()->userAgent, 'the cut is the root span\'s');
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>, array<int|string, string>}> */
    public static function headers(): iterable
    {
        yield 'a hyphenated name' => [['HTTP_X_FORWARDED_FOR' => '203.0.113.7, 10.0.0.1'], ['x-forwarded-for'], ['x-forwarded-for' => '203.0.113.7, 10.0.0.1']];
        yield 'a name in any case' => [['HTTP_X_FORWARDED_FOR' => 'a'], ['X-Forwarded-For'], ['x-forwarded-for' => 'a']];
        yield 'an underscore reads the same key' => [['HTTP_X_FOO' => 'a'], ['x_foo'], ['x_foo' => 'a']];
        yield 'content-type unprefixed' => [['CONTENT_TYPE' => 'application/json'], ['content-type'], ['content-type' => 'application/json']];
        yield 'content-type prefixed' => [['HTTP_CONTENT_TYPE' => 'text/plain'], ['content-type'], ['content-type' => 'text/plain']];
        yield 'content-type with both, the unprefixed one wins' => [['CONTENT_TYPE' => 'application/json', 'HTTP_CONTENT_TYPE' => 'text/plain'], ['content-type'], ['content-type' => 'application/json']];
        yield 'content-length unprefixed' => [['CONTENT_LENGTH' => '42'], ['content-length'], ['content-length' => '42']];
        yield 'content-md5 unprefixed' => [['CONTENT_MD5' => 'abc'], ['content-md5'], ['content-md5' => 'abc']];
        yield 'another name never reads an unprefixed key' => [['ACCEPT' => 'x'], ['accept'], []];
        yield 'absent' => [['HTTP_ACCEPT' => 'x'], ['referer'], []];
        yield 'empty' => [['HTTP_REFERER' => ''], ['referer'], []];
        yield 'an array' => [['HTTP_REFERER' => ['https://a.test/']], ['referer'], []];
        yield 'an int' => [['CONTENT_LENGTH' => 42], ['content-length'], []];
        yield 'a name twice' => [['HTTP_ACCEPT' => 'x'], ['accept', 'Accept'], ['accept' => 'x']];
        yield 'several, in the order given' => [['HTTP_ACCEPT' => 'x', 'HTTP_REFERER' => 'r'], ['referer', 'accept'], ['referer' => 'r', 'accept' => 'x']];
        yield 'an all-digit name, an int key' => [['HTTP_123' => 'x'], ['123'], [123 => 'x']];
        yield 'the value as received' => [['HTTP_ACCEPT' => " a\xFF "], ['accept'], ['accept' => " a\xFF "]];
    }

    /**
     * @param array<string, mixed> $server
     * @param list<string> $names
     * @param array<int|string, string> $expected
     */
    #[Test]
    #[DataProvider('headers')]
    public function theNamedHeadersAreReadByKey(array $server, array $names, array $expected): void
    {
        $_SERVER = $server;

        $this->assertSame($expected, Request::createFromGlobals(...$names)->headers);
    }

    #[Test]
    public function noNameReadsNoHeader(): void
    {
        $_SERVER = ['HTTP_ACCEPT' => 'x', 'CONTENT_TYPE' => 'text/plain'];

        $this->assertSame([], Request::createFromGlobals()->headers);
    }

    #[Test]
    public function onlyTheNamedHeadersAreReadAmongThousands(): void
    {
        $_SERVER = [];
        for ($i = 0; $i < 5000; ++$i) {
            $_SERVER['HTTP_X_PLANTED_' . $i] = 'planted-' . $i;
        }
        $_SERVER['HTTP_ACCEPT'] = 'x';

        $this->assertSame(['accept' => 'x', 'x-planted-4999' => 'planted-4999'], Request::createFromGlobals('accept', 'x-planted-4999')->headers);
    }

    #[Test]
    public function aNonStringTraceContextHeaderCountsAsAbsent(): void
    {
        $_SERVER = ['HTTP_TRACEPARENT' => ['00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01'], 'HTTP_TRACESTATE' => ['rojo=1']];

        $request = Request::createFromGlobals();

        $this->assertNull($request->traceparent);
        $this->assertNull($request->tracestate);
    }

    #[Test]
    public function aTracestateWithoutTraceparentIsKeptForThePropagatorToDiscard(): void
    {
        $_SERVER = ['HTTP_TRACESTATE' => 'rojo=1'];

        $request = Request::createFromGlobals();

        $this->assertNull($request->traceparent);
        $this->assertSame('rojo=1', $request->tracestate);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function requestUris(): iterable
    {
        yield 'a double slash starts a path, not a host' => ['//wp-json/wp/v2/posts', '//wp-json/wp/v2/posts', ''];
        yield 'a colon in the path' => ['/events/a:80/?x=1', '/events/a:80/', 'x=1'];
        yield 'a triple slash' => ['///x?y=1', '///x', 'y=1'];
        yield 'a fragment after the query' => ['/p?x=1#frag', '/p', 'x=1'];
        yield 'a fragment without a query' => ['/p#frag', '/p', ''];
        yield 'a question mark inside the query' => ['/p?a=?b', '/p', 'a=?b'];
        yield 'an empty uri' => ['', '/', ''];
        yield 'an absolute-form uri' => ['http://shop.test/p?x=1#frag', '/p', 'x=1'];
        yield 'an absolute-form uri without a path' => ['http://shop.test', '/', ''];
    }

    #[Test]
    #[DataProvider('requestUris')]
    public function itSplitsTheRequestUriLikeSymfony(string $uri, string $path, string $query): void
    {
        $_SERVER = ['REQUEST_URI' => $uri];

        $request = Request::createFromGlobals();

        $this->assertSame($path, $request->path);
        $this->assertSame($query, $request->query);
    }

    /** @return iterable<string, array{array<string, mixed>, string, ?int}> */
    public static function hosts(): iterable
    {
        yield 'a host with a port' => [['HTTP_HOST' => 'shop.test:8080'], 'shop.test', 8080];
        yield 'an ipv6 host with a port' => [['HTTP_HOST' => '[::1]:8080'], '[::1]', 8080];
        yield 'an ipv6 host without a port' => [['HTTP_HOST' => '[::1]', 'SERVER_PORT' => '8443'], '[::1]', 8443];
        yield 'the port from SERVER_PORT' => [['HTTP_HOST' => 'shop.test', 'SERVER_PORT' => '8080'], 'shop.test', 8080];
        yield 'an integer SERVER_PORT' => [['HTTP_HOST' => 'shop.test', 'SERVER_PORT' => 8080], 'shop.test', 8080];
        yield 'a non-numeric SERVER_PORT' => [['HTTP_HOST' => 'shop.test', 'SERVER_PORT' => '80a'], 'shop.test', null];
        yield 'the HTTP_HOST port wins over SERVER_PORT' => [['HTTP_HOST' => 'shop.test:8080', 'SERVER_PORT' => '80'], 'shop.test', 8080];
        yield 'the SERVER_NAME fallback' => [['SERVER_NAME' => 'shop.test', 'SERVER_PORT' => '80'], 'shop.test', 80];
        yield 'an empty port is dropped with its colon' => [['HTTP_HOST' => 'shop.test:'], 'shop.test', null];
        yield 'an empty port falls back to SERVER_PORT' => [['HTTP_HOST' => 'shop.test:', 'SERVER_PORT' => '8080'], 'shop.test', 8080];
        yield 'an ipv6 host with an empty port' => [['HTTP_HOST' => '[::1]:'], '[::1]', null];
        yield 'two ports are kept whole' => [['HTTP_HOST' => 'shop.test:8080:9', 'SERVER_PORT' => '80'], 'shop.test:8080:9', 80];
        yield 'a port with a letter is kept whole' => [['HTTP_HOST' => 'host:80x', 'SERVER_PORT' => '80'], 'host:80x', 80];
        yield 'a line break after the port is kept whole' => [['HTTP_HOST' => "shop.test:8080\n", 'SERVER_PORT' => '80'], "shop.test:8080\n", 80];
        yield 'the lowest port' => [['HTTP_HOST' => 'shop.test:1'], 'shop.test', 1];
        yield 'the highest port' => [['HTTP_HOST' => 'shop.test:65535'], 'shop.test', 65535];
        yield 'a port above 65535' => [['HTTP_HOST' => 'shop.test:99999'], 'shop.test', null];
        yield 'port zero' => [['HTTP_HOST' => 'shop.test:0'], 'shop.test', null];
        yield 'an overlong port does not saturate' => [['HTTP_HOST' => 'shop.test:' . \str_repeat('9', 30)], 'shop.test', null];
        yield 'a port with leading zeros' => [['HTTP_HOST' => 'shop.test:08080'], 'shop.test', 8080];
        yield 'a port zero-padded beyond five digits' => [['HTTP_HOST' => 'shop.test:000008080'], 'shop.test', 8080];
        yield 'a SERVER_PORT above 65535' => [['HTTP_HOST' => 'shop.test', 'SERVER_PORT' => '70000'], 'shop.test', null];
        yield 'an integer SERVER_PORT zero' => [['HTTP_HOST' => 'shop.test', 'SERVER_PORT' => 0], 'shop.test', null];
        yield 'an integer SERVER_PORT above 65535' => [['HTTP_HOST' => 'shop.test', 'SERVER_PORT' => 65536], 'shop.test', null];
        yield 'an uppercase host is lowercased' => [['HTTP_HOST' => 'SHOP.Test:8080'], 'shop.test', 8080];
        yield 'an uppercase host kept whole is lowercased' => [['HTTP_HOST' => 'SHOP.Test:80x'], 'shop.test:80x', null];
        yield 'an uppercase SERVER_NAME is lowercased' => [['SERVER_NAME' => 'SHOP.Test'], 'shop.test', null];
    }

    /** @param array<string, mixed> $server */
    #[Test]
    #[DataProvider('hosts')]
    public function itSeparatesTheHostFromThePort(array $server, string $host, ?int $port): void
    {
        $_SERVER = $server;

        $request = Request::createFromGlobals();

        $this->assertSame($host, $request->host);
        $this->assertSame($port, $request->port);
    }

    #[Test]
    public function serverPort443WithoutAPortInTheHostMeansHttps(): void
    {
        $_SERVER = ['HTTP_HOST' => 'shop.test', 'SERVER_PORT' => '443'];

        $request = Request::createFromGlobals();

        $this->assertSame(443, $request->port);
        $this->assertSame('https', $request->scheme);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function schemes(): iterable
    {
        yield 'HTTPS on' => [['HTTPS' => 'on'], 'https'];
        yield 'HTTPS On' => [['HTTPS' => 'On'], 'https'];
        yield 'HTTPS 1' => [['HTTPS' => '1'], 'https'];
        yield 'HTTPS off' => [['HTTPS' => 'off'], 'http'];
        yield 'HTTPS OFF' => [['HTTPS' => 'OFF'], 'http'];
        yield 'HTTPS 0' => [['HTTPS' => '0'], 'http'];
        yield 'HTTPS empty' => [['HTTPS' => ''], 'http'];
        yield 'an integer SERVER_PORT 443' => [['SERVER_PORT' => 443], 'https'];
        yield 'SERVER_PORT 80' => [['SERVER_PORT' => '80'], 'http'];
        yield 'HTTPS off wins over SERVER_PORT 443, like is_ssl()' => [['HTTPS' => 'off', 'SERVER_PORT' => '443'], 'http'];
        yield 'an integer HTTPS 1' => [['HTTPS' => 1], 'https'];
        yield 'a boolean HTTPS true' => [['HTTPS' => true], 'https'];
        yield 'a boolean HTTPS false' => [['HTTPS' => false], 'http'];
        yield 'a non-scalar HTTPS' => [['HTTPS' => ['on']], 'http'];
        yield 'SERVER_PORT 0443 is not 443' => [['SERVER_PORT' => '0443'], 'http'];
        yield 'a non-scalar SERVER_PORT' => [['SERVER_PORT' => ['443']], 'http'];
        yield 'nothing' => [[], 'http'];
    }

    /** @param array<string, mixed> $server */
    #[Test]
    #[DataProvider('schemes')]
    public function theSchemeMirrorsIsSsl(array $server, string $scheme): void
    {
        $_SERVER = $server;

        $this->assertSame($scheme, Request::createFromGlobals()->scheme);
    }
}
