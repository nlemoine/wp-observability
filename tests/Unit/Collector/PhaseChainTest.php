<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\AdminCollector;
use n5s\WpObservability\Collector\CoreCollector;
use n5s\WpObservability\Collector\LoginCollector;
use n5s\WpObservability\Collector\PhaseCollector;
use n5s\WpObservability\Collector\RestCollector;
use n5s\WpObservability\Collector\TemplateRequestCollector;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Request\Constants;
use n5s\WpObservability\Request\Request;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Tests\Support\RecordingHookRegistry;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The phase chain per context, as Bootstrap composes it: the collectors' boundaries on one PhaseCollector booted before
 * wp-settings.php, hooks fired by hand through the recording fake in WordPress's order, one millisecond apart.
 */
final class PhaseChainTest extends TestCase
{
    private const int ROOT_START = 9_000_000_000;

    private TestClock $clock;

    private RecordingHooks $hooks;

    private RecordingProcessor $processor;

    private Marks $marks;

    private Tracer $tracer;

    private PhaseCollector $phases;

    /** @var array<string, true> the constants the injected defined() reader reports */
    private array $defined = [];

    protected function setUp(): void
    {
        $this->clock = new TestClock(10_000_000_000);
        $this->hooks = new RecordingHooks();
        $this->processor = new RecordingProcessor();
        $this->marks = new Marks();
    }

    /** Bootstrap's composition and registration order for a request of this context, constants and script. */
    private function boot(RequestContext $context, Constants $constants = new Constants(), string $script = '/index.php'): void
    {
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET', SpanKind::Server, self::ROOT_START, Attributes::create([RequestContext::ATTRIBUTE => $context->value]));
        $request = new Request(method: 'GET', methodOriginal: 'GET', scheme: 'https', host: 'shop.test', port: null, path: $script, query: '', scriptName: $script, traceparent: null);
        $core = new CoreCollector($this->marks, $this->hooks, $this->clock, new RecordingHookRegistry());
        $template = new TemplateRequestCollector($this->hooks);
        $rest = new RestCollector($this->marks, $this->hooks);
        $admin = new AdminCollector($constants, $request, $this->hooks);
        $login = new LoginCollector($this->hooks);
        $timestart = null;
        $this->phases = new PhaseCollector(
            [...$core->boundaries(), ...$template->boundaries(), ...$rest->boundaries(), ...$admin->boundaries()],
            [...$core->subPhases(), ...$template->subPhases()],
            $this->marks,
            $this->clock,
            $this->hooks,
            'wp.bootstrap',
            static function () use (&$timestart): mixed {
                return $timestart;
            },
            fn (string $name): bool => isset($this->defined[$name]),
        );
        $this->phases->register($this->tracer);
        $rest->register($this->tracer);
        $admin->register($this->tracer);
        $login->register($this->tracer);
        $template->register($this->tracer);
        $core->register($this->tracer);
        $timestart = 9.5; // wp-settings.php ran timer_start()
    }

    private function fire(string $hook, mixed ...$args): void
    {
        $this->clock->advance(1_000_000);
        $this->hooks->fire($hook, null, ...$args);
    }

    /** The trunk, from the root's start to the end of wp_loaded at 10.005 s. */
    private function trunk(): void
    {
        foreach (['muplugins_loaded', 'plugins_loaded', 'after_setup_theme', 'init', 'wp_loaded'] as $hook) {
            $this->fire($hook);
        }
    }

    /** @return list<SpanData> the root's children, the phases, in dispatch order */
    private function phases(): array
    {
        $root = $this->tracer->getRootSpan()->getSpanId();

        return \array_values(\array_filter($this->processor->spans, static fn (SpanData $span): bool => $span->parentSpanId?->equals($root) ?? false));
    }

    /** @return array<string, array{int, int}> name => [start, end] of every phase after wp.loaded, in dispatch order */
    private function contextPhases(): array
    {
        $windows = [];
        $trunk = ['wp.bootstrap', 'wp.plugins', 'wp.theme', 'wp.init', 'wp.loaded'];
        foreach ($this->phases() as $index => $span) {
            if ($index < \count($trunk)) {
                $this->assertSame($trunk[$index], $span->name, 'the trunk comes first');

                continue;
            }
            $this->assertArrayNotHasKey($span->name, $windows, $span->name . ' is emitted once');
            $windows[$span->name] = [$span->startEpochNanos, $span->endEpochNanos];
        }

        return $windows;
    }

    private function context(): ?string
    {
        $context = $this->tracer->getRootSpan()->getAttributes()->get(RequestContext::ATTRIBUTE);

        return \is_string($context) ? $context : null;
    }

    #[Test]
    public function aFrontRequestHasWpMainThenWpTemplate(): void
    {
        $this->boot(RequestContext::Front);
        $this->trunk();

        $this->fire('do_parse_request', true);
        $this->fire('wp');
        $this->fire('template_redirect');
        $this->fire('shutdown');

        $this->assertSame([
            'wp.main' => [10_005_000_000, 10_007_000_000],
            'wp.template' => [10_007_000_000, 10_009_000_000],
        ], $this->contextPhases(), 'wp.template starts at the end of wp');
        $this->assertSame(10_009_000_000, $this->tracer->getCurrentSpan()->getStartEpochNanos(), 'wp.shutdown opens where wp.template ends');
    }

    #[Test]
    public function withoutATemplateTheStretchAfterWpIsRootTime(): void
    {
        $this->boot(RequestContext::Front);
        $this->trunk();

        $this->fire('wp');
        $this->fire('wp'); // a second wp() call, with no template either
        $this->fire('shutdown');

        $this->assertSame(['wp.main' => [10_005_000_000, 10_006_000_000]], $this->contextPhases());
    }

    #[Test]
    public function wpCalledEarlyIsIgnoredAndTheRealOneAccepted(): void
    {
        $this->boot(RequestContext::Front);
        foreach (['muplugins_loaded', 'plugins_loaded', 'after_setup_theme'] as $hook) {
            $this->fire($hook);
        }
        $this->clock->advance(1_000_000);
        $this->hooks->fire('init', \PHP_INT_MIN);
        $this->fire('wp'); // a plugin calling wp() on init
        $this->clock->advance(1_000_000);
        $this->hooks->fire('init', \PHP_INT_MAX);
        $this->fire('wp_loaded');
        $this->fire('wp');
        $this->fire('shutdown');

        $this->assertSame(['wp.main' => [10_007_000_000, 10_008_000_000]], $this->contextPhases());
    }

    #[Test]
    public function wpIsNoBoundaryOutsideTheFrontAndRestContexts(): void
    {
        $this->boot(RequestContext::Admin);
        $this->trunk();

        $this->fire('wp');
        $this->fire('template_redirect');
        $this->fire('shutdown');

        $this->assertSame([], $this->contextPhases());
        $this->assertNull($this->marks->get('wp:end'));
    }

    #[Test]
    public function aLoginServedFromTemplateRedirectKeepsWpTemplate(): void
    {
        $this->boot(RequestContext::Front);
        $this->trunk();

        $this->fire('wp');
        $this->fire('template_redirect');
        $this->fire('login_init'); // a plugin serving wp-login.php from template_redirect
        $this->fire('shutdown');

        $this->assertSame('login', $this->context());
        $this->assertSame([
            'wp.main' => [10_005_000_000, 10_006_000_000],
            'wp.template' => [10_006_000_000, 10_009_000_000],
        ], $this->contextPhases());
    }

    #[Test]
    public function theRestTakeoverOnRestApiInitClosesWpMainAndCorrectsTheContext(): void
    {
        // A custom rest_url_prefix: the URL guessed Front.
        $this->boot(RequestContext::Front);
        $this->trunk();

        $this->fire('do_parse_request', true);
        $this->defined['REST_REQUEST'] = true; // rest_api_loaded() on parse_request
        $this->fire('rest_api_init');
        $this->fire('rest_authentication_errors', null);
        $this->fire('rest_jsonp_enabled', true); // serve_request(): ignored, the takeover happened
        $this->fire('shutdown');

        $this->assertSame([
            'wp.main' => [10_005_000_000, 10_007_000_000],
            'wp.rest.init' => [10_007_000_000, 10_007_000_000],
            'wp.rest' => [10_007_000_000, 10_010_000_000],
        ], $this->contextPhases());
        $this->assertSame('rest', $this->context());
    }

    #[Test]
    public function aServerBuiltOnInitHasTheTakeoverOnRestJsonpEnabled(): void
    {
        $this->boot(RequestContext::Rest);
        foreach (['muplugins_loaded', 'plugins_loaded', 'after_setup_theme'] as $hook) {
            $this->fire($hook);
        }
        $this->clock->advance(1_000_000);
        $this->hooks->fire('init', \PHP_INT_MIN);
        $this->fire('rest_api_init'); // a plugin calling rest_get_server() on init, before REST_REQUEST
        $this->clock->advance(1_000_000);
        $this->hooks->fire('init', \PHP_INT_MAX);
        $this->fire('wp_loaded');
        $this->defined['REST_REQUEST'] = true;
        $this->fire('rest_jsonp_enabled', true);
        $this->fire('shutdown');

        $this->assertSame([
            'wp.main' => [10_007_000_000, 10_008_000_000],
            'wp.rest' => [10_008_000_000, 10_009_000_000],
        ], $this->contextPhases(), 'no wp.rest.init: its time sits in wp.init');
        $this->assertNull($this->marks->get('rest_api_init:start'));
    }

    #[Test]
    public function aJsonpWpDieOnARestRequestAfterTheTakeoverIsIgnored(): void
    {
        $this->boot(RequestContext::Rest);
        $this->trunk();
        $this->defined['REST_REQUEST'] = true;

        $this->fire('rest_api_init');
        // ?_jsonp=: wp_die() in the endpoint applies rest_jsonp_enabled through wp_is_jsonp_request().
        $this->fire('rest_jsonp_enabled', true);
        $this->fire('shutdown');

        $this->assertSame(['wp.main', 'wp.rest.init', 'wp.rest'], \array_keys($this->contextPhases()));
        $this->assertSame([10_006_000_000, 10_008_000_000], $this->contextPhases()['wp.rest']);
    }

    #[Test]
    public function restApiInitWithoutRestRequestIsNoBoundary(): void
    {
        // A front page preloading REST data: rest_do_request() builds the server.
        $this->boot(RequestContext::Front);
        $this->trunk();

        $this->fire('rest_api_init');
        $this->fire('rest_jsonp_enabled', true);
        $this->fire('wp');
        $this->fire('shutdown');

        $this->assertSame(['wp.main' => [10_005_000_000, 10_008_000_000]], $this->contextPhases());
        $this->assertSame('front', $this->context());
    }

    #[Test]
    public function theTakeoverIsRefusedOutsideTheNeutralStretch(): void
    {
        $this->boot(RequestContext::Front);
        $this->trunk();
        $this->fire('wp');
        $this->fire('template_redirect');
        $this->defined['REST_REQUEST'] = true;

        $this->fire('rest_api_init'); // rest_do_request() inside the template, REST_REQUEST defined by a plugin
        $this->fire('shutdown');

        $this->assertSame(['wp.main', 'wp.template'], \array_keys($this->contextPhases()));
        $this->assertSame('front', $this->context());
    }

    #[Test]
    public function aWpCliCommandDefiningRestRequestMovesNothingAfterWpLoaded(): void
    {
        $this->boot(RequestContext::WpCli);
        $this->trunk();
        $this->defined['REST_REQUEST'] = true; // LifterLMS's CLI does it

        $this->fire('do_parse_request', true);
        $this->fire('rest_api_init');
        $this->fire('rest_jsonp_enabled', true);
        $this->fire('wp');
        $this->fire('template_redirect');
        $this->fire('shutdown');

        $this->assertSame([], $this->contextPhases());
        $this->assertSame('wpcli', $this->context());
    }

    /** @return iterable<string, array{string}> */
    public static function menus(): iterable
    {
        yield 'blog admin' => ['admin_menu'];
        yield 'network admin' => ['network_admin_menu'];
        yield 'user admin' => ['user_admin_menu'];
    }

    #[Test]
    #[DataProvider('menus')]
    public function anAdminScreenHasTheMenuInitAndScreenPhases(string $menu): void
    {
        $this->boot(RequestContext::Admin, new Constants(admin: true), '/wp-admin/edit.php');
        $this->trunk();

        $this->fire('_' . $menu);
        $this->fire($menu);
        $this->fire('admin_menu'); // a later variant, fired by hand: ignored
        $this->fire('admin_init');
        $this->fire('current_screen');
        $this->fire('shutdown');

        $this->assertSame([
            'wp.admin.menu' => [10_005_000_000, 10_007_000_000],
            'wp.admin.init' => [10_007_000_000, 10_009_000_000],
            'wp.admin.screen' => [10_009_000_000, 10_011_000_000],
        ], $this->contextPhases(), 'each phase starts at the end of the previous one');
    }

    #[Test]
    public function aLoggedOutRedirectBeforeTheMenuLeavesTheStretchUnnamed(): void
    {
        $this->boot(RequestContext::Admin, new Constants(admin: true), '/wp-admin/edit.php');
        $this->trunk();

        $this->fire('shutdown'); // auth_redirect() exits

        $this->assertSame([], $this->contextPhases());
    }

    #[Test]
    public function anAdminScreenCallingWpKeepsItsScreenPhase(): void
    {
        $this->boot(RequestContext::Admin, new Constants(admin: true), '/wp-admin/edit.php');
        $this->trunk();
        $this->fire('admin_menu');
        $this->fire('admin_init');

        // edit.php's wp_edit_posts_query() calls wp().
        $this->fire('do_parse_request', true);
        $this->fire('wp');
        $this->fire('template_redirect');
        $this->fire('shutdown');

        $this->assertSame(['wp.admin.menu', 'wp.admin.init', 'wp.admin.screen'], \array_keys($this->contextPhases()));
        $this->assertSame([10_007_000_000, 10_011_000_000], $this->contextPhases()['wp.admin.screen']);
    }

    #[Test]
    public function adminPostHasTheInitAndAdminPostPhases(): void
    {
        $this->boot(RequestContext::Admin, new Constants(admin: true), '/wp/wp-admin/admin-post.php');
        $this->trunk();

        $this->fire('admin_init');
        $this->fire('current_screen');
        $this->fire('shutdown');

        $this->assertSame([
            'wp.admin.init' => [10_005_000_000, 10_006_000_000],
            'wp.admin-post' => [10_006_000_000, 10_008_000_000],
        ], $this->contextPhases());
    }

    /** @return iterable<string, array{string}> */
    public static function ajaxScripts(): iterable
    {
        yield 'admin-ajax.php' => ['/wp-admin/admin-ajax.php'];
        // A proxy rewriting SCRIPT_NAME: DOING_AJAX decides, not the script.
        yield 'an unexpected script name' => ['/index.php'];
    }

    #[Test]
    #[DataProvider('ajaxScripts')]
    public function anAjaxRequestHasTheInitAndAjaxPhases(string $script): void
    {
        $this->boot(RequestContext::Ajax, new Constants(admin: true, doingAjax: true), $script);
        $this->trunk();

        $this->fire('admin_init');
        $this->fire('current_screen'); // wp_ajax_inline_save() sets a screen: the ajax work stays wp.ajax
        $this->fire('shutdown');

        $this->assertSame([
            'wp.admin.init' => [10_005_000_000, 10_006_000_000],
            'wp.ajax' => [10_006_000_000, 10_008_000_000],
        ], $this->contextPhases(), 'wp.admin.init starts at the end of wp_loaded');
    }

    #[Test]
    public function asyncUploadUnderDoingAjaxKeepsItsMenu(): void
    {
        $this->boot(RequestContext::Ajax, new Constants(admin: true, doingAjax: true), '/wp-admin/async-upload.php');
        $this->trunk();

        $this->fire('admin_menu');
        $this->fire('admin_init');
        $this->fire('shutdown');

        $this->assertSame([
            'wp.admin.menu' => [10_005_000_000, 10_006_000_000],
            'wp.admin.init' => [10_006_000_000, 10_007_000_000],
            'wp.ajax' => [10_007_000_000, 10_008_000_000],
        ], $this->contextPhases());
    }

    /** @return iterable<string, array{RequestContext, Constants, string, string}> */
    public static function menuLessScripts(): iterable
    {
        yield 'admin-ajax.php' => [RequestContext::Ajax, new Constants(admin: true, doingAjax: true), '/wp-admin/admin-ajax.php', 'wp.ajax'];
        yield 'admin-post.php' => [RequestContext::Admin, new Constants(admin: true), '/wp/wp-admin/admin-post.php', 'wp.admin-post'];
    }

    #[Test]
    #[DataProvider('menuLessScripts')]
    public function adminMenuFiredFromAdminInitOnAMenuLessScriptIsNoBoundary(RequestContext $context, Constants $constants, string $script, string $work): void
    {
        $this->boot($context, $constants, $script);
        $this->trunk();
        $this->hooks->addAction('admin_init', fn (): mixed => $this->hooks->fire('admin_menu'), 10, 0);

        $this->fire('admin_init');
        $this->fire('admin_menu'); // and by hand afterwards
        $this->fire('shutdown');

        $this->assertSame([
            'wp.admin.init' => [10_005_000_000, 10_006_000_000],
            $work => [10_006_000_000, 10_008_000_000],
        ], $this->contextPhases());
        $this->assertNull($this->marks->get('admin_menu:end'));
    }

    #[Test]
    public function adminInitFiredInsideAdminMenuOnAnAdminScreenLeavesTheMenuPhaseIntact(): void
    {
        $this->boot(RequestContext::Admin, new Constants(admin: true), '/wp-admin/edit.php');
        $this->trunk();
        $this->hooks->addAction('admin_menu', fn (): mixed => $this->hooks->fire('admin_init'), 10, 0);

        $this->fire('admin_menu');
        $this->fire('admin_init');
        $this->fire('shutdown');

        $this->assertSame([
            'wp.admin.menu' => [10_005_000_000, 10_006_000_000],
            'wp.admin.init' => [10_006_000_000, 10_007_000_000],
            'wp.admin.screen' => [10_007_000_000, 10_008_000_000],
        ], $this->contextPhases(), 'the real admin_init closes wp.admin.init');
    }

    #[Test]
    public function anAdminScreenWithoutAMenuNeverReachesTheScreenPhase(): void
    {
        // An admin.php script exiting before menu.php: admin_init is accepted from wp.admin.init only.
        $this->boot(RequestContext::Admin, new Constants(admin: true), '/wp-admin/edit.php');
        $this->trunk();

        $this->fire('admin_init');
        $this->fire('shutdown');

        $this->assertSame([], $this->contextPhases());
        $this->assertNull($this->marks->get('admin_init:end'));
    }

    /** @return iterable<string, array{RequestContext, Constants}> */
    public static function adminInitByHand(): iterable
    {
        yield 'a cron event' => [RequestContext::Cron, new Constants(doingCron: true)];
        yield 'a front request' => [RequestContext::Front, new Constants()];
        yield 'a WP-CLI command with --context=admin' => [RequestContext::WpCli, new Constants(admin: true, cli: true)];
    }

    #[Test]
    #[DataProvider('adminInitByHand')]
    public function adminHooksFiredByHandOutsideWpAdminAreNoBoundary(RequestContext $context, Constants $constants): void
    {
        $this->boot($context, $constants);
        $this->trunk();

        $this->fire('admin_menu');
        $this->fire('admin_init'); // 58 wordpress.org plugins call do_action('admin_init') themselves
        $this->fire('shutdown');

        $this->assertNull($this->marks->get('admin_menu:end'));
        $this->assertNull($this->marks->get('admin_init:end'));
        $this->assertSame([], \array_intersect(['wp.admin.menu', 'wp.admin.init', 'wp.admin.screen'], \array_keys($this->contextPhases())));
    }

    #[Test]
    public function adminInitOnAFrontRequestBeforeWpLeavesWpMain(): void
    {
        $this->boot(RequestContext::Front);
        $this->trunk();

        $this->fire('admin_init');
        $this->fire('wp');
        $this->fire('shutdown');

        $this->assertSame(['wp.main' => [10_005_000_000, 10_007_000_000]], $this->contextPhases());
    }

    /** @return iterable<string, array{RequestContext, string}> */
    public static function neutralNames(): iterable
    {
        yield 'wp-cron.php' => [RequestContext::Cron, 'wp.cron'];
        yield 'wp-login.php' => [RequestContext::Login, 'wp.login'];
        yield 'xmlrpc.php' => [RequestContext::XmlRpc, 'wp.xmlrpc'];
    }

    #[Test]
    #[DataProvider('neutralNames')]
    public function theNeutralStretchIsNamedAfterTheContextAtTheShutdown(RequestContext $context, string $name): void
    {
        $this->boot($context);
        $this->trunk();

        $this->fire('shutdown');

        $this->assertSame([$name => [10_005_000_000, 10_006_000_000]], $this->contextPhases());
        $this->assertSame(10_006_000_000, $this->tracer->getCurrentSpan()->getStartEpochNanos(), 'wp.shutdown opens where it ends');
    }

    #[Test]
    #[DataProvider('neutralNames')]
    public function endAppliesTheNeutralNamesWhenTheShutdownActionNeverFired(RequestContext $context, string $name): void
    {
        $this->boot($context);
        $this->trunk();
        $this->clock->advance(1_000_000);

        $this->phases->end();

        $this->assertSame([$name => [10_005_000_000, 10_006_000_000]], $this->contextPhases());
        $this->assertNull($this->marks->get('shutdown:start'), 'end() records no shutdown mark');
    }

    #[Test]
    public function theCorrectedContextNamesTheNeutralStretch(): void
    {
        // wp-login.php behind another path: guessed Front, corrected on login_init.
        $this->boot(RequestContext::Front);
        $this->trunk();

        $this->fire('login_init');
        $this->fire('shutdown');

        $this->assertSame(['wp.login' => [10_005_000_000, 10_007_000_000]], $this->contextPhases());
    }

    /** @return iterable<string, array{RequestContext, Constants}> */
    public static function unnamedNeutralStretches(): iterable
    {
        yield 'a front script without wp()' => [RequestContext::Front, new Constants()];
        yield 'a REST request exiting before the takeover' => [RequestContext::Rest, new Constants()];
        yield 'an ajax 400 before admin_init' => [RequestContext::Ajax, new Constants(admin: true, doingAjax: true)];
        yield 'an admin redirect before the menu' => [RequestContext::Admin, new Constants(admin: true)];
        yield 'a WP-CLI command' => [RequestContext::WpCli, new Constants(cli: true)];
        yield 'wp cron event run' => [RequestContext::WpCli, new Constants(doingCron: true, cli: true)];
    }

    #[Test]
    #[DataProvider('unnamedNeutralStretches')]
    public function theNeutralStretchOfTheOtherContextsStaysRootTime(RequestContext $context, Constants $constants): void
    {
        $this->boot($context, $constants);
        $this->trunk();

        $this->fire('shutdown');

        $this->assertSame([], $this->contextPhases());
    }

    #[Test]
    public function anExitInsideWpIsACutWpMain(): void
    {
        $this->boot(RequestContext::Front);
        $this->trunk();

        $this->fire('do_parse_request', true);
        $this->fire('shutdown'); // a framework route exits inside parse_request

        $this->assertSame(['wp.main' => [10_005_000_000, 10_007_000_000]], $this->contextPhases());
    }

    #[Test]
    public function doParseRequestNamesNothingOutsideTheFrontAndRestContexts(): void
    {
        $this->boot(RequestContext::Admin);
        $this->trunk();

        $this->fire('do_parse_request', true);
        $this->fire('shutdown');

        $this->assertSame([], $this->contextPhases());
        $this->assertNull($this->marks->get('do_parse_request:start'));
    }

    #[Test]
    public function aWpLoginContextKeepsTheWpMainNameGivenEarlier(): void
    {
        $this->boot(RequestContext::Front);
        $this->trunk();

        $this->fire('do_parse_request', true);
        $this->fire('login_init'); // a plugin serving wp-login.php from parse_request, then exit
        $this->fire('shutdown');

        $this->assertSame(['wp.main' => [10_005_000_000, 10_008_000_000]], $this->contextPhases(), 'the first name wins');
    }

    #[Test]
    public function underAlternateCronWpLoadedRunsToTheShutdownWithoutWpCron(): void
    {
        $this->boot(RequestContext::Front);
        foreach (['muplugins_loaded', 'plugins_loaded', 'after_setup_theme', 'init'] as $hook) {
            $this->fire($hook);
        }
        $this->clock->advance(1_000_000);
        $this->hooks->fire('wp_loaded', \PHP_INT_MIN);
        // spawn_cron() runs wp-cron.php at wp_loaded priority 20; an event corrects the context, then wp-cron.php dies.
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Cron->value);
        $this->fire('shutdown');

        $this->assertSame([], $this->contextPhases());
        $this->assertSame([10_004_000_000, 10_006_000_000], [$this->phases()[4]->startEpochNanos, $this->phases()[4]->endEpochNanos]);
        $this->assertSame('wp.loaded', $this->phases()[4]->name);
    }

    #[Test]
    public function aRestRequestNamedOnDoParseRequestIsTakenOver(): void
    {
        $this->boot(RequestContext::Rest);
        $this->trunk();

        $this->fire('do_parse_request', true);
        $this->defined['REST_REQUEST'] = true;
        $this->fire('rest_api_init');
        $this->fire('shutdown');

        $this->assertSame([
            'wp.main' => [10_005_000_000, 10_007_000_000],
            'wp.rest.init' => [10_007_000_000, 10_007_000_000],
            'wp.rest' => [10_007_000_000, 10_008_000_000],
        ], $this->contextPhases());
    }

    /** @return list<string> the phases' names */
    private function names(): array
    {
        return \array_map(static fn (SpanData $span): string => $span->name, $this->phases());
    }

    #[Test]
    public function anExitBeforeTheShutdownActionClosesTheOpenPhaseInFinish(): void
    {
        $this->boot(RequestContext::Front);
        $this->trunk();
        $this->fire('wp');
        $this->fire('template_redirect');
        $this->clock->advance(1_000_000);

        $this->phases->end();

        $this->assertSame(['wp.bootstrap', 'wp.plugins', 'wp.theme', 'wp.init', 'wp.loaded', 'wp.main', 'wp.template'], $this->names());
    }

    /** @return array<string, array{int, int, ?string}> name => [start, end, parent name] of every sub-phase recorded */
    private function subPhases(): array
    {
        $names = [];
        foreach ($this->processor->spans as $span) {
            $names[$span->spanId->toString()] = $span->name;
        }
        $subPhases = [];
        foreach ($this->processor->spans as $span) {
            if (!\in_array($span->name, ['wp.plugins_loaded', 'wp.query', 'wp.template_redirect', 'wp.template_include'], true)) {
                continue;
            }
            $this->assertArrayNotHasKey($span->name, $subPhases, $span->name . ' is recorded once');
            $subPhases[$span->name] = [$span->startEpochNanos, $span->endEpochNanos, $names[$span->parentSpanId?->toString() ?? ''] ?? null];
        }

        return $subPhases;
    }

    /**
     * WP::main() and template-loader.php, each hook fired whole one millisecond apart, from 10.006 s; the
     * template_redirect callbacks take a millisecond. A zero-length sub-phase would be adopted by the next one, which
     * starts at the same instant: containment is inclusive.
     */
    private function templateRequest(): void
    {
        $this->hooks->addAction('template_redirect', fn () => $this->clock->advance(1_000_000), 10, 0);
        $this->fire('do_parse_request', true);
        $this->fire('parse_request');
        $this->fire('pre_handle_404', false);
        $this->fire('wp');
        $this->fire('template_redirect');
        $this->fire('template_include', '/themes/twenty/index.php');
    }

    #[Test]
    public function aFrontRequestHasEachSubPhaseInsideItsPhase(): void
    {
        $this->boot(RequestContext::Front);
        $this->trunk();

        $this->templateRequest();
        $this->fire('shutdown');

        $this->assertSame([
            'wp.plugins_loaded' => [10_002_000_000, 10_002_000_000, 'wp.plugins'],
            'wp.query' => [10_007_000_000, 10_008_000_000, 'wp.main'],
            'wp.template_redirect' => [10_010_000_000, 10_011_000_000, 'wp.template'],
            'wp.template_include' => [10_011_000_000, 10_012_000_000, 'wp.template'],
        ], $this->subPhases());
        $this->assertSame([
            'wp.main' => [10_005_000_000, 10_009_000_000],
            'wp.template' => [10_009_000_000, 10_013_000_000],
        ], $this->contextPhases(), 'the phases are unchanged');
    }

    #[Test]
    public function eachSubPhaseIsTimedByItsHooks(): void
    {
        $this->boot(RequestContext::Front);
        $this->fire('muplugins_loaded');
        foreach (['plugins_loaded', 'parse_request', 'template_redirect'] as $hook) {
            $this->hooks->addAction($hook, fn () => $this->clock->advance(4_000_000), 10, 0);
        }
        $this->hooks->addFilterSideEffect('template_include', fn () => $this->clock->advance(2_000_000), 10, 1);
        $this->fire('plugins_loaded'); // 10.002, its callbacks take 4 ms
        foreach (['after_setup_theme', 'init', 'wp_loaded'] as $hook) {
            $this->fire($hook);
        }

        $this->templateRequest(); // from 10.010
        $this->fire('shutdown');

        $this->assertSame([
            'wp.plugins_loaded' => [10_002_000_000, 10_006_000_000, 'wp.plugins'],
            'wp.query' => [10_015_000_000, 10_016_000_000, 'wp.main'],
            'wp.template_redirect' => [10_018_000_000, 10_023_000_000, 'wp.template'],
            'wp.template_include' => [10_023_000_000, 10_026_000_000, 'wp.template'],
        ], $this->subPhases());
        $this->assertSame([10_006_000_000, 10_007_000_000], [$this->processor->get('wp.theme')?->startEpochNanos, $this->processor->get('wp.theme')?->endEpochNanos], 'wp.plugins_loaded ends where wp.plugins does');
    }

    #[Test]
    public function aRestRequestHasNoWpQuery(): void
    {
        $this->boot(RequestContext::Rest);
        $this->trunk();

        $this->fire('do_parse_request', true);
        $this->clock->advance(1_000_000);
        $this->hooks->fire('parse_request', \PHP_INT_MIN);
        // rest_api_loaded() on parse_request: the takeover, then the response, then the die.
        $this->defined['REST_REQUEST'] = true;
        $this->fire('rest_api_init');
        $this->fire('shutdown');

        $this->assertSame(['wp.plugins_loaded'], \array_keys($this->subPhases()));
    }

    #[Test]
    public function aRestRequestServedInsideParseRequestHasNoWpQueryWhenWpGoesOn(): void
    {
        // Mantle's simulated REST request: WP::main() carries on once the response is served.
        $this->boot(RequestContext::Rest);
        $this->trunk();
        $this->defined['REST_REQUEST'] = true;
        $this->hooks->addAction('parse_request', fn () => $this->fire('rest_api_init'), 10, 0);

        $this->templateRequest();
        $this->fire('shutdown');

        $this->assertSame(['wp.plugins_loaded'], \array_keys($this->subPhases()));
    }

    /** @return iterable<string, array{RequestContext, Constants, string}> */
    public static function contextsWithoutATemplate(): iterable
    {
        yield 'an admin screen' => [RequestContext::Admin, new Constants(admin: true), '/wp-admin/edit.php'];
        yield 'an ajax request' => [RequestContext::Ajax, new Constants(admin: true, doingAjax: true), '/wp-admin/admin-ajax.php'];
        yield 'wp-cron.php' => [RequestContext::Cron, new Constants(doingCron: true), '/wp-cron.php'];
        yield 'wp-login.php' => [RequestContext::Login, new Constants(), '/wp-login.php'];
    }

    #[Test]
    #[DataProvider('contextsWithoutATemplate')]
    public function theOtherContextsHaveOnlyWpPluginsLoadedEvenWhenTheTemplateHooksFire(RequestContext $context, Constants $constants, string $script): void
    {
        $this->boot($context, $constants, $script);
        $this->trunk();
        $this->fire('admin_menu');
        $this->fire('admin_init');

        // edit.php's wp_edit_posts_query() calls wp(); a plugin fires the template hooks by hand.
        $this->templateRequest();
        $this->fire('shutdown');

        $this->assertSame(['wp.plugins_loaded' => [10_002_000_000, 10_002_000_000, 'wp.plugins']], $this->subPhases());
    }

    #[Test]
    public function wpSignupHasWpQueryAndNoTemplateSubPhase(): void
    {
        // wp-signup.php, wp-activate.php and a direct wp-trackback.php call wp() without the template loader.
        $this->boot(RequestContext::Front, script: '/wp-signup.php');
        $this->trunk();

        $this->fire('do_parse_request', true);
        $this->fire('parse_request');
        $this->fire('pre_handle_404', false);
        $this->fire('wp');
        $this->fire('shutdown');

        $this->assertSame(['wp.plugins_loaded', 'wp.query'], \array_keys($this->subPhases()));
    }

    #[Test]
    public function templateHooksFiredByHandOutsideTheirPhaseAreIgnored(): void
    {
        $this->boot(RequestContext::Front);
        $this->trunk();
        // A plugin firing them on wp_loaded's neutral stretch, before wp().
        $this->fire('parse_request');
        $this->fire('pre_handle_404', false);
        $this->fire('template_redirect');
        $this->fire('template_include', '/x.php');

        $this->templateRequest(); // from 10.010
        $this->fire('plugins_loaded'); // and again in wp.template
        $this->fire('shutdown');

        $this->assertSame([
            'wp.plugins_loaded' => [10_002_000_000, 10_002_000_000, 'wp.plugins'],
            'wp.query' => [10_011_000_000, 10_012_000_000, 'wp.main'],
            'wp.template_redirect' => [10_014_000_000, 10_015_000_000, 'wp.template'],
            'wp.template_include' => [10_015_000_000, 10_016_000_000, 'wp.template'],
        ], $this->subPhases());
    }

    #[Test]
    public function aTemplateIncludeAppliedByHandInsideTemplateRedirectIsIgnored(): void
    {
        $this->boot(RequestContext::Front);
        $this->trunk();
        $this->hooks->addAction('template_redirect', fn () => $this->fire('template_include', '/x.php'), 10, 0);

        $this->templateRequest();
        $this->fire('shutdown');

        // template_redirect at 10.010, the hand-applied filter at 10.011, the end at 10.012, the real filter at 10.013.
        $this->assertSame([10_010_000_000, 10_012_000_000, 'wp.template'], $this->subPhases()['wp.template_redirect']);
        $this->assertSame([10_012_000_000, 10_013_000_000, 'wp.template'], $this->subPhases()['wp.template_include']);
    }

    #[Test]
    public function aSecondPairIsIgnored(): void
    {
        $this->boot(RequestContext::Front);
        $this->trunk();

        $this->templateRequest();
        // A plugin calling wp() again, then firing the template hooks.
        $this->fire('do_parse_request', true);
        $this->fire('parse_request');
        $this->fire('pre_handle_404', false);
        $this->fire('template_redirect');
        $this->fire('template_include', '/x.php');
        $this->fire('shutdown');

        $this->assertSame([
            'wp.plugins_loaded' => [10_002_000_000, 10_002_000_000, 'wp.plugins'],
            'wp.query' => [10_007_000_000, 10_008_000_000, 'wp.main'],
            'wp.template_redirect' => [10_010_000_000, 10_011_000_000, 'wp.template'],
            'wp.template_include' => [10_011_000_000, 10_012_000_000, 'wp.template'],
        ], $this->subPhases());
    }

    #[Test]
    public function aNestedTemplateRedirectKeepsTheOutermostPair(): void
    {
        $this->boot(RequestContext::Front);
        $this->trunk();
        $fired = false;
        $this->hooks->addAction('template_redirect', function () use (&$fired): void {
            if ($fired) {
                return;
            }
            $fired = true;
            $this->fire('template_redirect'); // at 10.011
            $this->clock->advance(1_000_000);
        }, 10, 0);

        // template_redirect at 10.010, fired again at 10.011, which ends at 10.012; the outer end at 10.014.
        $this->templateRequest();
        $this->fire('shutdown');

        $this->assertSame([10_010_000_000, 10_014_000_000, 'wp.template'], $this->subPhases()['wp.template_redirect']);
        $this->assertSame([10_014_000_000, 10_015_000_000, 'wp.template'], $this->subPhases()['wp.template_include'], 'from the outermost end');
        $this->assertSame([10_009_000_000, 10_016_000_000], $this->contextPhases()['wp.template']);
    }

    #[Test]
    public function aSecondParseRequestEndRestartsWpQuery(): void
    {
        $this->boot(RequestContext::Front);
        $this->trunk();

        $this->fire('do_parse_request', true);
        $this->fire('parse_request');
        $this->fire('parse_request'); // a plugin parsing the request again, before query_posts()
        $this->fire('pre_handle_404', false);
        $this->fire('wp');
        $this->fire('shutdown');

        $this->assertSame([10_008_000_000, 10_009_000_000, 'wp.main'], $this->subPhases()['wp.query'], 'the latest start');
    }

    #[Test]
    public function aCanonicalRedirectCutsWpTemplateRedirectAtTheShutdown(): void
    {
        $this->boot(RequestContext::Front);
        $this->trunk();
        $this->fire('do_parse_request', true);
        $this->fire('parse_request');
        $this->fire('pre_handle_404', false);
        $this->fire('wp');
        $this->clock->advance(1_000_000);
        $this->hooks->fire('template_redirect', \PHP_INT_MIN); // redirect_canonical() exits at priority 10

        $this->fire('shutdown');

        $this->assertSame([10_010_000_000, 10_011_000_000, 'wp.template'], $this->subPhases()['wp.template_redirect']);
        $this->assertArrayNotHasKey('wp.template_include', $this->subPhases());
        $this->assertSame([10_009_000_000, 10_011_000_000], $this->contextPhases()['wp.template']);
    }

    #[Test]
    public function aWpDieInsideTheMainQueryCutsWpQueryWhenEndClosesTheChain(): void
    {
        $this->boot(RequestContext::Front);
        $this->trunk();
        $this->fire('do_parse_request', true);
        $this->fire('parse_request');
        $this->clock->advance(1_000_000);

        $this->phases->end(); // the shutdown action never fired

        $this->assertSame([10_007_000_000, 10_008_000_000, 'wp.main'], $this->subPhases()['wp.query']);
        $this->assertSame(['wp.main' => [10_005_000_000, 10_008_000_000]], $this->contextPhases());
    }

    /** @return iterable<string, array{string}> */
    public static function exitsBeforeTemplateInclude(): iterable
    {
        yield 'a feed' => ['do_feed_rss2'];
        yield 'robots.txt' => ['do_robots'];
        yield 'the favicon' => ['do_favicon'];
        yield 'a trackback' => ['do_trackback'];
        yield 'a HEAD request' => ['exit_on_http_head'];
    }

    #[Test]
    #[DataProvider('exitsBeforeTemplateInclude')]
    public function wpTemplateIncludeIsDroppedNotCutWhenTheLoaderReturnsBeforeTheFilter(string $hook): void
    {
        $this->boot(RequestContext::Front);
        $this->trunk();
        $this->fire('do_parse_request', true);
        $this->fire('parse_request');
        $this->fire('pre_handle_404', false);
        $this->fire('wp');
        $this->fire('template_redirect');

        $this->fire($hook, true);
        $this->fire('shutdown');

        $this->assertSame(['wp.plugins_loaded', 'wp.query', 'wp.template_redirect'], \array_keys($this->subPhases()));
        $this->assertSame([10_009_000_000, 10_012_000_000], $this->contextPhases()['wp.template']);
    }

    #[Test]
    public function wpTemplateIncludeIsDroppedWhenEndClosesTheChain(): void
    {
        $this->boot(RequestContext::Front);
        $this->trunk();
        $this->fire('do_parse_request', true);
        $this->fire('wp');
        $this->fire('template_redirect');
        $this->clock->advance(1_000_000);

        $this->phases->end();

        $this->assertSame(['wp.plugins_loaded', 'wp.template_redirect'], \array_keys($this->subPhases()));
    }

    #[Test]
    public function underAWpEvalLateBootWpPluginsLoadedWaitsUnderWpCli(): void
    {
        $this->boot(RequestContext::WpCli, new Constants(cli: true));
        $cli = $this->tracer->startSpan('wp.cli'); // wp eval: the command loads WordPress from its callback

        $this->trunk();
        $cli->end();
        $this->fire('shutdown');

        $this->assertSame(['wp.plugins_loaded' => [10_002_000_000, 10_002_000_000, 'wp.cli']], $this->subPhases());
    }

    #[Test]
    public function aWpCliCommandHasWpPluginsLoadedUnderWpPlugins(): void
    {
        $this->boot(RequestContext::WpCli, new Constants(cli: true));

        $this->trunk();
        $this->fire('shutdown');

        $this->assertSame(['wp.plugins_loaded' => [10_002_000_000, 10_002_000_000, 'wp.plugins']], $this->subPhases());
    }

    #[Test]
    public function aSpanAListenerEndsAtTheEndOfPluginsLoadedIsAChildOfWpPluginsLoaded(): void
    {
        $this->boot(RequestContext::Front);
        // A collector ending a span on the boundary, at the mark's timestamp (contiguous design §2).
        $this->marks->addListener('plugins_loaded:end', fn (int $time): ?SpanData => $this->tracer->recordSpan('block', $time - 500_000, $time));
        $this->hooks->addAction('plugins_loaded', fn () => $this->clock->advance(1_000_000), 10, 0);

        $this->trunk();
        $this->fire('shutdown');

        $block = $this->processor->get('block');
        $loaded = $this->processor->get('wp.plugins_loaded');
        $this->assertInstanceOf(SpanData::class, $block);
        $this->assertInstanceOf(SpanData::class, $loaded);
        $this->assertTrue($block->parentSpanId?->equals($loaded->spanId) ?? false);
        $this->assertSame($loaded->endEpochNanos, $block->endEpochNanos);
    }
}
