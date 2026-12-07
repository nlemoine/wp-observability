<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Transaction;

use n5s\WpObservability\Transaction\HttpRoute;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class HttpRouteTest extends TestCase
{
    /**
     * Default WordPress rewrite rules (permalink structure /%postname%/) and the request they matched.
     *
     * @return iterable<string, array{string, string, string, ?string}>
     */
    public static function rules(): iterable
    {
        yield 'post' => ['hello-world', '([^/]+)(?:/([0-9]+))?/?$', 'index.php?name=$matches[1]&page=$matches[2]', '/{name}'];
        yield 'paged post' => ['hello-world/2', '([^/]+)(?:/([0-9]+))?/?$', 'index.php?name=$matches[1]&page=$matches[2]', '/{name}/{page}'];
        yield 'category page 2' => ['category/news/page/2', 'category/(.+?)/page/?([0-9]{1,})/?$', 'index.php?category_name=$matches[1]&paged=$matches[2]', '/category/{category_name}/page/{paged}'];
        yield 'author' => ['author/nico', 'author/([^/]+)/?$', 'index.php?author_name=$matches[1]', '/author/{author_name}'];
        yield 'date' => ['2026/11', '([0-9]{4})/([0-9]{1,2})/?$', 'index.php?year=$matches[1]&monthnum=$matches[2]', '/{year}/{monthnum}'];
        yield 'feed' => ['feed/rss2', 'feed/(feed|rdf|rss|rss2|atom)/?$', 'index.php?&feed=$matches[1]', '/feed/{feed}'];
        yield 'custom post type' => ['product/shoe', 'product/([^/]+)/?$', 'index.php?product=$matches[1]', '/product/{product}'];
        yield 'post embed' => ['hello-world/embed', '([^/]+)/embed/?$', 'index.php?name=$matches[1]&embed=true', '/{name}/embed'];
        yield 'home' => ['', '$', 'index.php', '/'];
        yield 'static slug without capture' => ['robots.txt', 'robots\.txt$', 'index.php?robots=1', '/robots.txt'];
        yield 'rule that does not match the path' => ['nope', 'product/([^/]+)/?$', 'index.php?product=$matches[1]', null];
        yield 'a path that is a literal of a rule it does not match' => ['category', 'category/(.+?)/?$', 'index.php?category_name=$matches[1]', null];
        // WordPress strips the captures of the permalink part of attachment rules: the parent segment is client-chosen.
        yield 'attachment under a post' => ['hello-world/attachment/picture', '[^/]+/attachment/([^/]+)/?$', 'index.php?attachment=$matches[1]', null];
        yield 'attachment rule of /%postname%/' => ['random-123/whatever', '[^/]+/([^/]+)/?$', 'index.php?attachment=$matches[1]', null];
        yield 'a literal brace in the client-chosen part' => ['{name}/attachment/picture', '[^/]+/attachment/([^/]+)/?$', 'index.php?attachment=$matches[1]', null];
        // Substrings of the rule's own regex syntax, sent as the client-chosen segment.
        yield 'a quantifier fragment of the rule as a segment' => ['+/foo', '[^/]+/([^/]+)/?$', 'index.php?attachment=$matches[1]', null];
        yield 'a character class fragment of the rule as a segment' => [']+/foo', '[^/]+/([^/]+)/?$', 'index.php?attachment=$matches[1]', null];
        yield 'text after a rule without end anchor' => ['product/shoe/anything', 'product/([^/]+)', 'index.php?product=$matches[1]', null];
        yield 'nested groups' => ['api/v1/users', 'api/((v[0-9])/)?(.*)$', 'index.php?prefix=$matches[1]&version=$matches[2]&rest=$matches[3]', null];
        yield 'a mapped group inside a mapped group' => ['2026/11', '(([0-9]{4})/[0-9]{1,2})/?$', 'index.php?period=$matches[1]&year=$matches[2]', null];
        yield 'groups replaced by offset, not by number' => ['abc/12', '(?=[a-z]+/([0-9]+))([a-z]+)/[0-9]+$', 'index.php?page=$matches[1]&name=$matches[2]', '/{name}/{page}'];
        yield 'an empty group before a non-empty one' => ['12', '([a-z]*)([0-9]+)$', 'index.php?name=$matches[1]&page=$matches[2]', '/{name}{page}'];
        yield 'a group that did not participate before one that did' => ['bar', '(?:(foo)/)?(bar)$', 'index.php?foo=$matches[1]&bar=$matches[2]', '/{bar}'];
        yield 'a matched group mapped to no query variable stays literal' => ['robots.txt', '(robots)\.txt$', 'index.php?robots=1', '/robots.txt'];
        // WordPress's own legacy feed rule: the leading .* lets the client choose the prefix.
        yield 'a client-chosen prefix before an unmapped group' => ['anything/wp-atom.php', '.*wp-(atom|rdf|rss|rss2|feed|commentsrss2)\.php$', 'index.php?feed=old', null];
    }

    #[Test]
    #[DataProvider('rules')]
    public function itTurnsAMatchedRuleIntoARouteTemplate(string $request, string $rule, string $target, ?string $expected): void
    {
        $this->assertSame($expected, HttpRoute::fromMatchedRule($request, $rule, $target));
    }

    /**
     * Registered REST routes (core and plugin shapes) and the http.route they give.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function restRoutes(): iterable
    {
        yield 'a named group' => ['/wp/v2/posts/(?P<id>[\d]+)', '/wp/v2/posts/{id}'];
        yield 'two named groups' => ['/wp/v2/posts/(?P<parent>[\d]+)/revisions/(?P<id>[\d]+)', '/wp/v2/posts/{parent}/revisions/{id}'];
        yield 'an alternation inside the named group' => ['/wp/v2/users/(?P<id>(?:[\d]+|me))', '/wp/v2/users/{id}'];
        yield 'nested groups inside the named one' => ['/wp/v2/templates/(?P<id>([^\/:<>\*\?"\|]+(?:\/[^\/:<>\*\?"\|]+)?)[\/\w%-]+)', '/wp/v2/templates/{id}'];
        yield 'a slash inside the named group' => ['/wp/v2/block-renderer/(?P<name>[a-z0-9-]+/[a-z0-9-]+)', '/wp/v2/block-renderer/{name}'];
        yield 'escaped parentheses and brackets inside a class' => ['/wp/v2/global-styles/themes/(?P<stylesheet>[\/\s%\w\.\(\)\[\]\@_\-]+)/variations', '/wp/v2/global-styles/themes/{stylesheet}/variations'];
        yield 'no group' => ['/wp/v2/settings', '/wp/v2/settings'];
        yield 'the root route' => ['/', '/'];
        yield 'an unnamed group stays as it is' => ['/acme/v1/items/([\d]+)', '/acme/v1/items/([\d]+)'];
        yield 'a non-capturing top-level group stays as it is' => ['/acme/v1/items(?:/all)?', '/acme/v1/items(?:/all)?'];
        yield 'the (?<name>) spelling' => ['/acme/v1/items/(?<slug>[a-z-]+)', '/acme/v1/items/{slug}'];
        yield 'an escaped parenthesis outside a group' => ['/acme/v1/\(legacy\)/(?P<id>\d+)', '/acme/v1/\(legacy\)/{id}'];
        yield 'a class containing a parenthesis' => ['/acme/v1/[(]x[)]/(?P<id>\d+)', '/acme/v1/[(]x[)]/{id}'];
        yield 'a class starting with a closing bracket' => ['/acme/v1/[]a]+/(?P<id>\d+)', '/acme/v1/[]a]+/{id}'];
        yield 'a class right before the group closes' => ['/acme/v1/letters/(?P<letter>[a-z])', '/acme/v1/letters/{letter}'];
        // Unbalanced on purpose: a scanner that misreads the token still finds a matching ")" when they pair up.
        yield 'an escaped parenthesis that closes nothing' => ['/acme/v1/(?P<id>\d+\))', '/acme/v1/{id}'];
        yield 'a negated class starting with a closing bracket and holding a parenthesis' => ['/acme/v1/[^](]+/(?P<id>\d+)', '/acme/v1/[^](]+/{id}'];
        yield 'an unclosed group is copied' => ['/acme/v1/(?P<id>\d+', '/acme/v1/(?P<id>\d+'];
    }

    #[Test]
    #[DataProvider('restRoutes')]
    public function itTurnsARegisteredRestRouteIntoARouteTemplate(string $route, string $expected): void
    {
        $this->assertSame($expected, HttpRoute::fromRestRoute($route));
    }
}
