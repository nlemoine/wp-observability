<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\AdminCollector;
use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Phase\Boundary;
use n5s\WpObservability\Request\Constants;
use n5s\WpObservability\Request\Request;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AdminCollectorTest extends TestCase
{
    private RecordingHooks $hooks;

    private Tracer $tracer;

    private mixed $screen;

    protected function setUp(): void
    {
        // Under the Mantle bootstrap another test may have left a screen behind; the bare "admin" name needs none.
        $this->screen = $GLOBALS['current_screen'] ?? null;
        unset($GLOBALS['current_screen']);
        $this->hooks = new RecordingHooks();
        $this->tracer = new Tracer(new TestClock(10_000_000_000), TraceId::generate(), true);
        $this->tracer->startSpan('GET', SpanKind::Server, 9_000_000_000, Attributes::create([
            'http.request.method' => 'GET',
            RequestContext::ATTRIBUTE => RequestContext::Front->value,
        ]));
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['current_screen']);
        if ($this->screen !== null) {
            $GLOBALS['current_screen'] = $this->screen;
        }
    }

    private function request(string $script): Request
    {
        return new Request(method: 'GET', methodOriginal: 'GET', scheme: 'https', host: 'shop.test', port: null, path: $script, query: '', scriptName: $script, traceparent: null);
    }

    private function collector(Constants $constants, string $script = '/wp-admin/edit.php'): AdminCollector
    {
        $collector = new AdminCollector($constants, $this->request($script), $this->hooks);
        $collector->register($this->tracer);

        return $collector;
    }

    /** @return iterable<string, array{Constants, string, list<array{string, list<?string>, ?string, ?string}>}> */
    public static function boundarySets(): iterable
    {
        $menus = [
            ['admin_menu:end', [null], 'wp.admin.menu', 'wp.admin.init'],
            ['network_admin_menu:end', [null], 'wp.admin.menu', 'wp.admin.init'],
            ['user_admin_menu:end', [null], 'wp.admin.menu', 'wp.admin.init'],
        ];
        yield 'an admin screen' => [new Constants(admin: true), '/wp-admin/edit.php', [...$menus, ['admin_init:end', ['wp.admin.init'], null, 'wp.admin.screen']]];
        yield 'admin-post.php has no menu' => [new Constants(admin: true), '/wp/wp-admin/admin-post.php', [['admin_init:end', [null], 'wp.admin.init', 'wp.admin-post']]];
        yield 'admin-ajax.php has no menu' => [new Constants(admin: true, doingAjax: true), '/wp-admin/admin-ajax.php', [['admin_init:end', [null], 'wp.admin.init', 'wp.ajax']]];
        yield 'DOING_AJAX on an unexpected script has no menu' => [new Constants(admin: true, doingAjax: true), '/proxy/ajax.php', [['admin_init:end', [null], 'wp.admin.init', 'wp.ajax']]];
        yield 'async-upload.php under DOING_AJAX keeps its menu' => [new Constants(admin: true, doingAjax: true), '/wp-admin/async-upload.php', [...$menus, ['admin_init:end', ['wp.admin.init'], null, 'wp.ajax']]];
        yield 'none without WP_ADMIN' => [new Constants(), '/index.php', []];
        yield 'none without WP_ADMIN under DOING_CRON' => [new Constants(doingCron: true), '/wp-cron.php', []];
        yield 'none under WP-CLI' => [new Constants(admin: true, cli: true), '/usr/local/bin/wp', []];
    }

    /** @param list<array{string, list<?string>, ?string, ?string}> $expected mark, from, name, to */
    #[Test]
    #[DataProvider('boundarySets')]
    public function theBoundariesFollowTheBootFacts(Constants $constants, string $script, array $expected): void
    {
        $boundaries = $this->collector($constants, $script)->boundaries();

        $this->assertSame($expected, \array_map(static fn (Boundary $boundary): array => [$boundary->mark->name, $boundary->from, $boundary->name, $boundary->to], $boundaries));
        foreach ($boundaries as $boundary) {
            $this->assertTrue($boundary->isClosing);
            $this->assertNull($boundary->constant);
            $this->assertSame([], $boundary->contexts);
        }
    }

    #[Test]
    public function itRegistersTheScreenCorrectionWithoutTouchingWordpress(): void
    {
        $this->collector(new Constants(admin: true));

        $this->assertSame([10], $this->hooks->priorities('current_screen'));
        $this->assertSame([0], $this->hooks->acceptedArgs('current_screen'));
    }

    #[Test]
    public function currentScreenCorrectsAUrlDetectedContextToAdmin(): void
    {
        $this->collector(new Constants(admin: true));

        $this->hooks->fire('current_screen');

        $this->assertSame('admin', $this->tracer->getRootSpan()->getAttributes()->get(RequestContext::ATTRIBUTE));
    }

    #[Test]
    public function currentScreenOutsideWpAdminLeavesTheContextAlone(): void
    {
        // A front request where a plugin calls set_current_screen() after `wp`: still a template request.
        $this->collector(new Constants(), '/index.php');

        $this->hooks->fire('current_screen');

        $this->assertSame('front', $this->tracer->getRootSpan()->getAttributes()->get(RequestContext::ATTRIBUTE));
    }

    #[Test]
    public function currentScreenNeverOverwritesAConstantDecidedContext(): void
    {
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Ajax->value);
        $this->collector(new Constants(admin: true, doingAjax: true));

        $this->hooks->fire('current_screen');

        $this->assertSame('ajax', $this->tracer->getRootSpan()->getAttributes()->get(RequestContext::ATTRIBUTE));
    }

    #[Test]
    public function currentScreenLeavesAnEndedRootAlone(): void
    {
        $this->collector(new Constants(admin: true));
        $this->tracer->getRootSpan()->end();

        $this->hooks->fire('current_screen'); // no LogicException from setAttribute()

        $this->assertSame('front', $this->tracer->getRootSpan()->getAttributes()->get(RequestContext::ATTRIBUTE));
    }

    #[Test]
    public function theNamerLeavesAnotherContextAlone(): void
    {
        $this->collector(new Constants(admin: true))->nameTransaction();

        $this->assertSame('GET', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function theNamerLeavesAnEndedRootAlone(): void
    {
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Admin->value);
        $collector = $this->collector(new Constants(admin: true), '/wp-admin/upgrade.php');
        $this->tracer->getRootSpan()->end();

        $collector->nameTransaction(); // no LogicException from updateName()

        $this->assertSame('GET', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function anAdminRequestWithoutAScreenIsNamedAdmin(): void
    {
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Admin->value);

        $this->collector(new Constants(admin: true), '/wp-admin/upgrade.php')->nameTransaction();

        $this->assertSame('GET admin', $this->tracer->getRootSpan()->getName());
        $this->assertNull($this->tracer->getRootSpan()->getAttributes()->get('wp.admin.screen'));
    }

    #[Test]
    public function aCurrentScreenThatIsNoWpScreenFallsThroughToTheAdminPostRule(): void
    {
        $root = $this->tracer->getRootSpan();
        $root->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Admin->value);
        $GLOBALS['current_screen'] = (object) ['id' => 'edit-post'];

        $this->collector(new Constants(admin: true), '/wp-admin/admin-post.php')->nameTransaction();

        $this->assertSame('GET admin-post', $root->getName());
        $this->assertNull($root->getAttributes()->get('wp.admin.screen'));
    }

    #[Test]
    public function anAdminPostRequestIsNamedBeforeWordpressFinishedLoading(): void
    {
        // WP_ADMIN decides the context before wp-load.php: a request that dies in wp_maintenance(), on a plugin
        // fatal or a dead database reaches the end of the request without pluggable.php. composer test:unit has
        // no WordPress function at all; under the Mantle bootstrap they exist, no handler is registered for the
        // action, and the name is the same.
        $root = $this->tracer->getRootSpan();
        $root->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Admin->value);
        $root->setAttribute('http.request.method', 'POST');
        $request = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- test isolation, restored below.
        $_REQUEST['action'] = 'wpo_save';
        try {
            $this->collector(new Constants(admin: true), '/wp-admin/admin-post.php')->nameTransaction();
        } finally {
            $_REQUEST = $request;
        }

        $this->assertSame('POST admin-post', $root->getName());
        $this->assertNull($root->getAttributes()->get('wp.admin.action'));
    }

    #[Test]
    public function aNameWithoutAScreenIsNotFinal(): void
    {
        // The head may print before set_current_screen(): without a screen the name is not final, and a later call
        // names the request again, here over a name written in between.
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Admin->value);
        $collector = $this->collector(new Constants(admin: true), '/wp-admin/upgrade.php');
        $collector->nameTransaction();
        $this->tracer->getRootSpan()->updateName('GET checkout');

        $collector->nameTransaction();

        $this->assertSame('GET admin', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function theNamerCannotRunBeforeRegister(): void
    {
        $this->expectException(LogicException::class);

        (new AdminCollector(new Constants(admin: true), $this->request('/wp-admin/edit.php'), new RecordingHooks()))->nameTransaction();
    }
}
