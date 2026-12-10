<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\CoreCollector;
use n5s\WpObservability\Collector\PhaseCollector;
use n5s\WpObservability\Collector\PluginLoadCollector;
use n5s\WpObservability\Phase\Mark;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Tests\Support\RecordingHookRegistry;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PluginLoadCollectorTest extends TestCase
{
    private const int T0 = 10_000_000_000;

    private RecordingHooks $hooks;

    private Marks $marks;

    private TestClock $clock;

    private RecordingProcessor $processor;

    private Tracer $tracer;

    private RecordingHookRegistry $registry;

    protected function setUp(): void
    {
        $this->hooks = new RecordingHooks();
        $this->registry = new RecordingHookRegistry();
        $this->marks = new Marks();
        $this->clock = new TestClock(self::T0);
        $this->processor = new RecordingProcessor();
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET', SpanKind::Server, 9_000_000_000);
    }

    /** @param ?\Closure(string): string $basename replaces the plugin_basename() stand-in */
    private function collector(?SpansLimit $limit = null, ?\Closure $basename = null): void
    {
        // plugin_basename() stand-in: the path relative to its plugin directory.
        $basename ??= static fn (string $file): string => (string) \preg_replace('~^/srv/wp-content/(?:mu-)?plugins/~', '', $file);
        (new PluginLoadCollector($this->hooks, $this->marks, $this->clock, $limit ?? new SpansLimit(), $basename))->register($this->tracer);
    }

    private function loaded(string $hook, mixed $file, int $after = 0): void
    {
        $this->clock->advance($after);
        $this->hooks->fire($hook, null, $file);
    }

    private function headers(int $after = 0): void
    {
        $this->clock->advance($after);
        $this->hooks->fire('extra_plugin_headers', null, []);
    }

    /** @return array<string, array{int, int}> name => [start offset, duration] from T0, after the tracer ended */
    private function timings(): array
    {
        $this->tracer->end();
        $timings = [];
        foreach ($this->processor->spans as $span) {
            if ($span->name !== 'GET') {
                $timings[$span->name] = [$span->startEpochNanos - self::T0, $span->endEpochNanos - $span->startEpochNanos];
            }
        }

        return $timings;
    }

    #[Test]
    public function theFirstMuPluginHasNoSpanAndTheNextStartsWhenThePreviousActionEnded(): void
    {
        $this->collector();

        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/first.php', 1_000_000);
        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/acme/acme.php', 3_000_000);

        $this->assertSame(['acme/acme.php' => [1_000_000, 3_000_000]], $this->timings());
        $span = $this->processor->get('acme/acme.php');
        $this->assertSame(['wp.component.type' => 'mu-plugin', 'wp.component.name' => 'acme'], $span?->attributes->toArray());
        $this->assertSame(SpanKind::Internal, $span?->kind);
    }

    #[Test]
    public function aLoaderFiringMuPluginLoadedGivesEachLoadedPluginItsSpan(): void
    {
        // WP Starter's mu-loader after first.php: it loads a, then b, then WordPress reports the loader.
        $this->collector();

        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/first.php');
        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/a/a.php', 2_000_000);
        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/b/b.php', 3_000_000);
        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/wpstarter-mu-loader.php', 1_000_000);

        $this->assertSame([
            'a/a.php' => [0, 2_000_000],
            'b/b.php' => [2_000_000, 3_000_000],
            'wpstarter-mu-loader.php' => [5_000_000, 1_000_000],
        ], $this->timings());
        $this->assertSame('wpstarter-mu-loader.php', $this->processor->get('wpstarter-mu-loader.php')?->attributes->get('wp.component.name'));
    }

    #[Test]
    public function aLoaderFirstInTheDirectoryLeavesTheFirstPluginItLoadsWithoutASpan(): void
    {
        // No hook precedes the first must-use plugin the loader loads.
        $this->collector();

        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/a/a.php', 2_000_000);
        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/b/b.php', 3_000_000);
        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/wpstarter-mu-loader.php', 1_000_000);

        $this->assertSame([
            'b/b.php' => [2_000_000, 3_000_000],
            'wpstarter-mu-loader.php' => [5_000_000, 1_000_000],
        ], $this->timings());
    }

    #[Test]
    public function networkPluginsContinueFromTheLastMuPluginThenFromThePreviousNetworkPlugin(): void
    {
        $this->collector();

        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/first.php');
        $this->loaded('network_plugin_loaded', '/srv/wp-content/plugins/network/network.php', 2_000_000);
        $this->loaded('network_plugin_loaded', '/srv/wp-content/plugins/other/other.php', 3_000_000);

        $this->assertSame([
            'network/network.php' => [0, 2_000_000],
            'other/other.php' => [2_000_000, 3_000_000],
        ], $this->timings());
        $this->assertSame(
            ['wp.component.type' => 'plugin', 'wp.component.name' => 'network'],
            $this->processor->get('network/network.php')?->attributes->toArray(),
        );
    }

    #[Test]
    public function withoutAMuPluginTheFirstNetworkPluginIsSkipped(): void
    {
        $this->collector();

        $this->loaded('network_plugin_loaded', '/srv/wp-content/plugins/network/network.php', 2_000_000);

        $this->assertSame([], $this->timings());
    }

    #[Test]
    public function aPluginStartsAtItsHeaderReadAndItsOwnHeaderReadDoesNotMoveIt(): void
    {
        $this->collector();
        $this->marks->record(Mark::end('muplugins_loaded')->name, self::T0);

        $this->headers(1_000_000);
        $this->headers(4_000_000);
        $this->loaded('plugin_loaded', '/srv/wp-content/plugins/woocommerce/woocommerce.php', 1_000_000);

        $this->assertSame(['woocommerce/woocommerce.php' => [1_000_000, 5_000_000]], $this->timings());
        $this->assertSame(
            ['wp.component.type' => 'plugin', 'wp.component.name' => 'woocommerce'],
            $this->processor->get('woocommerce/woocommerce.php')?->attributes->toArray(),
        );
    }

    #[Test]
    public function aHeaderReadBeforeThePluginLoopIsIgnored(): void
    {
        $this->collector();

        $this->headers();
        $this->clock->advance(5_000_000);
        $this->marks->record(Mark::end('muplugins_loaded')->name, $this->clock->now());
        $this->headers(2_000_000);
        $this->loaded('plugin_loaded', '/srv/wp-content/plugins/hello.php', 1_000_000);

        $this->assertSame(['hello.php' => [7_000_000, 1_000_000]], $this->timings());
        $this->assertSame('hello.php', $this->processor->get('hello.php')?->attributes->get('wp.component.name'));
    }

    #[Test]
    public function eachPluginStartsAtItsOwnHeaderReadNotAtOneMadeAfterThePreviousLoad(): void
    {
        $this->collector();
        $this->marks->record(Mark::end('muplugins_loaded')->name, self::T0);
        // A plugin_loaded callback reading a plugin header (a plugin listing its add-ons) belongs to no plugin's load.
        $this->hooks->addAction('plugin_loaded', function (): void {
            $this->headers(2_000_000);
        }, 10, 0);

        $this->headers(1_000_000);
        $this->loaded('plugin_loaded', '/srv/wp-content/plugins/a/a.php', 1_000_000);
        $this->headers(3_000_000);
        $this->loaded('plugin_loaded', '/srv/wp-content/plugins/b/b.php', 1_000_000);

        $this->assertSame([
            'a/a.php' => [1_000_000, 1_000_000],
            'b/b.php' => [7_000_000, 1_000_000],
        ], $this->timings());
    }

    #[Test]
    public function withoutHeaderReadsAPluginStartsWhenThePreviousOneEndedAndTheFirstIsSkipped(): void
    {
        $this->collector();
        $this->marks->record(Mark::end('muplugins_loaded')->name, self::T0);

        $this->loaded('plugin_loaded', '/srv/wp-content/plugins/a/a.php', 1_000_000);
        $this->loaded('plugin_loaded', '/srv/wp-content/plugins/b/b.php', 2_000_000);

        $this->assertSame(['b/b.php' => [1_000_000, 2_000_000]], $this->timings());
    }

    #[Test]
    public function theCallbacksHookedOnALoadedActionBelongToNoPluginLoad(): void
    {
        $this->collector();
        // Hooked before the first firing, as the first must-use plugin would: the boundary, armed then, runs after
        // the callback at PHP_INT_MAX as well.
        $this->hooks->addAction('mu_plugin_loaded', fn () => $this->clock->advance(1_000_000), 10, 0);
        $this->hooks->addAction('mu_plugin_loaded', fn () => $this->clock->advance(2_000_000), \PHP_INT_MAX, 0);

        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/first.php');
        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/second.php', 4_000_000);

        $this->assertSame(['second.php' => [3_000_000, 4_000_000]], $this->timings());
    }

    #[Test]
    public function aSecondActionForAFileAlreadyLoadedGetsNoSpan(): void
    {
        $this->collector();
        $this->marks->record(Mark::end('muplugins_loaded')->name, self::T0);

        $this->headers(1_000_000);
        $this->loaded('plugin_loaded', '/srv/wp-content/plugins/a/a.php', 1_000_000);
        // include_once loads a file once: the action fired again for it (by a plugin, a loader) is no load.
        $this->loaded('plugin_loaded', '/srv/wp-content/plugins/a/a.php', 5_000_000);
        $this->headers(1_000_000);
        $this->loaded('plugin_loaded', '/srv/wp-content/plugins/b/b.php', 1_000_000);

        $this->assertSame([
            'a/a.php' => [1_000_000, 1_000_000],
            'b/b.php' => [8_000_000, 1_000_000],
        ], $this->timings());
        $this->assertCount(3, $this->processor->spans, 'the root, a and b');
    }

    /** @return iterable<string, array{mixed}> */
    public static function notAFile(): iterable
    {
        yield 'null' => [null];
        yield 'an int' => [42];
        yield 'an empty string' => [''];
    }

    #[Test]
    #[DataProvider('notAFile')]
    public function anActionWithoutAFileGetsNoSpanAndTheNextLoadStartsAfterIt(mixed $file): void
    {
        // Room for one span: a malformed call consumes nothing.
        $limit = new SpansLimit(1);
        $this->collector($limit);

        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/first.php');
        $this->loaded('mu_plugin_loaded', $file, 1_000_000);
        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/second.php', 3_000_000);

        $this->assertSame(['second.php' => [1_000_000, 3_000_000]], $this->timings());
        $this->assertSame([], $limit->getDroppedCounts());
    }

    #[Test]
    public function pluginSpansWaitForTheirPhase(): void
    {
        $this->collector();
        $this->marks->record(Mark::end('muplugins_loaded')->name, self::T0);
        $this->headers(1_000_000);
        $this->loaded('plugin_loaded', '/srv/wp-content/plugins/a/a.php', 1_000_000);

        $phase = $this->tracer->recordSpan('wp.plugins', self::T0, $this->clock->now(), parentSpanId: $this->tracer->getRootSpan()->getSpanId());

        $this->assertInstanceOf(SpanData::class, $phase);
        $this->assertTrue($this->processor->get('a/a.php')?->parentSpanId?->equals($phase->spanId) ?? false);
    }

    #[Test]
    public function theLimitCountsRefusedPlugins(): void
    {
        $limit = new SpansLimit(0);
        $this->collector($limit);

        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/first.php');
        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/second.php', 1_000_000);

        $this->assertSame([], $this->timings());
        $this->assertSame(['plugin' => 1], $limit->getDroppedCounts(), 'the first one never had a start to refuse');
        $this->assertSame(['plugin' => 1_000_000], $limit->getDroppedDurations(), 'the refused load\'s own time, from the end of the first one');
    }

    #[Test]
    public function theLimitIsConsultedBeforeTheName(): void
    {
        $limit = new SpansLimit(0);
        $this->collector($limit, fn (string $file): string => $this->fail('no work after a refusal'));

        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/first.php');
        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/second.php', 1_000_000);

        $this->assertSame([], $this->timings());
        $this->assertSame(['plugin' => 1], $limit->getDroppedCounts());
    }

    #[Test]
    public function aLoadShorterThanThePluginMinimumGivesNoSpanTakesNoPlaceAndIsCounted(): void
    {
        // Room for one span, which the load at the minimum takes.
        $limit = new SpansLimit(1, ['plugin' => 2_000_000]);
        $this->collector($limit);

        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/first.php');
        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/fast.php', 1_000_000);
        $this->loaded('network_plugin_loaded', '/srv/wp-content/plugins/network/network.php', 2_000_000);

        $this->assertSame(['network/network.php' => [1_000_000, 2_000_000]], $this->timings(), 'it starts where the filtered load ended');
        $this->assertSame(['plugin' => 1], $limit->getDroppedCounts());
        $this->assertSame(['plugin' => 1_000_000], $limit->getDroppedDurations(), 'the filtered load\'s time, not the kept one\'s');
    }

    #[Test]
    public function aFilteredPluginLoadStillMovesTheBoundaryOfThePluginLoop(): void
    {
        $limit = new SpansLimit(10, ['plugin' => 2_000_000]);
        $this->collector($limit);
        $this->marks->record(Mark::end('muplugins_loaded')->name, self::T0);

        // Without header reads, each plugin starts where the previous one ended.
        $this->loaded('plugin_loaded', '/srv/wp-content/plugins/first/first.php');
        $this->loaded('plugin_loaded', '/srv/wp-content/plugins/fast/fast.php', 1_000_000);
        $this->loaded('plugin_loaded', '/srv/wp-content/plugins/slow/slow.php', 3_000_000);

        $this->assertSame(['slow/slow.php' => [1_000_000, 3_000_000]], $this->timings());
        $this->assertSame(['plugin' => 1], $limit->getDroppedCounts());
    }

    #[Test]
    public function anEndedTracerRecordsNothing(): void
    {
        $this->collector();
        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/first.php');
        $this->tracer->end();

        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/second.php', 1_000_000);

        $this->assertNull($this->processor->get('second.php'));
    }

    /** @return iterable<string, array{string}> */
    public static function muLoopActions(): iterable
    {
        yield 'mu_plugin_loaded' => ['mu_plugin_loaded'];
        yield 'network_plugin_loaded' => ['network_plugin_loaded'];
    }

    #[Test]
    #[DataProvider('muLoopActions')]
    public function aMuLoopActionFiredAfterMuPluginsLoadedGetsNoSpan(string $hook): void
    {
        $this->collector();
        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/first.php');
        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/second.php', 1_000_000);
        $this->clock->advance(1_000_000);
        $this->marks->record(Mark::end('muplugins_loaded')->name, $this->clock->now());

        $this->loaded($hook, '/srv/wp-content/mu-plugins/late.php', 5_000_000);
        // Its own action does not give the next late one a start either.
        $this->loaded($hook, '/srv/wp-content/mu-plugins/later.php', 3_000_000);

        $this->assertSame(['second.php' => [0, 1_000_000]], $this->timings());
    }

    #[Test]
    #[DataProvider('muLoopActions')]
    public function aHeaderReadDuringTheMuLoopDoesNotStartALaterPluginLoad(string $hook): void
    {
        $this->collector();
        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/first.php');

        // A plugin of the loop calls get_plugin_data() while it loads.
        $this->headers(1_000_000);
        $this->loaded($hook, '/srv/wp-content/mu-plugins/reader.php', 1_000_000);
        $this->loaded($hook, '/srv/wp-content/mu-plugins/between.php', 3_000_000);
        // A later one announces a plugin it bundles: the header read is no start for it.
        $this->loaded('plugin_loaded', '/srv/wp-content/plugins/bundled/bundled.php', 2_000_000);

        $this->assertSame(['reader.php' => [0, 2_000_000], 'between.php' => [2_000_000, 3_000_000]], $this->timings());
        $this->assertTrue($this->processor->get('between.php')?->parentSpanId?->equals($this->tracer->getRootSpan()->getSpanId()) ?? false, 'adopted by no plugin span');
    }

    #[Test]
    public function aPluginLoadedActionFiredAfterPluginsLoadedGetsNoSpan(): void
    {
        $this->collector();
        $this->marks->record(Mark::end('muplugins_loaded')->name, self::T0);
        $this->headers(1_000_000);
        $this->loaded('plugin_loaded', '/srv/wp-content/plugins/a/a.php', 1_000_000);
        $this->clock->advance(1_000_000);
        $this->marks->record(Mark::end('plugins_loaded')->name, $this->clock->now());

        // A header read after the loop (the plugins screen reads every plugin's) opens no load either.
        $this->headers(2_000_000);
        $this->loaded('plugin_loaded', '/srv/wp-content/plugins/late/late.php', 5_000_000);
        $this->loaded('plugin_loaded', '/srv/wp-content/plugins/later/later.php', 3_000_000);

        $this->assertSame(['a/a.php' => [1_000_000, 1_000_000]], $this->timings());
    }

    #[Test]
    public function theCallbacksHookedOnPluginLoadedBelongToNoPluginLoad(): void
    {
        $this->collector();
        $this->marks->record(Mark::end('muplugins_loaded')->name, self::T0);
        // Hooked before the first firing, as a plugin would: a header read there opens no start for the next plugin.
        $this->hooks->addAction('plugin_loaded', function (): void {
            $this->headers(2_000_000);
        }, \PHP_INT_MAX, 0);

        $this->headers(1_000_000);
        $this->loaded('plugin_loaded', '/srv/wp-content/plugins/a/a.php', 1_000_000);
        $this->headers(3_000_000);
        $this->loaded('plugin_loaded', '/srv/wp-content/plugins/b/b.php', 1_000_000);

        $this->assertSame(['a/a.php' => [1_000_000, 1_000_000], 'b/b.php' => [7_000_000, 1_000_000]], $this->timings());
    }

    #[Test]
    public function withoutHeaderReadsTheCallbacksHookedOnPluginLoadedBelongToNoPluginLoad(): void
    {
        $this->collector();
        $this->marks->record(Mark::end('muplugins_loaded')->name, self::T0);
        $this->hooks->addAction('plugin_loaded', fn () => $this->clock->advance(1_000_000), \PHP_INT_MAX, 0);

        $this->loaded('plugin_loaded', '/srv/wp-content/plugins/a/a.php', 1_000_000);
        $this->loaded('plugin_loaded', '/srv/wp-content/plugins/b/b.php', 2_000_000);

        $this->assertSame(['b/b.php' => [2_000_000, 2_000_000]], $this->timings());
    }

    #[Test]
    public function withoutHeaderReadsTheFirstPluginDoesNotContinueFromTheMuLoop(): void
    {
        $this->collector();
        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/first.php');
        $this->marks->record(Mark::end('muplugins_loaded')->name, $this->clock->now());

        $this->loaded('plugin_loaded', '/srv/wp-content/plugins/a/a.php', 1_000_000);

        $this->assertSame([], $this->timings());
    }

    #[Test]
    public function aMuPluginLoadedFiredFromAMuPluginLoadedCallbackStartsWhereTheEnclosingLoadEnded(): void
    {
        $this->collector();
        // A loader hooked on mu_plugin_loaded: after x.php, it loads y.php and reports it.
        $this->hooks->addAction('mu_plugin_loaded', function (string $file): void {
            if ($file === '/srv/wp-content/mu-plugins/x.php') {
                $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/y.php', 2_000_000);
            }
        }, 10, 1);

        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/first.php');
        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/x.php', 1_000_000);

        $this->assertSame(['x.php' => [0, 1_000_000], 'y.php' => [1_000_000, 2_000_000]], $this->timings());
        $this->assertTrue($this->processor->get('x.php')?->parentSpanId?->equals($this->tracer->getRootSpan()->getSpanId()) ?? false, 'not adopted by y.php');
    }

    /** @return iterable<string, array{bool, array{int, int}}> whether the add-on reads its header, its timing */
    public static function addOnHeaderReads(): iterable
    {
        yield 'with a header read' => [true, [3_000_000, 2_000_000]];
        yield 'without a header read' => [false, [2_000_000, 3_000_000]];
    }

    /** @param array{int, int} $timing */
    #[Test]
    #[DataProvider('addOnHeaderReads')]
    public function aPluginLoadedFiredFromAPluginLoadedCallbackStartsWhereTheEnclosingLoadEnded(bool $readsHeader, array $timing): void
    {
        $this->collector();
        $this->marks->record(Mark::end('muplugins_loaded')->name, self::T0);
        // An add-on loader hooked on plugin_loaded: after x, it loads y and reports it.
        $this->hooks->addAction('plugin_loaded', function (string $file) use ($readsHeader): void {
            if ($file !== '/srv/wp-content/plugins/x/x.php') {
                return;
            }
            $this->clock->advance(1_000_000);
            if ($readsHeader) {
                $this->headers();
            }
            $this->loaded('plugin_loaded', '/srv/wp-content/plugins/y/y.php', 2_000_000);
        }, 10, 1);

        $this->headers(1_000_000);
        $this->loaded('plugin_loaded', '/srv/wp-content/plugins/x/x.php', 1_000_000);

        $this->assertSame(['x/x.php' => [1_000_000, 1_000_000], 'y/y.php' => $timing], $this->timings());
        $this->assertTrue($this->processor->get('x/x.php')?->parentSpanId?->equals($this->tracer->getRootSpan()->getSpanId()) ?? false, 'not adopted by y/y.php');
    }

    #[Test]
    public function aPluginAnnouncingABundledPluginWhileItLoadsKeepsOnlyItsTail(): void
    {
        $this->collector();
        $this->marks->record(Mark::end('muplugins_loaded')->name, self::T0);

        // WordPress reads the host's header, then its include announces the plugin it bundles before it ends.
        $this->headers(1_000_000);
        $this->loaded('plugin_loaded', '/srv/wp-content/plugins/host/packages/bundled/bundled.php', 2_000_000);
        $this->loaded('plugin_loaded', '/srv/wp-content/plugins/host/host.php', 4_000_000);

        // The bundled span covers the first part of the host's include, the host's span its tail.
        $this->assertSame([
            'host/packages/bundled/bundled.php' => [1_000_000, 2_000_000],
            'host/host.php' => [3_000_000, 4_000_000],
        ], $this->timings());
        $this->assertTrue($this->processor->get('host/packages/bundled/bundled.php')?->parentSpanId?->equals($this->tracer->getRootSpan()->getSpanId()) ?? false, 'not adopted by host/host.php');
    }

    /**
     * Bootstrap's order: the phase collector with the trunk, booted before wp-settings.php (timer_start() then sets
     * $timestart), this collector, then the core one.
     */
    private function chain(): void
    {
        $timestart = null;
        // WP_CONTENT_URL undefined until wp_plugin_directory_constants() defines it, as without it in wp-config.php.
        $core = new CoreCollector($this->marks, $this->hooks, $this->clock, $this->registry, static fn (): bool => false, static fn (): mixed => null);
        (new PhaseCollector($core->boundaries(), [], $this->marks, $this->clock, $this->hooks, 'wp.bootstrap', static function () use (&$timestart): mixed {
            return $timestart;
        }))->register($this->tracer);
        $this->collector();
        $core->register($this->tracer);
        $timestart = 9.5;
    }

    /** The phase that adopted each load span. @return array<string, string> */
    private function parents(): array
    {
        $this->tracer->end();
        $names = [];
        foreach ($this->processor->spans as $span) {
            $names[$span->spanId->toString()] = $span->name;
        }
        $parents = [];
        foreach ($this->processor->spans as $span) {
            if (\str_ends_with($span->name, '.php')) {
                $parents[$span->name] = $names[$span->parentSpanId?->toString() ?? ''] ?? 'GET';
            }
        }

        return $parents;
    }

    #[Test]
    public function mustUseNetworkAndRegularPluginsAreAdoptedByWpPlugins(): void
    {
        $this->chain();

        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/first.php', 1_000_000);
        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/acme/acme.php', 1_000_000);
        $this->loaded('network_plugin_loaded', '/srv/wp-content/plugins/network/network.php', 1_000_000);
        $this->clock->advance(1_000_000);
        $this->hooks->fire('muplugins_loaded');
        $this->headers(1_000_000);
        $this->loaded('plugin_loaded', '/srv/wp-content/plugins/woocommerce/woocommerce.php', 1_000_000);
        $this->clock->advance(1_000_000);
        $this->hooks->fire('plugins_loaded');

        $this->assertSame([
            'acme/acme.php' => 'wp.plugins',
            'network/network.php' => 'wp.plugins',
            'woocommerce/woocommerce.php' => 'wp.plugins',
        ], $this->parents(), 'the first must-use plugin closes wp.bootstrap and has no span');
        $plugins = $this->processor->get('wp.plugins');
        $this->assertSame(self::T0 + 1_000_000, $plugins?->startEpochNanos);
        $this->assertSame(self::T0 + 1_000_000, $this->processor->get('acme/acme.php')?->startEpochNanos, 'the second one starts where wp.plugins does');
    }

    #[Test]
    public function withoutMustUsePluginsNetworkPluginsStayInWpBootstrap(): void
    {
        $this->chain();

        $this->loaded('network_plugin_loaded', '/srv/wp-content/plugins/network/network.php', 1_000_000);
        $this->loaded('network_plugin_loaded', '/srv/wp-content/plugins/other/other.php', 1_000_000);
        $this->clock->advance(1_000_000);
        $this->hooks->fire('muplugins_loaded');
        $this->headers(1_000_000);
        $this->loaded('plugin_loaded', '/srv/wp-content/plugins/woocommerce/woocommerce.php', 1_000_000);
        $this->clock->advance(1_000_000);
        $this->hooks->fire('plugins_loaded');

        $this->assertSame([
            'other/other.php' => 'wp.bootstrap',
            'woocommerce/woocommerce.php' => 'wp.plugins',
        ], $this->parents());
    }

    #[Test]
    public function aCandidateGivesTheFirstMustUsePluginItsStartAtTheEndOfWpBootstrap(): void
    {
        $this->chain();

        $this->clock->advance(1_000_000);
        $this->hooks->fire('pre_option_siteurl', null, false); // wp_plugin_directory_constants(), right before the loop
        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/first.php', 2_000_000);
        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/second.php', 1_000_000);
        $this->clock->advance(1_000_000);
        $this->hooks->fire('muplugins_loaded');
        $this->clock->advance(1_000_000);
        $this->hooks->fire('plugins_loaded');

        $this->assertSame([1_000_000, 2_000_000], $this->timings()['first.php']);
        $this->assertSame(self::T0 + 1_000_000, $this->processor->get('wp.bootstrap')?->endEpochNanos);
        $this->assertSame(self::T0 + 1_000_000, $this->marks->get(Mark::BOOTSTRAP_END));
        $this->assertSame(['first.php' => 'wp.plugins', 'second.php' => 'wp.plugins'], $this->parents());
    }

    #[Test]
    public function aCandidateGivesTheFirstNetworkPluginItsStartWithoutMustUsePlugins(): void
    {
        $this->chain();

        $this->clock->advance(1_000_000);
        $this->hooks->fire('pre_option_siteurl', null, false);
        $this->loaded('network_plugin_loaded', '/srv/wp-content/plugins/network/network.php', 2_000_000);
        $this->clock->advance(1_000_000);
        $this->hooks->fire('muplugins_loaded');
        $this->clock->advance(1_000_000);
        $this->hooks->fire('plugins_loaded');

        $this->assertSame([1_000_000, 2_000_000], $this->timings()['network/network.php']);
        $this->assertSame(['network/network.php' => 'wp.plugins'], $this->parents());
    }

    #[Test]
    public function withoutACandidateTheFirstMustUsePluginHasNoSpanAndTheSecondStartsInWpPlugins(): void
    {
        $this->chain();

        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/first.php', 1_000_000);
        $this->loaded('mu_plugin_loaded', '/srv/wp-content/mu-plugins/second.php', 1_000_000);
        $this->clock->advance(1_000_000);
        $this->hooks->fire('muplugins_loaded');
        $this->clock->advance(1_000_000);
        $this->hooks->fire('plugins_loaded');

        $this->assertSame(['second.php' => [1_000_000, 1_000_000]], \array_intersect_key($this->timings(), ['first.php' => 0, 'second.php' => 0]));
        $this->assertSame(self::T0 + 1_000_000, $this->processor->get('wp.bootstrap')?->endEpochNanos, 'the end of the first action');
        $this->assertSame(['second.php' => 'wp.plugins'], $this->parents());
    }

    #[Test]
    public function eachCallbackTakesTheArgumentsItReads(): void
    {
        $this->collector();
        foreach (['mu_plugin_loaded', 'network_plugin_loaded', 'plugin_loaded'] as $hook) {
            $this->hooks->fire($hook, \PHP_INT_MIN, '/srv/wp-content/plugins/x/x.php', 'extra');
        }

        // The record takes the file, the last callback nothing; the arming left once it had armed.
        foreach (['mu_plugin_loaded', 'network_plugin_loaded', 'plugin_loaded'] as $hook) {
            $this->assertSame([1, 0], $this->hooks->acceptedArgs($hook), $hook);
        }
        $this->assertSame([1], $this->hooks->acceptedArgs('extra_plugin_headers'));
    }
}
