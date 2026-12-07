<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use ColinODell\PsrTestLogger\TestLogger;
use Mantle\Testing\Concerns\Reset_Server;
use Mantle\Testkit\TestCase;
use n5s\WpObservability\Bootstrap;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\AdminCollector;
use n5s\WpObservability\Collector\LoginCollector;
use n5s\WpObservability\Collector\TemplateRequestCollector;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Observability;
use n5s\WpObservability\Propagation\MetaEmitter;
use n5s\WpObservability\Propagation\TraceparentPresenter;
use n5s\WpObservability\Propagation\TransactionNamePresenter;
use n5s\WpObservability\Request\Constants;
use n5s\WpObservability\Request\Request;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\ErrorHandlerState;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/** The metas in the heads WordPress prints: on a front page through wp_head(), and in an admin screen's head. */
final class MetaEmitterTest extends TestCase
{
    // A Mantle request leaves its REQUEST_URI and query in $_SERVER: reset before each test and after the class, so a
    // later boot never reads the last request (a /wp-json/ path makes it a REST request).
    use Reset_Server;

    private const string META = '/<meta name="traceparent" content="00-[0-9a-f]{32}-[0-9a-f]{16}-01">\n/';

    private const string NAME_META = '/<meta name="transaction-name" content="[^"]*">\n/';

    /** The globals set_current_screen() reads or writes. */
    private const array SCREEN_GLOBALS = ['current_screen', 'typenow', 'taxnow', 'hook_suffix'];

    /** @var array<string, mixed> */
    private array $screen = [];

    private Tracer $tracer;

    /** wp_print_head_scripts() fires wp_print_scripts only while did_action() says it never fired in the process. */
    private mixed $printScriptsCount = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tracer = new Tracer(new TestClock(1_000), TraceId::generate(), true);
        $this->printScriptsCount = $GLOBALS['wp_actions']['wp_print_scripts'] ?? null;
        unset($GLOBALS['wp_actions']['wp_print_scripts']);
        // Not loaded by the test bootstrap; Mantle's Admin_Screen trait does the same.
        if (!\function_exists('set_current_screen')) {
            require_once \ABSPATH . 'wp-admin/includes/class-wp-screen.php';
            require_once \ABSPATH . 'wp-admin/includes/screen.php';
        }
        $this->screen = \array_intersect_key($GLOBALS, \array_flip(self::SCREEN_GLOBALS));
        unset($GLOBALS['current_screen']);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wp_actions']['wp_print_scripts']);
        if ($this->printScriptsCount !== null) {
            $GLOBALS['wp_actions']['wp_print_scripts'] = $this->printScriptsCount;
        }
        foreach (self::SCREEN_GLOBALS as $name) {
            unset($GLOBALS[$name]);
        }
        foreach ($this->screen as $name => $value) {
            $GLOBALS[$name] = $value;
        }
        // A real boot registers the package's handlers on both stacks.
        ErrorHandlerState::reset();

        parent::tearDown();
    }

    private function register(RequestContext $context): void
    {
        $this->tracer->startSpan('GET', SpanKind::Server, 0, Attributes::create([RequestContext::ATTRIBUTE => $context->value]));
        (new MetaEmitter(new WpHookKitHooks(new Rescue(rethrow: true)), [new TraceparentPresenter($this->tracer)]))->register($this->tracer);
    }

    private function expectedMeta(): string
    {
        return \sprintf('<meta name="traceparent" content="00-%s-%s-01">', $this->tracer->getTraceId()->toString(), $this->tracer->getRootSpan()->getSpanId()->toString());
    }

    #[Test]
    public function aFrontPageCarriesTheMetaOnceBeforeItsHeadScripts(): void
    {
        $this->register(RequestContext::Front);
        // A head script to be printed after the meta, and a plugin printing a script in the body, which fires
        // wp_print_scripts again.
        \add_action('wp_enqueue_scripts', static function (): void {
            \wp_enqueue_script('wpobs-head', 'https://example.test/head.js', [], '1', false);
        });
        \add_action('wp_footer', static function (): void {
            \wp_print_scripts('wpobs-head');
        });

        $body = (string) $this->get('/')->assertOk()->get_content();

        $this->assertSame(1, \preg_match_all(self::META, $body));
        $meta = \strpos($body, $this->expectedMeta());
        $this->assertIsInt($meta);
        $script = \strpos($body, 'head.js');
        $this->assertIsInt($script);
        $this->assertLessThan($script, $meta);
        $this->assertLessThan(\strpos($body, '</head>'), $meta);
    }

    /** What wp-admin/admin-header.php and iframe_header() fire, with the print_head_scripts() callback admin-filters.php adds. */
    private function adminHead(): string
    {
        // admin-filters.php, which this front process never loaded.
        if (\has_action('admin_print_scripts', 'print_head_scripts') === false) {
            \add_action('admin_print_scripts', 'print_head_scripts', 20);
        }
        \ob_start();
        \do_action('admin_print_styles');
        \do_action('admin_print_scripts');

        return (string) \ob_get_clean();
    }

    #[Test]
    public function anAdminHeadCarriesTheMetaBeforeItsHeadScripts(): void
    {
        $this->register(RequestContext::Admin);
        \wp_enqueue_script('wpobs-admin', 'https://example.test/admin.js', [], '1', false);

        $head = $this->adminHead();

        $this->assertSame(1, \preg_match_all(self::META, $head));
        $meta = \strpos($head, $this->expectedMeta());
        $this->assertIsInt($meta);
        $script = \strpos($head, 'admin.js');
        $this->assertIsInt($script);
        $this->assertLessThan($script, $meta);
        $this->assertSame(1, \did_action('wp_print_scripts'), 'print_head_scripts() fired wp_print_scripts after the meta');
    }

    /**
     * edit-form-blocks.php, site-editor.php and widgets-form-blocks.php call get_block_editor_settings() before
     * admin-header.php: _wp_get_iframed_editor_assets() fires wp_print_scripts first, inside ob_start(), for the
     * editor iframe's assets.
     */
    #[Test]
    public function aBlockEditorScreenCarriesTheMetaInItsHeadAfterTheIframeAssets(): void
    {
        $this->register(RequestContext::Admin);

        $assets = \_wp_get_iframed_editor_assets();
        $this->assertSame(1, \did_action('wp_print_scripts'), 'the iframe assets fired wp_print_scripts first');
        $head = $this->adminHead();

        $this->assertSame(1, \preg_match_all(self::META, $head), 'one meta in the head of the screen');
        $this->assertSame(1, \preg_match_all(self::META, $assets['scripts']), 'and one in the editor iframe\'s assets');
    }

    /** @return iterable<string, array{bool}> */
    public static function customizerWidgets(): iterable
    {
        yield 'classic widgets' => [false];
        // WP_Customize_Widgets::enqueue_scripts() calls get_block_editor_settings() at customize_controls_enqueue_scripts.
        yield 'block widgets' => [true];
    }

    /**
     * customize.php: customize_controls_print_scripts runs WP_Customize_Widgets::print_scripts(), which fires
     * admin_print_scripts, at 10, then print_head_scripts(), which fires wp_print_scripts, at 20.
     */
    #[Test]
    #[DataProvider('customizerWidgets')]
    public function theCustomizerHeadCarriesTheMetaOnce(bool $blockWidgets): void
    {
        $this->register(RequestContext::Admin);
        if ($blockWidgets) {
            \_wp_get_iframed_editor_assets();
        }
        \add_action('customize_controls_print_scripts', static function (): void {
            \do_action('admin_print_scripts');
        });
        \add_action('customize_controls_print_scripts', 'print_head_scripts', 20);

        \ob_start();
        \do_action('customize_controls_print_scripts');
        $head = (string) \ob_get_clean();

        $this->assertSame(1, \preg_match_all(self::META, $head));
    }

    /** @return iterable<string, array{RequestContext, string}> */
    public static function frontHeads(): iterable
    {
        // wp_print_head_scripts() at 9 on login_head, at 20 on embed_head.
        yield 'login screen' => [RequestContext::Login, 'login_head'];
        yield 'embed' => [RequestContext::Front, 'embed_head'];
    }

    #[Test]
    #[DataProvider('frontHeads')]
    public function aLoginOrEmbedHeadCarriesTheMetaOnce(RequestContext $context, string $hook): void
    {
        $this->register($context);

        \ob_start();
        \do_action($hook);
        $head = (string) \ob_get_clean();

        $this->assertSame(1, \preg_match_all(self::META, $head));
    }

    /**
     * Gutenberg's /wp-block-editor/v1/settings route (not in core) returns get_block_editor_settings(), whose
     * _wp_get_iframed_editor_assets() fires wp_print_scripts into the JSON: a route doing the same.
     */
    #[Test]
    public function aRestRoutePrintingTheIframeAssetsGetsNoMetaInItsJson(): void
    {
        $this->register(RequestContext::Rest);
        \add_action('rest_api_init', static function (): void {
            \register_rest_route('wpobs/v1', '/assets', [
                'methods' => 'GET',
                'callback' => static fn (): array => \_wp_get_iframed_editor_assets(),
                'permission_callback' => '__return_true',
            ]);
        });

        $body = (string) $this->get('/wp-json/wpobs/v1/assets')->assertOk()->get_content();

        $this->assertSame(1, \did_action('wp_print_scripts'), 'the route printed the iframe assets');
        $this->assertStringContainsString('"scripts"', $body);
        $this->assertStringNotContainsString('traceparent', $body);
    }

    #[Test]
    public function withoutTheOptionAFrontPageHasNoMeta(): void
    {
        // The process boot of tests/bootstrap.php calls neither meta option.
        $body = (string) $this->get('/')->assertOk()->get_content();

        $this->assertStringContainsString('</head>', $body);
        $this->assertStringNotContainsString('name="traceparent"', $body);
        $this->assertStringNotContainsString('name="transaction-name"', $body);
    }

    #[Test]
    public function anAjaxRequestPrintsNoMetaIntoItsResponse(): void
    {
        // admin-ajax's parse-embed prints scripts, which fires wp_print_scripts, into its JSON.
        $this->register(RequestContext::Ajax);

        \ob_start();
        \wp_print_scripts([]);
        $printed = (string) \ob_get_clean();

        $this->assertStringNotContainsString('traceparent', $printed);
    }

    /**
     * The emitter as Bootstrap builds it with withTransactionNameMeta(): a GET root, the namers of the contexts that
     * have a head, run in order when the head prints.
     */
    private function registerNamed(RequestContext $context, bool $traceparent = false, string $script = '/index.php'): void
    {
        $this->set_permalink_structure('/%postname%/');
        $this->tracer->startSpan('GET', SpanKind::Server, 0, Attributes::create(['http.request.method' => 'GET', RequestContext::ATTRIBUTE => $context->value]));
        $hooks = new WpHookKitHooks(new Rescue(rethrow: true));
        $request = new Request(method: 'GET', methodOriginal: 'GET', scheme: 'https', host: 'example.org', port: null, path: $script, query: '', scriptName: $script, traceparent: null);
        $namers = [new TemplateRequestCollector($hooks), new AdminCollector(new Constants(admin: $context === RequestContext::Admin), $request, $hooks), new LoginCollector($hooks)];
        foreach ($namers as $namer) {
            $namer->register($this->tracer);
        }
        $presenters = $traceparent ? [new TraceparentPresenter($this->tracer)] : [];
        $presenters[] = new TransactionNamePresenter($this->tracer, function () use ($namers): string {
            foreach ($namers as $namer) {
                $namer->nameTransaction();
            }

            return $this->tracer->getRootSpan()->getName();
        });
        (new MetaEmitter($hooks, $presenters))->register($this->tracer);
    }

    private function nameMeta(string $name): string
    {
        return '<meta name="transaction-name" content="' . $name . '">' . "\n";
    }

    #[Test]
    public function aSinglePostCarriesItsNameOnceBeforeItsHeadScripts(): void
    {
        self::factory()->post->create(['post_name' => 'hello-world']);
        $this->registerNamed(RequestContext::Front);
        \add_action('wp_enqueue_scripts', static function (): void {
            \wp_enqueue_script('wpobs-head', 'https://example.test/head.js', [], '1', false);
        });
        \add_action('wp_footer', static function (): void {
            \wp_print_scripts('wpobs-head');
        });

        $body = (string) $this->get('/hello-world/')->assertOk()->get_content();

        $this->assertSame(1, \preg_match_all(self::NAME_META, $body));
        $meta = \strpos($body, $this->nameMeta('single.post'));
        $this->assertIsInt($meta);
        $this->assertLessThan(\strpos($body, 'head.js'), $meta);
        $this->assertLessThan(\strpos($body, '</head>'), $meta);
        $this->assertSame('GET single.post', $this->tracer->getRootSpan()->getName(), 'the server root keeps its method');
    }

    /** @return iterable<string, array{string, string}> */
    public static function frontPages(): iterable
    {
        yield 'the front page' => ['/', 'frontpage'];
        yield 'a search' => ['/?s=hello', 'search'];
        yield 'a missing page' => ['/nothing-here/', '404'];
    }

    #[Test]
    #[DataProvider('frontPages')]
    public function aFrontPageCarriesTheNameOfItsTemplate(string $uri, string $name): void
    {
        $this->registerNamed(RequestContext::Front);

        $body = (string) $this->get($uri)->get_content();

        $this->assertSame(1, \preg_match_all(self::NAME_META, $body));
        $this->assertStringContainsString($this->nameMeta($name), $body);
    }

    #[Test]
    public function anAdminScreenIsNamedAtItsHead(): void
    {
        $this->registerNamed(RequestContext::Admin, script: '/wp-admin/edit.php');
        \set_current_screen('edit-post');

        $head = $this->adminHead();

        $this->assertSame($this->nameMeta('admin.edit-post'), $head);
        $this->assertSame('GET admin.edit-post', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function theLoginScreenIsNamedAtItsHead(): void
    {
        $this->registerNamed(RequestContext::Login, script: '/wp-login.php');

        \ob_start();
        \do_action('login_head');
        $head = (string) \ob_get_clean();

        $this->assertSame(1, \preg_match_all(self::NAME_META, $head));
        $this->assertStringContainsString($this->nameMeta('login.login'), $head);
        $this->assertSame('GET login.login', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function theLoginHeadCarriesBothMetasOnceTheTraceContextFirst(): void
    {
        $this->registerNamed(RequestContext::Login, traceparent: true, script: '/wp-login.php');

        \ob_start();
        \do_action('login_head');
        $head = (string) \ob_get_clean();

        $this->assertSame(1, \preg_match_all(self::META, $head));
        $this->assertSame(1, \preg_match_all(self::NAME_META, $head));
        $this->assertStringContainsString($this->expectedMeta() . "\n" . $this->nameMeta('login.login'), $head);
    }

    #[Test]
    public function aBlockEditorScreenCarriesBothMetasInItsHeadAndInTheIframeAssets(): void
    {
        $this->registerNamed(RequestContext::Admin, traceparent: true, script: '/wp-admin/post-new.php');
        \set_current_screen('post');

        $assets = \_wp_get_iframed_editor_assets();
        $head = $this->adminHead();

        foreach (['the head of the screen' => $head, 'the editor iframe\'s assets' => (string) $assets['scripts']] as $where => $html) {
            $this->assertSame(1, \preg_match_all(self::META, $html), $where);
            $this->assertSame(1, \preg_match_all(self::NAME_META, $html), $where);
            $this->assertLessThan(\strpos($html, 'transaction-name'), \strpos($html, 'traceparent'), $where);
            $this->assertStringContainsString($this->nameMeta('admin.post'), $html, $where);
        }
    }

    #[Test]
    public function aRestRoutePrintingTheIframeAssetsGetsNoNameInItsJson(): void
    {
        $this->registerNamed(RequestContext::Rest, traceparent: true);
        // A name to print: no namer acts in a REST root here, and the provisional GET would print nothing anyway.
        $this->tracer->getRootSpan()->updateName('GET shop');
        \add_action('rest_api_init', static function (): void {
            \register_rest_route('wpobs/v1', '/assets', [
                'methods' => 'GET',
                'callback' => static fn (): array => \_wp_get_iframed_editor_assets(),
                'permission_callback' => '__return_true',
            ]);
        });

        $body = (string) $this->get('/wp-json/wpobs/v1/assets')->assertOk()->get_content();

        $this->assertSame(1, \did_action('wp_print_scripts'), 'the route printed the iframe assets');
        $this->assertStringNotContainsString('transaction-name', $body);
        $this->assertStringNotContainsString('traceparent', $body);
    }

    #[Test]
    public function anAjaxRequestPrintsNoNameIntoItsResponse(): void
    {
        $this->registerNamed(RequestContext::Ajax, traceparent: true);
        // A name to print: no namer acts in an ajax root here, and the provisional GET would print nothing anyway.
        $this->tracer->getRootSpan()->updateName('GET shop');

        \ob_start();
        \wp_print_scripts([]);
        $printed = (string) \ob_get_clean();

        $this->assertSame('', $printed);
    }

    /**
     * Bootstrap's closure runs each namer in its own rescue, as handleShutdown() does: a namer that throws is logged, and the
     * namers after it still act. Here the login namer, through has_filter() on a hook entry no plugin.php function can
     * read, then Observability, which gives back the name the site set.
     */
    #[Test]
    public function aNamerThrowingAtTheHeadIsLoggedAndTheOthersStillName(): void
    {
        $server = $_SERVER;
        $request = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- test isolation, restored below.
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['SCRIPT_NAME'] = '/wp-login.php';
        $_REQUEST['action'] = 'wpobs';
        $GLOBALS['wp_filter']['login_form_wpobs'] = new \stdClass();
        $logger = new TestLogger();
        // The process boot of tests/bootstrap.php wired the accessor, which refuses a second builder.
        Observability::set(null);
        try {
            $tracer = Bootstrap::fromEnvironment(static fn (): ?string => null)->withLogger($logger)->withTransactionNameMeta()->boot();
            $this->assertInstanceOf(Tracer::class, $tracer);
            Observability::get()->setTransactionName('account.sign-in');
            // Renamed behind the API: only Observability's namer, after the failing one, gives the site's name back.
            $tracer->getRootSpan()->updateName('GET other');

            \ob_start();
            \do_action('wp_print_scripts');
            $head = (string) \ob_get_clean();
            $tracer->end();
        } finally {
            unset($GLOBALS['wp_filter']['login_form_wpobs']);
            $_SERVER = $server;
            $_REQUEST = $request;
            Observability::set(null);
        }

        $this->assertStringContainsString($this->nameMeta('account.sign-in'), $head);
        $this->assertTrue($logger->hasErrorThatContains('has_filter'), 'the login namer failed and was logged');
    }
}
