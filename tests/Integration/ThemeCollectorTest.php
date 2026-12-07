<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use Composer\Autoload\ClassLoader;
use Mantle\Testing\Concerns\Reset_Server;
use Mantle\Testkit\TestCase;
use n5s\WpObservability\Clock\SystemClock;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\RestCollector;
use n5s\WpObservability\Collector\ThemeCollector;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Phase\Boundary;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Tests\Support\TestBoundary;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\Test;

/**
 * The units on the real WordPress, with a tracer of the test's own: whole pages rendered by the install's block theme
 * and by a classic fixture theme, an embed, then loops, excerpts, widget areas, menus and a REST response one by one.
 */
final class ThemeCollectorTest extends TestCase
{
    // A Mantle request leaves its REQUEST_URI and query in $_SERVER: reset before each test and after the class, so a
    // later boot never reads the last request (a /wp-json/ path makes it a REST request).
    use Reset_Server;

    /** The WordPress globals a test changes, put back by tearDown() as they were, set or not. */
    private const array GLOBALS = [
        'wp_theme_directories',
        'wp_stylesheet_path',
        'wp_template_path',
        'wp_registered_sidebars',
        'wp_registered_widgets',
        '_wp_sidebars_widgets',
        'sidebars_widgets',
        '_wp_theme_features',
    ];

    private SystemClock $clock;

    private Tracer $tracer;

    private RecordingProcessor $processor;

    private WpHookKitHooks $hooks;

    /** @var array<string, mixed> */
    private array $globals = [];

    /** The nav_menu_locations theme mod as it was, restored by tearDown() when a test set it. */
    private mixed $locations = null;

    private bool $hasSetLocations = false;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::GLOBALS as $name) {
            if (\array_key_exists($name, $GLOBALS)) {
                $this->globals[$name] = $GLOBALS[$name];
            }
        }
        $this->set_permalink_structure('/%postname%/');
        $this->clock = new SystemClock();
        $this->processor = new RecordingProcessor();
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET', SpanKind::Server);
        $this->hooks = new WpHookKitHooks(new Rescue(rethrow: true));
    }

    protected function tearDown(): void
    {
        if ($this->hasSetLocations) {
            \remove_theme_mod('nav_menu_locations');
            if ($this->locations !== false) {
                \set_theme_mod('nav_menu_locations', $this->locations);
            }
        }
        foreach (self::GLOBALS as $name) {
            unset($GLOBALS[$name]);
            if (\array_key_exists($name, $this->globals)) {
                $GLOBALS[$name] = $this->globals[$name];
            }
        }
        // The fixture's theme root leaves the themes WordPress lists.
        \delete_site_transient('theme_roots');
        \search_theme_directories(true);
        parent::tearDown();
    }

    private function collect(SpansLimit $limit = new SpansLimit()): void
    {
        (new ThemeCollector($this->hooks, $this->clock, $limit, new BacktraceFactory(\array_keys(ClassLoader::getRegisteredLoaders()))))->register($this->tracer);
    }

    /** The fixture's root, resolved: no ".." reaches locate_template(). */
    private function themes(): string
    {
        return (string) \realpath(__DIR__ . '/../fixtures/themes');
    }

    /**
     * Renders with the classic fixture theme as a theme preview does: the stylesheet and template filters, its root
     * registered. The install's block theme declared block templates at its set-up: without them, the template loader
     * keeps the theme's index.php.
     */
    private function useClassicTheme(): void
    {
        \register_theme_directory($this->themes());
        \search_theme_directories(true);
        \add_filter('stylesheet', static fn (): string => 'wpobs-theme');
        \add_filter('template', static fn (): string => 'wpobs-theme');
        // locate_template() sets them again from the filtered theme.
        unset($GLOBALS['wp_stylesheet_path'], $GLOBALS['wp_template_path'], $GLOBALS['_wp_theme_features']['block-templates']);
        // Twenty Twenty-Five's functions.php was loaded at boot: its stylesheet would be looked for in the fixture.
        \remove_action('wp_enqueue_scripts', 'twentytwentyfive_enqueue_styles');
        $this->assertFalse(\wp_is_block_theme());
    }

    /** A widget area with a widget, and one without; what wp_get_sidebars_widgets() returns comes from a filter. */
    private function registerWidgetAreas(): void
    {
        \register_sidebar(['id' => 'wpobs-sidebar', 'name' => 'WPObs area']);
        \register_sidebar(['id' => 'wpobs-empty', 'name' => 'WPObs empty area']);
        \wp_register_sidebar_widget('wpobs-widget', 'WPObs widget', static function (): void {
            echo 'widget';
        }, ['classname' => 'wpobs-widget']);
        \add_filter('sidebars_widgets', static fn (mixed $widgets): array => [...(\is_array($widgets) ? $widgets : []), 'wpobs-sidebar' => ['wpobs-widget'], 'wpobs-empty' => []]);
    }

    /** A menu with one item, the menu of the wpobs-primary location; tearDown() restores the locations. */
    private function createMenu(): int
    {
        $menu = \wp_create_nav_menu('WPObs menu');
        $this->assertIsInt($menu);
        \wp_update_nav_menu_item($menu, 0, [
            'menu-item-title' => 'Home',
            'menu-item-url' => 'https://example.org/',
            'menu-item-type' => 'custom',
            'menu-item-status' => 'publish',
        ]);
        $this->locations = \get_theme_mod('nav_menu_locations');
        $this->hasSetLocations = true;
        \set_theme_mod('nav_menu_locations', ['wpobs-primary' => $menu]);

        return $menu;
    }

    /** @return list<SpanData> the spans named $name, once the tracer has ended, in dispatch order */
    private function spans(string $name): array
    {
        $this->tracer->end();

        return \array_values(\array_filter($this->processor->spans, static fn (SpanData $span): bool => $span->name === $name));
    }

    /** The one span named $name. */
    private function span(string $name): SpanData
    {
        $spans = $this->spans($name);
        $this->assertCount(1, $spans, $name);

        return $spans[0];
    }

    /** The one template part loaded from $path, as its code.file.path shows it. */
    private function part(string $path): SpanData
    {
        $parts = \array_values(\array_filter($this->spans('wp.template_part'), static fn (SpanData $span): bool => $span->attributes->get('code.file.path') === $path));
        $this->assertCount(1, $parts, $path);

        return $parts[0];
    }

    /** @return list<SpanData> the children of $parent (the root by default), once the tracer has ended, by name */
    private function children(?SpanData $parent = null): array
    {
        $this->tracer->end();
        $id = $parent instanceof SpanData ? $parent->spanId : $this->tracer->getRootSpan()->getSpanId();
        $children = \array_values(\array_filter($this->processor->spans, static fn (SpanData $span): bool => $span->parentSpanId instanceof SpanId && $span->parentSpanId->equals($id)));
        \usort($children, static fn (SpanData $a, SpanData $b): int => [$a->name, $a->startEpochNanos] <=> [$b->name, $b->startEpochNanos]);

        return $children;
    }

    /**
     * @param list<SpanData> $spans
     * @return list<string>
     */
    private function names(array $spans): array
    {
        return \array_map(static fn (SpanData $span): string => $span->name, $spans);
    }

    private function isChildOf(SpanData $parent, SpanData $span): bool
    {
        return $span->parentSpanId instanceof SpanId && $span->parentSpanId->equals($parent->spanId);
    }

    #[Test]
    public function aClassicPageNestsItsUnitsAsItRenders(): void
    {
        $this->collect();
        $this->useClassicTheme();
        $this->registerWidgetAreas();
        $menu = $this->createMenu();
        // The factory writes an excerpt unless told not to: these ones are generated.
        self::factory()->post->create_many(2, ['post_excerpt' => '']);

        $this->get('/')->assertOk()->assertSee('widget');

        $parts = $this->themes() . '/wpobs-theme/template-parts/';
        $header = $this->part($parts . 'header.php');
        $footer = $this->part($parts . 'footer.php');
        $loop = $this->span('wp.loop');
        $this->assertSame(['wp.loop', 'wp.template_part', 'wp.template_part'], $this->names($this->children()));
        // Outside the install: classified by its theme root, its path kept absolute.
        $this->assertSame(['wp.component.type' => 'theme', 'wp.component.name' => 'wpobs-theme', 'code.file.path' => $parts . 'header.php'], $header->attributes->toArray());
        $this->assertSame(['wp.head', 'wp.menu'], $this->names($this->children($header)));
        $this->assertSame(['wp.menu.location' => 'wpobs-primary', 'wp.menu.id' => $menu], $this->span('wp.menu')->attributes->toArray());
        // The empty area gives no span.
        $this->assertSame(['wp.footer', 'wp.sidebar'], $this->names($this->children($footer)));
        $this->assertSame(['wp.sidebar.id' => 'wpobs-sidebar'], $this->span('wp.sidebar')->attributes->toArray());

        $count = $loop->attributes->get('wp.query.post_count');
        $this->assertIsInt($count);
        $this->assertGreaterThanOrEqual(2, $count);
        $this->assertTrue($loop->attributes->get('wp.query.main'));
        $contents = $this->children($loop);
        $this->assertSame(\array_fill(0, $count, 'wp.template_part'), $this->names($contents));
        foreach ($contents as $content) {
            $this->assertSame($parts . 'content.php', $content->attributes->get('code.file.path'));
            [$excerpt] = $this->children($content);
            $this->assertSame('wp.excerpt', $excerpt->name);
            $this->assertSame('post', $excerpt->attributes->get('wp.post_type'));
            $this->assertIsInt($excerpt->attributes->get('wp.post_id'));
            // The content the generated excerpt applies carries its post.
            $this->assertSame(['wp.content'], $this->names($this->children($excerpt)));
            $this->assertSame($excerpt->attributes->toArray(), $this->children($excerpt)[0]->attributes->toArray());
        }
    }

    #[Test]
    public function pastTheLimitAPageKeepsItsHeadAndFooterAndCountsTheOtherUnits(): void
    {
        $limit = new SpansLimit(0);
        $this->collect($limit);
        $this->useClassicTheme();
        $this->registerWidgetAreas();
        $this->createMenu();
        self::factory()->post->create_many(2, ['post_excerpt' => '']);

        $this->get('/')->assertOk();

        $this->assertSame(['wp.footer', 'wp.head'], $this->names($this->children()));
        $this->assertSame([], $this->spans('wp.loop'));
        $posts = $GLOBALS['wp_query']->post_count;
        $this->assertIsInt($posts);
        // The header and footer parts, the menu, the loop and the widget area; a part, an excerpt and a content per post.
        $this->assertSame(['theme' => 5 + 3 * $posts], $limit->getDroppedCounts());
    }

    #[Test]
    public function aBlockThemeRendersItsUnitsInsideTheMainLoopBeforeItsHead(): void
    {
        $this->collect();
        $this->assertTrue(\wp_is_block_theme(), 'the install renders with a block theme');
        $post = self::factory()->post->create(['post_content' => 'Body.']);

        $this->get((string) \get_permalink($post))->assertOk();

        $main = \array_values(\array_filter($this->spans('wp.loop'), static fn (SpanData $loop): bool => $loop->attributes->get('wp.query.main') === true));
        $this->assertCount(1, $main, 'the singular loop of the block template');
        $this->assertSame(['wp.query.main' => true, 'wp.query.post_count' => 1], $main[0]->attributes->toArray());
        $contents = \array_values(\array_filter($this->children($main[0]), static fn (SpanData $span): bool => $span->name === 'wp.content'));
        $this->assertCount(1, $contents, 'core/post-content');
        $this->assertSame(['wp.post_id' => $post, 'wp.post_type' => 'post'], $contents[0]->attributes->toArray());
        // The block tree renders before wp_head(), so blocks can still enqueue; block template parts load no file.
        $head = $this->span('wp.head');
        $footer = $this->span('wp.footer');
        $this->assertSame(['wp.footer', 'wp.head', 'wp.loop'], $this->names($this->children()));
        $this->assertGreaterThanOrEqual($main[0]->endEpochNanos, $head->startEpochNanos);
        $this->assertGreaterThanOrEqual($head->endEpochNanos, $footer->startEpochNanos);
        $this->assertSame([], $this->spans('wp.template_part'));
    }

    #[Test]
    public function anEmbedTimesTheCoreTemplatePartItLoadsWithoutAHeadOrAFooter(): void
    {
        $this->collect();
        $post = self::factory()->post->create(['post_content' => 'Some words.', 'post_excerpt' => '']);

        $this->get((string) \get_post_embed_url($post))->assertOk();

        // No embed.php in the theme: WordPress falls back to its own theme-compat files, shown relative to the install.
        $part = $this->part('wp-includes/theme-compat/embed-content.php');
        $this->assertSame(['wp.component.type' => 'core', 'code.file.path' => 'wp-includes/theme-compat/embed-content.php'], $part->attributes->toArray());
        $this->assertTrue($this->isChildOf($this->span('wp.loop'), $part));
        $children = $this->children($part);
        $this->assertSame(['wp.excerpt'], $this->names($children));
        $this->assertSame(['wp.post_id' => $post, 'wp.post_type' => 'post'], $children[0]->attributes->toArray());
        $this->assertSame(['wp.content'], $this->names($this->children($children[0])));
        $this->assertSame([], $this->spans('wp.head'));
        $this->assertSame([], $this->spans('wp.footer'));
    }

    #[Test]
    public function aSecondaryLoopHoldsTheContentOfEachPost(): void
    {
        $this->collect();
        $first = self::factory()->post->create(['post_content' => 'First.']);
        $second = self::factory()->post->create(['post_content' => 'Second.']);
        $query = new \WP_Query(['post__in' => [$first, $second], 'orderby' => 'post__in']);

        \ob_start();
        while ($query->have_posts()) {
            $query->the_post();
            \the_content();
        }
        \ob_end_clean();
        \wp_reset_postdata();

        $loop = $this->span('wp.loop');
        $this->assertSame(['wp.query.main' => false, 'wp.query.post_count' => 2], $loop->attributes->toArray());
        $contents = $this->children($loop);
        $this->assertSame(['wp.content', 'wp.content'], $this->names($contents));
        $this->assertSame([$first, $second], \array_map(static fn (SpanData $content): mixed => $content->attributes->get('wp.post_id'), $contents));
    }

    #[Test]
    public function aGeneratedExcerptHoldsItsContentAndAHandWrittenOneGivesNoSpan(): void
    {
        $this->collect();
        $generated = self::factory()->post->create(['post_content' => 'Some words.', 'post_excerpt' => '']);
        $written = self::factory()->post->create(['post_content' => 'Other words.', 'post_excerpt' => 'Written by hand.']);

        \get_the_excerpt($generated);
        \get_the_excerpt($written);

        $excerpt = $this->span('wp.excerpt');
        $this->assertSame(['wp.post_id' => $generated, 'wp.post_type' => 'post'], $excerpt->attributes->toArray());
        $content = $this->span('wp.content');
        $this->assertTrue($this->isChildOf($excerpt, $content), 'the hand-written excerpt applies no the_content');
        // No loop runs: the content's post is the excerpt's, not the current post.
        $this->assertSame(['wp.post_id' => $generated, 'wp.post_type' => 'post'], $content->attributes->toArray());
    }

    #[Test]
    public function aMenuNamedByItsIdIsTimedAndAFallbackIsNot(): void
    {
        $this->collect();
        $menu = $this->createMenu();

        // A menu named: WordPress leaves the id in the arguments.
        \wp_nav_menu(['menu' => $menu, 'echo' => false]);
        // A location without a menu: wp_nav_menu() returns its fallback, wp_page_menu(), before its end filter.
        $fallback = \wp_nav_menu(['theme_location' => 'wpobs-nowhere', 'echo' => false]);

        $this->assertIsString($fallback);
        $this->assertStringContainsString('menu', $fallback, 'the fallback was drawn');
        $this->assertSame(['wp.menu.id' => $menu], $this->span('wp.menu')->attributes->toArray());
    }

    #[Test]
    public function aPhaseAdoptsTheUnitsRenderedInsideIt(): void
    {
        $this->collect();
        TestBoundary::collector([
            Boundary::start('wpobs_render')->withFrom(null)->withTo('wpobs.render'),
            Boundary::end('wpobs_render')->withFrom('wpobs.render')->withTo(null),
        ], new Marks(), $this->clock, $this->hooks)->register($this->tracer);
        \do_action(TestBoundary::HOOK);
        $post = self::factory()->post->create(['post_content' => 'Body.']);
        \add_action('wpobs_render', static function () use ($post): void {
            $query = new \WP_Query(['p' => $post]);
            \ob_start();
            while ($query->have_posts()) {
                $query->the_post();
                \the_content();
            }
            \ob_end_clean();
            \wp_reset_postdata();
        });

        \do_action('wpobs_render');

        $this->assertSame(['wp.loop'], $this->names($this->children($this->span('wpobs.render'))));
        $this->assertSame(['wp.content'], $this->names($this->children($this->span('wp.loop'))));
    }

    #[Test]
    public function aRestResponseNestsItsUnitsUnderItsDispatch(): void
    {
        $this->collect();
        // rest_get_server() creates the server once per process: a fresh one, as RestRequestTest does.
        unset($GLOBALS['wp_rest_server']);
        (new RestCollector(new Marks(), $this->hooks))->register($this->tracer);
        $post = self::factory()->post->create(['post_content' => 'Body.', 'post_excerpt' => '']);

        $this->get('/wp-json/wp/v2/posts/' . $post)->assertOk();

        // content.rendered, then the generated excerpt and the content it applies.
        $units = $this->children($this->span('wp.rest.dispatch'));
        $this->assertSame(['wp.content', 'wp.excerpt'], $this->names($units));
        $applied = $this->children($units[1]);
        $this->assertSame(['wp.content'], $this->names($applied));
        foreach ([$units[0], $applied[0]] as $content) {
            $this->assertSame(['wp.post_id' => $post, 'wp.post_type' => 'post'], $content->attributes->toArray(), 'the controller sets the global post');
        }
    }
}
