<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\BlockCollector;
use n5s\WpObservability\Collector\OverviewCollector;
use n5s\WpObservability\Tests\Fixtures\Blocks\AbstractBlock;
use n5s\WpObservability\Tests\Fixtures\Blocks\InvokableBlock;
use n5s\WpObservability\Tests\Fixtures\Blocks\ProxyBlock;
use n5s\WpObservability\Tests\Fixtures\Blocks\RenderTrait;
use n5s\WpObservability\Tests\Fixtures\Blocks\StaticBlock;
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

use function n5s\WpObservability\Tests\Fixtures\Blocks\create_render_closure;

/**
 * Every event is fired a millisecond after the previous one: bounds are inclusive, so two zero-length blocks at one
 * instant would adopt each other. A render is its start (interactivity_process_directives) and its end (render_block
 * with the instance), as WP_Block::render() fires them.
 */
final class BlockCollectorTest extends TestCase
{
    private const int T0 = 10_000_000_000;

    private const string FIXTURES = __DIR__ . '/../../fixtures/blocks';

    private RecordingHooks $hooks;

    private TestClock $clock;

    private RecordingProcessor $processor;

    private Tracer $tracer;

    private ?BlockCollector $collector = null;

    /** A temporary directory, removed by tearDown(). */
    private ?string $dir = null;

    /** WordPress's map of symlinked plugins as it was, set or not, put back by tearDown(). */
    private mixed $pluginPaths = null;

    private bool $hasPluginPaths = false;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../Support/stubs/wordpress.php';
        require_once self::FIXTURES . '/render-callbacks.php';
    }

    protected function setUp(): void
    {
        $this->hooks = new RecordingHooks();
        $this->clock = new TestClock(self::T0);
        $this->processor = new RecordingProcessor();
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET', SpanKind::Server, 9_000_000_000);
        $this->hasPluginPaths = \array_key_exists('wp_plugin_paths', $GLOBALS);
        $this->pluginPaths = $GLOBALS['wp_plugin_paths'] ?? null;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wp_plugin_paths']);
        if ($this->hasPluginPaths) {
            $GLOBALS['wp_plugin_paths'] = $this->pluginPaths;
        }
        if ($this->dir === null) {
            return;
        }
        foreach (\glob($this->dir . '/*') ?: [] as $file) {
            \unlink($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a test's temporary directory, not a WordPress file.
        }
        \rmdir($this->dir); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- a test's temporary directory, not a WordPress file.
    }

    private function collector(?SpansLimit $limit = null): void
    {
        $this->collector = new BlockCollector($this->hooks, $this->clock, $limit ?? new SpansLimit(), new BacktraceFactory());
        $this->collector->register($this->tracer);
    }

    /** A type class that says it is dynamic whatever its callback, so a callback WordPress would refuse reaches the end. */
    private static function dynamicType(string $name, mixed $callback): \WP_Block_Type
    {
        return new class ($name, ['render_callback' => $callback]) extends \WP_Block_Type {
            public function is_dynamic(): bool // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WP_Block_Type's method name.
            {
                return true;
            }
        };
    }

    /** A parsed block whose reads throw, as a plugin's object might; Rescue contains the failure in production. */
    private static function throwingParsedBlock(): \ArrayAccess
    {
        return new class implements \ArrayAccess {
            public function offsetExists(mixed $offset): bool
            {
                return true;
            }

            public function offsetGet(mixed $offset): mixed
            {
                throw new \RuntimeException('The parsed block failed.');
            }

            public function offsetSet(mixed $offset, mixed $value): void
            {
            }

            public function offsetUnset(mixed $offset): void
            {
            }
        };
    }

    /**
     * A block instance as WP_Block holds it, built without its constructor, which would look the type up in the
     * registry: its name, its type (null for an unregistered name) and its parsed block.
     *
     * @param array<string, mixed> $attrs
     */
    private static function block(mixed $name, mixed $callback = null, array $attrs = [], bool $isRegistered = true): \WP_Block
    {
        $block = (new \ReflectionClass(\WP_Block::class))->newInstanceWithoutConstructor();
        $block->name = $name;
        $block->block_type = $isRegistered && \is_string($name) ? new \WP_Block_Type($name, ['render_callback' => $callback]) : null;
        $block->parsed_block = ['blockName' => $name, 'attrs' => $attrs, 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => []];

        return $block;
    }

    /** WooCommerce's shape: the render callback is a method AbstractBlock declares, the object's class is declared here. */
    private static function childBlock(): AbstractBlock
    {
        return new class extends AbstractBlock {
        };
    }

    /** A dynamic block whose callback is a function name. */
    private static function dynamic(string $name): \WP_Block
    {
        return self::block($name, 'n5s\WpObservability\Tests\Fixtures\Blocks\render');
    }

    /** The start of a render, a millisecond after the previous event. */
    private function start(mixed $enabled = true): void
    {
        $this->clock->advance(1_000_000);
        $this->hooks->fire('interactivity_process_directives', null, $enabled);
    }

    /** The end of a render, a millisecond after the previous event: render_block with the content, the parsed block and the instance. */
    private function end(\WP_Block $block): void
    {
        $this->clock->advance(1_000_000);
        $this->hooks->fire('render_block', null, '<div></div>', $block->parsed_block, $block);
    }

    /** A whole render of a block without inner blocks. */
    private function render(\WP_Block $block): void
    {
        $this->start();
        $this->end($block);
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

    /** @return list<array<string, mixed>> the attributes of each span but the root, once the tracer has ended, in dispatch order */
    private function attributes(): array
    {
        $this->tracer->end();
        $spans = \array_filter($this->processor->spans, static fn (SpanData $span): bool => $span->parentSpanId instanceof SpanId);

        return \array_values(\array_map(static fn (SpanData $span): array => $span->attributes->toArray(), $spans));
    }

    /** A file as code.file.path shows it outside every component: resolved, forward slashes. */
    private static function path(string $file): string
    {
        return \str_replace('\\', '/', (string) \realpath($file));
    }

    #[Test]
    public function itStartsFirstOnTheEntryFilterAndEndsLastOnRenderBlock(): void
    {
        $this->collector();
        // Before the first render, the arming of the end at PHP_INT_MIN.
        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('render_block'));
        $this->assertSame([1], $this->hooks->acceptedArgs('render_block'));

        $this->render(self::dynamic('acme/latest'));

        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('interactivity_process_directives'));
        $this->assertSame([1], $this->hooks->acceptedArgs('interactivity_process_directives'));
        // The end the arming added at PHP_INT_MAX, which reads the instance; the arming left once it had armed.
        $this->assertSame([\PHP_INT_MAX], $this->hooks->priorities('render_block'));
        $this->assertSame([3], $this->hooks->acceptedArgs('render_block'));
    }

    #[Test]
    public function aDynamicBlockIsNamedAfterItsTypeAndCoversTheRenderBlockCallbacks(): void
    {
        $this->collector();
        // A plugin's render_block callback at PHP_INT_MAX, added before the first firing: the end runs after it.
        $this->hooks->addFilterSideEffect('render_block', function (): void {
            $this->clock->advance(4_000_000);
        }, \PHP_INT_MAX);

        $this->render(self::dynamic('acme/latest'));

        $this->assertSame([['acme/latest', 'GET', 1, 6]], $this->spans());
        $this->assertSame([['wp.block.name' => 'acme/latest', 'code.file.path' => self::path(self::FIXTURES . '/render-callbacks.php')]], $this->attributes());
        $this->assertSame(SpanKind::Internal, $this->processor->get('acme/latest')?->kind);
    }

    #[Test]
    public function blocksNestAsTheyRenderAndAStaticBlockLeavesItsChildrenToTheBlockAroundIt(): void
    {
        $limit = new SpansLimit(2);
        $this->collector($limit);

        $this->start();
        $this->start();
        $this->render(self::dynamic('acme/inner'));
        $this->end(self::block('core/group'));
        $this->end(self::dynamic('acme/outer'));

        $this->assertSame([
            ['acme/outer', 'GET', 1, 6],
            ['acme/inner', 'acme/outer', 3, 4],
        ], $this->spans());
        $this->assertSame([], $limit->getDroppedCounts(), 'the static block asked for no place');
    }

    /** @return iterable<string, array{mixed}> */
    public static function filteredValues(): iterable
    {
        yield 'false: a plugin turning the directives off' => [false];
        yield 'a value that is no bool' => ['no'];
    }

    #[Test]
    #[DataProvider('filteredValues')]
    public function theStartIsPushedWhateverTheFilteredValue(mixed $enabled): void
    {
        $this->collector();

        $this->start();
        $this->start($enabled);
        $this->end(self::dynamic('acme/inner'));
        $this->end(self::dynamic('acme/outer'));

        $this->assertSame([
            ['acme/outer', 'GET', 1, 4],
            ['acme/inner', 'acme/outer', 2, 3],
        ], $this->spans());
    }

    /** @return iterable<string, array{list<mixed>}> the arguments of a render_block a plugin applies by hand without an instance */
    public static function endsWithoutAnInstance(): iterable
    {
        yield 'two arguments' => [['<p></p>', ['blockName' => 'acme/inner']]];
        yield 'null' => [['<p></p>', [], null]];
        yield 'an array' => [['<p></p>', [], ['blockName' => 'acme/inner']]];
        yield 'another object' => [['<p></p>', [], new \stdClass()]];
    }

    /** @param list<mixed> $arguments */
    #[Test]
    #[DataProvider('endsWithoutAnInstance')]
    public function anEndWithoutABlockInstancePopsNothing(array $arguments): void
    {
        $this->collector();

        $this->start();
        $this->clock->advance(1_000_000);
        $this->hooks->fire('render_block', null, ...$arguments);
        $this->end(self::dynamic('acme/outer'));

        $this->assertSame([['acme/outer', 'GET', 1, 3]], $this->spans());
    }

    #[Test]
    public function anEndOnAnEmptyStackRecordsNothingAndConsumesNothing(): void
    {
        $limit = new SpansLimit(0);
        $this->collector($limit);

        $this->end(self::dynamic('acme/latest'));

        $this->assertSame([], $this->spans());
        $this->assertSame([], $limit->getDroppedCounts());
    }

    /**
     * Built in the test: data providers run before setUpBeforeClass() declares the stubs.
     *
     * @return iterable<string, array{?string, ?string, bool}> the name, the render callback and whether the type is registered
     */
    public static function blocksThatAreNotDynamic(): iterable
    {
        yield 'a static block' => ['core/paragraph', null, true];
        yield 'a callback that is not callable' => ['acme/broken', 'n5s\WpObservability\Tests\Fixtures\Blocks\missing', true];
        yield 'an unregistered name: core/null, the inner instances of a query loop' => ['core/null', null, false];
        yield 'freeform: no name' => [null, null, false];
        yield 'an empty name' => ['', 'n5s\WpObservability\Tests\Fixtures\Blocks\render', true];
    }

    #[Test]
    #[DataProvider('blocksThatAreNotDynamic')]
    public function aBlockThatIsNotDynamicGivesNoSpanConsumesNothingAndKeepsThePairing(?string $name, ?string $callback, bool $isRegistered): void
    {
        $limit = new SpansLimit(1);
        $this->collector($limit);

        $this->start();
        $this->render(self::block($name, $callback, isRegistered: $isRegistered));
        $this->end(self::dynamic('acme/outer'));

        $this->assertSame([['acme/outer', 'GET', 1, 4]], $this->spans());
        $this->assertSame([], $limit->getDroppedCounts());
    }

    #[Test]
    public function theSpanIsNamedAfterTheTypeWhateverTheInstanceSays(): void
    {
        $this->collector();
        $renamed = self::dynamic('acme/latest');
        // A plugin may leave anything in the untyped property: the registry's name is the type's.
        $renamed->name = 'acme/other';
        $unnamed = self::dynamic('acme/latest');
        $unnamed->name = 42;

        $this->render($renamed);
        $this->render($unnamed);

        $this->assertSame([['acme/latest', 'GET', 1, 2], ['acme/latest', 'GET', 3, 4]], $this->spans());
    }

    #[Test]
    public function aTypeWhoseNameIsNoStringGivesNoSpan(): void
    {
        $limit = new SpansLimit(0);
        $this->collector($limit);
        $block = self::dynamic('acme/latest');
        $this->assertInstanceOf(\WP_Block_Type::class, $block->block_type);
        $block->block_type->name = 42;

        $this->render($block);

        $this->assertSame([], $this->spans());
        $this->assertSame([], $limit->getDroppedCounts(), 'it asked for no place');
    }

    #[Test]
    public function theStackKeepsItsSixtyFourNewestStarts(): void
    {
        // Orphan starts (a caught exception, the filter applied by hand) must not pile up over a long WP-CLI run.
        $this->collector();
        for ($index = 0; $index < 65; ++$index) {
            $this->start();
        }
        for ($index = 0; $index < 65; ++$index) {
            $this->end(self::dynamic('acme/nested'));
        }

        $spans = $this->spans();
        $this->assertCount(64, $spans);
        $this->assertSame(['acme/nested', 'GET', 2, 129], $spans[0], 'the outermost start was dropped: its end found nothing');
        $this->assertSame(['acme/nested', 'acme/nested', 65, 66], $spans[63]);
    }

    #[Test]
    public function aBlockShorterThanTheBlockMinimumGivesNoSpanTakesNoPlaceAndIsCounted(): void
    {
        // Room for two spans, which the blocks at and above the minimum take.
        $limit = new SpansLimit(2, ['block' => 2_000_000]);
        $this->collector($limit);

        // 1 ms: filtered.
        $this->render(self::dynamic('acme/fast'));
        // 2 ms: kept.
        $this->start();
        $this->clock->advance(1_000_000);
        $this->end(self::dynamic('acme/at'));
        // 3 ms: kept.
        $this->start();
        $this->clock->advance(2_000_000);
        $this->end(self::dynamic('acme/slow'));

        $this->assertSame([['acme/at', 'GET', 3, 5], ['acme/slow', 'GET', 6, 9]], $this->spans());
        $this->assertSame(['block' => 1], $limit->getDroppedCounts());
    }

    #[Test]
    public function pastTheLimitABlockIsRefusedAndTheRootCountsIt(): void
    {
        $limit = new SpansLimit(1);
        $this->collector($limit);
        (new OverviewCollector($this->hooks, $limit))->register($this->tracer);

        $this->render(self::dynamic('acme/first'));
        $this->render(self::dynamic('acme/second'));
        $this->render(self::dynamic('acme/third'));
        $this->hooks->fire('shutdown', null);

        $this->assertSame(2, $this->tracer->getRootSpan()->getAttributes()->get('wp.block.dropped_spans_count'));
        $this->assertSame([['acme/first', 'GET', 1, 2]], $this->spans());
    }

    #[Test]
    public function theChildrenOfAFilteredBlockGoToTheNextSpanContainingThem(): void
    {
        $this->collector(new SpansLimit(10, ['block' => 3_000_000]));

        $this->start();
        $this->start();
        // A detail span of another type, recorded inside the inner block: it waits for a span containing it.
        $this->tracer->recordSpan('SELECT wp_posts', self::T0 + 2_200_000, self::T0 + 2_800_000, SpanKind::Client);
        // 1 ms: filtered, it adopts nothing.
        $this->end(self::dynamic('acme/inner'));
        // 3 ms: kept.
        $this->end(self::dynamic('acme/outer'));

        $this->assertSame([
            ['acme/outer', 'GET', 1, 4],
            ['SELECT wp_posts', 'acme/outer', 2, 2],
        ], $this->spans());
    }

    #[Test]
    public function anEndedTracerRecordsNothingAndConsumesNothing(): void
    {
        $limit = new SpansLimit(0);
        $this->collector($limit);
        $this->tracer->end();

        $this->render(self::dynamic('acme/latest'));

        $this->assertSame([], $this->spans());
        $this->assertSame([], $limit->getDroppedCounts());
    }

    #[Test]
    public function aTemplatePartCarriesItsSlug(): void
    {
        $this->collector();

        $this->render(self::block('core/template-part', 'n5s\WpObservability\Tests\Fixtures\Blocks\render', ['slug' => 'header', 'theme' => 'acme']));

        $this->assertSame([
            [
                'wp.block.name' => 'core/template-part',
                'wp.template_part.slug' => 'header',
                'wp.component.type' => 'core',
            ],
        ], $this->attributes());
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, array<string, string>}> a block name, attributes that
     *                                                                                      give no slug, and the span's
     *                                                                                      attribution
     */
    public static function blocksWithoutASlug(): iterable
    {
        $core = ['wp.component.type' => 'core'];
        yield 'a template part without a slug' => ['core/template-part', ['area' => 'header'], $core];
        yield 'a slug that is an int' => ['core/template-part', ['slug' => 42], $core];
        yield 'a slug that is an array' => ['core/template-part', ['slug' => ['header']], $core];
        yield 'an empty slug' => ['core/template-part', ['slug' => ''], $core];
        yield 'another block with a slug attribute' => ['acme/part', ['slug' => 'header'], ['code.file.path' => self::path(self::FIXTURES . '/render-callbacks.php')]];
    }

    /**
     * @param array<string, mixed> $attrs
     * @param array<string, string> $attribution
     */
    #[Test]
    #[DataProvider('blocksWithoutASlug')]
    public function aSlugIsReadFromATemplatePartAndOnlyWhenItIsAString(string $name, array $attrs, array $attribution): void
    {
        $this->collector();

        $this->render(self::block($name, 'n5s\WpObservability\Tests\Fixtures\Blocks\render', $attrs));

        $this->assertSame([['wp.block.name' => $name, ...$attribution]], $this->attributes());
    }

    #[Test]
    public function aParsedBlockThatIsNoArrayGivesNoSlug(): void
    {
        $this->collector();
        $block = self::dynamic('core/template-part');
        $block->parsed_block = 'header';

        $this->render($block);

        $this->assertSame([['wp.block.name' => 'core/template-part', 'wp.component.type' => 'core']], $this->attributes());
    }

    #[Test]
    public function aRefusedTemplatePartReadsNothingFromItsParsedBlock(): void
    {
        $limit = new SpansLimit(10, ['block' => \PHP_INT_MAX]);
        $this->collector($limit);
        $block = self::dynamic('core/template-part');
        $block->parsed_block = self::throwingParsedBlock();

        $this->render($block);

        $this->assertSame([], $this->spans());
        $this->assertSame(['block' => 1], $limit->getDroppedCounts());
    }

    /** @return iterable<string, array{\Closure(): mixed}> render callbacks a plugin may put on a core block, built in the test */
    public static function replacedCoreCallbacks(): iterable
    {
        // WooCommerce's decorator of core/template-part: a method of its own object.
        yield "[\$object, 'method']" => [static fn (): array => [new ProxyBlock(), 'render']];
        yield 'a closure' => [static fn (): \Closure => static fn (): string => ''];
        // Reflection would fail on it: a core block reflects nothing.
        yield 'a function that does not exist' => [static fn (): string => 'wpobs_no_such_function'];
    }

    /** @param \Closure(): mixed $callback */
    #[Test]
    #[DataProvider('replacedCoreCallbacks')]
    public function aCoreBlockIsCoreWhateverItsCallback(\Closure $callback): void
    {
        $this->collector();
        $block = self::block('core/template-part', attrs: ['slug' => 'header']);
        // So the missing function reaches the end.
        $block->block_type = self::dynamicType('core/template-part', $callback());

        $this->render($block);
        $this->render($block);

        $expected = ['wp.block.name' => 'core/template-part', 'wp.template_part.slug' => 'header', 'wp.component.type' => 'core'];
        $this->assertSame([$expected, $expected], $this->attributes());
        $this->assertSame([], (new \ReflectionProperty(BlockCollector::class, 'callbackAttributes'))->getValue($this->collector), 'no cache entry');
    }

    #[Test]
    public function aFailingAttributeReadStillRecordsTheSpanWithItsName(): void
    {
        $this->collector();
        $block = self::dynamic('core/template-part');
        $block->parsed_block = self::throwingParsedBlock();

        try {
            $this->render($block);
            $this->fail('the parsed block failed');
        } catch (\RuntimeException $exception) {
            // Rescue contains it in production.
            $this->assertSame('The parsed block failed.', $exception->getMessage());
        }

        $this->assertSame([['core/template-part', 'GET', 1, 2]], $this->spans());
        $this->assertSame([['wp.block.name' => 'core/template-part']], $this->attributes());
    }

    /** @return iterable<string, array{\Closure(): mixed, \Closure(): ?string}> a render callback, and the file its span names (null: no attribution) */
    public static function callbacks(): iterable
    {
        $fixture = static fn (): string => self::path(self::FIXTURES . '/render-callbacks.php');
        $test = static fn (): string => self::path(__FILE__);
        yield 'a function name' => [static fn (): string => 'n5s\WpObservability\Tests\Fixtures\Blocks\render', $fixture];
        yield 'a function name with a leading backslash' => [static fn (): string => '\n5s\WpObservability\Tests\Fixtures\Blocks\render', $fixture];
        yield "[\$object, 'method']: the object's class file, not the method's" => [static fn (): array => [self::childBlock(), 'render_callback'], $test];
        yield "[\$object, 'method'] on a __call proxy" => [static fn (): array => [new ProxyBlock(), 'render'], $fixture];
        yield 'a Class::method string' => [static fn (): string => StaticBlock::class . '::render', $fixture];
        yield 'a Class::method string on a __callStatic proxy' => [static fn (): string => ProxyBlock::class . '::render', $fixture];
        yield "[\$class, 'method']" => [static fn (): array => [StaticBlock::class, 'render'], $fixture];
        yield 'a Class::method string naming a trait' => [static fn (): string => RenderTrait::class . '::render', $fixture];
        yield 'an invokable object' => [static fn (): InvokableBlock => new InvokableBlock(), $fixture];
        yield 'a closure: its declaring file' => [static fn (): \Closure => static fn (): string => '', $test];
        yield "a first-class callable: its method's declaring file" => [static fn (): \Closure => self::childBlock()->render_callback(...), $fixture];
        yield 'a closure binding $template_path outside wp-includes/blocks.php' => [static fn (): \Closure => create_render_closure(self::FIXTURES . '/render-file/render.php'), $fixture];
        yield "the closure of wp-includes/blocks.php: the block.json render file" => [
            static fn (): \Closure => (require self::FIXTURES . '/wp-includes/blocks.php')(self::path(self::FIXTURES . '/render-file/render.php')),
            static fn (): string => self::path(self::FIXTURES . '/render-file/render.php'),
        ];
        yield 'the closure of wp-includes/blocks.php binding no string' => [
            static fn (): \Closure => (require self::FIXTURES . '/wp-includes/blocks.php')(42),
            static fn (): string => self::path(self::FIXTURES . '/wp-includes/blocks.php'),
        ];
        yield 'an internal function: no file' => [static fn (): string => 'strtoupper', static fn (): ?string => null];
        yield 'an internal function as a closure: no file' => [static fn (): \Closure => \strtoupper(...), static fn (): ?string => null];
        yield 'a method of an internal class: no file' => [static fn (): array => [new \ArrayObject(), 'count'], static fn (): ?string => null];
        yield "[\$closure, '__invoke']: Closure's class, internal, no file" => [static fn (): array => [static fn (): string => '', '__invoke'], static fn (): ?string => null];
        yield 'a closure over a __call trampoline: no file' => [static fn (): \Closure => (new ProxyBlock())->render(...), static fn (): ?string => null];
    }

    /**
     * @param \Closure(): mixed $callback
     * @param \Closure(): ?string $file
     */
    #[Test]
    #[DataProvider('callbacks')]
    public function aBlockIsAttributedToTheFileOfItsRenderCallback(\Closure $callback, \Closure $file): void
    {
        $this->collector();
        $path = $file();

        $this->render(self::block('acme/latest', $callback()));

        $expected = $path === null ? ['wp.block.name' => 'acme/latest'] : ['wp.block.name' => 'acme/latest', 'code.file.path' => $path];
        $this->assertSame([$expected], $this->attributes());
    }

    /** @return iterable<string, array{mixed}> callbacks reflection cannot locate, under a type that says it is dynamic */
    public static function callbacksNamingNoClass(): iterable
    {
        yield 'a Class::method string naming no class' => ['WpObsNoSuchBlock::render'];
        yield "[\$class, 'method'] naming no class" => [['WpObsNoSuchBlock', 'render']];
        yield 'an array whose class is neither an object nor a string' => [[42, 'render']];
    }

    #[Test]
    #[DataProvider('callbacksNamingNoClass')]
    public function aCallbackNamingNoClassGivesNoAttribution(mixed $callback): void
    {
        $this->collector();
        $block = self::dynamic('acme/latest');
        // WordPress's own test would refuse such a callback.
        $block->block_type = self::dynamicType('acme/latest', $callback);

        $this->render($block);

        $this->assertSame([['wp.block.name' => 'acme/latest']], $this->attributes());
    }

    #[Test]
    public function aBlockWhoseCallbackFileAPluginOwnsCarriesThePlugin(): void
    {
        $fixtures = (string) \realpath(self::FIXTURES);
        // WordPress's map of a symlinked plugin: installed as acme-blocks, its files really in the fixtures directory.
        $GLOBALS['wp_plugin_paths'] = [\dirname($fixtures) . '/acme-blocks' => $fixtures];
        $this->collector();

        $this->render(self::dynamic('acme/latest'));

        [$attributes] = $this->attributes();
        $this->assertSame('plugin', $attributes['wp.component.type'] ?? null);
        $this->assertSame('acme-blocks', $attributes['wp.component.name'] ?? null);
    }

    #[Test]
    public function aBlockTypeWhoseAttributionFailsIsNotLookedUpAgain(): void
    {
        $this->collector();
        $block = self::dynamic('acme/latest');
        // Reflection throws on a function that does not exist.
        $block->block_type = self::dynamicType('acme/latest', 'wpobs_no_such_function');

        try {
            $this->render($block);
            $this->fail('the reflection failed');
        } catch (\ReflectionException) {
            // Rescue contains it in production.
        }
        $this->render($block);

        $this->assertSame([['wp.block.name' => 'acme/latest'], ['wp.block.name' => 'acme/latest']], $this->attributes());
    }

    #[Test]
    public function theEndIsReadFromTheClockBeforeAnyAttributeWork(): void
    {
        // A clock that ticks a millisecond on each read, and a parsed block whose reads take the clock, as slow
        // attribute work would: had the end been read after them, the span would reach 3 ms.
        $clock = new readonly class ($this->clock) implements ClockInterface {
            public function __construct(private TestClock $clock)
            {
            }

            public function now(): int
            {
                $now = $this->clock->now();
                $this->clock->advance(1_000_000);

                return $now;
            }
        };
        (new BlockCollector($this->hooks, $clock, new SpansLimit(), new BacktraceFactory()))->register($this->tracer);
        $block = self::dynamic('core/template-part');
        $block->parsed_block = new readonly class ($clock) implements \ArrayAccess {
            public function __construct(private ClockInterface $clock)
            {
            }

            public function offsetExists(mixed $offset): bool
            {
                $this->clock->now();

                return true;
            }

            public function offsetGet(mixed $offset): mixed
            {
                $this->clock->now();

                return ['slug' => 'header'];
            }

            public function offsetSet(mixed $offset, mixed $value): void
            {
            }

            public function offsetUnset(mixed $offset): void
            {
            }
        };

        $this->hooks->fire('interactivity_process_directives', null, true);
        $this->hooks->fire('render_block', null, '<div></div>', [], $block);

        $this->assertSame([['core/template-part', 'GET', 0, 1]], $this->spans());
        $this->assertSame([['wp.block.name' => 'core/template-part', 'wp.template_part.slug' => 'header', 'wp.component.type' => 'core']], $this->attributes());
    }

    #[Test]
    public function aClassDeclaredInEvaluatedCodeGivesNoAttribution(): void
    {
        $this->collector();
        $class = 'WpObsEvalBlock' . \bin2hex(\random_bytes(4));
        eval('final class ' . $class . ' { public function __invoke(): string { return ""; } }'); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- the case under test: a class whose file is not a path.

        $this->render(self::block('acme/latest', new $class()));

        $this->assertSame([['wp.block.name' => 'acme/latest']], $this->attributes());
    }

    #[Test]
    public function theClosureOfWpIncludesBlocksIsRecognizedWithBackslashes(): void
    {
        // A backslash is a file name character on Unix: written where a Windows path has its separators.
        $this->dir = \realpath(\sys_get_temp_dir()) . '/wpobs-blocks-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- a test's temporary directory, not a WordPress file.
        $blocks = $this->dir . '/wp-includes\\blocks.php';
        \copy(self::FIXTURES . '/wp-includes/blocks.php', $blocks);
        $this->collector();

        $this->render(self::block('acme/latest', (require $blocks)(self::path(self::FIXTURES . '/render-file/render.php'))));

        $this->assertSame([['wp.block.name' => 'acme/latest', 'code.file.path' => self::path(self::FIXTURES . '/render-file/render.php')]], $this->attributes());
    }

    #[Test]
    public function aBlockTypeKeepsTheAttributionOfItsFirstSpan(): void
    {
        $this->collector();
        $first = self::block('acme/latest', 'n5s\WpObservability\Tests\Fixtures\Blocks\render');
        // The same type registered again with a closure declared here: still attributed to the first callback.
        $second = self::block('acme/latest', static fn (): string => '');

        $this->render($first);
        $this->render($second);

        $path = self::path(self::FIXTURES . '/render-callbacks.php');
        $this->assertSame([
            ['wp.block.name' => 'acme/latest', 'code.file.path' => $path],
            ['wp.block.name' => 'acme/latest', 'code.file.path' => $path],
        ], $this->attributes());
    }

    #[Test]
    public function aRefusedBlockReflectsNothing(): void
    {
        $this->collector(new SpansLimit(10, ['block' => 2_000_000]));

        // 1 ms, refused: had its callback been reflected, the type would keep that attribution.
        $this->render(self::block('acme/latest', 'n5s\WpObservability\Tests\Fixtures\Blocks\render'));
        $this->start();
        $this->clock->advance(1_000_000);
        $this->end(self::block('acme/latest', static fn (): string => ''));

        $this->assertSame([['wp.block.name' => 'acme/latest', 'code.file.path' => self::path(__FILE__)]], $this->attributes());
    }

    #[Test]
    public function aRenderBlockAppliedByHandWithAnInstancePopsOneStartTooMany(): void
    {
        $this->collector();

        $this->start();
        $this->render(self::dynamic('acme/sibling'));
        $this->start();
        // A plugin applies render_block by hand with an instance, inside the inner block: it pops the inner block's start.
        $this->end(self::dynamic('acme/by-hand'));
        $this->end(self::dynamic('acme/inner'));
        $this->end(self::dynamic('acme/outer'));

        // The inner block takes the outer one's start, adopting its earlier sibling; the outermost gets no span.
        $this->assertSame([
            ['acme/inner', 'GET', 1, 6],
            ['acme/sibling', 'acme/inner', 2, 3],
            ['acme/by-hand', 'acme/inner', 4, 5],
        ], $this->spans());
    }

    #[Test]
    public function aBlockLeftOpenByACaughtExceptionShortensTheBlockAroundIt(): void
    {
        // The inner render threw and its caller caught it: its start stays, and the outer end pops it.
        $this->collector();

        $this->start();
        $this->start();
        $this->end(self::dynamic('acme/outer'));

        $this->assertSame([['acme/outer', 'GET', 2, 3]], $this->spans());
    }
}
