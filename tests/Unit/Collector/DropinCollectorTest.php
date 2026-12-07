<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\CoreCollector;
use n5s\WpObservability\Collector\DropinCollector;
use n5s\WpObservability\Collector\PhaseCollector;
use n5s\WpObservability\Collector\PreinitializedHook;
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

/** The drop-in spans through the fake registry, whose rebuild() is the one wp-settings.php runs after each include. */
final class DropinCollectorTest extends TestCase
{
    private const int T0 = 10_000_000_000;

    private const string ADVANCED = 'wp_observability_advanced_cache';

    private const string OBJECT = 'wp_observability_object_cache';

    private RecordingHooks $hooks;

    private RecordingHookRegistry $registry;

    private Marks $marks;

    private TestClock $clock;

    private RecordingProcessor $processor;

    private Tracer $tracer;

    /** @var array<string, true> the drop-in files the injected reader finds */
    private array $files = ['advanced-cache.php' => true, 'object-cache.php' => true];

    private bool $cacheInit = false;

    /** What the injected reader of WordPress's $timestart answers at register(): null before wp-settings.php. */
    private mixed $timestart = null;

    public static function setUpBeforeClass(): void
    {
        // Without WordPress (composer test:unit) the fake registry's WP_Hook is this stub; under Mantle the real class.
        require_once __DIR__ . '/../../Support/stubs/wordpress.php';
    }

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

    private function collector(?SpansLimit $limit = null): DropinCollector
    {
        $collector = new DropinCollector(
            $this->hooks,
            $this->marks,
            $this->clock,
            $limit ?? new SpansLimit(),
            $this->registry,
            fn (string $file): bool => isset($this->files[$file]),
            function (string $function): bool {
                $this->assertSame('wp_cache_init', $function);

                return $this->cacheInit;
            },
            fn (): mixed => $this->timestart,
        );
        $collector->register($this->tracer);

        return $collector;
    }

    private function filter(string $hook, mixed $value, int $after = 1_000_000): void
    {
        $this->clock->advance($after);
        $this->hooks->fire($hook, null, $value);
    }

    /** The include, then the rebuild right after it. */
    private function load(int $duration = 2_000_000): void
    {
        $this->clock->advance($duration);
        $this->registry->rebuild();
    }

    /** @return array<string, array{int, int}> name => [start, end] of every span but the root, after the tracer ended */
    private function windows(): array
    {
        $this->tracer->end();
        $windows = [];
        foreach ($this->processor->spans as $span) {
            if ($span->name !== 'GET') {
                $windows[$span->name] = [$span->startEpochNanos, $span->endEpochNanos];
            }
        }

        return $windows;
    }

    #[Test]
    public function aLoadedAdvancedCacheGetsASpanFromItsFilterToTheRebuild(): void
    {
        $this->collector();

        $this->filter('enable_loading_advanced_cache_dropin', true);
        $this->assertInstanceOf(PreinitializedHook::class, $this->registry->get(self::ADVANCED));
        $this->load();

        $this->assertNull($this->processor->get('advanced-cache.php'), 'recorded at the rebuild, waiting under the root for wp.bootstrap');
        $this->tracer->end();
        $span = $this->processor->get('advanced-cache.php');
        $this->assertInstanceOf(SpanData::class, $span);
        $this->assertSame([self::T0 + 1_000_000, self::T0 + 3_000_000], [$span->startEpochNanos, $span->endEpochNanos]);
        $this->assertSame(SpanKind::Internal, $span->kind);
        $this->assertSame(['wp.component.type' => 'dropin', 'wp.component.name' => 'advanced-cache.php'], $span->attributes->toArray());
    }

    #[Test]
    public function theFilterCallbackRunsLastWithOneArgument(): void
    {
        $this->collector();

        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('enable_loading_advanced_cache_dropin'));
        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('enable_loading_object_cache_dropin'));
        $this->filter('enable_loading_advanced_cache_dropin', false);
        $this->filter('enable_loading_object_cache_dropin', false);

        // The armings left once they had armed.
        $this->assertSame([\PHP_INT_MAX], $this->hooks->priorities('enable_loading_advanced_cache_dropin'));
        $this->assertSame([1], $this->hooks->acceptedArgs('enable_loading_advanced_cache_dropin'));
        $this->assertSame([1], $this->hooks->acceptedArgs('enable_loading_object_cache_dropin'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function refusals(): iterable
    {
        yield 'false, as WP-CLI filters it' => [false];
        yield 'another falsy value' => [0];
    }

    #[Test]
    #[DataProvider('refusals')]
    public function aFilteredFalsePlacesNoMarker(mixed $value): void
    {
        $this->collector();

        $this->filter('enable_loading_advanced_cache_dropin', $value);
        $this->filter('enable_loading_object_cache_dropin', $value);

        $this->assertSame([], $this->registry->entries);
    }

    #[Test]
    public function aTruthyValueOtherThanTrueLoadsTheFileAsWordPressDoes(): void
    {
        $this->collector();

        $this->filter('enable_loading_advanced_cache_dropin', 1);

        $this->assertInstanceOf(PreinitializedHook::class, $this->registry->get(self::ADVANCED));
    }

    #[Test]
    public function aMissingFilePlacesNoMarker(): void
    {
        $this->files = [];
        $this->collector();

        $this->filter('enable_loading_advanced_cache_dropin', true);
        $this->filter('enable_loading_object_cache_dropin', true);

        $this->assertSame([], $this->registry->entries);
    }

    #[Test]
    public function anObjectCacheLoadedAlreadyPlacesNoMarker(): void
    {
        $this->cacheInit = true; // an advanced-cache.php loaded object-cache.php
        $this->collector();

        $this->filter('enable_loading_object_cache_dropin', true);

        $this->assertNull($this->registry->get(self::OBJECT));
    }

    #[Test]
    public function aLoadedObjectCacheGetsASpanAndItsLeftoverGoesAtTheEndOfWpBootstrap(): void
    {
        $this->collector();

        $this->filter('enable_loading_object_cache_dropin', true);
        $this->load(3_000_000);
        $this->assertInstanceOf(\WP_Hook::class, $this->registry->get(self::OBJECT), 'the rebuild left an empty WP_Hook');
        $this->marks->record(Mark::BOOTSTRAP_END, self::T0 + 5_000_000);

        $this->assertNull($this->registry->get(self::OBJECT));
        $this->assertSame(['object-cache.php' => [self::T0 + 1_000_000, self::T0 + 4_000_000]], $this->windows());
    }

    #[Test]
    public function theAdvancedCacheLeftoverGoesAtTheObjectCacheFilter(): void
    {
        $this->collector();
        $this->filter('enable_loading_advanced_cache_dropin', true);
        $this->load();
        $this->assertInstanceOf(\WP_Hook::class, $this->registry->get(self::ADVANCED));

        $this->filter('enable_loading_object_cache_dropin', false);

        $this->assertNull($this->registry->get(self::ADVANCED));
        $this->assertSame(['advanced-cache.php'], \array_keys($this->windows()));
    }

    #[Test]
    public function aStuckAdvancedCacheMarkerGoesWithoutASpan(): void
    {
        $collector = $this->collector();
        // A filter returning false after ours, or a loader without global $wp_filter: no rebuild iterates the marker.
        $this->filter('enable_loading_advanced_cache_dropin', true);

        $this->filter('enable_loading_object_cache_dropin', false);
        $collector->end();

        $this->assertNull($this->registry->get(self::ADVANCED));
        $this->assertSame([], $this->windows());
    }

    #[Test]
    public function aStuckObjectCacheMarkerGoesWithoutASpanAtTheEndOfWpBootstrap(): void
    {
        $collector = $this->collector();
        $this->filter('enable_loading_object_cache_dropin', true);

        $this->marks->record(Mark::BOOTSTRAP_END, self::T0 + 2_000_000);
        $this->registry->rebuild(); // a later rebuild finds nothing of ours
        $collector->end();

        $this->assertSame([], $this->registry->entries);
        $this->assertSame([], $this->windows());
    }

    #[Test]
    public function aPageCacheHitIsClosedByEndAndEndIsIdempotent(): void
    {
        $collector = $this->collector();
        $this->filter('enable_loading_advanced_cache_dropin', true);
        $this->clock->advance(5_000_000); // the cached page is sent, then exit

        $collector->end();
        $this->clock->advance(1_000_000);
        $collector->end();

        $this->assertSame(['advanced-cache.php' => [self::T0 + 1_000_000, self::T0 + 6_000_000]], $this->windows());
    }

    #[Test]
    public function endWithoutALoadInProgressRecordsNothing(): void
    {
        $collector = $this->collector();
        $collector->end();
        $this->filter('enable_loading_advanced_cache_dropin', true);
        $this->load();

        $collector->end();

        $this->assertSame(['advanced-cache.php'], \array_keys($this->windows()));
    }

    #[Test]
    public function endBeforeRegisterRecordsNothing(): void
    {
        $collector = new DropinCollector($this->hooks, $this->marks, $this->clock, new SpansLimit(), $this->registry);

        $collector->end();

        $this->assertSame([], $this->windows());
    }

    #[Test]
    public function aRefusedSpanIsCountedAsADropin(): void
    {
        $limit = new SpansLimit(0);
        $collector = $this->collector($limit);

        $this->filter('enable_loading_advanced_cache_dropin', true);
        $this->load();
        $this->filter('enable_loading_object_cache_dropin', true);
        $collector->end();

        $this->assertSame(['dropin' => 2], $limit->getDroppedCounts());
        $this->assertSame([], $this->windows());
    }

    #[Test]
    public function aShortLoadIsKeptWhateverTheMinimumsAndStillTakesAPlace(): void
    {
        // Room for one span: the first load takes it, however short; the second one is past the limit.
        $limit = new SpansLimit(1, ['dropin' => \PHP_INT_MAX, 'plugin' => \PHP_INT_MAX]);
        $this->collector($limit);

        $this->filter('enable_loading_advanced_cache_dropin', true);
        $this->load(1);
        $this->filter('enable_loading_object_cache_dropin', true);
        $this->load();

        $this->assertSame(['advanced-cache.php' => [self::T0 + 1_000_000, self::T0 + 1_000_001]], $this->windows());
        $this->assertSame(['dropin' => 1], $limit->getDroppedCounts());
    }

    #[Test]
    public function aShortPageCacheHitIsKeptWhateverTheMinimums(): void
    {
        // A hit writes no root counter: a filtered span would hide it uncounted.
        $limit = new SpansLimit(10, ['dropin' => \PHP_INT_MAX, 'plugin' => \PHP_INT_MAX]);
        $collector = $this->collector($limit);
        $this->filter('enable_loading_advanced_cache_dropin', true);
        $this->clock->advance(1);

        $collector->end();

        $this->assertSame(['advanced-cache.php' => [self::T0 + 1_000_000, self::T0 + 1_000_001]], $this->windows());
        $this->assertSame([], $limit->getDroppedCounts());
    }

    #[Test]
    public function anEndedTracerGetsNoSpanAndConsumesNothing(): void
    {
        $limit = new SpansLimit(0);
        $collector = $this->collector($limit);
        $this->filter('enable_loading_advanced_cache_dropin', true);
        $this->tracer->end();

        $collector->end();

        $this->assertSame([], $limit->getDroppedCounts());
        $this->assertNull($this->processor->get('advanced-cache.php'));
    }

    #[Test]
    public function theDefaultReadersFindNoDropinInTheTestInstall(): void
    {
        // Unit suite: no WP_CONTENT_DIR. Mantle: tmp/wordpress/wp-content holds neither file, and wp_cache_init() exists.
        // $timestart read as unset, as before wp-settings.php: Mantle sets it.
        (new DropinCollector($this->hooks, $this->marks, $this->clock, new SpansLimit(), $this->registry, timestart: static fn (): mixed => null))->register($this->tracer);

        $this->filter('enable_loading_advanced_cache_dropin', true);
        $this->assertSame([], $this->registry->entries, 'no advanced-cache.php');
        $this->filter('enable_loading_object_cache_dropin', true);
        $this->assertSame([], $this->registry->entries, 'no object-cache.php to load');
    }

    /**
     * Bootstrap's order: the phase collector booted before wp-settings.php, this collector, the core one.
     *
     * @return array{PhaseCollector, DropinCollector} both, for their end()
     */
    private function chain(): array
    {
        $timestart = null;
        $core = new CoreCollector($this->marks, $this->hooks, $this->clock, $this->registry, static fn (): bool => false, static fn (): mixed => null);
        $phases = new PhaseCollector($core->boundaries(), [], $this->marks, $this->clock, $this->hooks, 'wp.bootstrap', static function () use (&$timestart): mixed {
            return $timestart;
        });
        $phases->register($this->tracer);
        $collector = $this->collector();
        $core->register($this->tracer);
        $timestart = 9.5;

        return [$phases, $collector];
    }

    /** @return array<string, string> each span's parent name */
    private function parents(): array
    {
        $this->tracer->end();
        $names = [];
        foreach ($this->processor->spans as $span) {
            $names[$span->spanId->toString()] = $span->name;
        }
        $parents = [];
        foreach ($this->processor->spans as $span) {
            $parents[$span->name] = $names[$span->parentSpanId?->toString() ?? ''] ?? '';
        }

        return $parents;
    }

    #[Test]
    public function bothDropinsAreAdoptedByWpBootstrap(): void
    {
        $this->chain();

        $this->filter('enable_loading_advanced_cache_dropin', true);
        $this->load();
        $this->filter('enable_loading_object_cache_dropin', true);
        $this->load();
        $this->filter('pre_option_siteurl', false);
        $this->filter('muplugins_loaded', null);

        $parents = $this->parents();
        $this->assertSame('wp.bootstrap', $parents['advanced-cache.php']);
        $this->assertSame('wp.bootstrap', $parents['object-cache.php']);
        $this->assertSame([], \array_intersect([self::ADVANCED, self::OBJECT], \array_keys($this->registry->entries)), 'no leftover');
    }

    #[Test]
    public function aPageCacheHitClosedBeforeWpBootstrapIsAdoptedByIt(): void
    {
        [$phases, $collector] = $this->chain();
        $this->filter('enable_loading_advanced_cache_dropin', true);
        $this->clock->advance(5_000_000);

        // ShutdownHandler::handleShutdown()'s order.
        $collector->end();
        $phases->end();

        $this->assertSame('wp.bootstrap', $this->parents()['advanced-cache.php']);
    }

    #[Test]
    public function anAdvancedCacheFilterAppliedAfterTheWindowPlacesNoMarker(): void
    {
        $collector = $this->collector();
        $this->filter('enable_loading_advanced_cache_dropin', true);
        $this->load();
        $this->filter('enable_loading_object_cache_dropin', false); // the first early hook after advanced-cache.php

        // WP_Site_Health::check_for_page_caching(), from its REST test or the scheduled check.
        $this->filter('enable_loading_advanced_cache_dropin', true);
        $collector->end();

        $this->assertNull($this->registry->get(self::ADVANCED));
        $this->assertSame(['advanced-cache.php'], \array_keys($this->windows()), 'the real load only');
    }

    #[Test]
    public function anObjectCacheFilterAppliedAgainIsIgnored(): void
    {
        $collector = $this->collector();
        $this->filter('enable_loading_object_cache_dropin', false);
        $this->filter('enable_loading_advanced_cache_dropin', true);
        $this->assertNull($this->registry->get(self::ADVANCED), 'the window closed already');

        $this->filter('enable_loading_object_cache_dropin', true); // a plugin applying it at runtime
        $collector->end();

        $this->assertSame([], $this->registry->entries);
        $this->assertSame([], $this->windows());
    }

    /** @return iterable<string, array{mixed}> */
    public static function lateTimestarts(): iterable
    {
        yield 'a float, as timer_start() sets it' => [9.5];
        yield 'an integer' => [9];
    }

    #[Test]
    #[DataProvider('lateTimestarts')]
    public function aLateBootRegistersNothing(mixed $timestart): void
    {
        // Booted from a plugin: wp-settings.php ran timer_start() already, and no drop-in will load anymore.
        $this->timestart = $timestart;
        $collector = $this->collector();

        $this->assertFalse($this->hooks->has('enable_loading_advanced_cache_dropin'));
        $this->assertFalse($this->hooks->has('enable_loading_object_cache_dropin'));
        $this->marks->record(Mark::BOOTSTRAP_END, self::T0);
        $collector->end();
        $this->assertSame([], $this->windows());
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
        $this->collector();

        $this->filter('enable_loading_advanced_cache_dropin', true);

        $this->assertInstanceOf(PreinitializedHook::class, $this->registry->get(self::ADVANCED));
    }
}
