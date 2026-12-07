<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use Mantle\Testing\Concerns\Reset_Server;
use Mantle\Testing\WP_Die;
use Mantle\Testkit\TestCase;
use n5s\WpObservability\Clock\SystemClock;
use n5s\WpObservability\Collector\Collectors;
use n5s\WpObservability\Collector\CoreCollector;
use n5s\WpObservability\Collector\PhaseCollector;
use n5s\WpObservability\Collector\TemplateRequestCollector;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Observability;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingHookRegistry;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Tests\Support\TestBoundary;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\Test;

final class TemplateRequestTest extends TestCase
{
    // A Mantle request leaves its REQUEST_URI and query in $_SERVER: reset before each test and after the class, so a
    // later boot never reads the last request (a /wp-json/ path makes it a REST request).
    use Reset_Server;

    private Tracer $tracer;

    private RecordingProcessor $processor;

    private Marks $marks;

    private SystemClock $clock;

    private TemplateRequestCollector $template;

    private PhaseCollector $phases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->set_permalink_structure('/%postname%/');

        // A fresh tracer per test: load-time hooks fired once per process, request hooks fire per request.
        $this->processor = new RecordingProcessor();
        $this->marks = new Marks();
        $this->clock = new SystemClock();
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET', SpanKind::Server, null, Attributes::create([
            'http.request.method' => 'GET',
            RequestContext::ATTRIBUTE => RequestContext::Front->value,
        ]));
        $hooks = new WpHookKitHooks(new Rescue(rethrow: true)); // surface package failures in tests
        $core = new CoreCollector($this->marks, $hooks, $this->clock, new RecordingHookRegistry());
        $this->template = new TemplateRequestCollector($hooks);
        $this->phases = TestBoundary::collector([...$core->boundaries(), ...$this->template->boundaries()], $this->marks, $this->clock, $hooks, subPhases: $this->template->subPhases());
        $this->phases->register($this->tracer);
        $this->template->register($this->tracer);
        $core->register($this->tracer);
        \do_action(TestBoundary::HOOK); // the end of wp_loaded: the neutral stretch opens
    }

    /**
     * The feed body is not under test, and the feed templates call header() directly: once PHP 8.5's
     * SQLite deprecations have been printed, that warns "headers already sent" and PHPUnit fails on warnings.
     */
    private function skipFeedTemplates(string ...$feeds): void
    {
        foreach ($feeds as $feed) {
            \remove_all_actions('do_feed_' . $feed);
            \add_action('do_feed_' . $feed, static function (): void {
            });
        }
    }

    private function matchedRule(): string
    {
        $wp = $GLOBALS['wp'] ?? null;

        return $wp instanceof \WP && \is_string($wp->matched_rule) ? $wp->matched_rule : '(none)';
    }

    #[Test]
    public function theNameTheSiteSetWinsOverTheTemplateNameAtTheEnd(): void
    {
        self::factory()->post->create_and_get(['post_name' => 'hello-world']);
        $rescue = new Rescue(rethrow: true);
        $observability = new Observability($rescue, $this->clock, new Collectors(), new WpHookKitHooks($rescue), $this->tracer);

        $observability->setTransactionName('x', '/x');
        $this->get('/hello-world/')->assertOk();
        $root = $this->tracer->getRootSpan();
        $this->assertSame('GET single.post', $root->getName(), 'the template collector named the request on wp');
        // handleShutdown(): the built-in namers, then Observability.
        $this->template->nameTransaction();
        $observability->nameTransaction();

        $this->assertSame('x', $root->getName());
        $this->assertSame('/x', $root->getAttributes()->get('http.route'));
    }

    #[Test]
    public function aSinglePostIsNamedAndRouted(): void
    {
        $post = self::factory()->post->create_and_get(['post_name' => 'hello-world']);

        $this->get('/hello-world/')->assertOk();

        $root = $this->tracer->getRootSpan();
        $this->assertSame('GET single.post', $root->getName());
        $this->assertSame('/{name}', $root->getAttributes()->get('http.route'));
        $this->assertSame('single', $root->getAttributes()->get('wp.template.type'));
        $this->assertSame('post', $root->getAttributes()->get('wp.post_type'));
        $this->assertInstanceOf(SpanData::class, $this->processor->get('wp.main'));
        $this->assertNotNull($this->marks->get('template_redirect:start'), 'template_redirect fired and named wp.template');
        $this->assertNull($this->processor->get('wp.template'), 'no shutdown in-process, the phase is still open');
        $this->assertSame('hello-world', $post->post_name);
    }

    #[Test]
    public function wpMainRunsFromTheEndOfWpLoadedToTheEndOfWpAndCoversTheRewriteMatching(): void
    {
        // WP::parse_request() applies query_vars right after the rewrite loop: the routing cost is in wp.main.
        $rewritten = null;
        \add_filter('query_vars', function (array $vars) use (&$rewritten): array {
            $rewritten ??= $this->clock->now();

            return $vars;
        }, \PHP_INT_MIN);
        self::factory()->post->create(['post_name' => 'hello-world']);

        $this->get('/hello-world/')->assertOk();

        $loaded = $this->processor->get(TestBoundary::STATE);
        $main = $this->processor->get('wp.main');
        $this->assertInstanceOf(SpanData::class, $loaded);
        $this->assertInstanceOf(SpanData::class, $main);
        $this->assertSame($loaded->endEpochNanos, $main->startEpochNanos, 'contiguous with the trunk');
        $this->assertIsInt($rewritten);
        $this->assertLessThan($rewritten, $main->startEpochNanos);
        $this->assertSame($this->marks->get('wp:end'), $main->endEpochNanos);
        $this->assertTrue($main->parentSpanId?->equals($this->tracer->getRootSpan()->getSpanId()) ?? false);
    }

    private function parentName(string $name): ?string
    {
        $parent = $this->processor->get($name)?->parentSpanId;
        foreach ($this->processor->spans as $span) {
            if ($parent instanceof SpanId && $span->spanId->equals($parent)) {
                return $span->name;
            }
        }

        return null;
    }

    #[Test]
    public function aFrontRequestHasItsSubPhasesUnderTheirPhases(): void
    {
        self::factory()->post->create(['post_name' => 'hello-world']);
        $queried = null;
        \add_filter('posts_results', function (array $posts, \WP_Query $query) use (&$queried): array {
            if ($query->is_main_query()) {
                $queried = $this->clock->now();
            }

            return $posts;
        }, 10, 2);
        $included = null;
        \add_action('wp_before_include_template', function () use (&$included): void {
            $included = $this->clock->now();
        });

        $this->get('/hello-world/')->assertOk();
        $this->marks->record('shutdown:start', $this->clock->now());

        $query = $this->processor->get('wp.query');
        $redirect = $this->processor->get('wp.template_redirect');
        $include = $this->processor->get('wp.template_include');
        $this->assertInstanceOf(SpanData::class, $query);
        $this->assertInstanceOf(SpanData::class, $redirect);
        $this->assertInstanceOf(SpanData::class, $include);
        $this->assertSame('wp.main', $this->parentName('wp.query'));
        $this->assertSame('wp.template', $this->parentName('wp.template_redirect'));
        $this->assertSame('wp.template', $this->parentName('wp.template_include'));
        $this->assertIsInt($queried);
        $this->assertTrue($query->startEpochNanos <= $queried && $queried <= $query->endEpochNanos, 'the main query runs inside wp.query');
        $this->assertSame($this->marks->get('template_redirect:start'), $redirect->startEpochNanos);
        $this->assertSame($redirect->endEpochNanos, $include->startEpochNanos);
        $this->assertIsInt($included);
        $this->assertLessThanOrEqual($included, $include->endEpochNanos, 'the resolution ends before the template is included');
    }

    #[Test]
    public function aCanonicalRedirectCutsWpTemplateRedirect(): void
    {
        // rss2 is the default feed: redirect_canonical() answers 301 to /feed/ and exits inside template_redirect.
        $this->get('/feed/rss2/')->assertStatus(301);
        // No shutdown action in-process: ShutdownHandler::handleShutdown() closes the chain through end(), as after a real exit
        // whose shutdown never fired; at a real shutdown, the shutdown:start mark does the same.
        $this->phases->end();

        $redirect = $this->processor->get('wp.template_redirect');
        $template = $this->processor->get('wp.template');
        $this->assertInstanceOf(SpanData::class, $redirect);
        $this->assertInstanceOf(SpanData::class, $template);
        $this->assertSame($template->endEpochNanos, $redirect->endEpochNanos, 'cut with its phase');
        $this->assertSame('wp.template', $this->parentName('wp.template_redirect'));
        $this->assertNull($this->processor->get('wp.template_include'), 'its start never came');
    }

    #[Test]
    public function wpTemplateStartsAtTheEndOfWpAndRunsToTheShutdown(): void
    {
        self::factory()->post->create(['post_name' => 'hello-world']);

        $this->get('/hello-world/')->assertOk();
        $this->marks->record('shutdown:start', $this->clock->now()); // what the shutdown action's start mark does

        $template = $this->processor->get('wp.template');
        $this->assertInstanceOf(SpanData::class, $template);
        $this->assertSame($this->marks->get('wp:end'), $template->startEpochNanos);
        $this->assertSame($this->marks->get('shutdown:start'), $template->endEpochNanos);
        $this->assertSame(['wp.loaded', 'wp.query', 'wp.main', 'wp.template_redirect', 'wp.template_include', 'wp.template'], \array_values(\array_filter(
            \array_map(static fn (SpanData $span): string => $span->name, $this->processor->spans),
            static fn (string $name): bool => \str_starts_with($name, 'wp.') && $name !== 'wp.shutdown',
        )));
    }

    #[Test]
    public function anAdminContextCallingWpGetsNoWpMain(): void
    {
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Admin->value);

        $this->get('/')->assertOk();

        $this->assertNull($this->processor->get('wp.main'));
        $this->assertNull($this->marks->get('wp:end'));
        $this->assertNull($this->marks->get('template_redirect:start'));
    }

    #[Test]
    public function theTransactionIsNamedOnce(): void
    {
        self::factory()->post->create(['post_name' => 'hello-world']);
        $this->get('/hello-world/')->assertOk();
        // An integrator renaming the root span after `wp`: the final step's second call must keep that name.
        $this->tracer->getRootSpan()->updateName('GET checkout');

        $this->template->nameTransaction();

        $this->assertSame('GET checkout', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function aSecondaryQueryOnWpDoesNotNameTheRequest(): void
    {
        // A plugin replacing $wp_query on `wp`, before the naming at PHP_INT_MAX: the main query still names it.
        self::factory()->post->create(['post_name' => 'hello-world']);
        $page = self::factory()->post->create(['post_type' => 'page']);
        \add_action('wp', static function () use ($page): void {
            \query_posts(['page_id' => $page]); // phpcs:ignore WordPress.WP.DiscouragedFunctions.query_posts_query_posts -- the plugin behaviour under test.
        });

        $this->get('/hello-world/')->assertOk();

        $root = $this->tracer->getRootSpan();
        $this->assertSame('GET single.post', $root->getName());
        $this->assertSame('post', $root->getAttributes()->get('wp.post_type'));
    }

    #[Test]
    public function plainPermalinksGiveNoRoute(): void
    {
        // WP::parse_request() leaves $wp->request empty for every path without rewrite rules.
        $this->set_permalink_structure('');
        $post = self::factory()->post->create();

        $this->get('/?p=' . $post)->assertOk();

        $root = $this->tracer->getRootSpan();
        $this->assertSame('GET single.post', $root->getName());
        $this->assertNull($root->getAttributes()->get('http.route'));
    }

    #[Test]
    public function aCategoryArchiveIsACategory(): void
    {
        $term = self::factory()->category->create_and_get(['slug' => 'news']);
        self::factory()->post->create(['post_category' => [$term->term_id]]);

        $this->get('/category/news/')->assertOk();

        $root = $this->tracer->getRootSpan();
        $this->assertSame('GET category', $root->getName());
        $this->assertSame('/category/{category_name}', $root->getAttributes()->get('http.route'));
    }

    #[Test]
    public function aPostTypeArchiveIsNamedWithItsPostType(): void
    {
        \register_post_type('product', ['public' => true, 'has_archive' => true]);
        try {
            \flush_rewrite_rules(false);
            self::factory()->post->create(['post_type' => 'product']);

            $this->get('/product/')->assertOk();

            $root = $this->tracer->getRootSpan();
            $this->assertSame('GET archive.product', $root->getName());
            $this->assertSame('product', $root->getAttributes()->get('wp.post_type'));
            $this->assertNull($root->getAttributes()->get('wp.taxonomy'));
        } finally {
            \unregister_post_type('product');
            \flush_rewrite_rules(false);
        }
    }

    #[Test]
    public function aCustomTaxonomyIsNamedWithItsTaxonomy(): void
    {
        \register_taxonomy('genre', 'post', ['public' => true]);
        try {
            \flush_rewrite_rules(false);
            $post = self::factory()->post->create();
            \wp_set_object_terms($post, 'rock', 'genre');

            $this->get('/genre/rock/')->assertOk();

            $root = $this->tracer->getRootSpan();
            $this->assertSame('GET taxonomy.genre', $root->getName());
            $this->assertSame('genre', $root->getAttributes()->get('wp.taxonomy'));
            $this->assertNull($root->getAttributes()->get('wp.post_type'));
            $this->assertSame('/genre/{genre}', $root->getAttributes()->get('http.route'));
        } finally {
            \unregister_taxonomy('genre');
            \flush_rewrite_rules(false);
        }
    }

    #[Test]
    public function theFrontPageIsNamedFrontpage(): void
    {
        // A fresh install has show_on_front = posts: is_front_page() is true and comes before is_home()
        // in the template-loader order, so the blog index at / is "frontpage", not "home".
        $this->get('/')->assertOk();
        $this->assertSame('GET frontpage', $this->tracer->getRootSpan()->getName());
        $this->assertSame('/', $this->tracer->getRootSpan()->getAttributes()->get('http.route'));
    }

    #[Test]
    public function aMissingPageIsA404(): void
    {
        $this->get('/nothing-here-404/')->assertNotFound();

        $this->assertSame('GET 404', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function aBogusFeedQueryVarDoesNotMintAName(): void
    {
        // do_feed() calls wp_die() for an unknown feed, and a feed request picks the XML die handler,
        // which Mantle does not replace: without this filter the PHP process exits.
        \add_filter('wp_die_xml_handler', WP_Die::get_handler(...));

        $this->get('/?feed=x7698d15a');

        $this->assertSame('GET feed', $this->tracer->getRootSpan()->getName());
        $this->assertNull($this->tracer->getRootSpan()->getAttributes()->get('wp.post_type'));
    }

    #[Test]
    public function aRegisteredFeedIsNamedWithItsType(): void
    {
        self::factory()->post->create();

        $this->skipFeedTemplates('atom');

        // Not /feed/rss2/: rss2 is the default feed and redirect_canonical() sends it to /feed/ with a 301.
        $this->get('/feed/atom/')->assertOk();

        $root = $this->tracer->getRootSpan();
        $this->assertSame('GET feed.atom', $root->getName());
        $this->assertNull($root->getAttributes()->get('wp.post_type'));
        $this->assertSame('/feed/{feed}', $root->getAttributes()->get('http.route'));
    }

    #[Test]
    public function aPaddedFeedQueryVarIsReadLikeDoFeedReadsIt(): void
    {
        self::factory()->post->create();

        $this->skipFeedTemplates('atom');

        $this->get('/?feed=_atom')->assertOk();

        $this->assertSame('GET feed.atom', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function theDefaultFeedHasNoType(): void
    {
        self::factory()->post->create();

        $this->skipFeedTemplates('rss2');

        $this->get('/feed/')->assertOk();

        $this->assertSame('GET feed', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function anAttachmentUrlGetsNoRouteRatherThanAWrongOne(): void
    {
        $post = self::factory()->post->create_and_get(['post_name' => 'hello-world']);
        $attachment = self::factory()->attachment->create_and_get(['post_parent' => $post->ID, 'post_name' => 'picture']);

        // WordPress redirects it to the canonical /hello-world/picture/; the route is set at `wp`, before.
        $this->get('/hello-world/attachment/picture/')->assertRedirect((string) \get_permalink($attachment));

        $root = $this->tracer->getRootSpan();
        $this->assertSame('GET attachment', $root->getName(), 'is_attachment() already implies the post type');
        $this->assertNull($root->getAttributes()->get('wp.post_type'));
        // The attachment rules are built with the parent segment's captures stripped, so the parent segment
        // is client-chosen text: no route rather than one carrying it. Rule strings drift across WordPress
        // versions; the matched one is only reported.
        $this->assertNull($root->getAttributes()->get('http.route'), 'matched rule: ' . $this->matchedRule());
        $this->assertSame('picture', $attachment->post_name);
    }

    #[Test]
    public function aRandomTwoSegmentUrlGetsNoRoute(): void
    {
        $this->get('/random-123/whatever/')->assertNotFound();

        $root = $this->tracer->getRootSpan();
        $this->assertSame('GET 404', $root->getName());
        $this->assertNull($root->getAttributes()->get('http.route'), 'matched rule: ' . $this->matchedRule());
    }

    #[Test]
    public function aRequestWhoseContextIsNotFrontIsNotNamed(): void
    {
        // The context names the request: a root span another context owns is left alone by the template
        // namer, on the `wp` hook and at the end of the request alike. Ajax: a constant-decided context,
        // so no correction can move it back.
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Ajax->value);

        $this->get('/')->assertOk();
        $this->template->nameTransaction();

        $this->assertSame('GET', $this->tracer->getRootSpan()->getName(), 'the provisional name: the ajax namer owns this request');
        $this->assertNull($this->tracer->getRootSpan()->getAttributes()->get('wp.template.type'));
    }

    #[Test]
    public function theNamerIsANoOpWithoutTheWpObject(): void
    {
        $wp = $GLOBALS['wp'] ?? null;
        $fired = $GLOBALS['wp_actions']['wp'] ?? null;
        unset($GLOBALS['wp']);
        $GLOBALS['wp_actions']['wp'] = 1; // as if `wp` had fired: only the missing object stops the naming
        try {
            $this->template->nameTransaction();
        } finally {
            $GLOBALS['wp'] = $wp;
            $this->restoreWpActionCount($fired);
        }

        $this->assertSame('GET', $this->tracer->getRootSpan()->getName());
        $this->assertNull($this->tracer->getRootSpan()->getAttributes()->get('wp.template.type'));
    }

    #[Test]
    public function theNamerIsANoOpBeforeWpFired(): void
    {
        $this->assertInstanceOf(\WP::class, $GLOBALS['wp'] ?? null);
        $this->assertInstanceOf(\WP_Query::class, $GLOBALS['wp_the_query'] ?? null);
        $fired = $GLOBALS['wp_actions']['wp'] ?? null;
        unset($GLOBALS['wp_actions']['wp']); // As if wp never fired.
        try {
            $this->template->nameTransaction();
        } finally {
            $this->restoreWpActionCount($fired);
        }

        $this->assertSame('GET', $this->tracer->getRootSpan()->getName());
        $this->get('/')->assertOk();
        $this->assertSame('GET frontpage', $this->tracer->getRootSpan()->getName(), 'not marked named: `wp` names it later');
    }

    private function restoreWpActionCount(mixed $count): void
    {
        unset($GLOBALS['wp_actions']['wp']);
        if ($count !== null) {
            $GLOBALS['wp_actions']['wp'] = $count;
        }
    }

    #[Test]
    public function aRootSpanEndedByTheIntegratorIsLeftAlone(): void
    {
        $this->tracer->getRootSpan()->end();

        $this->get('/')->assertOk(); // the rethrowing Rescue would surface a LogicException from updateName()

        $this->assertSame('GET', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function anEndedTracerIsLeftAlone(): void
    {
        $this->tracer->end();

        $this->get('/')->assertOk();

        $this->assertSame('GET', $this->tracer->getRootSpan()->getName());
    }
}
