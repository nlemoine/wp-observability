<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Propagation;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Propagation\TransactionNamePresenter;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use n5s\WpObservability\Transaction\TransactionName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TransactionNamePresenterTest extends TestCase
{
    private function tracer(?string $method, bool $sampled = true): Tracer
    {
        $tracer = new Tracer(new TestClock(1_000), TraceId::generate(), $sampled);
        $attributes = $method === null ? [] : ['http.request.method' => $method];
        $tracer->startSpan($method === null ? 'front' : ($method === '_OTHER' ? 'HTTP' : $method), SpanKind::Server, null, Attributes::create($attributes));

        return $tracer;
    }

    /** A presenter whose closure gives the name the namers gave the root. */
    private function presenter(Tracer $tracer, string $name): TransactionNamePresenter
    {
        return new TransactionNamePresenter($tracer, static fn (): string => $name);
    }

    /** @return iterable<string, array{?string, string, ?string}> */
    public static function names(): iterable
    {
        yield 'a front page' => ['GET', 'GET frontpage', 'frontpage'];
        yield 'a post' => ['POST', 'POST single.post', 'single.post'];
        yield 'an admin screen' => ['GET', 'GET admin.edit-post', 'admin.edit-post'];
        yield 'the login screen' => ['GET', 'GET login.login', 'login.login'];
        // TransactionName::format() writes HTTP for the semconv placeholder of an unknown method.
        yield 'an unknown method' => ['_OTHER', 'HTTP search', 'search'];
        yield 'a name the site set' => ['GET', 'checkout', 'checkout'];
        yield 'a name the site set with another method' => ['GET', 'POST checkout', 'POST checkout'];
        yield 'a method that is the start of a word' => ['GET', 'GETTER x', 'GETTER x'];
        yield 'the method without a space' => ['GET', 'GET', null];
        yield 'the method and a space only' => ['GET', 'GET ', null];
        yield 'a root without a method' => [null, 'archive', 'archive'];
        yield 'a site name with a method and no root method' => [null, 'GET x', 'GET x'];
    }

    #[Test]
    #[DataProvider('names')]
    public function itPresentsTheNameWithoutTheMethod(?string $method, string $name, ?string $content): void
    {
        $tracer = $this->tracer($method);

        $tag = (string) $this->presenter($tracer, $name);

        $this->assertSame($content === null ? '' : \sprintf('<meta name="transaction-name" content="%s">', $content), $tag);
    }

    /** @return iterable<string, array{?string, string, ?string, string}> */
    public static function formattedNames(): iterable
    {
        yield 'a known method' => ['POST', 'single', 'post', 'single.post'];
        yield 'an unknown method' => ['_OTHER', 'search', null, 'search'];
        yield 'a REST route' => ['GET', '/wp/v2/posts/{id}', null, '/wp/v2/posts/{id}'];
        yield 'no method' => [null, 'archive', 'product', 'archive.product'];
    }

    /** The value is the exact inverse of what TransactionName::format() writes. */
    #[Test]
    #[DataProvider('formattedNames')]
    public function itRemovesWhatTransactionNameFormatPutInFront(?string $method, string $type, ?string $object, string $content): void
    {
        $tracer = $this->tracer($method);

        $tag = (string) $this->presenter($tracer, TransactionName::format($method, $type, $object));

        $this->assertSame(\sprintf('<meta name="transaction-name" content="%s">', $content), $tag);
    }

    /** @return iterable<string, array{string}> */
    public static function provisionalNames(): iterable
    {
        yield 'a known method' => ['GET'];
        yield 'an unknown method' => ['_OTHER'];
    }

    /** The root before any namer acted (a page served before `wp`) keeps the method alone: nothing to present. */
    #[Test]
    #[DataProvider('provisionalNames')]
    public function aProvisionalRootPresentsNothing(string $method): void
    {
        $tracer = $this->tracer($method);

        $this->assertSame('', (string) new TransactionNamePresenter($tracer, static fn (): string => $tracer->getRootSpan()->getName()));
    }

    #[Test]
    public function theNameIsAskedForAtEachRendering(): void
    {
        $tracer = $this->tracer('GET');
        $calls = 0;
        $presenter = new TransactionNamePresenter($tracer, static function () use (&$calls): string {
            ++$calls;

            return 'GET page.' . $calls;
        });

        $this->assertSame('<meta name="transaction-name" content="page.1">', (string) $presenter);
        $this->assertSame('<meta name="transaction-name" content="page.2">', (string) $presenter);
    }

    /** @return iterable<string, array{string, string}> */
    public static function escapes(): iterable
    {
        yield 'quotes and angle brackets' => ['GET a"b\'c<d>&e', 'a&quot;b&apos;c&lt;d&gt;&amp;e'];
        yield 'a closing tag' => ['"><script>alert(1)</script>', '&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;'];
        yield 'invalid UTF-8' => ["GET caf\xE9", "caf\u{FFFD}"];
        yield 'UTF-8' => ['GET café', 'café'];
    }

    /** A name the site set can hold anything. */
    #[Test]
    #[DataProvider('escapes')]
    public function theNameIsEscaped(string $name, string $content): void
    {
        $tracer = $this->tracer('GET');

        $this->assertSame(\sprintf('<meta name="transaction-name" content="%s">', $content), (string) $this->presenter($tracer, $name));
    }

    /** A site whose default_charset is not UTF-8: the name is still read as UTF-8, invalid bytes replaced. */
    #[Test]
    public function theNameIsEscapedAsUtf8WhateverTheDefaultCharset(): void
    {
        $tracer = $this->tracer('GET');
        $charset = \ini_get('default_charset');
        \ini_set('default_charset', 'ISO-8859-1'); // phpcs:ignore WordPress.PHP.IniSet.Risky -- the setting under test, restored below.
        try {
            $tag = (string) $this->presenter($tracer, "GET caf\xE9 caf\u{E9}");
        } finally {
            \ini_set('default_charset', \is_string($charset) ? $charset : ''); // phpcs:ignore WordPress.PHP.IniSet.Risky -- puts back the value the test changed.
        }

        $this->assertSame("<meta name=\"transaction-name\" content=\"caf\u{FFFD} caf\u{E9}\">", $tag);
    }

    /** @return iterable<string, array{bool}> */
    public static function sampling(): iterable
    {
        yield 'sampled' => [true];
        yield 'not sampled' => [false];
    }

    #[Test]
    #[DataProvider('sampling')]
    public function theNameIsPresentedSampledOrNot(bool $sampled): void
    {
        $tracer = $this->tracer('GET', $sampled);

        $this->assertSame('<meta name="transaction-name" content="frontpage">', (string) $this->presenter($tracer, 'GET frontpage'));
    }

    #[Test]
    public function aRootEndedByAnIntegratorStillGivesItsMethod(): void
    {
        $tracer = $this->tracer('GET');
        $tracer->getRootSpan()->end();

        $this->assertSame('<meta name="transaction-name" content="single.post">', (string) $this->presenter($tracer, 'GET single.post'));
    }
}
