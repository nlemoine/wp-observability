<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Request;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Request\Constants;
use n5s\WpObservability\Request\Request;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\Span;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RequestContextTest extends TestCase
{
    private static function request(string $path = '/', string $query = '', string $script = '/index.php'): Request
    {
        return new Request(
            method: 'GET',
            methodOriginal: 'GET',
            scheme: 'https',
            host: 'shop.test',
            port: null,
            path: $path,
            query: $query,
            scriptName: $script,
            traceparent: null,
        );
    }

    /** @return iterable<string, array{Request, Constants, RequestContext}> */
    public static function cases(): iterable
    {
        yield 'front by default' => [self::request('/hello/'), new Constants(), RequestContext::Front];
        yield 'cli wins over everything' => [self::request('/wp-json/x'), new Constants(admin: true, cli: true), RequestContext::WpCli];
        yield 'xmlrpc' => [self::request(), new Constants(xmlrpc: true), RequestContext::XmlRpc];
        yield 'cron' => [self::request(), new Constants(doingCron: true), RequestContext::Cron];
        yield 'ajax before admin' => [self::request('/wp/wp-admin/admin-ajax.php'), new Constants(admin: true, doingAjax: true), RequestContext::Ajax];
        yield 'rest by path' => [self::request('/wp-json/wp/v2/posts'), new Constants(), RequestContext::Rest];
        yield 'rest by the bare prefix, like the ^wp-json/?$ rule' => [self::request('/wp-json'), new Constants(), RequestContext::Rest];
        yield 'a path that only starts like the prefix' => [self::request('/wp-jsonx'), new Constants(), RequestContext::Front];
        yield 'rest by query var' => [self::request('/', 'rest_route=/wp/v2/posts'), new Constants(), RequestContext::Rest];
        yield 'admin' => [self::request('/wp/wp-admin/post.php'), new Constants(admin: true), RequestContext::Admin];
        yield 'login by script name' => [self::request('/wp/wp-login.php', '', '/wp/wp-login.php'), new Constants(), RequestContext::Login];
        yield 'an empty rest_route renders the front page' => [self::request('/', 'rest_route='), new Constants(), RequestContext::Front];
        yield 'a zero rest_route renders the front page' => [self::request('/', 'rest_route=0'), new Constants(), RequestContext::Front];
        yield 'a script that only ends like the login one' => [self::request('/wp/my-wp-login.php', '', '/wp/my-wp-login.php'), new Constants(), RequestContext::Front];
        yield 'xmlrpc before cron' => [self::request(), new Constants(doingCron: true, xmlrpc: true), RequestContext::XmlRpc];
        yield 'cron before ajax' => [self::request(), new Constants(doingAjax: true, doingCron: true), RequestContext::Cron];
        yield 'admin before the rest url' => [self::request('/wp-json/x'), new Constants(admin: true), RequestContext::Admin];
        yield 'an admin-post script with a rest_route parameter stays admin' => [self::request('/wp/wp-admin/admin-post.php', 'rest_route=x', '/wp/wp-admin/admin-post.php'), new Constants(admin: true), RequestContext::Admin];
        yield 'alternate cron alone decides nothing' => [self::request(), new Constants(alternateCron: true), RequestContext::Front];
    }

    #[Test]
    #[DataProvider('cases')]
    public function itDetectsTheContext(Request $request, Constants $constants, RequestContext $expected): void
    {
        $this->assertSame($expected, RequestContext::determine($request, $constants));
    }

    #[Test]
    public function onlyContextsDetectedFromTheUrlAreCorrectable(): void
    {
        $this->assertTrue(RequestContext::Front->isCorrectable());
        $this->assertTrue(RequestContext::Rest->isCorrectable());
        $this->assertTrue(RequestContext::Admin->isCorrectable());
        $this->assertTrue(RequestContext::Login->isCorrectable());
        $this->assertFalse(RequestContext::Ajax->isCorrectable());
        $this->assertFalse(RequestContext::Cron->isCorrectable());
        $this->assertFalse(RequestContext::WpCli->isCorrectable());
        $this->assertFalse(RequestContext::XmlRpc->isCorrectable());
    }

    #[Test]
    public function valuesFollowWpContext(): void
    {
        $this->assertSame('front', RequestContext::Front->value);
        $this->assertSame('admin', RequestContext::Admin->value);
        $this->assertSame('wpcli', RequestContext::WpCli->value);
        $this->assertSame('xmlrpc', RequestContext::XmlRpc->value);
    }

    private function root(?string $context): Span
    {
        $tracer = new Tracer(new TestClock(1_000), TraceId::generate(), true);
        $attributes = $context === null ? Attributes::create() : Attributes::create([RequestContext::ATTRIBUTE => $context]);

        return $tracer->startSpan('GET', SpanKind::Server, null, $attributes);
    }

    #[Test]
    public function fromSpanReadsTheContextAttribute(): void
    {
        $this->assertSame(RequestContext::Rest, RequestContext::fromSpan($this->root('rest')));
        $this->assertNull(RequestContext::fromSpan($this->root('weird')), 'an unknown value is no context');
        $this->assertNull(RequestContext::fromSpan($this->root(null)), 'an absent attribute is no context');
    }

    /** @return iterable<string, array{RequestContext, bool}> */
    public static function corrections(): iterable
    {
        yield 'front is overwritten' => [RequestContext::Front, true];
        yield 'rest is overwritten' => [RequestContext::Rest, true];
        yield 'login is overwritten' => [RequestContext::Login, true];
        yield 'admin is overwritten' => [RequestContext::Admin, true];
        yield 'ajax is kept' => [RequestContext::Ajax, false];
        yield 'cron is kept' => [RequestContext::Cron, false];
        yield 'wpcli is kept' => [RequestContext::WpCli, false];
        yield 'xmlrpc is kept' => [RequestContext::XmlRpc, false];
    }

    #[Test]
    #[DataProvider('corrections')]
    public function correctFollowsTheCorrectableTable(RequestContext $current, bool $corrected): void
    {
        $correction = $current === RequestContext::Rest ? RequestContext::Login : RequestContext::Rest;
        $root = $this->root($current->value);

        $correction->correct($root);

        $expected = $corrected ? $correction : $current;
        $this->assertSame($expected->value, $root->getAttributes()->get(RequestContext::ATTRIBUTE));
    }

    #[Test]
    public function correctOverwritesAnUnknownOrMissingValue(): void
    {
        $weird = $this->root('weird');
        $none = $this->root(null);

        RequestContext::Login->correct($weird);
        RequestContext::Login->correct($none);

        $this->assertSame('login', $weird->getAttributes()->get(RequestContext::ATTRIBUTE));
        $this->assertSame('login', $none->getAttributes()->get(RequestContext::ATTRIBUTE));
    }
}
