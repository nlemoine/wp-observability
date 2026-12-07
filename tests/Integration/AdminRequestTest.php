<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use Mantle\Testkit\TestCase;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\AdminCollector;
use n5s\WpObservability\Collector\CoreCollector;
use n5s\WpObservability\Collector\TemplateRequestCollector;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Request\Constants;
use n5s\WpObservability\Request\Request;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingHookRegistry;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Tests\Support\TestBoundary;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\Test;

/**
 * Mantle has no admin.php simulation: the hooks are fired by hand, in admin.php order, through the recording
 * fake, while set_current_screen(), has_action() and is_user_logged_in() are the real functions. The chain starts at
 * the test boundary, standing for the end of wp_loaded.
 */
final class AdminRequestTest extends TestCase
{
    /** The globals set_current_screen() reads or writes. */
    private const array SCREEN_GLOBALS = ['current_screen', 'typenow', 'taxnow', 'hook_suffix'];

    private RecordingHooks $hooks;

    private RecordingProcessor $processor;

    private Marks $marks;

    private TestClock $clock;

    private Tracer $tracer;

    /** @var array<string, mixed> */
    private array $screen;

    /** @var array<mixed> */
    private array $request;

    protected function setUp(): void
    {
        parent::setUp();
        // Not loaded by the test bootstrap; Mantle's Admin_Screen trait does the same.
        if (!\function_exists('set_current_screen')) {
            require_once \ABSPATH . 'wp-admin/includes/class-wp-screen.php';
            require_once \ABSPATH . 'wp-admin/includes/screen.php';
        }
        $this->screen = \array_intersect_key($GLOBALS, \array_flip(self::SCREEN_GLOBALS));
        unset($GLOBALS['current_screen']);
        $this->request = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- test isolation, restored in tearDown().
        $this->hooks = new RecordingHooks();
        $this->processor = new RecordingProcessor();
        $this->marks = new Marks();
        $this->clock = new TestClock(10_000_000_000);
    }

    protected function tearDown(): void
    {
        foreach (self::SCREEN_GLOBALS as $name) {
            unset($GLOBALS[$name]);
        }
        foreach ($this->screen as $name => $value) {
            $GLOBALS[$name] = $value;
        }
        $_REQUEST = $this->request;
        parent::tearDown();
    }

    private function wire(Constants $constants, string $script, string $method = 'GET', RequestContext $context = RequestContext::Admin): AdminCollector
    {
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan($method, SpanKind::Server, null, Attributes::create([
            'http.request.method' => $method,
            RequestContext::ATTRIBUTE => $context->value,
        ]));
        $request = new Request(method: $method, methodOriginal: $method, scheme: 'https', host: 'shop.test', port: null, path: $script, query: '', scriptName: $script, traceparent: null);
        $admin = new AdminCollector($constants, $request, $this->hooks);
        TestBoundary::collector($admin->boundaries(), $this->marks, $this->clock, $this->hooks)->register($this->tracer);
        $admin->register($this->tracer);
        $this->fire(TestBoundary::HOOK);

        return $admin;
    }

    /** Fires a hook through the fake at a priority, one millisecond later than the previous step. */
    private function fire(string $hook, ?int $priority = null): void
    {
        $this->clock->advance(1_000_000);
        $this->hooks->fire($hook, $priority);
    }

    /** @return list<string> */
    private function spanNames(): array
    {
        return \array_map(static fn (SpanData $span): string => $span->name, $this->processor->spans);
    }

    #[Test]
    public function anAdminScreenIsPhasedAndNamedAfterItsScreen(): void
    {
        // Front at the start: only the current_screen correction can make the request admin.
        $admin = $this->wire(new Constants(admin: true), '/wp-admin/edit.php', context: RequestContext::Front);

        $this->fire('_admin_menu', \PHP_INT_MIN);
        $this->fire('admin_menu'); // the whole hook: the end mark is armed when it starts
        $this->fire('admin_init', \PHP_INT_MIN);
        $this->fire('admin_init', \PHP_INT_MAX);
        \set_current_screen('edit-post'); // sets the global and fires the real current_screen, which the fake cannot see
        $this->fire('current_screen');
        $this->fire('shutdown', \PHP_INT_MIN);
        $admin->nameTransaction();

        $this->assertSame([TestBoundary::STATE, 'wp.admin.menu', 'wp.admin.init', 'wp.admin.screen'], $this->spanNames());
        [$loaded, $menu, $init, $screen] = $this->processor->spans;
        $this->assertSame($loaded->endEpochNanos, $menu->startEpochNanos, 'wp.admin.menu starts at the end of wp_loaded');
        $this->assertSame($this->marks->get('admin_menu:end'), $menu->endEpochNanos);
        $this->assertSame($menu->endEpochNanos, $init->startEpochNanos);
        $this->assertSame($this->marks->get('admin_init:end'), $init->endEpochNanos);
        $this->assertSame($init->endEpochNanos, $screen->startEpochNanos, 'wp.admin.screen starts at the end of admin_init');
        $this->assertSame($this->marks->get('shutdown:start'), $screen->endEpochNanos);
        $root = $this->tracer->getRootSpan();
        $this->assertSame('GET admin.edit-post', $root->getName());
        $this->assertSame('edit-post', $root->getAttributes()->get('wp.admin.screen'));
        $this->assertSame('admin', $root->getAttributes()->get(RequestContext::ATTRIBUTE));
    }

    /**
     * With the name meta on, the namers also run when the head prints: a print before set_current_screen() (a plugin
     * calling wp_print_scripts() on admin_init) leaves the name to a later call.
     */
    #[Test]
    public function aNameWithoutAScreenIsGivenAgainOnceTheScreenIsSet(): void
    {
        $admin = $this->wire(new Constants(admin: true), '/wp-admin/edit.php');
        $admin->nameTransaction();
        $this->assertSame('GET admin', $this->tracer->getRootSpan()->getName());

        \set_current_screen('edit-post');
        $admin->nameTransaction();

        $this->assertSame('GET admin.edit-post', $this->tracer->getRootSpan()->getName());
        $this->assertSame('edit-post', $this->tracer->getRootSpan()->getAttributes()->get('wp.admin.screen'));
    }

    /** admin-post.php has no screen: its name is never final, and a handler registered later names the action. */
    #[Test]
    public function anAdminPostNameIsGivenAgainAtTheNextCall(): void
    {
        $_REQUEST['action'] = 'wpo_save';
        \wp_set_current_user(0);
        $admin = $this->wire(new Constants(admin: true), '/wp/wp-admin/admin-post.php', 'POST');
        $admin->nameTransaction();
        $this->assertSame('POST admin-post', $this->tracer->getRootSpan()->getName());

        \add_action('admin_post_nopriv_wpo_save', '__return_null');
        $admin->nameTransaction();

        $this->assertSame('POST admin-post.wpo_save', $this->tracer->getRootSpan()->getName());
    }

    /** The screen of the head names the request: one set later (in the body) changes nothing. */
    #[Test]
    public function aNameFromAScreenIsFinal(): void
    {
        $admin = $this->wire(new Constants(admin: true), '/wp-admin/edit.php');
        \set_current_screen('edit-post');
        $admin->nameTransaction();

        \set_current_screen('upload');
        $admin->nameTransaction();

        $this->assertSame('GET admin.edit-post', $this->tracer->getRootSpan()->getName());
        $this->assertSame('edit-post', $this->tracer->getRootSpan()->getAttributes()->get('wp.admin.screen'));
    }

    #[Test]
    public function theNetworkAdminMenuIsTheSamePhase(): void
    {
        $this->wire(new Constants(admin: true), '/wp-admin/network/sites.php');

        $this->fire('_network_admin_menu', \PHP_INT_MIN);
        $this->fire('network_admin_menu');
        $this->fire('admin_menu'); // a later variant, fired by hand

        $this->assertSame([TestBoundary::STATE, 'wp.admin.menu'], $this->spanNames());
        $this->assertNull($this->marks->get('admin_menu:end'), 'only the first variant is a boundary');
    }

    #[Test]
    public function aRegisteredAdminPostActionIsNamed(): void
    {
        $_REQUEST['action'] = 'wpo_save';
        \wp_set_current_user(0);
        \add_action('admin_post_nopriv_wpo_save', '__return_null');
        $admin = $this->wire(new Constants(admin: true), '/wp/wp-admin/admin-post.php', 'POST');

        $this->fire('admin_init', \PHP_INT_MIN);
        $this->fire('admin_init', \PHP_INT_MAX);
        $this->fire('shutdown', \PHP_INT_MIN);
        $admin->nameTransaction();

        $this->assertSame([TestBoundary::STATE, 'wp.admin.init', 'wp.admin-post'], $this->spanNames());
        $this->assertSame($this->processor->spans[0]->endEpochNanos, $this->processor->spans[1]->startEpochNanos, 'wp.admin.init starts at the end of wp_loaded');
        $this->assertSame('POST admin-post.wpo_save', $this->tracer->getRootSpan()->getName());
        $this->assertSame('wpo_save', $this->tracer->getRootSpan()->getAttributes()->get('wp.admin.action'));
    }

    #[Test]
    public function theLoggedInVariantOfTheAdminPostHookIsChecked(): void
    {
        $_REQUEST['action'] = 'wpo_save';
        \wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        \add_action('admin_post_wpo_save', '__return_null');
        $admin = $this->wire(new Constants(admin: true), '/wp-admin/admin-post.php', 'POST');

        $admin->nameTransaction();

        $this->assertSame('POST admin-post.wpo_save', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function theAnonymousVariantIsNotCheckedForALoggedInUser(): void
    {
        $_REQUEST['action'] = 'wpo_save';
        \wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        \add_action('admin_post_nopriv_wpo_save', '__return_null');
        $admin = $this->wire(new Constants(admin: true), '/wp-admin/admin-post.php', 'POST');

        $admin->nameTransaction();

        $this->assertSame('POST admin-post', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function theAdminPostActionIsSanitizedAsWordpressDispatchesIt(): void
    {
        // admin-post.php fires admin_post_nopriv_{sanitize_text_field($_REQUEST['action'])}: trimmed here.
        $_REQUEST['action'] = ' wpo_save ';
        \wp_set_current_user(0);
        \add_action('admin_post_nopriv_wpo_save', '__return_null');
        $admin = $this->wire(new Constants(admin: true), '/wp-admin/admin-post.php', 'POST');

        $admin->nameTransaction();

        $this->assertSame('POST admin-post.wpo_save', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function anUnregisteredAdminPostActionIsNotAName(): void
    {
        $_REQUEST['action'] = 'wpo_unknown';
        \wp_set_current_user(0);
        $admin = $this->wire(new Constants(admin: true), '/wp-admin/admin-post.php', 'POST');

        $admin->nameTransaction();

        $this->assertSame('POST admin-post', $this->tracer->getRootSpan()->getName());
        $this->assertNull($this->tracer->getRootSpan()->getAttributes()->get('wp.admin.action'));
    }

    #[Test]
    public function anEmptyAdminPostActionIsNoAction(): void
    {
        // "0" is empty() for admin-post.php, which then fires admin_post_nopriv, never admin_post_nopriv_0.
        $_REQUEST['action'] = '0';
        \wp_set_current_user(0);
        \add_action('admin_post_nopriv_0', '__return_null');
        $admin = $this->wire(new Constants(admin: true), '/wp-admin/admin-post.php', 'POST');

        $admin->nameTransaction();

        $this->assertSame('POST admin-post', $this->tracer->getRootSpan()->getName());
        $this->assertNull($this->tracer->getRootSpan()->getAttributes()->get('wp.admin.action'));
    }

    #[Test]
    public function anArrayAdminPostActionIsNoAction(): void
    {
        // sanitize_text_field() turns an array into "": admin-post.php then fires admin_post_nopriv.
        $_REQUEST['action'] = ['wpo_save'];
        \wp_set_current_user(0);
        \add_action('admin_post_nopriv_wpo_save', '__return_null');
        \add_action('admin_post_nopriv_', '__return_null');
        $admin = $this->wire(new Constants(admin: true), '/wp-admin/admin-post.php', 'POST');

        $admin->nameTransaction();

        $this->assertSame('POST admin-post', $this->tracer->getRootSpan()->getName());
        $this->assertNull($this->tracer->getRootSpan()->getAttributes()->get('wp.admin.action'));
    }

    #[Test]
    public function anActionEmptyOnceSanitizedIsNoAction(): void
    {
        // sanitize_text_field() strips the tags: admin-post.php sees "" and fires admin_post_nopriv.
        $_REQUEST['action'] = '<b></b>';
        \wp_set_current_user(0);
        \add_action('admin_post_nopriv_', '__return_null');
        $admin = $this->wire(new Constants(admin: true), '/wp-admin/admin-post.php', 'POST');

        $admin->nameTransaction();

        $this->assertSame('POST admin-post', $this->tracer->getRootSpan()->getName());
        $this->assertNull($this->tracer->getRootSpan()->getAttributes()->get('wp.admin.action'));
    }

    #[Test]
    public function aScreenWithoutAnIdLeavesTheAdminPostAction(): void
    {
        $_REQUEST['action'] = 'wpo_save';
        \wp_set_current_user(0);
        \add_action('admin_post_nopriv_wpo_save', '__return_null');
        $admin = $this->wire(new Constants(admin: true), '/wp-admin/admin-post.php', 'POST');
        unset($GLOBALS['hook_suffix']); // WP_Screen::get() without an argument falls back to it
        \set_current_screen();

        $admin->nameTransaction();

        $this->assertSame('', \get_current_screen()?->id, 'a screen whose id is empty');
        $this->assertSame('POST admin-post.wpo_save', $this->tracer->getRootSpan()->getName());
        $this->assertNull($this->tracer->getRootSpan()->getAttributes()->get('wp.admin.screen'));
    }

    #[Test]
    public function editPhpCallingWpKeepsItsScreenPhaseAndName(): void
    {
        // The real hooks: edit.php's wp_edit_posts_query() calls the real wp(). Mantle restores every hook after the test.
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET', SpanKind::Server, null, Attributes::create(['http.request.method' => 'GET', RequestContext::ATTRIBUTE => RequestContext::Admin->value]));
        $request = new Request(method: 'GET', methodOriginal: 'GET', scheme: 'https', host: 'shop.test', port: null, path: '/wp-admin/edit.php', query: '', scriptName: '/wp-admin/edit.php', traceparent: null);
        $hooks = new WpHookKitHooks(new Rescue(rethrow: true));
        $core = new CoreCollector($this->marks, $hooks, $this->clock, new RecordingHookRegistry());
        $template = new TemplateRequestCollector($hooks);
        $admin = new AdminCollector(new Constants(admin: true), $request, $hooks);
        \remove_all_actions('admin_menu');
        \remove_all_actions('admin_init');
        TestBoundary::collector([...$core->boundaries(), ...$template->boundaries(), ...$admin->boundaries()], $this->marks, $this->clock, $hooks)->register($this->tracer);
        $admin->register($this->tracer);
        $template->register($this->tracer);
        $core->register($this->tracer);
        \do_action(TestBoundary::HOOK);
        \do_action('admin_menu');
        \do_action('admin_init');
        \set_current_screen('edit-post');

        // The URI of edit.php: one left by an earlier simulated REST request would make wp() serve it and die.
        $uri = $_SERVER['REQUEST_URI'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- saved and restored verbatim.
        $_SERVER['REQUEST_URI'] = '/wp-admin/edit.php';
        try {
            \wp(['post_type' => 'post']);
        } finally {
            $_SERVER['REQUEST_URI'] = $uri;
        }
        $this->marks->record('shutdown:start', $this->clock->now());
        $template->nameTransaction();
        $admin->nameTransaction();

        $this->assertSame([TestBoundary::STATE, 'wp.admin.menu', 'wp.admin.init', 'wp.admin.screen'], $this->spanNames());
        $this->assertNull($this->marks->get('wp:end'), 'the end of wp is no boundary in an admin context');
        $this->assertSame('GET admin.edit-post', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function aScreenWinsOverTheAdminPostScript(): void
    {
        // async-upload.php runs admin.php and gets a screen; a plugin may set one on admin-post.php too.
        $admin = $this->wire(new Constants(admin: true), '/wp-admin/admin-post.php', 'POST');
        \set_current_screen('async-upload');

        $admin->nameTransaction();

        $this->assertSame('POST admin.async-upload', $this->tracer->getRootSpan()->getName());
    }
}
