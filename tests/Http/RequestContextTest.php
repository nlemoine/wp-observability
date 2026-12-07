<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The real entry scripts on both servers: the script core runs, and the constants it defines (REST_REQUEST, DOING_AJAX,
 * DOING_CRON, WP_ADMIN, XMLRPC_REQUEST), decide the context, so each request gives its context's root name and phase
 * chain (docs/root-span.md, docs/phases.md). The sibling of tests/Unit/Request/RequestContextTest, which decides the
 * context from given facts; the names are those the in-process tests of each context expect.
 */
final class RequestContextTest extends WebTestCase
{
    /**
     * One case per entry script and server: the request, whether it needs an administrator, then the root's name, its
     * wp.context, the response's status and the phases after the trunk.
     *
     * @return iterable<string, array{string, string, string, array<string, string>, ?string, bool, string, string, int, list<string>}>
     */
    public static function entryPoints(): iterable
    {
        $form = ['Content-Type' => 'application/x-www-form-urlencoded'];
        $entryPoints = [
            'a REST route' => ['GET', '/wp-json/wp/v2/posts', [], null, false, 'GET /wp/v2/posts', 'rest', 200, ['wp.main', 'wp.rest.init', 'wp.rest']],
            // Core registers heartbeat for visitors too (wp_ajax_nopriv_heartbeat).
            'admin-ajax.php' => ['POST', '/wp-admin/admin-ajax.php', $form, 'action=heartbeat', false, 'POST ajax.heartbeat', 'ajax', 200, ['wp.admin.init', 'wp.ajax']],
            'wp-cron.php' => ['GET', '/wp-cron.php', [], null, false, 'GET cron', 'cron', 200, ['wp.cron']],
            'an admin screen' => ['GET', '/wp-admin/', [], null, true, 'GET admin.dashboard', 'admin', 200, ['wp.admin.menu', 'wp.admin.init', 'wp.admin.screen']],
            'xmlrpc.php' => [
                'POST',
                '/xmlrpc.php',
                ['Content-Type' => 'text/xml'],
                '<?xml version="1.0"?><methodCall><methodName>system.listMethods</methodName><params></params></methodCall>',
                false,
                'POST xmlrpc.system.listMethods',
                'xmlrpc',
                200,
                ['wp.xmlrpc'],
            ],
            // Empty credentials: the form again with its error, nothing written.
            'wp-login.php' => ['POST', '/wp-login.php', $form, 'log=&pwd=', false, 'POST login.login', 'login', 200, ['wp.login']],
            // Not /feed/: rss2 is the default feed, which has no type in the name.
            'a feed' => ['GET', '/feed/atom/', [], null, false, 'GET feed.atom', 'front', 200, ['wp.main', 'wp.template']],
            'a URL that matches nothing' => ['GET', '/wpobs-nothing-here/', [], null, false, 'GET 404', 'front', 404, ['wp.main', 'wp.template']],
        ];
        foreach (self::servers() as $label => [$server]) {
            foreach ($entryPoints as $entryPoint => $case) {
                yield $label . ', ' . $entryPoint => [$server, ...$case];
            }
        }
    }

    /**
     * @param array<string, string> $headers
     * @param list<string>          $phases
     */
    #[Test]
    #[DataProvider('entryPoints')]
    public function anEntryScriptGivesItsContextsNameAndPhases(
        string $server,
        string $method,
        string $uri,
        array $headers,
        ?string $body,
        bool $needsAdministrator,
        string $name,
        string $context,
        int $status,
        array $phases,
    ): void {

        if ($needsAdministrator) {
            $headers['Cookie'] = $this->loginUser($server);
        }
        $parent = self::createSpanContext();

        $response = $this->request($server, $method, $uri, parent: $parent, headers: $headers, body: $body);

        $this->assertSame($status, $response->getStatusCode());
        $spans = self::spans($this->waitFor($parent));
        $root = self::root($spans, $parent);
        $this->assertSame($name, $root['name'] ?? null);
        $attributes = self::attributes($root);
        $this->assertSame($context, $attributes['wp.context'] ?? null);
        $this->assertSame($status, $attributes['http.response.status_code'] ?? null);
        $this->assertSame([...self::TRUNK, ...$phases, 'wp.shutdown'], self::names(self::children($spans, $root)), 'the phase chain, by start');
    }
}
