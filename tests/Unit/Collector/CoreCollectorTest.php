<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\CoreCollector;
use n5s\WpObservability\Collector\PhaseCollector;
use n5s\WpObservability\Collector\PreinitializedHook;
use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Phase\Boundary;
use n5s\WpObservability\Phase\Mark;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingHookRegistry;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CoreCollectorTest extends TestCase
{
    private const string MARKER_HOOK = 'upgrader_process_complete';

    private RecordingProcessor $processor;

    private Marks $marks;

    private Tracer $tracer;

    private CoreCollector $collector;

    private TestClock $clock;

    private RecordingHooks $hooks;

    private RecordingHookRegistry $registry;

    /** What the injected defined() reader answers for WP_CONTENT_URL. */
    private bool $contentUrl = false;

    /** What the injected reader of WordPress's $timestart answers at register(): null before wp-settings.php. */
    private mixed $timestart = null;

    public static function setUpBeforeClass(): void
    {
        // Without WordPress (composer test:unit) WP_Hook and WP_Textdomain_Registry are these stubs.
        require_once __DIR__ . '/../../Support/stubs/wordpress.php';
    }

    protected function setUp(): void
    {
        $this->processor = new RecordingProcessor();
        $this->marks = new Marks();
        $this->clock = new TestClock(10_000_000_000);
        $this->hooks = new RecordingHooks();
        $this->registry = new RecordingHookRegistry();
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET', SpanKind::Server, 9_000_000_000);
        $this->collector = $this->core();
    }

    private function core(?ClockInterface $clock = null): CoreCollector
    {
        return new CoreCollector($this->marks, $this->hooks, $clock ?? $this->clock, $this->registry, function (string $name): bool {
            $this->assertSame('WP_CONTENT_URL', $name);

            return $this->contentUrl;
        }, fn (): mixed => $this->timestart);
    }

    /**
     * Bootstrap's order: a phase collector booted before wp-settings.php, which then runs timer_start(), and the core
     * collector registered after it.
     */
    private function trunk(?CoreCollector $core = null): void
    {
        $core ??= $this->collector;
        $timestart = null;
        $phases = new PhaseCollector($core->boundaries(), [], $this->marks, $this->clock, $this->hooks, 'wp.bootstrap', static function () use (&$timestart): mixed {
            return $timestart;
        });
        $phases->register($this->tracer);
        $core->register($this->tracer);
        $timestart = 9.5;
    }

    private function tick(string $hook, mixed ...$args): void
    {
        $this->clock->advance(1_000_000);
        $this->hooks->fire($hook, null, ...$args);
    }

    /** @return array<string, array{int, int}> name => [start, end] of the root's children, in dispatch order */
    private function phases(): array
    {
        $windows = [];
        foreach ($this->processor->spans as $span) {
            $windows[$span->name] = [$span->startEpochNanos, $span->endEpochNanos];
            $this->assertTrue($span->parentSpanId?->equals($this->tracer->getRootSpan()->getSpanId()) ?? false, $span->name . ' is a root child');
        }

        return $windows;
    }

    private function marker(): PreinitializedHook
    {
        $marker = $this->registry->get(self::MARKER_HOOK);
        $this->assertInstanceOf(PreinitializedHook::class, $marker);

        return $marker;
    }

    /** What WP_Textdomain_Registry::init() does, at l.480 of wp-settings.php. */
    private function registryAdd(): void
    {
        $this->clock->advance(1_000_000);
        $registry = new \WP_Textdomain_Registry();
        $this->marker()->add_filter(self::MARKER_HOOK, [$registry, 'invalidate_mo_files_cache'], 10, 2);
    }

    #[Test]
    public function theTrunkBoundariesAreDeclaredInLoadOrder(): void
    {
        $trunk = \array_slice($this->collector->boundaries(), 0, 10);

        $this->assertSame(
            [
                ['mu_plugin_loaded:start', ['wp.bootstrap'], 'wp.plugins', true],
                ['network_plugin_loaded:start', ['wp.bootstrap'], 'wp.plugins', true],
                ['muplugins_loaded:start', ['wp.bootstrap'], 'wp.plugins', true],
                ['mu_plugin_loaded:end', ['wp.bootstrap'], 'wp.plugins', false],
                ['muplugins_loaded:start', ['wp.bootstrap'], 'wp.plugins', false],
                ['plugins_loaded:end', ['wp.plugins'], 'wp.theme', false],
                ['after_setup_theme:end', ['wp.theme'], 'wp.init', false],
                ['init:end', ['wp.init'], 'wp.loaded', false],
                ['wp_loaded:end', ['wp.loaded'], null, false],
            ],
            \array_map(static fn (Boundary $boundary): array => [$boundary->mark->name, $boundary->from, $boundary->to, $boundary->timestamp instanceof \Closure], \array_slice($trunk, 0, 9)),
        );
        foreach (\array_slice($trunk, 0, 9) as $boundary) {
            $this->assertTrue($boundary->isClosing);
            $this->assertNull($boundary->name);
            $this->assertNull($boundary->constant);
            $this->assertSame([], $boundary->contexts);
        }
        $this->assertSame('shutdown:start', $trunk[9]->mark->name);
    }

    #[Test]
    public function theNeutralStretchIsNamedAtTheShutdownAfterThreeContexts(): void
    {
        $names = \array_slice($this->collector->boundaries(), 9);

        $this->assertSame(
            [
                ['shutdown:start', ['cron'], 'wp.cron'],
                ['shutdown:start', ['login'], 'wp.login'],
                ['shutdown:start', ['xmlrpc'], 'wp.xmlrpc'],
            ],
            \array_map(static fn (Boundary $boundary): array => [$boundary->mark->name, $boundary->contexts, $boundary->name], $names),
        );
        foreach ($names as $boundary) {
            $this->assertSame([null], $boundary->from);
            $this->assertFalse($boundary->isClosing, 'a name only: the shutdown:start mark closes the stretch');
            $this->assertNull($boundary->constant);
        }
    }

    #[Test]
    public function theTrunkIsContiguousAndWithoutACandidateWpBootstrapEndsWithTheFirstMustUsePlugin(): void
    {
        $this->trunk();

        $this->tick('mu_plugin_loaded', '/srv/wp-content/mu-plugins/first.php');
        $this->tick('mu_plugin_loaded', '/srv/wp-content/mu-plugins/second.php');
        $this->tick('muplugins_loaded');
        $this->tick('plugins_loaded');
        $this->tick('setup_theme');
        $this->tick('after_setup_theme');
        $this->tick('init');
        $this->tick('wp_loaded');
        $this->tick('shutdown');

        $this->assertSame([
            'wp.bootstrap' => [9_000_000_000, 10_001_000_000],
            'wp.plugins' => [10_001_000_000, 10_004_000_000],
            'wp.theme' => [10_004_000_000, 10_006_000_000],
            'wp.init' => [10_006_000_000, 10_007_000_000],
            'wp.loaded' => [10_007_000_000, 10_008_000_000],
        ], $this->phases(), 'the stretch after wp_loaded is unnamed: root time');
        $this->assertSame(10_001_000_000, $this->marks->get(Mark::BOOTSTRAP_END));
        $this->assertSame('wp.shutdown', $this->tracer->getCurrentSpan()->getName());
        $this->assertSame(10_009_000_000, $this->tracer->getCurrentSpan()->getStartEpochNanos());
    }

    #[Test]
    public function withoutMustUsePluginsOrACandidateWpBootstrapEndsWhenMuPluginsLoadedStarts(): void
    {
        $this->trunk();

        $this->tick('network_plugin_loaded', '/srv/wp-content/plugins/network/network.php');
        $this->clock->advance(1_000_000);
        $this->hooks->fire('muplugins_loaded', \PHP_INT_MIN);
        $this->clock->advance(1_000_000);
        $this->hooks->fire('muplugins_loaded', \PHP_INT_MAX);
        $this->tick('mu_plugin_loaded', '/srv/wp-content/mu-plugins/late.php'); // fired by hand, later
        $this->tick('plugins_loaded');

        $this->assertSame([
            'wp.bootstrap' => [9_000_000_000, 10_002_000_000],
            'wp.plugins' => [10_002_000_000, 10_005_000_000],
        ], $this->phases(), 'the muplugins_loaded callbacks are in wp.plugins');
        $this->assertSame(10_003_000_000, $this->marks->get('muplugins_loaded:end'));
        $this->assertSame(10_002_000_000, $this->marks->get(Mark::BOOTSTRAP_END));
    }

    /** @return iterable<string, array{string, mixed}> the hook that fixes the boundary and the argument it passes */
    public static function fixingHooks(): iterable
    {
        yield 'the first must-use plugin' => ['mu_plugin_loaded', '/srv/wp-content/mu-plugins/first.php'];
        yield 'the first network plugin' => ['network_plugin_loaded', '/srv/wp-content/plugins/network/network.php'];
        yield 'muplugins_loaded' => ['muplugins_loaded', null];
    }

    #[Test]
    #[DataProvider('fixingHooks')]
    public function theRegistryAddIsACandidateAndTheBoundaryIsFixedAtItsTime(string $hook, mixed $argument): void
    {
        $this->trunk();

        $this->registryAdd();
        $this->tick($hook, $argument);

        $this->assertSame(['wp.bootstrap' => [9_000_000_000, 10_001_000_000]], $this->phases());
        $this->assertSame(10_001_000_000, $this->marks->get(Mark::BOOTSTRAP_END));
        $this->assertInstanceOf(\WP_Hook::class, $this->registry->get(self::MARKER_HOOK), 'the add was forwarded');
    }

    /** @return iterable<string, array{mixed}> */
    public static function foreignCallbacks(): iterable
    {
        yield 'a function' => ['strlen'];
        yield 'another object\'s method' => [[new \ArrayObject(), 'count']];
    }

    #[Test]
    #[DataProvider('foreignCallbacks')]
    public function aForeignAddIsForwardedButIsNoCandidate(mixed $callback): void
    {
        $this->trunk();

        $this->clock->advance(1_000_000);
        $this->marker()->add_filter(self::MARKER_HOOK, $callback, 10, 1);
        $this->tick('wp_doing_ajax', false);
        $this->assertInstanceOf(\WP_Hook::class, $this->registry->get(self::MARKER_HOOK), 'no marker placed again over the real hook the add left');
        $this->tick('mu_plugin_loaded', '/srv/wp-content/mu-plugins/first.php');

        $this->assertSame(['wp.bootstrap' => [9_000_000_000, 10_003_000_000]], $this->phases(), 'the end of the first mu_plugin_loaded');
    }

    #[Test]
    public function preOptionSiteurlIsACandidateOnlyWhileWpContentUrlIsUndefinedAndTheLatestWins(): void
    {
        $this->trunk();

        $this->registryAdd();
        // What wp_plugin_directory_constants() reads right before the loop.
        $this->tick('pre_option_siteurl', false);
        $this->contentUrl = true; // it defined WP_CONTENT_URL: a must-use plugin calling site_url() is no candidate
        $this->tick('pre_option_siteurl', false);
        $this->tick('mu_plugin_loaded', '/srv/wp-content/mu-plugins/first.php');

        $this->assertSame(['wp.bootstrap' => [9_000_000_000, 10_002_000_000]], $this->phases());
    }

    #[Test]
    public function theCandidateCallbacksAndAMarkerStillInPlaceAreRemovedOnceTheBoundaryIsFixed(): void
    {
        $this->trunk();
        foreach (['enable_loading_object_cache_dropin' => 1, 'wp_doing_ajax' => 1, 'ms_loaded' => 0, 'pre_option_siteurl' => 1] as $hook => $acceptedArgs) {
            $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities($hook), $hook);
            $this->assertSame([$acceptedArgs], $this->hooks->acceptedArgs($hook), $hook);
        }
        $this->marker();

        $this->tick('muplugins_loaded');

        foreach (['enable_loading_object_cache_dropin', 'wp_doing_ajax', 'ms_loaded', 'pre_option_siteurl'] as $hook) {
            $this->assertFalse($this->hooks->has($hook), $hook . ' callback removed');
        }
        $this->assertNull($this->registry->get(self::MARKER_HOOK), 'the marker that neither an add nor a rebuild replaced is gone');
    }

    #[Test]
    public function aMarkerStillInPlaceThatSomethingWroteToIsSwappedOnceTheBoundaryIsFixed(): void
    {
        $this->trunk();
        $this->marker()[10]['manual'] = ['function' => 'strlen', 'accepted_args' => 1];

        $this->tick('muplugins_loaded');

        $hook = $this->registry->get(self::MARKER_HOOK);
        $this->assertInstanceOf(\WP_Hook::class, $hook);
        $this->assertSame(10, $hook->has_filter(self::MARKER_HOOK, 'strlen'));
    }

    #[Test]
    public function aRealHookLeftByTheRegistryAddStaysOnceTheBoundaryIsFixed(): void
    {
        $this->trunk();
        $this->registryAdd();
        $hook = $this->registry->get(self::MARKER_HOOK);

        $this->tick('mu_plugin_loaded', '/srv/wp-content/mu-plugins/first.php');

        $this->assertSame($hook, $this->registry->get(self::MARKER_HOOK));
        $this->assertCount(1, $this->registry->swaps, 'swapped once, by the add');
    }

    #[Test]
    public function registerPlacesTheMarkerOnlyWhereTheEntryIsAbsent(): void
    {
        $real = new \WP_Hook();
        $real->add_filter(self::MARKER_HOOK, 'strlen', 10, 1);
        $this->registry->entries[self::MARKER_HOOK] = $real;
        $this->core()->register($this->tracer);
        $this->assertSame($real, $this->registry->get(self::MARKER_HOOK), 'a real hook is never replaced');

        $this->registry->entries[self::MARKER_HOOK] = [10 => [['function' => 'strlen', 'accepted_args' => 1]]];
        $this->tick('wp_doing_ajax', false);
        $this->assertIsArray($this->registry->get(self::MARKER_HOOK), 'nor an early registration');

        $this->registry->remove(self::MARKER_HOOK);
        $this->collector->register($this->tracer);
        $this->assertInstanceOf(PreinitializedHook::class, $this->registry->get(self::MARKER_HOOK));
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function placingHooks(): iterable
    {
        yield 'enable_loading_object_cache_dropin, after advanced-cache.php\'s rebuild' => ['enable_loading_object_cache_dropin', true];
        yield 'wp_doing_ajax, after object-cache.php\'s rebuild' => ['wp_doing_ajax', false];
        yield 'ms_loaded, on a multisite' => ['ms_loaded', null];
    }

    #[Test]
    #[DataProvider('placingHooks')]
    public function theMarkerIsPlacedAgainOverTheEmptyWpHookARebuildLeft(string $hook, mixed $argument): void
    {
        $this->trunk();
        $marker = $this->marker();
        $this->hooks->fire($hook, null, $argument);
        $this->assertSame($marker, $this->marker(), 'idempotent: a marker in place stays');

        $this->registry->rebuild(); // what wp-settings.php does after a drop-in
        $this->assertInstanceOf(\WP_Hook::class, $this->registry->get(self::MARKER_HOOK));
        $this->hooks->fire($hook, null, $argument);

        $this->assertNotSame($marker, $this->marker());
        $this->registryAdd();
        $this->tick('mu_plugin_loaded', '/srv/wp-content/mu-plugins/first.php');
        $this->assertSame(10_001_000_000, $this->marks->get(Mark::BOOTSTRAP_END), 'the marker placed again saw the add');
    }

    #[Test]
    public function aBootBeforePluginPhpGetsItsMarkerBackAfterThePluginPhpRebuild(): void
    {
        // wp-hook-kit's fallback: plain arrays in $wp_filter, the marker among them, until plugin.php rebuilds them.
        $this->trunk();
        $this->registry->entries['init'] = [10 => [['function' => 'strlen', 'accepted_args' => 1]]];

        $this->registry->rebuild();
        $this->assertInstanceOf(\WP_Hook::class, $this->registry->get(self::MARKER_HOOK));
        $this->tick('wp_doing_ajax', false); // wp_debug_mode(), l.85

        $this->registryAdd();
        $this->tick('mu_plugin_loaded', '/srv/wp-content/mu-plugins/first.php');
        $this->assertSame(10_002_000_000, $this->marks->get(Mark::BOOTSTRAP_END));
    }

    #[Test]
    public function aThrowingRecorderInsideTheMarkerIsLoggedOnceWhileTheAddIsStillForwarded(): void
    {
        $logger = new TestLogger();
        $this->registry = new RecordingHookRegistry(new Rescue($logger));
        $clock = new class implements ClockInterface {
            public function now(): int
            {
                throw new \RuntimeException('clock failure');
            }
        };
        $this->core($clock)->register($this->tracer);
        $registry = new \WP_Textdomain_Registry();

        $this->marker()->add_filter(self::MARKER_HOOK, [$registry, 'invalidate_mo_files_cache'], 10, 2);

        $hook = $this->registry->get(self::MARKER_HOOK);
        $this->assertInstanceOf(\WP_Hook::class, $hook);
        $this->assertSame(10, $hook->has_filter(self::MARKER_HOOK, [$registry, 'invalidate_mo_files_cache']));
        $this->assertCount(1, $logger->records);
        $this->assertStringContainsString('clock failure', (string) $logger->records[0]['message']);
    }

    #[Test]
    public function theShutdownMarkOpensTheShutdownSpanAtTheMarkTimestamp(): void
    {
        $this->collector->register($this->tracer);
        $this->marks->record(Mark::start('shutdown')->name, 10_500_000_000);

        $span = $this->tracer->getCurrentSpan();
        $this->assertSame('wp.shutdown', $span->getName());
        $this->assertSame(SpanKind::Internal, $span->getKind());
        $this->assertSame(10_500_000_000, $span->getStartEpochNanos());
        $this->assertTrue($span->getParentSpanId()?->equals($this->tracer->getRootSpan()->getSpanId()) ?? false);

        $this->tracer->end(11_000_000_000);
        $this->assertSame(['wp.shutdown', 'GET'], \array_map(static fn (SpanData $s): string => $s->name, $this->processor->spans));
    }

    #[Test]
    public function aTracerEndedBeforeTheShutdownMarkOpensNoShutdownSpan(): void
    {
        $this->collector->register($this->tracer);
        $this->tracer->end(10_400_000_000);

        $this->marks->record(Mark::start('shutdown')->name, 10_500_000_000);

        $this->assertSame(['GET'], \array_map(static fn (SpanData $s): string => $s->name, $this->processor->spans));
    }

    #[Test]
    public function registeringTwiceThrows(): void
    {
        $this->collector->register($this->tracer);

        $this->expectException(LogicException::class);

        $this->collector->register($this->tracer);
    }

    /** @return iterable<string, array{mixed}> */
    public static function lateTimestarts(): iterable
    {
        yield 'a float, as timer_start() sets it' => [9.5];
        yield 'an integer' => [9];
    }

    #[Test]
    #[DataProvider('lateTimestarts')]
    public function aLateBootPlacesNoMarkerAndAddsNoCandidateCallback(mixed $timestart): void
    {
        // Booted from a plugin: the boundary is never fixed, so nothing would ever remove them.
        $this->timestart = $timestart;

        $this->collector->register($this->tracer);

        $this->assertNull($this->registry->get(self::MARKER_HOOK));
        foreach (['enable_loading_object_cache_dropin', 'wp_doing_ajax', 'ms_loaded', 'pre_option_siteurl'] as $hook) {
            $this->assertFalse($this->hooks->has($hook), $hook);
        }
        $this->marks->record(Mark::start('shutdown')->name, 10_500_000_000);
        $this->assertSame('wp.shutdown', $this->tracer->getCurrentSpan()->getName(), 'wp.shutdown still opens');
    }

    /** @return iterable<string, array{mixed}> */
    public static function earlyTimestarts(): iterable
    {
        yield 'zero' => [0.0];
        yield 'a string' => ['9.5'];
    }

    #[Test]
    #[DataProvider('earlyTimestarts')]
    public function aTimestartThatIsNoPositiveNumberIsNoLateBoot(mixed $timestart): void
    {
        $this->timestart = $timestart;

        $this->collector->register($this->tracer);

        $this->marker();
        $this->assertTrue($this->hooks->has('pre_option_siteurl'));
    }
}
