<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use Composer\Autoload\ClassLoader;
use Mantle\Testing\Concerns\Reset_Server;
use Mantle\Testkit\TestCase;
use n5s\WpObservability\Clock\SystemClock;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\BlockCollector;
use n5s\WpObservability\Collector\RestCollector;
use n5s\WpObservability\Collector\ThemeCollector;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\Test;

/**
 * Block spans on the real WP_Block, with a tracer of the test's own and no minimum duration. They guard the start:
 * interactivity_process_directives must stay the first filter WP_Block::render() applies, which every balanced render
 * below proves (no start left open once the markup is rendered).
 */
final class BlockCollectorTest extends TestCase
{
    // A Mantle request leaves its REQUEST_URI and query in $_SERVER: reset before each test and after the class, so a
    // later boot never reads the last request (a /wp-json/ path makes it a REST request).
    use Reset_Server;

    private const string FIXTURES = __DIR__ . '/../fixtures/blocks';

    private SystemClock $clock;

    private Tracer $tracer;

    private RecordingProcessor $processor;

    private WpHookKitHooks $hooks;

    private BlockCollector $collector;

    /** The global post as it was, put back by tearDown(). */
    private mixed $post = null;

    /** @var list<string> the block types a test registered, unregistered by tearDown() */
    private array $types = [];

    /** @var list<string> the patterns a test registered, unregistered by tearDown() */
    private array $patterns = [];

    /** @var list<int> the clock read right after each start, once recordStarts() was called */
    private array $starts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->post = $GLOBALS['post'] ?? null;
        $this->clock = new SystemClock();
        $this->processor = new RecordingProcessor();
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET', SpanKind::Server);
        $this->hooks = new WpHookKitHooks(new Rescue(rethrow: true));
        $this->collector = new BlockCollector($this->hooks, $this->clock, new SpansLimit(), new BacktraceFactory(\array_keys(ClassLoader::getRegisteredLoaders())));
        $this->collector->register($this->tracer);
    }

    protected function tearDown(): void
    {
        foreach ($this->types as $type) {
            \unregister_block_type($type);
        }
        foreach ($this->patterns as $pattern) {
            \unregister_block_pattern($pattern);
        }
        $GLOBALS['post'] = $this->post;
        parent::tearDown();
    }

    /** @param callable(array<string, mixed>, string, \WP_Block): string $callback */
    private function registerBlock(string $name, callable $callback): void
    {
        \register_block_type($name, ['render_callback' => $callback]);
        $this->types[] = $name;
    }

    /**
     * Reads the clock right after each start, just after the collector's own callback: each start lies strictly between
     * the previous read and its own, which tells which start a span kept. The clock is waited on before and after the
     * read, so that the comparisons stay strict on a clock coarser than the time between two callbacks.
     */
    private function recordStarts(): void
    {
        \add_filter('interactivity_process_directives', function (mixed $enabled): mixed {
            // After the start: strictly later than it. Then waited past: the next start is strictly later than the read.
            $read = $this->tick($this->clock->now());
            $this->starts[] = $read;
            $this->tick($read);

            return $enabled;
        }, \PHP_INT_MIN + 1);
    }

    /** The first clock read after $time: the clock waited on until it moves past it. */
    private function tick(int $time): int
    {
        do {
            $now = $this->clock->now();
        } while ($now <= $time);

        return $now;
    }

    /** The renders started and not ended: none once a balanced rendering is over. */
    private function openRenders(): int
    {
        $starts = (new \ReflectionProperty(BlockCollector::class, 'starts'))->getValue($this->collector);
        $this->assertIsArray($starts);

        return \count($starts);
    }

    /** @return list<SpanData> every span but the root, once the tracer has ended, by start */
    private function spans(): array
    {
        $this->tracer->end();
        $root = $this->tracer->getRootSpan()->getSpanId();
        $spans = \array_values(\array_filter($this->processor->spans, static fn (SpanData $span): bool => !$span->spanId->equals($root)));
        \usort($spans, static fn (SpanData $a, SpanData $b): int => [$a->startEpochNanos, $b->endEpochNanos] <=> [$b->startEpochNanos, $a->endEpochNanos]);

        return $spans;
    }

    /** @return list<SpanData> the spans named $name, once the tracer has ended, by start */
    private function named(string $name): array
    {
        return \array_values(\array_filter($this->spans(), static fn (SpanData $span): bool => $span->name === $name));
    }

    /**
     * Each span but the root as the names of its ancestors and its own, outermost first, joined by " > "; by start,
     * the outer one first. The tree as a list of paths.
     *
     * @return list<string>
     */
    private function paths(): array
    {
        $spans = $this->spans();
        $byId = [];
        foreach ($spans as $span) {
            $byId[$span->spanId->toString()] = $span;
        }
        $paths = [];
        foreach ($spans as $span) {
            $names = [$span->name];
            $parent = $span->parentSpanId;
            while ($parent instanceof SpanId && isset($byId[$parent->toString()])) {
                $span = $byId[$parent->toString()];
                \array_unshift($names, $span->name);
                $parent = $span->parentSpanId;
            }
            $paths[] = \implode(' > ', $names);
        }

        return $paths;
    }

    /** @param list<string> $paths the expected tree, by start, outer spans first */
    private function assertTree(array $paths): void
    {
        $this->assertSame(0, $this->openRenders(), 'balanced: every start was popped');
        $this->assertSame($paths, $this->paths());
    }

    #[Test]
    public function theEntryFilterIsTheFirstHookWpBlockRenderFiresAndRenderBlockGetsTheInstance(): void
    {
        // Created once per request: the first call may fire an action of its own before the filter.
        \wp_styles();
        \wp_scripts();
        $block = new \WP_Block(['blockName' => 'core/site-title', 'attrs' => [], 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => []]);
        $hooks = [];
        $instances = [];
        // The all hook receives the hook name, then the hook's own arguments, whatever its accepted arguments.
        $recorder = static function (mixed ...$arguments) use (&$hooks, &$instances): void {
            $hooks[] = $arguments[0];
            if ($arguments[0] === 'render_block') {
                $instances[] = $arguments[3] ?? null;
            }
        };
        \add_filter('all', $recorder);

        $block->render();

        \remove_filter('all', $recorder);
        $this->assertSame('interactivity_process_directives', $hooks[0] ?? null);
        $this->assertSame([$block], $instances);
        $this->assertTree(['core/site-title']);
    }

    #[Test]
    public function aNavigationTimesItsLinksTwiceAsWordPressRendersThem(): void
    {
        \do_blocks('<!-- wp:navigation {"overlayMenu":"never"} --><!-- wp:navigation-link {"label":"One","url":"https://example.org/one","kind":"custom"} /--><!-- wp:navigation-link {"label":"Two","url":"https://example.org/two","kind":"custom"} /--><!-- /wp:navigation -->');

        // The navigation sets no skip_inner_blocks: WP_Block::render() renders its links first, announced, and the
        // navigation's callback renders them again, directly.
        $this->assertTree([
            'core/navigation',
            'core/navigation > core/navigation-link',
            'core/navigation > core/navigation-link',
            'core/navigation > core/navigation-link',
            'core/navigation > core/navigation-link',
        ]);
        $this->assertSame(
            ['wp.block.name' => 'core/navigation-link', 'wp.component.type' => 'core'],
            $this->named('core/navigation-link')[0]->attributes->toArray(),
        );
    }

    #[Test]
    public function aRefNavigationTimesEachOfItsLinksOnce(): void
    {
        // What the site editor saves: the links live in a wp_navigation post, not inside the block.
        $menu = self::factory()->post->create([
            'post_type' => 'wp_navigation',
            'post_content' => '<!-- wp:navigation-link {"label":"One","url":"https://example.org/one","kind":"custom"} /--><!-- wp:navigation-link {"label":"Two","url":"https://example.org/two","kind":"custom"} /-->',
        ]);

        \do_blocks('<!-- wp:navigation {"ref":' . $menu . ',"overlayMenu":"never"} /-->');

        $this->assertTree([
            'core/navigation',
            'core/navigation > core/navigation-link',
            'core/navigation > core/navigation-link',
        ]);
    }

    #[Test]
    public function aCoreBlockWhoseCallbackAPluginReplacedIsStillCore(): void
    {
        $type = \WP_Block_Type_Registry::get_instance()->get_registered('core/site-title');
        $this->assertInstanceOf(\WP_Block_Type::class, $type);
        $original = $type->render_callback;
        $this->assertIsCallable($original);
        // As WooCommerce decorates core/template-part: its own callback around the core one, declared outside core.
        $type->render_callback = static fn (array $attributes, string $content, \WP_Block $block): string => (string) $original($attributes, $content, $block);
        try {
            \do_blocks('<!-- wp:site-title /-->');
        } finally {
            $type->render_callback = $original;
        }

        $this->assertTree(['core/site-title']);
        $this->assertSame(['wp.block.name' => 'core/site-title', 'wp.component.type' => 'core'], $this->named('core/site-title')[0]->attributes->toArray());
    }

    #[Test]
    public function aQueryLoopTimesTheBlocksOfEachPostUnderItsPostTemplateAndCoreNullGivesNoSpan(): void
    {
        self::factory()->post->create_many(2);

        \do_blocks('<!-- wp:query {"queryId":1,"query":{"perPage":2,"postType":"post","inherit":false}} --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --></div><!-- /wp:query -->');

        // Each post renders a core/null instance of the template, directly: no span, its blocks go to the template.
        $this->assertTree([
            'core/query',
            'core/query > core/post-template',
            'core/query > core/post-template > core/post-title',
            'core/query > core/post-template > core/post-title',
        ]);
    }

    #[Test]
    public function commentsReRenderThemselvesStaticallyAndEachCommentIsANewInstanceOfTheTemplate(): void
    {
        $post = self::factory()->post->create();
        self::factory()->comment->create_many(2, ['comment_post_ID' => $post]);
        // render_block() gives the global post as context.
        $GLOBALS['post'] = \get_post($post);

        \do_blocks('<!-- wp:comments --><div class="wp-block-comments"><!-- wp:comment-template --><!-- wp:comment-content /--><!-- /wp:comment-template --></div><!-- /wp:comments -->');

        $this->assertTree([
            'core/comments',
            // The same instance rendered again with dynamic false: still a dynamic type at its end.
            'core/comments > core/comments',
            'core/comments > core/comments > core/comment-template',
            // One instance per comment, built from the template's parsed block and rendered with dynamic false.
            'core/comments > core/comments > core/comment-template > core/comment-template',
            'core/comments > core/comments > core/comment-template > core/comment-template > core/comment-content',
            'core/comments > core/comments > core/comment-template > core/comment-template',
            'core/comments > core/comments > core/comment-template > core/comment-template > core/comment-content',
        ]);
    }

    #[Test]
    public function aSyncedPatternReRendersItselfStatically(): void
    {
        $pattern = self::factory()->post->create(['post_type' => 'wp_block', 'post_content' => '<!-- wp:site-title /-->']);

        \do_blocks('<!-- wp:block {"ref":' . $pattern . '} /-->');

        $this->assertTree([
            'core/block',
            'core/block > core/block',
            'core/block > core/block > core/site-title',
        ]);
    }

    #[Test]
    public function aPatternHoldsItsBlocks(): void
    {
        \register_block_pattern('wpobs/pattern', ['title' => 'WPObs pattern', 'content' => '<!-- wp:site-tagline /-->']);
        $this->patterns[] = 'wpobs/pattern';

        \do_blocks('<!-- wp:pattern {"slug":"wpobs/pattern"} /-->');

        $this->assertTree([
            'core/pattern',
            'core/pattern > core/site-tagline',
        ]);
    }

    #[Test]
    public function aTemplatePartCarriesItsSlugAndHoldsItsBlocks(): void
    {
        \do_blocks('<!-- wp:template-part {"slug":"header","theme":"twentytwentyfive"} /-->');

        // Twenty Twenty-Five's header part is a pattern; its navigation, without a menu, falls back to a page list.
        $this->assertTree([
            'core/template-part',
            'core/template-part > core/pattern',
            'core/template-part > core/pattern > core/site-title',
            'core/template-part > core/pattern > core/navigation',
            'core/template-part > core/pattern > core/navigation > core/page-list',
        ]);
        $this->assertSame(
            ['wp.block.name' => 'core/template-part', 'wp.template_part.slug' => 'header', 'wp.component.type' => 'core'],
            $this->named('core/template-part')[0]->attributes->toArray(),
        );
    }

    #[Test]
    public function nestedTemplatePartsNestWithTheirOwnSlugs(): void
    {
        foreach (['wpobs-outer' => '<!-- wp:template-part {"slug":"wpobs-inner","theme":"twentytwentyfive"} /-->', 'wpobs-inner' => '<!-- wp:site-tagline /-->'] as $slug => $content) {
            $part = self::factory()->post->create(['post_type' => 'wp_template_part', 'post_name' => $slug, 'post_content' => $content]);
            \wp_set_post_terms($part, 'twentytwentyfive', 'wp_theme');
        }

        \do_blocks('<!-- wp:template-part {"slug":"wpobs-outer","theme":"twentytwentyfive"} /-->');

        $this->assertTree([
            'core/template-part',
            'core/template-part > core/template-part',
            'core/template-part > core/template-part > core/site-tagline',
        ]);
        $this->assertSame(['wpobs-outer', 'wpobs-inner'], \array_map(static fn (SpanData $span): mixed => $span->attributes->get('wp.template_part.slug'), $this->named('core/template-part')));
    }

    #[Test]
    public function aDirectlyRenderedDynamicBlockGetsASpanAndCoreNullNone(): void
    {
        $block = ['attrs' => [], 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => []];

        (new \WP_Block(['blockName' => 'core/site-title', ...$block]))->render();
        (new \WP_Block(['blockName' => 'core/null', ...$block]))->render();

        $this->assertTree(['core/site-title']);
    }

    #[Test]
    public function aBlockJsonRenderFileIsTheAttributionOfItsBlock(): void
    {
        \register_block_type_from_metadata(self::FIXTURES . '/render-file');
        $this->types[] = 'wpobs/render-file';

        $html = \do_blocks('<!-- wp:wpobs/render-file /-->');

        $this->assertStringContainsString('render file', (string) $html);
        $this->assertTree(['wpobs/render-file']);
        // Outside the install: no component, the absolute path.
        $this->assertSame(
            ['wp.block.name' => 'wpobs/render-file', 'code.file.path' => (string) \realpath(self::FIXTURES . '/render-file/render.php')],
            $this->named('wpobs/render-file')[0]->attributes->toArray(),
        );
    }

    #[Test]
    public function aShortCircuitedBlockFiresNeitherFilter(): void
    {
        \add_filter('pre_render_block', static fn (mixed $pre, array $block): mixed => $block['blockName'] === 'core/site-title' ? '<p>cached</p>' : $pre, 10, 2);

        \do_blocks('<!-- wp:cover --><div class="wp-block-cover"><div class="wp-block-cover__inner-container"><!-- wp:site-title /--><!-- wp:site-tagline /--></div></div><!-- /wp:cover -->');

        $this->assertTree(['core/cover', 'core/cover > core/site-tagline']);
    }

    #[Test]
    public function aRenderBlockFilterAppliedByHandWithoutAnInstancePopsNothing(): void
    {
        $this->registerBlock('wpobs/hand', static function (): string {
            // Not with two arguments: core's own duotone callback requires the third (an ArgumentCountError in 7.1).
            // No block name, so that core's callbacks leave the missing instance alone.
            \apply_filters('render_block', '<p></p>', ['blockName' => null, 'attrs' => []], null);

            return '';
        });

        \do_blocks('<!-- wp:cover --><div class="wp-block-cover"><div class="wp-block-cover__inner-container"><!-- wp:wpobs/hand /--></div></div><!-- /wp:cover -->');

        $this->assertTree(['core/cover', 'core/cover > wpobs/hand']);
    }

    #[Test]
    public function theEntryFilterAppliedByHandLeavesAnOrphanStartAndTheNamesRight(): void
    {
        $this->registerBlock('wpobs/orphan', static function (): string {
            \apply_filters('interactivity_process_directives', true);

            return '';
        });

        $this->recordStarts();

        \do_blocks('<!-- wp:cover --><div class="wp-block-cover"><div class="wp-block-cover__inner-container"><!-- wp:wpobs/orphan /--></div></div><!-- /wp:cover -->');

        // Three starts: the cover's, the orphan block's, the filter applied by hand. Each end pops the start above its
        // own: the cover keeps the orphan block's, the orphan block the filter's.
        $this->assertSame(1, $this->openRenders(), "the cover's own start");
        $this->assertCount(3, $this->starts);
        [$cover] = $this->named('core/cover');
        [$orphan] = $this->named('wpobs/orphan');
        $this->assertGreaterThan($this->starts[0], $cover->startEpochNanos, 'not its own start');
        $this->assertLessThan($this->starts[1], $cover->startEpochNanos, "the orphan block's start");
        $this->assertGreaterThan($this->starts[1], $orphan->startEpochNanos, 'not its own start');
        $this->assertLessThan($this->starts[2], $orphan->startEpochNanos, "the start of the filter applied by hand");
    }

    #[Test]
    public function aBlockRenderedFromARenderBlockCallbackNestsInsideTheBlock(): void
    {
        foreach ([10, \PHP_INT_MAX] as $priority) {
            \add_filter('render_block', static fn (string $content, array $block): string => $block['blockName'] === 'core/site-title' ? $content . \render_block(['blockName' => 'core/site-tagline', 'attrs' => [], 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => []]) : $content, $priority, 2);
        }

        \do_blocks('<!-- wp:site-title /-->');

        $this->assertTree(['core/site-title', 'core/site-title > core/site-tagline', 'core/site-title > core/site-tagline']);
    }

    #[Test]
    public function aRenderBlockCallbackAddedAtTheLastPriorityAfterTheFirstBlockRunsAfterTheEnd(): void
    {
        // The first render arms the end at PHP_INT_MAX, once: a callback added there later runs after it.
        \do_blocks('<!-- wp:site-tagline /-->');
        \add_filter('render_block', static fn (string $content, array $block): string => $block['blockName'] === 'core/site-title' ? $content . \render_block(['blockName' => 'core/site-tagline', 'attrs' => [], 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => []]) : $content, \PHP_INT_MAX, 2);

        \do_blocks('<!-- wp:site-title /-->');

        // The block it renders is recorded outside the site title and lands beside it.
        $this->assertTree(['core/site-tagline', 'core/site-title', 'core/site-tagline']);
    }

    #[Test]
    public function aCaughtExceptionLeavesItsStartAndShortensTheBlockThatCaughtIt(): void
    {
        $this->registerBlock('wpobs/throwing', static function (): string {
            throw new \RuntimeException('The render callback failed.');
        });
        $this->registerBlock('wpobs/catching', static function (): string {
            try {
                \do_blocks('<!-- wp:wpobs/throwing /-->');
            } catch (\RuntimeException) {
                return 'caught';
            }

            return '';
        });
        $this->recordStarts();

        \do_blocks('<!-- wp:wpobs/catching /-->');

        // The catching block's end popped the throwing block's start; its own start stays open.
        $this->assertSame(1, $this->openRenders());
        $this->assertSame(['wpobs/catching'], $this->paths());
        $this->assertCount(2, $this->starts);
        $catching = $this->named('wpobs/catching')[0]->startEpochNanos;
        $this->assertGreaterThan($this->starts[0], $catching, 'not its own start');
        $this->assertLessThan($this->starts[1], $catching, "the throwing block's start");
    }

    #[Test]
    public function aRestResponseNestsTheBlocksOfItsContentUnderItsDispatch(): void
    {
        // rest_get_server() creates the server once per process: a fresh one, as RestRequestTest does.
        unset($GLOBALS['wp_rest_server']);
        (new RestCollector(new Marks(), $this->hooks))->register($this->tracer);
        $post = self::factory()->post->create(['post_content' => '<!-- wp:site-tagline /-->', 'post_excerpt' => 'Written by hand.']);

        $this->get('/wp-json/wp/v2/posts/' . $post)->assertOk();

        // content.rendered applies the_content, which renders the post's blocks.
        $this->assertTree(['wp.rest.dispatch', 'wp.rest.dispatch > core/site-tagline']);
    }

    #[Test]
    public function aBlockThemePageNestsThePostBlocksInTheContentOfThePostContentBlock(): void
    {
        (new ThemeCollector($this->hooks, $this->clock, new SpansLimit(), new BacktraceFactory()))->register($this->tracer);
        $this->assertTrue(\wp_is_block_theme(), 'the install renders with a block theme');
        $post = self::factory()->post->create(['post_content' => '<!-- wp:site-tagline /-->']);

        $this->get((string) \get_permalink($post))->assertOk();

        $this->assertSame(0, $this->openRenders(), 'balanced over a whole page');
        // The singular loop of the block template holds the template; core/post-content applies the_content.
        $this->assertContains('wp.loop > core/post-content > wp.content > core/site-tagline', $this->paths());
        $slugs = \array_map(static fn (SpanData $span): mixed => $span->attributes->get('wp.template_part.slug'), $this->named('core/template-part'));
        $this->assertSame(['header', 'footer'], $slugs);
        $this->assertSame([], $this->named('core/null'));
    }
}
