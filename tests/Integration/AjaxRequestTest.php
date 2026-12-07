<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use Mantle\Testkit\TestCase;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\AdminCollector;
use n5s\WpObservability\Collector\AjaxCollector;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Request\Constants;
use n5s\WpObservability\Request\Request;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\ServerTiming\ServerTimingEmitter;
use n5s\WpObservability\ServerTiming\ServerTimingProcessor;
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
 * Mantle has no admin-ajax.php simulation: the hooks are fired by hand, in admin-ajax.php order, through the
 * recording fake, while set_current_screen(), has_action() and is_user_logged_in() are the real functions.
 */
final class AjaxRequestTest extends TestCase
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

    /** @var list<string> headers the emitter sent */
    private array $sent = [];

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

    private function wire(string $method = 'POST'): AjaxCollector
    {
        $this->sent = [];
        $serverTiming = new ServerTimingProcessor();
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->addSpanProcessor($serverTiming);
        $this->tracer->startSpan($method, SpanKind::Server, null, Attributes::create([
            'http.request.method' => $method,
            RequestContext::ATTRIBUTE => RequestContext::Ajax->value,
        ]));
        $constants = new Constants(admin: true, doingAjax: true);
        $script = '/wp-admin/admin-ajax.php';
        $request = new Request(method: $method, methodOriginal: $method, scheme: 'https', host: 'shop.test', port: null, path: $script, query: '', scriptName: $script, traceparent: null);
        $admin = new AdminCollector($constants, $request, $this->hooks);
        $ajax = new AjaxCollector();
        TestBoundary::collector($admin->boundaries(), $this->marks, $this->clock, $this->hooks)->register($this->tracer);
        $admin->register($this->tracer);
        $ajax->register($this->tracer);
        // Bootstrap's order: after the PhaseCollector, so the admin_init:end mark has closed wp.admin.init.
        (new ServerTimingEmitter($serverTiming, $this->hooks, static fn (): bool => true, function (string $header): void {
            $this->sent[] = $header;
        }))->register($this->tracer);
        $this->fire(TestBoundary::HOOK);

        return $ajax;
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
    public function anAjaxRequestHasTheInitAndAjaxPhasesAndNoScreenPhase(): void
    {
        $this->wire();

        $this->fire('admin_init', \PHP_INT_MIN);
        $this->fire('admin_init', \PHP_INT_MAX);
        \set_current_screen('edit-post'); // wp_ajax_inline_save() does this; the ajax work stays wp.ajax
        $this->fire('current_screen');
        $this->fire('shutdown', \PHP_INT_MIN);

        $this->assertSame([TestBoundary::STATE, 'wp.admin.init', 'wp.ajax'], $this->spanNames());
        $this->assertSame($this->processor->spans[0]->endEpochNanos, $this->processor->spans[1]->startEpochNanos, 'wp.admin.init starts at the end of wp_loaded');
        $this->assertSame($this->marks->get('admin_init:end'), $this->processor->spans[2]->startEpochNanos);
        $this->assertSame('ajax', $this->tracer->getRootSpan()->getAttributes()->get(RequestContext::ATTRIBUTE), 'constant-decided: current_screen cannot move it');
    }

    #[Test]
    public function theHeaderIsSentAtTheEndOfAdminInitWithTheInitPhase(): void
    {
        $this->wire();

        $this->fire('admin_init', \PHP_INT_MIN);
        $this->fire('admin_init', \PHP_INT_MAX);
        $this->fire('shutdown', \PHP_INT_MIN);

        $this->assertCount(1, $this->sent);
        // From the end of wp_loaded: 1 ms to the start of admin_init, 1 ms to its end.
        $this->assertStringContainsString('wp.admin.init;dur=2.00', $this->sent[0]);
        $this->assertStringNotContainsString('wp.ajax', $this->sent[0]);
    }

    #[Test]
    public function aRegisteredNoprivActionNamesAnAnonymousRequest(): void
    {
        $_REQUEST['action'] = 'wpo_ping';
        \wp_set_current_user(0);
        \add_action('wp_ajax_nopriv_wpo_ping', '__return_null');

        $this->wire()->nameTransaction();

        $this->assertSame('POST ajax.wpo_ping', $this->tracer->getRootSpan()->getName());
        $this->assertSame('wpo_ping', $this->tracer->getRootSpan()->getAttributes()->get('wp.ajax.action'));
    }

    #[Test]
    public function aLoggedInRequestChecksTheOtherVariant(): void
    {
        $_REQUEST['action'] = 'wpo_ping';
        \wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        \add_action('wp_ajax_nopriv_wpo_ping', '__return_null'); // the wrong variant for this user

        $this->wire()->nameTransaction();

        $this->assertSame('POST ajax', $this->tracer->getRootSpan()->getName(), 'WordPress would answer 400 here');

        \add_action('wp_ajax_wpo_ping', '__return_null');
        $this->wire()->nameTransaction();

        $this->assertSame('POST ajax.wpo_ping', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function anUnregisteredActionIsNotAName(): void
    {
        $_REQUEST['action'] = 'wpo_unknown';
        \wp_set_current_user(0);

        $this->wire()->nameTransaction();

        $this->assertSame('POST ajax', $this->tracer->getRootSpan()->getName());
        $this->assertNull($this->tracer->getRootSpan()->getAttributes()->get('wp.ajax.action'));
    }

    #[Test]
    public function aZeroActionIsNoAction(): void
    {
        // "0" is empty() for admin-ajax.php, which answers 400 before admin_init, whatever is registered.
        $_REQUEST['action'] = '0';
        \wp_set_current_user(0);
        \add_action('wp_ajax_nopriv_0', '__return_null');

        $this->wire()->nameTransaction();

        $this->assertSame('POST ajax', $this->tracer->getRootSpan()->getName());
        $this->assertNull($this->tracer->getRootSpan()->getAttributes()->get('wp.ajax.action'));
    }

    #[Test]
    public function anEmptyActionIsNoAction(): void
    {
        // "" is empty() too: admin-ajax.php answers 400 before admin_init, even with this handler registered.
        $_REQUEST['action'] = '';
        \wp_set_current_user(0);
        \add_action('wp_ajax_nopriv_', '__return_null');

        $this->wire()->nameTransaction();

        $this->assertSame('POST ajax', $this->tracer->getRootSpan()->getName());
        $this->assertNull($this->tracer->getRootSpan()->getAttributes()->get('wp.ajax.action'));
    }

    #[Test]
    public function anArrayActionIsNotAName(): void
    {
        // Concatenated, an array becomes "Array": with this handler, a missing is_string() check would return it.
        $_REQUEST['action'] = ['wpo_ping'];
        \wp_set_current_user(0);
        \add_action('wp_ajax_nopriv_Array', '__return_null');

        $this->wire()->nameTransaction();

        $this->assertSame('POST ajax', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function theActionIsReadRawAsAdminAjaxDoes(): void
    {
        // admin-ajax.php neither sanitizes nor unslashes: it checks wp_ajax_nopriv_{" wpo_ping"}, finds no handler
        // and answers 400, where a sanitize_text_field() copy would trim the value and find wpo_ping's.
        $_REQUEST['action'] = ' wpo_ping';
        \wp_set_current_user(0);
        \add_action('wp_ajax_nopriv_wpo_ping', '__return_null');

        $this->wire()->nameTransaction();

        $this->assertSame('POST ajax', $this->tracer->getRootSpan()->getName(), 'WordPress would answer 400 here');
        $this->assertNull($this->tracer->getRootSpan()->getAttributes()->get('wp.ajax.action'));
    }
}
