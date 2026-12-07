<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\ThemeCollector;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every event is fired a millisecond after the previous one: bounds are inclusive, so two zero-length units at one
 * instant would adopt each other. A unit whose start and end share a hook is driven priority by priority to give it a
 * duration: PHP_INT_MIN holds its start and the arming of its end, PHP_INT_MAX the end the arming added.
 */
final class ThemeCollectorTest extends TestCase
{
    private const int T0 = 10_000_000_000;

    private RecordingHooks $hooks;

    private TestClock $clock;

    private RecordingProcessor $processor;

    private Tracer $tracer;

    /** What the injected get_post() returns. */
    private ?\WP_Post $currentPost = null;

    /** Makes the injected get_post() throw, as a failing reader would; Rescue contains it in production. */
    private bool $postFails = false;

    /** Makes the collector's clock throw, as a failing clock would; Rescue contains it in production. */
    private bool $clockFails = false;

    /** A temporary directory, removed by tearDown(); its name holds a backslash, a file name character on Unix. */
    private ?string $dir = null;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../Support/stubs/wordpress.php';
    }

    protected function setUp(): void
    {
        $this->hooks = new RecordingHooks();
        $this->clock = new TestClock(self::T0);
        $this->processor = new RecordingProcessor();
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET', SpanKind::Server, 9_000_000_000);
    }

    protected function tearDown(): void
    {
        if ($this->dir === null) {
            return;
        }
        \unlink($this->dir . '/header.php'); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a test's temporary directory, not a WordPress file.
        \rmdir($this->dir); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- a test's temporary directory, not a WordPress file.
    }

    private function collector(?SpansLimit $limit = null): void
    {
        $getPost = fn (): ?\WP_Post => $this->postFails ? throw new \RuntimeException('get_post() failed') : $this->currentPost;
        (new ThemeCollector($this->hooks, $this->failingClock(), $limit ?? new SpansLimit(), new BacktraceFactory(), getPost: $getPost))->register($this->tracer);
    }

    /** The test clock, throwing while $clockFails is set. */
    private function failingClock(): ClockInterface
    {
        return new readonly class ($this->clock, fn (): bool => $this->clockFails) implements ClockInterface {
            /** @param \Closure(): bool $fails */
            public function __construct(
                private TestClock $clock,
                private \Closure $fails,
            ) {
            }

            public function now(): int
            {
                if (($this->fails)()) {
                    throw new \RuntimeException('The clock failed.');
                }

                return $this->clock->now();
            }
        };
    }

    /** Fires the hook a millisecond after the previous event: every priority, or only $priority. */
    private function fire(string $hook, ?int $priority, mixed ...$args): void
    {
        $this->clock->advance(1_000_000);
        $this->hooks->fire($hook, $priority, ...$args);
    }

    /** Fires the hook while the injected get_post() fails, and checks the failure reached the caller. */
    private function fireWhilePostFails(string $hook, ?int $priority, mixed ...$args): void
    {
        $this->postFails = true;
        try {
            $this->fire($hook, $priority, ...$args);
            $this->fail('the post reader failed');
        } catch (\RuntimeException $exception) {
            $this->assertSame('get_post() failed', $exception->getMessage());
        } finally {
            $this->postFails = false;
        }
    }

    /** Fires the hook while the collector's clock fails, and checks the failure reached the caller. */
    private function fireWhileClockFails(string $hook, ?int $priority, mixed ...$args): void
    {
        $this->clockFails = true;
        try {
            $this->fire($hook, $priority, ...$args);
            $this->fail('the clock failed');
        } catch (\RuntimeException $exception) {
            $this->assertSame('The clock failed.', $exception->getMessage());
        } finally {
            $this->clockFails = false;
        }
    }

    private function post(mixed $id, mixed $type = 'post'): \WP_Post
    {
        return new \WP_Post((object) ['ID' => $id, 'post_type' => $type]);
    }

    /** A real template file in the temporary directory, outside every component directory. */
    private function file(): string
    {
        $this->dir = \realpath(\sys_get_temp_dir()) . '/wpobs-theme\\' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- a test's temporary directory, not a WordPress file.
        \touch($this->dir . '/header.php'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- a test's temporary directory, not a WordPress file.

        return $this->dir . '/header.php';
    }

    /**
     * Every span but the root, once the tracer has ended: its name, its parent's name, its start and its end in
     * milliseconds after T0; by start, the outer one first.
     *
     * @return list<array{string, string, int, int}>
     */
    private function spans(): array
    {
        $this->tracer->end();
        $names = [];
        foreach ($this->processor->spans as $span) {
            $names[$span->spanId->toString()] = $span->name;
        }
        $spans = [];
        foreach ($this->processor->spans as $span) {
            if (!$span->parentSpanId instanceof SpanId) {
                continue;
            }
            $spans[] = [
                $span->name,
                $names[$span->parentSpanId->toString()] ?? '',
                \intdiv($span->startEpochNanos - self::T0, 1_000_000),
                \intdiv($span->endEpochNanos - self::T0, 1_000_000),
            ];
        }
        \usort($spans, static fn (array $a, array $b): int => [$a[2], $b[3]] <=> [$b[2], $a[3]]);

        return $spans;
    }

    /** @return array<string, mixed> the attributes of the only span named $name, once the tracer has ended */
    private function attributes(string $name): array
    {
        $this->tracer->end();
        $spans = \array_values(\array_filter($this->processor->spans, static fn (SpanData $span): bool => $span->name === $name));
        $this->assertCount(1, $spans);

        return $spans[0]->attributes->toArray();
    }

    /** @return list<mixed> the wp.post_id of each span named $name, once the tracer has ended, in dispatch order */
    private function postIds(string $name): array
    {
        $this->tracer->end();
        $spans = \array_filter($this->processor->spans, static fn (SpanData $span): bool => $span->name === $name);

        return \array_values(\array_map(static fn (SpanData $span): mixed => $span->attributes->get('wp.post_id'), $spans));
    }

    /** @return iterable<string, array{string, list<int>, list<int>}> a hook, its priorities and the accepted args of its callbacks once it fired */
    public static function hooks(): iterable
    {
        // A unit on one hook: its start at PHP_INT_MIN, the end at PHP_INT_MAX; the arming of the end left once it armed.
        yield 'wp_head' => ['wp_head', [\PHP_INT_MIN, \PHP_INT_MAX], [0, 0]];
        yield 'wp_footer' => ['wp_footer', [\PHP_INT_MIN, \PHP_INT_MAX], [0, 0]];
        yield 'the_content' => ['the_content', [\PHP_INT_MIN, \PHP_INT_MAX], [1, 1]];
        // The start reads the raw excerpt and the post.
        yield 'get_the_excerpt' => ['get_the_excerpt', [\PHP_INT_MIN, \PHP_INT_MAX], [2, 1]];
        // A unit on two hooks: the start alone on the first, the end alone on the second.
        yield 'wp_before_load_template' => ['wp_before_load_template', [\PHP_INT_MIN], [1]];
        yield 'wp_after_load_template' => ['wp_after_load_template', [\PHP_INT_MAX], [1]];
        yield 'loop_start' => ['loop_start', [\PHP_INT_MIN], [1]];
        yield 'loop_end' => ['loop_end', [\PHP_INT_MAX], [1]];
        // The start reads the index and whether the widget area has widgets.
        yield 'dynamic_sidebar_before' => ['dynamic_sidebar_before', [\PHP_INT_MIN], [2]];
        yield 'dynamic_sidebar_after' => ['dynamic_sidebar_after', [\PHP_INT_MAX], [2]];
        // Filters: both callbacks read the arguments object after the filtered value.
        yield 'pre_wp_nav_menu' => ['pre_wp_nav_menu', [\PHP_INT_MIN], [2]];
        yield 'wp_nav_menu' => ['wp_nav_menu', [\PHP_INT_MAX], [2]];
    }

    /**
     * @param list<int> $priorities
     * @param list<int> $acceptedArgs
     */
    #[Test]
    #[DataProvider('hooks')]
    public function itStartsFirstAndEndsLast(string $hook, array $priorities, array $acceptedArgs): void
    {
        $this->collector();

        $this->fire($hook, null);

        $this->assertSame($priorities, $this->hooks->priorities($hook));
        $this->assertSame($acceptedArgs, $this->hooks->acceptedArgs($hook));
    }

    #[Test]
    public function theHeadAndTheFooterCoverTheCallbacksOfTheirHook(): void
    {
        $this->collector();
        // A theme callback at PHP_INT_MAX, added before the first firing: the end runs after it.
        $this->hooks->addAction('wp_head', function (): void {
            $this->clock->advance(4_000_000);
        }, \PHP_INT_MAX, 0);

        $this->fire('wp_head', null);
        $this->fire('wp_footer', null);

        $this->assertSame([['wp.head', 'GET', 1, 5], ['wp.footer', 'GET', 6, 6]], $this->spans());
        $this->assertSame([], $this->attributes('wp.head'));
        $this->assertSame(SpanKind::Internal, $this->processor->get('wp.head')?->kind);
    }

    #[Test]
    public function aContentCarriesTheCurrentPost(): void
    {
        $this->collector();
        $this->currentPost = $this->post(7, 'page');

        $this->fire('the_content', \PHP_INT_MIN, 'Hello.');
        $this->fire('the_content', \PHP_INT_MAX, 'Hello.');

        $this->assertSame([['wp.content', 'GET', 1, 2]], $this->spans());
        $this->assertSame(['wp.post_id' => 7, 'wp.post_type' => 'page'], $this->attributes('wp.content'));
    }

    #[Test]
    public function aContentWithoutAPostHasNoAttribute(): void
    {
        // A term description passed through the_content on an archive.
        $this->collector();

        $this->fire('the_content', null, 'A term description.');

        $this->assertSame([], $this->attributes('wp.content'));
    }

    #[Test]
    public function nestedContentsCloseInnermostFirst(): void
    {
        // A shortcode applying the_content while the outer content renders.
        $this->collector();

        $this->fire('the_content', \PHP_INT_MIN, 'outer');
        $this->fire('the_content', \PHP_INT_MIN, 'inner');
        $this->fire('the_content', \PHP_INT_MAX, 'inner');
        $this->fire('the_content', \PHP_INT_MAX, 'outer');

        $this->assertSame([['wp.content', 'GET', 1, 4], ['wp.content', 'wp.content', 2, 3]], $this->spans());
    }

    #[Test]
    public function aWorkSpanOpenedInsideAContentStaysItsSibling(): void
    {
        // rest_do_request() from a shortcode: the dispatch keeps the parent it had at its start.
        $this->collector();

        $this->fire('the_content', \PHP_INT_MIN, 'Calls REST.');
        $this->clock->advance(1_000_000);
        $dispatch = $this->tracer->startSpan('wp.rest.dispatch');
        $this->clock->advance(1_000_000);
        $dispatch->end();
        $this->fire('the_content', \PHP_INT_MAX, 'Calls REST.');

        $this->assertSame([['wp.content', 'GET', 1, 4], ['wp.rest.dispatch', 'GET', 2, 3]], $this->spans());
    }

    #[Test]
    public function aGeneratedExcerptHoldsTheContentItAppliesWithItsPost(): void
    {
        $this->collector();
        $this->currentPost = $this->post(3);

        // wp_trim_excerpt() applies the_content to the post the filter was given, not to the current post.
        $this->fire('get_the_excerpt', \PHP_INT_MIN, '', $this->post(12));
        $this->fire('the_content', \PHP_INT_MIN, 'Body.');
        $this->fire('the_content', \PHP_INT_MAX, 'Body.');
        $this->fire('get_the_excerpt', \PHP_INT_MAX, 'Body.', $this->post(12));

        $this->assertSame([['wp.excerpt', 'GET', 1, 4], ['wp.content', 'wp.excerpt', 2, 3]], $this->spans());
        $this->assertSame(['wp.post_id' => 12, 'wp.post_type' => 'post'], $this->attributes('wp.excerpt'));
        $this->assertSame(['wp.post_id' => 12, 'wp.post_type' => 'post'], $this->attributes('wp.content'));
    }

    #[Test]
    public function aContentRenderedInsideTheContentOfAnExcerptTakesTheCurrentPost(): void
    {
        $this->collector();
        $this->currentPost = $this->post(3);

        $this->fire('get_the_excerpt', \PHP_INT_MIN, '', $this->post(12));
        $this->fire('the_content', \PHP_INT_MIN, 'Body with a loop.');
        // A loop inside that content: the_post() makes its post the current one.
        $this->currentPost = $this->post(99);
        $this->fire('the_content', \PHP_INT_MIN, 'Looped post.');
        $this->fire('the_content', \PHP_INT_MAX, 'Looped post.');
        $this->fire('the_content', \PHP_INT_MAX, 'Body with a loop.');
        $this->fire('get_the_excerpt', \PHP_INT_MAX, '', $this->post(12));

        $this->assertSame([
            ['wp.excerpt', 'GET', 1, 6],
            ['wp.content', 'wp.excerpt', 2, 5],
            ['wp.content', 'wp.content', 3, 4],
        ], $this->spans());
        $this->assertSame([99, 12], $this->postIds('wp.content'), 'the inner content, dispatched first, is the looped post');
    }

    /** @return iterable<string, array{string}> raw excerpts WordPress generates an excerpt for */
    public static function emptyExcerpts(): iterable
    {
        yield 'empty' => [''];
        yield 'blank, as trim() sees it' => [" \n\t"];
    }

    #[Test]
    #[DataProvider('emptyExcerpts')]
    public function anEmptyRawExcerptIsGenerated(string $raw): void
    {
        $this->collector();
        $this->currentPost = $this->post(5);

        // A plugin applying the filter with the text alone: the post is the current one.
        $this->fire('get_the_excerpt', \PHP_INT_MIN, $raw);
        $this->fire('get_the_excerpt', \PHP_INT_MAX, $raw);

        $this->assertSame([['wp.excerpt', 'GET', 1, 2]], $this->spans());
        $this->assertSame(['wp.post_id' => 5, 'wp.post_type' => 'post'], $this->attributes('wp.excerpt'));
    }

    #[Test]
    public function aRawExcerptThatIsNoStringIsNotGenerated(): void
    {
        $limit = new SpansLimit(0);
        $this->collector($limit);

        $this->fire('get_the_excerpt', null, null);
        $this->fire('get_the_excerpt', null, 42);

        $this->assertSame([], $this->spans());
        $this->assertSame([], $limit->getDroppedCounts(), 'a marker asks for no place');
    }

    #[Test]
    public function aPostIdGivenToTheExcerptFilterIsNotLookedUp(): void
    {
        $this->collector();
        $this->currentPost = $this->post(5);

        $this->fire('get_the_excerpt', null, '', 12);

        $this->assertSame(['wp.post_id' => 5, 'wp.post_type' => 'post'], $this->attributes('wp.excerpt'));
    }

    #[Test]
    public function aHandWrittenExcerptGivesNoSpanButItsPostToAContentInside(): void
    {
        $limit = new SpansLimit(1);
        $this->collector($limit);

        $this->fire('get_the_excerpt', \PHP_INT_MIN, 'Written by hand.', $this->post(12));
        $this->fire('the_content', \PHP_INT_MIN, 'Body.');
        $this->fire('the_content', \PHP_INT_MAX, 'Body.');
        $this->fire('get_the_excerpt', \PHP_INT_MAX, 'Written by hand.', $this->post(12));

        $this->assertSame([['wp.content', 'GET', 2, 3]], $this->spans());
        $this->assertSame(['wp.post_id' => 12, 'wp.post_type' => 'post'], $this->attributes('wp.content'));
        $this->assertSame([], $limit->getDroppedCounts(), 'the content took the only place; the hand-written excerpt asked for none');
    }

    #[Test]
    public function aContentWhosePostReaderFailsKeepsThePairing(): void
    {
        $this->collector();

        $this->fire('the_content', \PHP_INT_MIN, 'outer');
        $this->fireWhilePostFails('the_content', \PHP_INT_MIN, 'inner');
        $this->fire('the_content', \PHP_INT_MAX, 'inner');
        $this->fire('the_content', \PHP_INT_MAX, 'outer');

        // Without an entry for the inner start, its end would pop the outer one and cut it.
        $this->assertSame([['wp.content', 'GET', 1, 4], ['wp.content', 'wp.content', 2, 3]], $this->spans());
    }

    #[Test]
    public function anExcerptWhosePostReaderFailsIsTimedWithoutAPost(): void
    {
        $this->collector();
        // A hand-written excerpt first, to arm the end: the recording hooks stop a firing at its first failure, where
        // Rescue lets the next callbacks run.
        $this->fire('get_the_excerpt', null, 'Written by hand.');

        $this->fireWhilePostFails('get_the_excerpt', \PHP_INT_MIN, '');
        $this->fire('get_the_excerpt', \PHP_INT_MAX, '');

        $this->assertSame([['wp.excerpt', 'GET', 2, 3]], $this->spans());
        $this->assertSame([], $this->attributes('wp.excerpt'));
    }

    #[Test]
    public function aStringIdMadeOfDigitsIsGivenAsAnInt(): void
    {
        // WP_Post's properties are untyped: a post built by hand may carry a string id.
        $this->collector();
        $this->currentPost = $this->post('7');

        $this->fire('the_content', null, 'Body.');

        $this->assertSame(['wp.post_id' => 7, 'wp.post_type' => 'post'], $this->attributes('wp.content'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidIds(): iterable
    {
        yield 'null' => [null];
        yield 'a slug' => ['hello-world'];
        // Numeric for is_numeric(), not a post id.
        yield 'an exponent' => ['1e3'];
        yield 'a negative number' => ['-3'];
    }

    #[Test]
    #[DataProvider('invalidIds')]
    public function aPostWhoseIdIsNeitherAnIntNorDigitsGivesNoAttribute(mixed $id): void
    {
        $this->collector();
        $this->currentPost = $this->post($id);

        $this->fire('the_content', null, 'Body.');

        $this->assertSame([], $this->attributes('wp.content'));
    }

    #[Test]
    public function aPostTypeThatIsNoStringIsLeftOut(): void
    {
        $this->collector();
        $this->currentPost = $this->post(7, null);

        $this->fire('the_content', null, 'Body.');

        $this->assertSame(['wp.post_id' => 7], $this->attributes('wp.content'));
    }

    #[Test]
    public function aContentWhoseClockFailsKeepsThePairing(): void
    {
        $this->collector();

        $this->fire('the_content', \PHP_INT_MIN, 'outer');
        $this->fireWhileClockFails('the_content', \PHP_INT_MIN, 'inner');
        $this->fire('the_content', \PHP_INT_MAX, 'inner');
        $this->fire('the_content', \PHP_INT_MAX, 'outer');

        // The inner entry has no start: its end pops it without a span and leaves the outer one whole.
        $this->assertSame([['wp.content', 'GET', 1, 4]], $this->spans());
    }

    #[Test]
    public function anExcerptWhoseClockFailsKeepsThePairing(): void
    {
        $this->collector();

        $this->fire('get_the_excerpt', \PHP_INT_MIN, '', $this->post(12));
        $this->fireWhileClockFails('get_the_excerpt', \PHP_INT_MIN, '', $this->post(13));
        $this->fire('get_the_excerpt', \PHP_INT_MAX, '', $this->post(13));
        $this->fire('get_the_excerpt', \PHP_INT_MAX, '', $this->post(12));

        $this->assertSame([['wp.excerpt', 'GET', 1, 4]], $this->spans());
        $this->assertSame(['wp.post_id' => 12, 'wp.post_type' => 'post'], $this->attributes('wp.excerpt'));
    }

    #[Test]
    public function aContentInsideAnExcerptWhosePostReaderFailedGetsNoPost(): void
    {
        $this->collector();
        $this->currentPost = $this->post(3);
        // A hand-written excerpt first, to arm the end before the failing firing.
        $this->fire('get_the_excerpt', null, 'Written by hand.');

        $this->fireWhilePostFails('get_the_excerpt', \PHP_INT_MIN, '');
        $this->fire('the_content', null, 'Body.');
        $this->fire('get_the_excerpt', \PHP_INT_MAX, '');

        // The excerpt's post is unknown: the content does not take the current post in its place.
        $this->assertSame([], $this->attributes('wp.content'));
    }

    #[Test]
    public function anOrphanExcerptGivesItsPostToTheFirstContentAfterItAtMost(): void
    {
        $this->collector();
        $this->currentPost = $this->post(3);

        // An excerpt that never ends: its caller caught an exception.
        $this->fire('get_the_excerpt', \PHP_INT_MIN, '', $this->post(12));
        $this->fire('the_content', null, 'First.');
        $this->fire('the_content', null, 'Second.');

        $this->assertSame([12, 3], $this->postIds('wp.content'));
    }

    #[Test]
    public function aTemplatePartIsTimedWithItsResolvedFile(): void
    {
        $this->collector();
        $file = $this->file();

        // load_template()'s arguments: the file, whether it is required once, the template's arguments.
        $this->fire('wp_before_load_template', null, $file, true, []);
        $this->fire('wp_after_load_template', null, $file, true, []);

        $this->assertSame([['wp.template_part', 'GET', 1, 2]], $this->spans());
        // No component owns it: no component, and the absolute path with forward slashes.
        $this->assertSame(['code.file.path' => \str_replace('\\', '/', $file)], $this->attributes('wp.template_part'));
    }

    /** @return iterable<string, array{string}> */
    public static function unresolvableFiles(): iterable
    {
        yield 'a missing file' => ['/srv/wpobs/does-not-exist/header.php'];
        // realpath('') would be the working directory.
        yield 'an empty path' => [''];
    }

    #[Test]
    #[DataProvider('unresolvableFiles')]
    public function aFileThatDoesNotResolveIsKeptAsGivenAndNotClassified(string $file): void
    {
        $this->collector();

        $this->fire('wp_before_load_template', null, $file, true, []);
        $this->fire('wp_after_load_template', null, $file, true, []);

        $this->assertSame(['code.file.path' => $file], $this->attributes('wp.template_part'));
    }

    #[Test]
    public function templatePartsPairByFile(): void
    {
        $this->collector();

        $this->fire('wp_before_load_template', null, '/srv/themes/acme/header.php');
        $this->fire('wp_before_load_template', null, '/srv/themes/acme/template-parts/logo.php');
        $this->fire('wp_after_load_template', null, '/srv/themes/acme/template-parts/logo.php');
        $this->fire('wp_after_load_template', null, '/srv/themes/acme/header.php');

        $this->assertSame([
            ['wp.template_part', 'GET', 1, 4],
            ['wp.template_part', 'wp.template_part', 2, 3],
        ], $this->spans());
    }

    #[Test]
    public function aPartLoadingItselfClosesInnermostFirst(): void
    {
        $this->collector();
        $file = '/srv/themes/acme/template-parts/comment.php';

        $this->fire('wp_before_load_template', null, $file);
        $this->fire('wp_before_load_template', null, $file);
        $this->fire('wp_after_load_template', null, $file);
        $this->fire('wp_after_load_template', null, $file);

        $this->assertSame([
            ['wp.template_part', 'GET', 1, 4],
            ['wp.template_part', 'wp.template_part', 2, 3],
        ], $this->spans());
    }

    #[Test]
    public function anEndClosesTheNearestPartWithItsFileAndDropsThePartsAbove(): void
    {
        $this->collector();

        $this->fire('wp_before_load_template', null, '/srv/themes/acme/header.php');
        // A part that never ends: its caller caught an exception.
        $this->fire('wp_before_load_template', null, '/srv/themes/acme/template-parts/broken.php');
        $this->fire('wp_after_load_template', null, '/srv/themes/acme/header.php');
        $this->fire('wp_after_load_template', null, '/srv/themes/acme/template-parts/broken.php');
        // An end no start precedes.
        $this->fire('wp_after_load_template', null, '/srv/themes/acme/footer.php');

        $this->assertSame([['wp.template_part', 'GET', 1, 3]], $this->spans());
        $this->assertSame(['code.file.path' => '/srv/themes/acme/header.php'], $this->attributes('wp.template_part'));
    }

    /** @return iterable<string, array{list<mixed>}> the arguments of a load_template() hook whose file is no string */
    public static function filesThatAreNoString(): iterable
    {
        yield 'no argument' => [[]];
        yield 'null' => [[null]];
        yield 'an int' => [[42]];
        yield 'an array' => [[['x']]];
    }

    /** @param list<mixed> $arguments */
    #[Test]
    #[DataProvider('filesThatAreNoString')]
    public function aFileThatIsNoStringGivesNoSpanAndLeavesThePairing(array $arguments): void
    {
        $limit = new SpansLimit(1);
        $this->collector($limit);

        $this->fire('wp_before_load_template', null, '/srv/themes/acme/header.php');
        $this->fire('wp_before_load_template', null, ...$arguments);
        $this->fire('wp_after_load_template', null, ...$arguments);
        $this->fire('wp_after_load_template', null, '/srv/themes/acme/header.php');

        $this->assertSame([['wp.template_part', 'GET', 1, 4]], $this->spans());
        $this->assertSame([], $limit->getDroppedCounts(), 'the part that is no string asked for no place');
    }

    /** @param list<mixed> $arguments */
    #[Test]
    #[DataProvider('filesThatAreNoString')]
    public function aStartWhoseFileIsNoStringTakesNoPlaceInTheStack(array $arguments): void
    {
        $this->collector();
        for ($index = 0; $index < 32; ++$index) {
            $this->fire('wp_before_load_template', null, '/srv/themes/acme/header.php');
        }

        $this->fire('wp_before_load_template', null, ...$arguments);
        for ($index = 0; $index < 32; ++$index) {
            $this->fire('wp_after_load_template', null, '/srv/themes/acme/header.php');
        }

        $this->assertCount(32, $this->spans(), 'an entry pushed for it would have dropped the outermost part');
    }

    #[Test]
    public function aTemplatePartStackKeepsItsThirtyTwoNewestStarts(): void
    {
        // The same file 33 times: close() finds the newest start each time, and the oldest was dropped by the cap.
        $this->collector();
        for ($index = 0; $index < 33; ++$index) {
            $this->fire('wp_before_load_template', null, '/srv/themes/acme/template-parts/comment.php');
        }
        for ($index = 0; $index < 33; ++$index) {
            $this->fire('wp_after_load_template', null, '/srv/themes/acme/template-parts/comment.php');
        }

        $spans = $this->spans();
        $this->assertCount(32, $spans);
        $this->assertSame(['wp.template_part', 'GET', 2, 65], $spans[0], 'the outermost start was dropped: its end found nothing');
        $this->assertSame(['wp.template_part', 'wp.template_part', 33, 34], $spans[31]);
    }

    #[Test]
    public function theHeadAndTheFooterNeverCountAndTheOtherUnitsConsumeTheThemeType(): void
    {
        $limit = new SpansLimit(0);
        $this->collector($limit);
        $query = new \WP_Query();
        $args = (object) ['theme_location' => 'primary', 'menu' => ''];

        $this->fire('wp_head', null);
        $this->fire('the_content', null, 'Body.');
        $this->fire('get_the_excerpt', null, '', $this->post(1));
        $this->fire('wp_before_load_template', null, '/srv/themes/acme/header.php');
        $this->fire('wp_after_load_template', null, '/srv/themes/acme/header.php');
        $this->fire('loop_start', null, $query);
        $this->fire('loop_end', null, $query);
        $this->fire('dynamic_sidebar_before', null, 'sidebar-1', true);
        $this->fire('dynamic_sidebar_after', null, 'sidebar-1', true);
        $this->fire('pre_wp_nav_menu', null, null, $args);
        $this->fire('wp_nav_menu', null, '<ul></ul>', $args);
        $this->fire('wp_footer', null);

        $this->assertSame(['wp.head', 'wp.footer'], \array_column($this->spans(), 0));
        $this->assertSame(['theme' => 6], $limit->getDroppedCounts());
    }

    #[Test]
    public function aSecondHeadAndASecondFooterAreRefusedPastTheLimit(): void
    {
        $limit = new SpansLimit(0);
        $this->collector($limit);

        $this->fire('wp_head', null);
        $this->fire('wp_footer', null);
        $this->fire('wp_head', null);
        $this->fire('wp_footer', null);

        $this->assertSame(['wp.head', 'wp.footer'], \array_column($this->spans(), 0));
        $this->assertSame(['theme' => 2], $limit->getDroppedCounts());
    }

    #[Test]
    public function aSecondHeadAndASecondFooterConsumeAPlaceInTheLimit(): void
    {
        $limit = new SpansLimit(2);
        $this->collector($limit);

        $this->fire('wp_head', null);
        $this->fire('wp_footer', null);
        $this->fire('wp_head', null);
        $this->fire('wp_footer', null);
        $this->fire('the_content', null, 'Body.');

        $this->assertSame(['wp.head', 'wp.footer', 'wp.head', 'wp.footer'], \array_column($this->spans(), 0));
        $this->assertSame(['theme' => 1], $limit->getDroppedCounts());
    }

    #[Test]
    public function aUnitShorterThanTheThemeMinimumGivesNoSpanTakesNoPlaceAndIsCounted(): void
    {
        // Room for one span, which the content at the minimum takes.
        $limit = new SpansLimit(1, ['theme' => 2_000_000]);
        $this->collector($limit);

        // 1 ms: filtered.
        $this->fire('the_content', \PHP_INT_MIN, 'Fast.');
        $this->fire('the_content', \PHP_INT_MAX, 'Fast.');
        // 2 ms: kept.
        $this->fire('the_content', \PHP_INT_MIN, 'Slow.');
        $this->clock->advance(1_000_000);
        $this->fire('the_content', \PHP_INT_MAX, 'Slow.');

        $this->assertSame([['wp.content', 'GET', 3, 5]], $this->spans());
        $this->assertSame(['theme' => 1], $limit->getDroppedCounts());
    }

    #[Test]
    public function theFirstHeadAndFooterAreKeptUnderTheMinimumAndTheLaterOnesAreNot(): void
    {
        $limit = new SpansLimit(10, ['theme' => \PHP_INT_MAX]);
        $this->collector($limit);

        $this->fire('wp_head', null);
        $this->fire('wp_footer', null);
        $this->fire('wp_head', null);
        $this->fire('wp_footer', null);

        $this->assertSame(['wp.head', 'wp.footer'], \array_column($this->spans(), 0));
        $this->assertSame(['theme' => 2], $limit->getDroppedCounts());
    }

    /** @return iterable<string, array{bool}> whether the units run inside a work span */
    public static function defaultParents(): iterable
    {
        yield 'under the root' => [false];
        yield 'under a work span' => [true];
    }

    #[Test]
    #[DataProvider('defaultParents')]
    public function theChildrenOfAFilteredUnitGoToTheNextSpanContainingThem(bool $isInWorkSpan): void
    {
        $this->collector(new SpansLimit(10, ['theme' => 5_000_000]));
        $work = $isInWorkSpan ? $this->tracer->startSpan('wp.rest.dispatch', SpanKind::Server, self::T0) : null;
        $query = new \WP_Query();

        $this->fire('loop_start', null, $query);
        $this->fire('the_content', \PHP_INT_MIN, 'Body.');
        // A detail span of another type, recorded inside the content: it waits for a span containing it.
        $this->tracer->recordSpan('SELECT wp_posts', self::T0 + 2_200_000, self::T0 + 2_800_000, SpanKind::Client);
        // 1 ms: filtered, it adopts nothing.
        $this->fire('the_content', \PHP_INT_MAX, 'Body.');
        $this->clock->advance(3_000_000);
        // 6 ms: kept.
        $this->fire('loop_end', null, $query);
        $work?->end();

        $loopParent = $isInWorkSpan ? 'wp.rest.dispatch' : 'GET';
        $this->assertSame([
            ['wp.loop', $loopParent, 1, 7],
            ['SELECT wp_posts', 'wp.loop', 2, 2],
        ], \array_values(\array_filter($this->spans(), static fn (array $span): bool => $span[0] !== 'wp.rest.dispatch')));
    }

    #[Test]
    public function theChildrenOfAFilteredUnitThatNothingContainsGoToTheWorkSpanWhenItEnds(): void
    {
        $this->collector(new SpansLimit(10, ['theme' => 5_000_000]));
        $work = $this->tracer->startSpan('wp.rest.dispatch', SpanKind::Server, self::T0);

        $this->fire('the_content', \PHP_INT_MIN, 'Body.');
        $this->tracer->recordSpan('SELECT wp_posts', self::T0 + 1_200_000, self::T0 + 1_800_000, SpanKind::Client);
        $this->fire('the_content', \PHP_INT_MAX, 'Body.');
        $this->assertSame([], $this->processor->spans, 'still waiting under the work span');
        $this->clock->advance(1_000_000);
        $work->end();

        $this->assertSame([
            ['wp.rest.dispatch', 'GET', 0, 3],
            ['SELECT wp_posts', 'wp.rest.dispatch', 1, 1],
        ], $this->spans());
    }

    #[Test]
    public function aRefusedLoopReadsNothingFromItsQuery(): void
    {
        $limit = new SpansLimit(0);
        $this->collector($limit);
        $query = new class () extends \WP_Query {
            public function is_main_query(): mixed // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WP_Query's method name.
            {
                throw new \RuntimeException('is_main_query() was read');
            }
        };

        $this->fire('loop_start', null, $query);
        $this->fire('loop_end', null, $query);

        $this->assertSame([], $this->spans());
        $this->assertSame(['theme' => 1], $limit->getDroppedCounts());
    }

    #[Test]
    public function anEndWithoutAStartIsIgnored(): void
    {
        $limit = new SpansLimit(2);
        $this->collector($limit);

        foreach (['wp_head', 'wp_footer', 'the_content', 'get_the_excerpt'] as $hook) {
            // A whole firing arms the end; the second end finds no start.
            $this->fire($hook, null, '');
            $this->fire($hook, \PHP_INT_MAX, '');
        }

        $this->assertSame(['wp.head', 'wp.footer', 'wp.content', 'wp.excerpt'], \array_column($this->spans(), 0));
        $this->assertSame([], $limit->getDroppedCounts(), 'an end without a start consumes nothing');
    }

    #[Test]
    public function anEndedTracerRecordsNothingAndConsumesNothing(): void
    {
        $limit = new SpansLimit(0);
        $this->collector($limit);
        $this->tracer->end();

        $this->fire('wp_head', null);
        $this->fire('the_content', null, 'Body.');

        $this->assertSame([], $this->spans());
        $this->assertSame([], $limit->getDroppedCounts());
    }

    #[Test]
    public function aStackKeepsItsThirtyTwoNewestStarts(): void
    {
        // Orphan starts (an exit, a caught exception) must not pile up over a long WP-CLI run.
        $this->collector();
        for ($index = 0; $index < 33; ++$index) {
            $this->fire('the_content', \PHP_INT_MIN, 'Body.');
        }
        for ($index = 0; $index < 33; ++$index) {
            $this->fire('the_content', \PHP_INT_MAX, 'Body.');
        }

        $spans = $this->spans();
        $this->assertCount(32, $spans);
        $this->assertSame(['wp.content', 'GET', 2, 65], $spans[0], 'the outermost start was dropped: its end found nothing');
    }

    #[Test]
    public function aLoopIsTimedWithItsQueryReadAtTheEnd(): void
    {
        $this->collector();
        $query = new \WP_Query();

        $this->fire('loop_start', null, $query);
        $query->post_count = 3;
        $this->fire('loop_end', null, $query);

        $this->assertSame([['wp.loop', 'GET', 1, 2]], $this->spans());
        $this->assertSame(['wp.query.main' => false, 'wp.query.post_count' => 3], $this->attributes('wp.loop'));
    }

    #[Test]
    public function theMainQueryLoopSaysSo(): void
    {
        $this->collector();
        $query = new \WP_Query();
        // Under the Mantle bootstrap this is WordPress's main query: put back below.
        $hadMain = \array_key_exists('wp_the_query', $GLOBALS);
        $main = $GLOBALS['wp_the_query'] ?? null;
        $GLOBALS['wp_the_query'] = $query;
        try {
            $this->fire('loop_start', null, $query);
            $this->fire('loop_end', null, $query);
        } finally {
            unset($GLOBALS['wp_the_query']);
            if ($hadMain) {
                $GLOBALS['wp_the_query'] = $main;
            }
        }

        $this->assertSame(['wp.query.main' => true, 'wp.query.post_count' => 0], $this->attributes('wp.loop'));
    }

    #[Test]
    public function loopsOfDifferentQueriesNeverMix(): void
    {
        $this->collector();
        $first = new \WP_Query();
        $second = new \WP_Query();

        $this->fire('loop_start', null, $first);
        $this->fire('loop_start', null, $second);
        $this->fire('loop_end', null, $first);
        $this->fire('loop_end', null, $second);
        // A query whose loop never started, and an argument that is no query.
        $this->fire('loop_end', null, new \WP_Query());
        $this->fire('loop_end', null, 'not a query');

        $this->assertSame([['wp.loop', 'GET', 1, 3], ['wp.loop', 'GET', 2, 4]], $this->spans());
    }

    #[Test]
    public function aSecondLoopOverTheSameQueryGivesASecondSpan(): void
    {
        // rewind_posts(), or a theme going through the main query twice.
        $this->collector();
        $query = new \WP_Query();

        $this->fire('loop_start', null, $query);
        $this->fire('loop_end', null, $query);
        $this->fire('loop_start', null, $query);
        $this->fire('loop_end', null, $query);

        $this->assertSame([['wp.loop', 'GET', 1, 2], ['wp.loop', 'GET', 3, 4]], $this->spans());
    }

    #[Test]
    public function aLoopLeftWithBreakGivesNoSpanAndTheNextOneIsTimed(): void
    {
        $this->collector();
        $query = new \WP_Query();

        // loop_end fires only when the loop consumes its last post: a break leaves the start open.
        $this->fire('loop_start', null, $query);
        $this->fire('loop_start', null, $query);
        $this->fire('loop_end', null, $query);

        $this->assertSame([['wp.loop', 'GET', 2, 3]], $this->spans());
    }

    #[Test]
    public function aQueryKeepsTheThirtyTwoNewestStartsOfItsLoops(): void
    {
        $this->collector();
        $query = new \WP_Query();
        for ($index = 0; $index < 33; ++$index) {
            $this->fire('loop_start', null, $query);
        }
        for ($index = 0; $index < 33; ++$index) {
            $this->fire('loop_end', null, $query);
        }

        $spans = $this->spans();
        $this->assertCount(32, $spans);
        $this->assertSame(['wp.loop', 'GET', 2, 65], $spans[0]);
    }

    #[Test]
    public function aLoopRenderedInsideTheContentOfAnExcerptGivesItsContentsTheirOwnPost(): void
    {
        $this->collector();
        $query = new \WP_Query();

        $this->fire('get_the_excerpt', \PHP_INT_MIN, '', $this->post(12));
        $this->fire('the_content', \PHP_INT_MIN, 'Body with a loop.');
        $this->fire('loop_start', null, $query);
        // the_post() makes the looped post the current one.
        $this->currentPost = $this->post(99);
        $this->fire('the_content', \PHP_INT_MIN, 'Looped post.');
        $this->fire('the_content', \PHP_INT_MAX, 'Looped post.');
        $this->fire('loop_end', null, $query);
        $this->fire('the_content', \PHP_INT_MAX, 'Body with a loop.');
        $this->fire('get_the_excerpt', \PHP_INT_MAX, '', $this->post(12));

        $this->assertSame([
            ['wp.excerpt', 'GET', 1, 8],
            ['wp.content', 'wp.excerpt', 2, 7],
            ['wp.loop', 'wp.content', 3, 6],
            ['wp.content', 'wp.loop', 4, 5],
        ], $this->spans());
        $this->assertSame([99, 12], $this->postIds('wp.content'), 'the looped content, dispatched first, is post 99');
    }

    /** @return iterable<string, array{int|string, string}> the index dynamic_sidebar() passes, and wp.sidebar.id */
    public static function sidebarIndexes(): iterable
    {
        yield 'the id dynamic_sidebar() resolved' => ['sidebar-1', 'sidebar-1'];
        yield 'a number a plugin passed' => [2, '2'];
    }

    #[Test]
    #[DataProvider('sidebarIndexes')]
    public function aWidgetAreaWithWidgetsIsTimedWithItsId(int|string $index, string $id): void
    {
        $this->collector();

        $this->fire('dynamic_sidebar_before', null, $index, true);
        $this->fire('dynamic_sidebar_after', null, $index, true);

        $this->assertSame([['wp.sidebar', 'GET', 1, 2]], $this->spans());
        $this->assertSame(['wp.sidebar.id' => $id], $this->attributes('wp.sidebar'));
    }

    #[Test]
    public function widgetAreasPairByIndex(): void
    {
        $this->collector();

        $this->fire('dynamic_sidebar_before', null, 'sidebar-1', true);
        $this->fire('dynamic_sidebar_before', null, 'sidebar-2', true);
        $this->fire('dynamic_sidebar_after', null, 'sidebar-1', true);
        $this->fire('dynamic_sidebar_after', null, 'sidebar-2', true);

        $this->assertSame([['wp.sidebar', 'GET', 1, 3], ['wp.sidebar', 'GET', 2, 4]], $this->spans());
    }

    #[Test]
    public function aWidgetAreaRenderedInsideItselfClosesInnermostFirst(): void
    {
        // A widget that renders its own area again.
        $this->collector();

        $this->fire('dynamic_sidebar_before', null, 'sidebar-1', true);
        $this->fire('dynamic_sidebar_before', null, 'sidebar-1', true);
        $this->fire('dynamic_sidebar_after', null, 'sidebar-1', true);
        $this->fire('dynamic_sidebar_after', null, 'sidebar-1', true);

        $this->assertSame([['wp.sidebar', 'GET', 1, 4], ['wp.sidebar', 'wp.sidebar', 2, 3]], $this->spans());
    }

    #[Test]
    public function aWidgetAreaKeepsItsThirtyTwoNewestStarts(): void
    {
        $this->collector();
        for ($index = 0; $index < 33; ++$index) {
            $this->fire('dynamic_sidebar_before', null, 'sidebar-1', true);
        }
        for ($index = 0; $index < 33; ++$index) {
            $this->fire('dynamic_sidebar_after', null, 'sidebar-1', true);
        }

        $spans = $this->spans();
        $this->assertCount(32, $spans);
        $this->assertSame(['wp.sidebar', 'GET', 2, 65], $spans[0]);
    }

    #[Test]
    public function anIndexThatIsNeitherAStringNorAnIntIsIgnored(): void
    {
        // As an array key, the float 1.5 would become 1 and pair with the area of index 1.
        $this->collector();

        $this->fire('dynamic_sidebar_before', null, 1.5, true);
        $this->fire('dynamic_sidebar_after', null, 1, true);
        $this->fire('dynamic_sidebar_before', null, 1, true);
        $this->fire('dynamic_sidebar_after', null, 1.5, true);
        $this->fire('dynamic_sidebar_after', null, 1, true);

        $this->assertSame([['wp.sidebar', 'GET', 3, 5]], $this->spans());
        $this->assertSame(['wp.sidebar.id' => '1'], $this->attributes('wp.sidebar'));
    }

    #[Test]
    public function aWidgetAreaWithoutWidgetsGivesNoSpanAndConsumesNothing(): void
    {
        $limit = new SpansLimit(0);
        $this->collector($limit);

        $this->fire('dynamic_sidebar_before', null, 'sidebar-1', false);
        $this->fire('dynamic_sidebar_after', null, 'sidebar-1', false);
        // A plugin firing the actions with the index alone.
        $this->fire('dynamic_sidebar_before', null, 'sidebar-1');
        $this->fire('dynamic_sidebar_after', null, 'sidebar-1');

        $this->assertSame([], $this->spans());
        $this->assertSame([], $limit->getDroppedCounts());
    }

    #[Test]
    public function anEmptyRenderingInsideAnOpenAreaWithTheSameIndexLeavesItOpen(): void
    {
        // A sidebars_widgets filter may empty the area for a rendering nested in it.
        $this->collector();

        $this->fire('dynamic_sidebar_before', null, 'sidebar-1', true);
        $this->fire('dynamic_sidebar_before', null, 'sidebar-1', false);
        $this->fire('dynamic_sidebar_after', null, 'sidebar-1', false);
        $this->fire('dynamic_sidebar_after', null, 'sidebar-1', true);

        $this->assertSame([['wp.sidebar', 'GET', 1, 4]], $this->spans());
    }

    #[Test]
    public function anEndThatDoesNotSayTheAreaHasWidgetsClosesNothing(): void
    {
        // A plugin firing the end with the index alone, or with a truthy value that is not true.
        $this->collector();

        $this->fire('dynamic_sidebar_before', null, 'sidebar-1', true);
        $this->fire('dynamic_sidebar_after', null, 'sidebar-1');
        $this->fire('dynamic_sidebar_after', null, 'sidebar-1', 1);
        $this->fire('dynamic_sidebar_after', null, 'sidebar-1', true);

        $this->assertSame([['wp.sidebar', 'GET', 1, 4]], $this->spans());
    }

    /** @return iterable<string, array{mixed, array<string, int>}> a post_count a plugin may leave, and the attribute it gives */
    public static function postCounts(): iterable
    {
        yield 'an int' => [3, ['wp.query.post_count' => 3]];
        yield 'a string of digits' => ['3', ['wp.query.post_count' => 3]];
        yield 'null' => [null, []];
        yield 'a decimal string' => ['3.5', []];
        yield 'a padded string' => [' 3', []];
        yield 'a negative string' => ['-3', []];
        yield 'a float' => [3.0, []];
        yield 'an array' => [[3], []];
    }

    /** @param array<string, int> $expected */
    #[Test]
    #[DataProvider('postCounts')]
    public function aPostCountThatIsNeitherAnIntNorDigitsGivesNoAttribute(mixed $count, array $expected): void
    {
        $this->collector();
        $query = new \WP_Query();

        $this->fire('loop_start', null, $query);
        $query->post_count = $count;
        $this->fire('loop_end', null, $query);

        $this->assertSame(['wp.query.main' => false, ...$expected], $this->attributes('wp.loop'));
    }

    #[Test]
    public function aMainQueryAnswerThatIsNoBoolGivesNoAttribute(): void
    {
        $this->collector();
        $query = new class () extends \WP_Query {
            public function is_main_query(): mixed // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WP_Query's method name.
            {
                return 1;
            }
        };

        $this->fire('loop_start', null, $query);
        $this->fire('loop_end', null, $query);

        $this->assertSame(['wp.query.post_count' => 0], $this->attributes('wp.loop'));
    }

    #[Test]
    public function aLoopWhoseQueryFailsToAnswerIsStillRecorded(): void
    {
        $limit = new SpansLimit(1);
        $this->collector($limit);
        $query = new class () extends \WP_Query {
            public function is_main_query(): mixed // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WP_Query's method name.
            {
                throw new \RuntimeException('is_main_query() failed');
            }
        };

        $this->fire('loop_start', null, $query);
        try {
            $this->fire('loop_end', null, $query);
            $this->fail('the query failed');
        } catch (\RuntimeException $exception) {
            // Rescue contains it in production.
            $this->assertSame('is_main_query() failed', $exception->getMessage());
        }

        $this->assertSame([['wp.loop', 'GET', 1, 2]], $this->spans());
        $this->assertSame([], $this->attributes('wp.loop'));
        $this->assertSame([], $limit->getDroppedCounts());
    }

    #[Test]
    public function aKeyWhoseLastStartWasClosedLeavesNoEmptyList(): void
    {
        // No observable effect but memory: a long WP-CLI run renders many queries and areas.
        $collector = new ThemeCollector($this->hooks, $this->clock, new SpansLimit(), new BacktraceFactory());
        $collector->register($this->tracer);
        $query = new \WP_Query();

        $this->fire('loop_start', null, $query);
        $this->fire('loop_end', null, $query);
        $this->fire('dynamic_sidebar_before', null, 'sidebar-1', true);
        $this->fire('dynamic_sidebar_after', null, 'sidebar-1', true);
        // Ends no start precedes write nothing either.
        $this->fire('loop_end', null, new \WP_Query());
        $this->fire('dynamic_sidebar_after', null, 'sidebar-2', true);

        $loops = (new \ReflectionProperty(ThemeCollector::class, 'loops'))->getValue($collector);
        $this->assertInstanceOf(\WeakMap::class, $loops);
        $this->assertCount(0, $loops);
        $this->assertSame([], (new \ReflectionProperty(ThemeCollector::class, 'sidebars'))->getValue($collector));
    }

    /** @return iterable<string, array{mixed, array<string, int|string>}> what $args->menu holds at the end, and the attributes */
    public static function menuArguments(): iterable
    {
        yield 'an id' => [5, ['wp.menu.location' => 'primary', 'wp.menu.id' => 5]];
        yield 'a string of digits' => ['5', ['wp.menu.location' => 'primary', 'wp.menu.id' => 5]];
        yield 'a slug' => ['main-menu', ['wp.menu.location' => 'primary']];
        yield 'a name' => ['Main Menu', ['wp.menu.location' => 'primary']];
        // ctype_digit(): digits only, as a term id is written; is_numeric() would accept these.
        yield 'a number in exponent form' => ['1e3', ['wp.menu.location' => 'primary']];
        yield 'a decimal' => ['5.5', ['wp.menu.location' => 'primary']];
        yield 'a padded number' => [' 5', ['wp.menu.location' => 'primary']];
        // What a plugin may leave in the untyped arguments.
        yield 'nothing' => [null, ['wp.menu.location' => 'primary']];
        yield 'a float' => [5.0, ['wp.menu.location' => 'primary']];
        yield 'an array' => [[5], ['wp.menu.location' => 'primary']];
        yield 'false' => [false, ['wp.menu.location' => 'primary']];
    }

    /** @param array<string, int|string> $attributes */
    #[Test]
    #[DataProvider('menuArguments')]
    public function aMenuIsTimedWithItsLocationAndTheIdItWasGiven(mixed $menu, array $attributes): void
    {
        $this->collector();
        $args = (object) ['theme_location' => 'primary', 'menu' => $menu];

        $this->fire('pre_wp_nav_menu', null, null, $args);
        $this->fire('wp_nav_menu', null, '<ul></ul>', $args);

        $this->assertSame([['wp.menu', 'GET', 1, 2]], $this->spans());
        $this->assertSame($attributes, $this->attributes('wp.menu'));
    }

    #[Test]
    public function aMenuWordPressResolvedCarriesTheIdOfItsTerm(): void
    {
        $this->collector();
        $args = (object) ['theme_location' => '', 'menu' => ''];

        $this->fire('pre_wp_nav_menu', null, null, $args);
        // No menu given: wp_nav_menu() puts the menu it found in the arguments before its end filter.
        $args->menu = new \WP_Term((object) ['term_id' => 9]);
        $this->fire('wp_nav_menu', null, '<ul></ul>', $args);

        $this->assertSame(['wp.menu.id' => 9], $this->attributes('wp.menu'));
    }

    /** @return iterable<string, array{mixed, array<string, int>}> a term_id a term built by hand may carry, and the attribute it gives */
    public static function termIds(): iterable
    {
        yield 'a string of digits' => ['9', ['wp.menu.id' => 9]];
        yield 'null' => [null, []];
        yield 'a decimal string' => ['9.5', []];
        yield 'a float' => [9.0, []];
    }

    /** @param array<string, int> $attributes */
    #[Test]
    #[DataProvider('termIds')]
    public function aTermIdThatIsNeitherAnIntNorDigitsGivesNoId(mixed $id, array $attributes): void
    {
        $this->collector();
        $args = (object) ['menu' => new \WP_Term((object) ['term_id' => $id])];

        $this->fire('pre_wp_nav_menu', null, null, $args);
        $this->fire('wp_nav_menu', null, '<ul></ul>', $args);

        $this->assertSame($attributes, $this->attributes('wp.menu'));
    }

    /** @return iterable<string, array{array<string, mixed>}> arguments a plugin may leave: missing or of another type */
    public static function menuArgumentsWithoutAttributes(): iterable
    {
        yield 'no property' => [[]];
        yield 'an empty location' => [['theme_location' => '']];
        yield 'a location that is no string' => [['theme_location' => 1, 'menu' => 'main-menu']];
        yield 'an array location' => [['theme_location' => ['primary']]];
    }

    /** @param array<string, mixed> $properties */
    #[Test]
    #[DataProvider('menuArgumentsWithoutAttributes')]
    public function menuArgumentsThatSayNothingUsableGiveASpanWithoutAttributes(array $properties): void
    {
        $this->collector();
        $args = (object) $properties;

        $this->fire('pre_wp_nav_menu', null, null, $args);
        $this->fire('wp_nav_menu', null, '<ul></ul>', $args);

        $this->assertSame([['wp.menu', 'GET', 1, 2]], $this->spans());
        $this->assertSame([], $this->attributes('wp.menu'));
    }

    #[Test]
    public function menusPairByTheirArgumentsObject(): void
    {
        // A walker calling wp_nav_menu() while the outer menu renders: each call casts its own arguments object.
        $this->collector();
        $outer = (object) ['theme_location' => 'primary', 'menu' => 5];
        $inner = (object) ['theme_location' => 'footer', 'menu' => 6];

        $this->fire('pre_wp_nav_menu', null, null, $outer);
        $this->fire('pre_wp_nav_menu', null, null, $inner);
        $this->fire('wp_nav_menu', null, '<ul></ul>', $inner);
        $this->fire('wp_nav_menu', null, '<ul></ul>', $outer);

        $this->assertSame([['wp.menu', 'GET', 1, 4], ['wp.menu', 'wp.menu', 2, 3]], $this->spans());
    }

    #[Test]
    public function aMenuThatLeftEarlyCannotTruncateTheOuterOne(): void
    {
        $this->collector();
        $outer = (object) ['theme_location' => 'primary', 'menu' => 5];
        $inner = (object) ['theme_location' => 'footer', 'menu' => 6];

        $this->fire('pre_wp_nav_menu', null, null, $outer);
        // Drawn by its fallback: wp_nav_menu() returns before its end filter.
        $this->fire('pre_wp_nav_menu', null, null, $inner);
        $this->fire('wp_nav_menu', null, '<ul></ul>', $outer);
        $this->fire('wp_nav_menu', null, '<ul></ul>', $inner);
        // An equal arguments object is not the same call, and an array or another object is no arguments object.
        $this->fire('wp_nav_menu', null, '<ul></ul>', (object) ['theme_location' => 'primary', 'menu' => 5]);
        $this->fire('pre_wp_nav_menu', null, null, ['theme_location' => 'primary']);
        $this->fire('wp_nav_menu', null, '<ul></ul>', ['theme_location' => 'primary']);
        $other = new \ArrayObject(['theme_location' => 'primary']);
        $this->fire('pre_wp_nav_menu', null, null, $other);
        $this->fire('wp_nav_menu', null, '<ul></ul>', $other);
        // A plugin applying the filters with the value alone.
        $this->fire('pre_wp_nav_menu', null, null);
        $this->fire('wp_nav_menu', null, '<ul></ul>');

        $this->assertSame([['wp.menu', 'GET', 1, 3]], $this->spans());
        $this->assertSame(['wp.menu.location' => 'primary', 'wp.menu.id' => 5], $this->attributes('wp.menu'));
    }

    #[Test]
    public function aMenuStackKeepsItsThirtyTwoNewestStarts(): void
    {
        // Menus drawn by their fallback never end: a long WP-CLI run must not pile them up.
        $this->collector();
        $args = [];
        for ($index = 0; $index < 33; ++$index) {
            $args[] = (object) ['menu' => $index];
            $this->fire('pre_wp_nav_menu', null, null, $args[$index]);
        }
        foreach (\array_reverse($args) as $arguments) {
            $this->fire('wp_nav_menu', null, '<ul></ul>', $arguments);
        }

        $spans = $this->spans();
        $this->assertCount(32, $spans);
        $this->assertSame(['wp.menu', 'GET', 2, 65], $spans[0], 'the outermost start was dropped: its end found nothing');
    }
}
