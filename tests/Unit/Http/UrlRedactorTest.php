<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Http;

use n5s\WpObservability\Http\UrlRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class UrlRedactorTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function urls(): iterable
    {
        yield 'query values' => [
            'https://maps.googleapis.com/maps/api/geocode/json?address=Paris&key=AIza123',
            'https://maps.googleapis.com/maps/api/geocode/json?address=REDACTED&key=REDACTED',
        ];
        yield 'credentials, a password with @' => [
            'https://user:p@ss@api.example.com/v1?x=1',
            'https://REDACTED:REDACTED@api.example.com/v1?x=REDACTED',
        ];
        yield 'no query' => ['https://example.com/path', 'https://example.com/path'];
        yield 'a bare key and an empty pair' => ['https://example.com/?abc123&&x=1', 'https://example.com/?REDACTED&&x=REDACTED'];
        yield 'encoded values' => ['https://example.com/?q=caf%C3%A9&next=%2Fwp-admin', 'https://example.com/?q=REDACTED&next=REDACTED'];
        yield 'a fragment after the query' => ['https://x.test/?a=1#top', 'https://x.test/?a=REDACTED#top'];
        yield 'an empty last pair before the fragment' => ['https://x.test/?a=1&#top', 'https://x.test/?a=REDACTED&#top'];
        yield 'an empty query before the fragment' => ['https://x.test/?#top', 'https://x.test/?#top'];
        yield 'a one-character bare key last' => ['https://x.test/?a=1&b', 'https://x.test/?a=REDACTED&REDACTED'];
        yield 'a question mark inside the fragment' => ['https://x.test/#/route?tab=2', 'https://x.test/#/route?tab=2'];
        yield 'credentials in a scheme-relative URL' => ['//user:pass@host/?k=1', '//REDACTED:REDACTED@host/?k=REDACTED'];
        // base64 of user@example.com: its padding is no separator, the whole component is the value.
        yield 'a base64 value and its padding' => ['https://x.test/?dXNlckBleGFtcGxlLmNvbQ==', 'https://x.test/?REDACTED'];
        yield 'padding alone' => ['https://x.test/?abc==', 'https://x.test/?REDACTED'];
        yield 'one padding sign' => ['https://x.test/?YWJjZGU=', 'https://x.test/?REDACTED'];
        yield 'padding after a pair' => ['https://x.test/?a=1&tok==', 'https://x.test/?a=REDACTED&REDACTED'];
        yield 'an empty value, then a pair' => ['https://x.test/?s=&x=1', 'https://x.test/?REDACTED&x=REDACTED'];
        yield 'a value starting with =' => ['https://x.test/?a==b', 'https://x.test/?a=REDACTED'];
        yield 'a value ending with =' => ['https://x.test/?a=b=', 'https://x.test/?a=REDACTED'];
        yield 'an empty name' => ['https://x.test/?=b', 'https://x.test/?=REDACTED'];
    }

    #[Test]
    #[DataProvider('urls')]
    public function redactKeepsTheShapeAndDropsTheValues(string $url, string $expected): void
    {
        $this->assertSame($expected, (new UrlRedactor())->redact($url));
    }

    /** @return iterable<string, array{string}> */
    public static function unparsableUrls(): iterable
    {
        yield 'a password with #' => ['https://user:p#ss@host/?k=S'];
        yield 'a password with /' => ['https://user:p/ss@host/?k=S'];
        yield 'a password with ?' => ['https://user:p?ss@host/?k=S'];
        yield 'a single slash after the scheme' => ['http:/user:pass@host/'];
        yield 'no scheme' => ['user:pass@host/'];
        yield 'a leading space' => [' https://user:pass@host/'];
        yield 'not a URL' => ['not a url'];
        yield 'an empty string' => [''];
    }

    #[Test]
    #[DataProvider('unparsableUrls')]
    public function redactFailsClosedOnWhatPhpCannotParse(string $url): void
    {
        $this->assertSame(UrlRedactor::REDACTED, (new UrlRedactor())->redact($url));
    }

    /** @return iterable<string, array{string}> */
    public static function credentialsThePatternMisses(): iterable
    {
        yield 'a scheme starting with a digit' => ['1http://user:pass@host/?k=S'];
        yield 'a scheme starting with +' => ['+http://user:pass@host/'];
        yield 'a scheme of a single -' => ['-://user:pass@host/'];
        yield 'a scheme starting with .' => ['.x://user:pass@host/'];
        yield 'a scheme of a single digit' => ['9://TOKEN@host/'];
        yield 'a token, a host and a port, no scheme' => ['ghp_SECRET@github.com:443/repo?k=S'];
        yield 'a token, a host, a port and a path, no scheme' => ['TOKEN@host:443/path?k=S'];
    }

    #[Test]
    #[DataProvider('credentialsThePatternMisses')]
    public function redactFailsClosedOnCredentialsThePatternMisses(string $url): void
    {
        $this->assertSame(UrlRedactor::REDACTED, (new UrlRedactor())->redact($url));
    }

    #[Test]
    public function aPcreFailureRedactsTheWholeUrl(): void
    {
        // No userinfo, or the check on what parse_url() found would hide this branch; an "@" in the query, or PCRE
        // rejects the subject before it backtracks.
        $this->assertSame(UrlRedactor::REDACTED, $this->withPcreFailing(static fn (): string => (new UrlRedactor())->redact('https://host/?e=a@b')));
    }

    #[Test]
    public function aPcreFailureEmptiesTheMessage(): void
    {
        $this->assertSame('', $this->withPcreFailing(static fn (): string => (new UrlRedactor())->redactMessage('Failed: https://user:pass@host/?k=S')));
    }

    /** @param \Closure(): string $callback */
    private function withPcreFailing(\Closure $callback): string
    {
        $limit = (string) \ini_get('pcre.backtrack_limit');
        \ini_set('pcre.backtrack_limit', '1'); // phpcs:ignore WordPress.PHP.IniSet.Risky -- makes PCRE fail on the first backtrack, restored below.
        try {
            return $callback();
        } finally {
            \ini_set('pcre.backtrack_limit', $limit); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restores the limit the test lowered.
        }
    }

    #[Test]
    public function redactMessageRemovesTheUserinfoOfEveryUrlAndTheTextFromTheFirstQuery(): void
    {
        $message = 'Blocked: https://u:p@x.test/a then http://v:w@y.test/b?t=2 too, and https://z.test/?k=S';

        $this->assertSame('Blocked: https://x.test/a then http://y.test/b', (new UrlRedactor())->redactMessage($message));
    }

    #[Test]
    public function redactMessageCoversEveryScheme(): void
    {
        $message = 'User has blocked requests through HTTP to the URL: ftp://u:pass@host/x?k=S then done';

        $this->assertSame(
            'User has blocked requests through HTTP to the URL: ftp://host/x',
            (new UrlRedactor())->redactMessage($message),
        );
    }

    /**
     * Free text gives no end to a URL copied unencoded: a space or a line break may sit in its query. The text from the
     * first "?" or "#" after a host goes, to the end of the message; losing text is the price of never exporting a value.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function messagesWhereAQueryHasNoEnd(): iterable
    {
        yield 'a space in the query' => ['Request to https://api.example.com/search?q=john doe&api_key=SECRET failed', 'Request to https://api.example.com/search'];
        yield 'a line break in the query' => ["Request to https://api.example.com/a?x=1\nkey=SECRET failed", 'Request to https://api.example.com/a'];
        yield 'a space in the path, then the query' => ['Failed: https://h.test/a b?key=SECRET', 'Failed: https://h.test/a b'];
        yield 'a question mark after the URL' => ['Failed: https://h.test/a, retry? key=SECRET', 'Failed: https://h.test/a, retry'];
        yield 'a fragment' => ['Redirected to https://app.example.com/callback#access_token=SECRET&state=x', 'Redirected to https://app.example.com/callback'];
        yield 'a fragment after the query' => ['Failed: https://h.test/?a=1#b=SECRET', 'Failed: https://h.test/'];
        yield 'a query in the authority' => ['Failed: https://h.test?key=SECRET', 'Failed: https://h.test'];
        yield 'a scheme-relative URL' => ['Failed: //user:pass@h.test/x?key=SECRET', 'Failed: //h.test/x'];
        yield 'a scheme-relative URL without credentials' => ['Failed: (//h.test/x?key=SECRET)', 'Failed: (//h.test/x'];
    }

    #[Test]
    #[DataProvider('messagesWhereAQueryHasNoEnd')]
    public function redactMessageRemovesEverythingFromTheFirstQueryOrFragment(string $message, string $expected): void
    {
        $this->assertSame($expected, (new UrlRedactor())->redactMessage($message));
    }

    /**
     * A "?" or "#" before the userinfo's "@" is a password's or a query's that holds "@" (an email address): either way
     * the URL after its scheme goes.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function authoritiesWithAQueryOrFragmentBeforeTheAt(): iterable
    {
        yield 'a password with #' => ['Failed: https://user:pa#ss@h.test/x then', 'Failed: https://'];
        yield 'a password with ?' => ['Failed: https://user:pa?ss@h.test/x then', 'Failed: https://'];
        yield 'a query holding an email, no path' => ['Failed: https://h.test?email=john@example.com then', 'Failed: https://'];
        yield 'in PHP\'s message' => ['file_get_contents(https://user:pa#ss@h.test/x): Failed to open stream: refused', 'file_get_contents(https://): Failed to open stream: refused'];
    }

    #[Test]
    #[DataProvider('authoritiesWithAQueryOrFragmentBeforeTheAt')]
    public function redactMessageDropsAUrlWhoseUserinfoMayHoldItsQuery(string $message, string $expected): void
    {
        $this->assertSame($expected, (new UrlRedactor())->redactMessage($message));
    }

    /**
     * PHP's message for a function given a URL ends the URL at the one "): " after it: the query goes, PHP's text stays.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function phpMessages(): iterable
    {
        yield 'a space in the query' => [
            'file_get_contents(https://api.example.com/search?q=john doe&api_key=SECRET): Failed to open stream: HTTP request failed! HTTP/1.1 404 Not Found',
            'file_get_contents(https://api.example.com/search): Failed to open stream: HTTP request failed! HTTP/1.1 404 Not Found',
        ];
        yield 'a line break in the query' => [
            "fopen(http://127.0.0.1:9/a?x=1\nkey=SECRET): Failed to open stream: Connection refused",
            'fopen(http://127.0.0.1:9/a): Failed to open stream: Connection refused',
        ];
        yield '"): " in the query: ambiguous' => [
            'file_get_contents(https://h.test/?a=): x&key=SECRET): Failed to open stream: refused',
            'file_get_contents(https://h.test/',
        ];
        yield 'a method' => [
            'SplFileObject::__construct(https://h.test/a#key=SECRET): Failed to open stream: refused',
            'SplFileObject::__construct(https://h.test/a): Failed to open stream: refused',
        ];
        yield 'after a label' => [
            'Warning: copy(https://user:pass@h.test/a?key=SECRET): Failed to open stream: refused',
            'Warning: copy(https://h.test/a): Failed to open stream: refused',
        ];
        yield 'a space in the password' => [
            'file_get_contents(https://user:pa ss@h.test/a): Failed to open stream: refused',
            'file_get_contents(https://h.test/a): Failed to open stream: refused',
        ];
        yield 'no query, a space in the path, a "?" in PHP\'s text' => [
            'file_get_contents(https://h.test/a b): Failed to open stream: why?',
            'file_get_contents(https://h.test/a b): Failed to open stream: why?',
        ];
        yield 'a URL after the call' => [
            'file_get_contents(https://h.test/a): Failed to open stream: see https://h.test/b?key=SECRET',
            'file_get_contents(https://h.test/a): Failed to open stream: see https://h.test/b',
        ];
        yield 'no "): " after the URL' => ['file_get_contents(https://h.test/a?key=SECRET) failed', 'file_get_contents(https://h.test/a'];
        yield 'a space before the parenthesis' => ['failed (https://h.test/a?key=): x): y', 'failed (https://h.test/a'];
        yield 'the last "): " before the URL' => ['Error: f(x): see g(https://h.test/?key=SECRET) here', 'Error: f(x): see g(https://h.test/'];
    }

    #[Test]
    #[DataProvider('phpMessages')]
    public function redactMessageKeepsPhpsTextAfterTheUrlItWasGiven(string $message, string $expected): void
    {
        $this->assertSame($expected, (new UrlRedactor())->redactMessage($message));
    }

    /** @return iterable<string, array{string, string}> */
    public static function schemesGluedToText(): iterable
    {
        yield 'a digit before the scheme' => ['Failed: 1http://user:pass@host/?k=S', 'Failed: 1http://host/'];
        yield 'letters before the scheme' => ['Failed: xhttps://user:pass@host/?k=S', 'Failed: xhttps://host/'];
        yield 'a dot between a word and the scheme' => ['Failed: a.https://user:pass@host/?k=S', 'Failed: a.https://host/'];
    }

    #[Test]
    #[DataProvider('schemesGluedToText')]
    public function redactMessageStillRedactsASchemeGluedToText(string $message, string $expected): void
    {
        $this->assertSame($expected, (new UrlRedactor())->redactMessage($message));
    }

    /** @return iterable<string, array{string, string}> */
    public static function messagesWithSeveralUrls(): iterable
    {
        yield 'a URL without a query, then one with' => ['Failed: https://a/b then https://c/?k=S', 'Failed: https://a/b then https://c/'];
        yield 'a query inside a fragment, then a query' => ['Failed: https://a/b#x?k=S https://c/?k=S', 'Failed: https://a/b'];
        yield 'a scheme inside the path' => ['Failed: https://a/http://b?k=S', 'Failed: https://a/http://b'];
        yield 'URLs glued, a query after a space' => ['Failed: http://xhttp://xhttp://x ?k=S', 'Failed: http://xhttp://xhttp://x '];
        yield 'URLs glued, credentials in each' => ['Failed: http://a:b@xhttp://c:d@xhttp://e:f@x/', 'Failed: http://xhttp://xhttp://x/'];
        yield 'no URL' => ['Failed: no URL here? k=S', 'Failed: no URL here? k=S'];
        yield 'a space ends the authority outside a call' => ['Failed: https://h.test then mail@b.test/x', 'Failed: https://h.test then mail@b.test/x'];
        yield 'two slashes after a word, a path with a query' => ['Failed: a//b?k=S and // c?', 'Failed: a//b'];
    }

    #[Test]
    #[DataProvider('messagesWithSeveralUrls')]
    public function redactMessageRedactsEachUrlOfAMessage(string $message, string $expected): void
    {
        $this->assertSame($expected, (new UrlRedactor())->redactMessage($message));
    }

    /**
     * A URL is the argument of PHP's call form only when one "): " follows its host and PHP's words follow it: a second
     * one may be in its query or in a later URL's, and other text after either may be a value. Otherwise the call form
     * is not trusted.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function ambiguousCalls(): iterable
    {
        yield 'a "): " in a later URL' => ['fopen(https://a/?k=SECRET1): Failed, see https://b/?x=y): z=SECRET2', 'fopen(https://a/'];
        yield 'two "): " after a URL without a query' => ['fopen(https://a/p): Failed, see https://b/?x=y): z=SECRET', 'fopen(https://a/p): Failed, see https://b/'];
        yield 'a "): " in the query, then PHP\'s text' => ['f(https://h/?a=): SECRET): Failed to open stream: refused', 'f(https://h/'];
        yield 'one "): " before the URL, one after' => ['a(b): fopen(https://h/?k=SECRET): Failed to open stream', 'a(b): fopen(https://h/): Failed to open stream'];
        yield 'one "): " in the query, then no text of PHP\'s' => ['request(https://h/?a=x): SECRET', 'request(https://h/'];
        yield 'one "): " in a fragment, then no text of PHP\'s' => ['at(//db/a#x=y): z=SECRET#SECRET)', 'at(//db/a'];
        yield 'PHP 7\'s words' => ['fopen(https://h/?k=SECRET): failed to open stream: refused', 'fopen(https://h/): failed to open stream: refused'];
        yield 'PHP\'s words cut short' => ['fopen(https://h/?k=SECRET): Failed to open', 'fopen(https://h/'];
        yield 'a password holding PHP\'s words' => ['f(https://user:SE): Failed to open stream CRET@h/x', 'f(https://h/x'];
        yield 'a space before the parenthesis, PHP\'s words after' => ['a (https://h/p?t=SECRET): Failed to open stream', 'a (https://h/p'];
        yield 'a method named in capitals' => ['Foo::Open(https://h/?k=SECRET): Failed to open stream', 'Foo::Open(https://h/): Failed to open stream'];
        yield 'PHP\'s words at the start' => ['): Failed to open stream https://h/?k=SECRET', '): Failed to open stream https://h/'];
        yield 'a "): " right at the host' => ['x(https://): a?k=S): Failed to open stream', 'x(https://): a'];
    }

    #[Test]
    #[DataProvider('ambiguousCalls')]
    public function redactMessageKeepsPhpsTextOnlyWhenOneCallEndFollowsTheUrl(string $message, string $expected): void
    {
        $this->assertSame($expected, (new UrlRedactor())->redactMessage($message));
    }

    /**
     * Credentials before an "@" never survive, even when they hold a "/" or a space and the URL is not well formed;
     * part of a path that holds an "@" may go with them.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function malformedUserinfos(): iterable
    {
        yield 'a "/" in the password' => ['Could not connect to https://user:pa/ssSECRET@host/db', 'Could not connect to https://host/db'];
        yield 'a "/" in a token' => ['Could not connect to https://dXNl/cjpwYXNz@host/db now', 'Could not connect to https://host/db now'];
        yield 'a space in the password' => ['Could not connect to https://user:SECRET word@host/db', 'Could not connect to https://host/db'];
        yield 'spaces and "@" in the password' => ['Could not connect to https://user:SE CR@ET wo@rd@host/db then', 'Could not connect to https://host/db then'];
        yield 'a "/" in the password of a call' => ['fopen(https://user:pa/ssSECRET@host/x): Failed to open stream: refused', 'fopen(https://host/x): Failed to open stream: refused'];
        yield 'a "/" and a query in the password' => ['Failed: https://user:pa/s?s@host/db', 'Failed: https://'];
        yield 'a path holding "@"' => ['Failed: https://h.test/users/@me/x', 'Failed: https://me/x'];
        yield 'a port is no password' => ['Failed: https://h.test:8080/x then mail@b.test', 'Failed: https://h.test:8080/x then mail@b.test'];
        yield 'a password without "@" is no userinfo' => ['Failed: https://user:SECRET word', 'Failed: https://user:SECRET word'];
        yield 'a password, then an address later' => ['Failed: https://user:SECRET word@host/db for bob@b.test', 'Failed: https://b.test'];
        yield 'a password without "@" before the next URL' => ['Failed: https://user:SECRET word then http://bob@b.test/x', 'Failed: https://user:SECRET word then http://b.test/x'];
        yield 'a ":" in the query is no password' => ['Failed: https://h.test?x:y z@w', 'Failed: https://h.test'];
        yield 'an IPv6 host and its port' => ['Failed: https://[::1]:443/x for bob@b.test', 'Failed: https://[::1]:443/x for bob@b.test'];
    }

    #[Test]
    #[DataProvider('malformedUserinfos')]
    public function redactMessageRemovesAMalformedUserinfo(string $message, string $expected): void
    {
        $this->assertSame($expected, (new UrlRedactor())->redactMessage($message));
    }

    /**
     * A relative URL's query and fragment go too: a "?" or "#" in a word that holds a "/" or a ".", or one followed by a
     * name and "=", ends the message.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function relativeUrls(): iterable
    {
        yield 'a path and its query' => ['GET /wp-json/x?key=SECRET failed', 'GET /wp-json/x'];
        yield 'a path and a bare token' => ['GET /wp-json/x?SECRET failed', 'GET /wp-json/x'];
        yield 'a path and a fragment' => ['Redirected to /callback#access_token=SECRET', 'Redirected to /callback'];
        yield 'a file and its query' => ['Requested index.php?token=SECRET', 'Requested index.php'];
        yield 'a query alone' => ['Bad parameters ?key=SECRET&x=1', 'Bad parameters '];
        yield 'quoted' => ['Route "/wp/v2/posts?per_page=SECRET" not found', 'Route "/wp/v2/posts'];
        yield 'after a URL kept whole' => ['fopen(https://h/x): Failed to open stream: see /docs?k=SECRET', 'fopen(https://h/x): Failed to open stream: see /docs'];
        yield 'a question' => ['Why? Is /path/to/file.php writable? Retry.', 'Why? Is /path/to/file.php writable? Retry.'];
        yield 'a hash tag' => ['See ticket #12 and #34', 'See ticket #12 and #34'];
        yield 'a question mark at the end of a path' => ['Is it /tmp/x?', 'Is it /tmp/x?'];
    }

    #[Test]
    #[DataProvider('relativeUrls')]
    public function redactMessageRemovesTheQueryOfARelativeUrl(string $message, string $expected): void
    {
        $this->assertSame($expected, (new UrlRedactor())->redactMessage($message));
    }
}
