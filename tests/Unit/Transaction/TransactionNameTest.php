<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Transaction;

use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Transaction\TransactionName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TransactionNameTest extends TestCase
{
    /** @return iterable<string, array{?string, string, ?string, string}> */
    public static function cases(): iterable
    {
        yield 'post' => ['GET', 'single', 'post', 'GET single.post'];
        yield 'custom post type' => ['GET', 'single', 'product', 'GET single.product'];
        yield 'page has no object' => ['GET', 'page', null, 'GET page'];
        yield 'category' => ['GET', 'category', null, 'GET category'];
        yield 'custom taxonomy' => ['GET', 'taxonomy', 'product_cat', 'GET taxonomy.product_cat'];
        yield 'post type archive' => ['GET', 'archive', 'product', 'GET archive.product'];
        yield 'plain archive' => ['GET', 'archive', null, 'GET archive'];
        yield 'feed' => ['GET', 'feed', 'rss2', 'GET feed.rss2'];
        yield 'not found' => ['HEAD', '404', null, 'HEAD 404'];
        yield 'method is uppercased' => ['post', 'home', null, 'POST home'];
        yield 'empty object is no object' => ['GET', 'single', '', 'GET single'];
        yield 'unknown method renders as HTTP' => ['_OTHER', 'single', 'post', 'HTTP single.post'];
        yield 'no method on the cli, no invented verb' => [null, 'single', 'post', 'single.post'];
        yield 'no method and no object' => [null, '404', null, '404'];
        yield 'an ajax action' => ['POST', 'ajax', 'heartbeat', 'POST ajax.heartbeat'];
        yield 'an admin screen' => ['GET', 'admin', 'edit-post', 'GET admin.edit-post'];
        yield 'a type alone' => ['POST', 'cron', null, 'POST cron'];
        yield 'a rest route is a type of its own' => ['GET', '/wp/v2/posts/{id}', null, 'GET /wp/v2/posts/{id}'];
    }

    #[Test]
    #[DataProvider('cases')]
    public function itFormatsMethodTypeAndObject(?string $method, string $type, ?string $object, string $expected): void
    {
        $this->assertSame($expected, TransactionName::format($method, $type, $object));
    }

    #[Test]
    public function theObjectDefaultsToNone(): void
    {
        $this->assertSame('GET rest', TransactionName::format('GET', 'rest'));
    }

    #[Test]
    public function anEmptyTypeIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        TransactionName::format('GET', '');
    }
}
