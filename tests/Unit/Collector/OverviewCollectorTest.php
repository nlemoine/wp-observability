<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\OverviewCollector;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Trace\Span;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class OverviewCollectorTest extends TestCase
{
    private mixed $wpdb = null;

    private bool $hadWpdb = false;

    private mixed $objectCache = null;

    private bool $hadObjectCache = false;

    private RecordingHooks $hooks;

    private Tracer $tracer;

    private Span $root;

    /** The getrusage() readings the collector took. */
    private int $readings = 0;

    protected function setUp(): void
    {
        // Under the Mantle bootstrap this is the real connection: put back in tearDown().
        $this->hadWpdb = \array_key_exists('wpdb', $GLOBALS);
        $this->wpdb = $GLOBALS['wpdb'] ?? null;
        $this->hadObjectCache = \array_key_exists('wp_object_cache', $GLOBALS);
        $this->objectCache = $GLOBALS['wp_object_cache'] ?? null;
        $this->hooks = new RecordingHooks();
        // Unsampled on purpose: the counters go on every request, exported or not.
        $this->tracer = new Tracer(new TestClock(10_000_000_000), TraceId::generate(), false);
        $this->root = $this->tracer->startSpan('GET', SpanKind::Server);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb']);
        if ($this->hadWpdb) {
            $GLOBALS['wpdb'] = $this->wpdb;
        }
        unset($GLOBALS['wp_object_cache']);
        if ($this->hadObjectCache) {
            $GLOBALS['wp_object_cache'] = $this->objectCache;
        }
    }

    /** A connection shaped like core's wpdb for what the collector reads: the public num_queries, which query() counts. */
    private static function connection(mixed $numQueries): object
    {
        return new class ($numQueries) {
            public function __construct(public mixed $num_queries) // phpcs:ignore Syde.NamingConventions.VariableName.SnakeCaseVar -- wpdb's property name.
            {
            }

            public function query(): void
            {
                \assert(\is_int($this->num_queries));
                ++$this->num_queries;
            }
        };
    }

    /** An object cache shaped like core's WP_Object_Cache for what the collector reads: the public cache_hits and cache_misses. */
    private static function objectCache(mixed $hits, mixed $misses): object
    {
        return new class ($hits, $misses) {
            // phpcs:disable Syde.NamingConventions.VariableName.SnakeCaseVar -- WP_Object_Cache's property names.
            public function __construct(
                public mixed $cache_hits,
                public mixed $cache_misses,
            ) {
            }

            // phpcs:enable Syde.NamingConventions.VariableName.SnakeCaseVar

            public function get(bool $found): void
            {
                \assert(\is_int($this->cache_hits) && \is_int($this->cache_misses));
                $found ? ++$this->cache_hits : ++$this->cache_misses;
            }
        };
    }

    private function register(SpansLimit $limit = new SpansLimit()): void
    {
        (new OverviewCollector($this->hooks, $limit))->register($this->tracer);
    }

    private function shutdown(SpansLimit $limit = new SpansLimit()): void
    {
        $this->register($limit);
        $this->hooks->fire('shutdown');
    }

    #[Test]
    public function theCountersGoOnTheRootAtTheEndOfShutdown(): void
    {
        $GLOBALS['wpdb'] = self::connection(42);
        $before = \memory_get_peak_usage(true);

        $this->shutdown();

        $this->assertSame(42, $this->root->getAttributes()->get('wp.db.num_queries'));
        $peak = $this->root->getAttributes()->get('php.memory.peak_bytes');
        $this->assertIsInt($peak);
        $this->assertGreaterThanOrEqual($before, $peak, 'the real peak, not the emalloc one');
        $this->assertLessThanOrEqual(\memory_get_peak_usage(true), $peak);
        $this->assertSame([\PHP_INT_MAX], $this->hooks->priorities('shutdown'), 'last, and the arming gone');
        $this->assertSame([0], $this->hooks->acceptedArgs('shutdown'));
    }

    #[Test]
    public function theCountersWaitForShutdownAndReadTheConnectionThen(): void
    {
        unset($GLOBALS['wpdb']);

        $this->register();

        $this->assertCount(0, $this->root->getAttributes(), 'nothing before shutdown');
        // wp-settings.php creates $wpdb after the package boots.
        $GLOBALS['wpdb'] = self::connection(3);
        $this->hooks->fire('shutdown');
        $this->assertSame(3, $this->root->getAttributes()->get('wp.db.num_queries'));
    }

    #[Test]
    public function queriesRunDuringShutdownAreCounted(): void
    {
        $connection = self::connection(10);
        $GLOBALS['wpdb'] = $connection;
        $this->register();
        // A plugin's queries on shutdown, hooked after the package booted, one of them last at PHP_INT_MAX.
        $this->hooks->addAction('shutdown', $connection->query(...), 10, 0);
        $this->hooks->addAction('shutdown', $connection->query(...), \PHP_INT_MAX, 0);

        $this->hooks->fire('shutdown');

        $this->assertSame(12, $this->root->getAttributes()->get('wp.db.num_queries'));
    }

    #[Test]
    public function aShutdownFiredAgainTakesTheLaterCounts(): void
    {
        $connection = self::connection(5);
        $GLOBALS['wpdb'] = $connection;
        $limit = new SpansLimit(0);
        $this->shutdown($limit);
        $this->assertSame(5, $this->root->getAttributes()->get('wp.db.num_queries'));
        $this->assertFalse($this->root->getAttributes()->has('wp.http.dropped_spans_count'));

        // A plugin firing the action again, from a shutdown function of its own, before the root ends.
        $connection->query();
        $connection->query();
        $limit->consume('http');
        $this->hooks->fire('shutdown');

        $this->assertSame(7, $this->root->getAttributes()->get('wp.db.num_queries'));
        $this->assertSame(1, $this->root->getAttributes()->get('wp.http.dropped_spans_count'));
    }

    #[Test]
    public function droppedSpansAreCountedByTypeOnlyWhenThereAreSome(): void
    {
        $limit = new SpansLimit(0);
        $limit->consume('db');
        $limit->consume('db');
        $limit->consume('http');

        $this->shutdown($limit);

        $this->assertSame(2, $this->root->getAttributes()->get('wp.db.dropped_spans_count'));
        $this->assertSame(1, $this->root->getAttributes()->get('wp.http.dropped_spans_count'));
        $this->assertFalse($this->root->getAttributes()->has('wp.plugin.dropped_spans_count'));
    }

    #[Test]
    public function theRefusedQueriesAndPluginLoadsAreTimedInMilliseconds(): void
    {
        $limit = new SpansLimit(10, ['db' => 5_000_000, 'plugin' => 1_000_000]);
        $limit->consume('db', 1_234_567);
        $limit->consume('db', 2_000_999);
        $limit->consume('plugin', 400_000);

        $this->shutdown($limit);

        $this->assertEqualsWithDelta(3.235, $this->root->getAttributes()->get('wp.db.dropped_spans_duration_ms'), \PHP_FLOAT_EPSILON, 'the sum, cut at the microsecond');
        $this->assertEqualsWithDelta(0.4, $this->root->getAttributes()->get('wp.plugin.dropped_spans_duration_ms'), \PHP_FLOAT_EPSILON);
    }

    /** Present as soon as a refused span was timed, even under a microsecond in all: absent means not timed. */
    #[Test]
    public function refusedSpansTimedUnderAMicrosecondWriteAZero(): void
    {
        $limit = new SpansLimit(0);
        $limit->consume('db', 0);
        $limit->consume('db', 999);

        $this->shutdown($limit);

        $this->assertTrue($this->root->getAttributes()->has('wp.db.dropped_spans_duration_ms'));
        $this->assertEqualsWithDelta(0.0, $this->root->getAttributes()->get('wp.db.dropped_spans_duration_ms'), \PHP_FLOAT_EPSILON);
    }

    /** A sum at the end of the int range is still written, and the counters after it too. */
    #[Test]
    public function aSaturatedSumIsWrittenAndCostsNoOtherCounter(): void
    {
        $GLOBALS['wpdb'] = self::connection(7);
        $limit = new SpansLimit(0);
        $limit->consume('db', \PHP_INT_MAX);
        $limit->consume('db', \PHP_INT_MAX);

        $this->shutdown($limit);

        $this->assertEqualsWithDelta(\intdiv(\PHP_INT_MAX, 1_000) / 1e3, $this->root->getAttributes()->get('wp.db.dropped_spans_duration_ms'), 1.0);
        $this->assertSame(7, $this->root->getAttributes()->get('wp.db.num_queries'));
    }

    #[Test]
    public function theTypesWhoseSpansNestAreCountedAndNotTimed(): void
    {
        $limit = new SpansLimit(0);
        foreach (['theme', 'block', 'custom', 'otel', 'http', 'dropin'] as $type) {
            $limit->consume($type, 2_000_000);
        }

        $this->shutdown($limit);

        foreach (['theme', 'block', 'custom', 'otel', 'http', 'dropin'] as $type) {
            $this->assertSame(1, $this->root->getAttributes()->get(\sprintf('wp.%s.dropped_spans_count', $type)));
            $this->assertFalse($this->root->getAttributes()->has(\sprintf('wp.%s.dropped_spans_duration_ms', $type)), $type);
        }
    }

    #[Test]
    public function aRefusedQueryWithoutADurationIsNotTimed(): void
    {
        $limit = new SpansLimit(0);
        $limit->consume('db');

        $this->shutdown($limit);

        $this->assertSame(1, $this->root->getAttributes()->get('wp.db.dropped_spans_count'));
        $this->assertFalse($this->root->getAttributes()->has('wp.db.dropped_spans_duration_ms'));
        $this->assertFalse($this->root->getAttributes()->has('wp.plugin.dropped_spans_duration_ms'));
    }

    #[Test]
    public function aCompleteTraceHasNoDroppedCount(): void
    {
        $limit = new SpansLimit(1);
        $limit->consume('plugin');

        $this->shutdown($limit);

        $this->assertFalse($this->root->getAttributes()->has('wp.db.dropped_spans_count'));
        $this->assertFalse($this->root->getAttributes()->has('wp.http.dropped_spans_count'));
        $this->assertFalse($this->root->getAttributes()->has('wp.plugin.dropped_spans_count'));
    }

    #[Test]
    public function withoutAConnectionThereIsNoQueryCount(): void
    {
        unset($GLOBALS['wpdb']);

        $this->shutdown();

        $this->assertFalse($this->root->getAttributes()->has('wp.db.num_queries'));
        $this->assertTrue($this->root->getAttributes()->has('php.memory.peak_bytes'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function notAQueryCount(): iterable
    {
        yield 'not an object' => ['wpdb'];
        yield 'no num_queries' => [new \stdClass()];
        yield 'a numeric string' => [self::connection('42')];
        yield 'null' => [self::connection(null)];
        yield 'protected num_queries' => [
            new class {
                protected int $num_queries = 3; // phpcs:ignore Syde.NamingConventions.VariableName.SnakeCaseVar -- wpdb's property name.
            },
        ];
    }

    #[Test]
    #[DataProvider('notAQueryCount')]
    public function aConnectionWithoutAnIntegerCountGivesNoQueryCount(mixed $connection): void
    {
        $GLOBALS['wpdb'] = $connection;

        $this->shutdown();

        $this->assertFalse($this->root->getAttributes()->has('wp.db.num_queries'));
        $this->assertTrue($this->root->getAttributes()->has('php.memory.peak_bytes'));
    }

    #[Test]
    public function theObjectCacheCountsGoOnTheRoot(): void
    {
        $GLOBALS['wpdb'] = self::connection(42);
        $GLOBALS['wp_object_cache'] = self::objectCache(120, 7);

        $this->shutdown();

        $this->assertSame(120, $this->root->getAttributes()->get('wp.object_cache.hits'));
        $this->assertSame(7, $this->root->getAttributes()->get('wp.object_cache.misses'));
        $this->assertSame(42, $this->root->getAttributes()->get('wp.db.num_queries'));
    }

    #[Test]
    public function aCacheNeverReadCountsZero(): void
    {
        $GLOBALS['wp_object_cache'] = self::objectCache(0, 0);

        $this->shutdown();

        $this->assertSame(0, $this->root->getAttributes()->get('wp.object_cache.hits'));
        $this->assertSame(0, $this->root->getAttributes()->get('wp.object_cache.misses'));
    }

    #[Test]
    public function cacheReadsDuringShutdownAreCountedAndAShutdownFiredAgainTakesTheLaterCounts(): void
    {
        unset($GLOBALS['wp_object_cache']);
        $this->register();
        // wp-settings.php starts the object cache after the package boots.
        $cache = self::objectCache(10, 2);
        $GLOBALS['wp_object_cache'] = $cache;
        $this->hooks->addAction('shutdown', static fn () => $cache->get(true), 10, 0);
        $this->hooks->addAction('shutdown', static fn () => $cache->get(false), \PHP_INT_MAX, 0);

        $this->hooks->fire('shutdown');

        $this->assertSame(11, $this->root->getAttributes()->get('wp.object_cache.hits'));
        $this->assertSame(3, $this->root->getAttributes()->get('wp.object_cache.misses'));

        $this->hooks->fire('shutdown');

        $this->assertSame(12, $this->root->getAttributes()->get('wp.object_cache.hits'));
        $this->assertSame(4, $this->root->getAttributes()->get('wp.object_cache.misses'));
    }

    #[Test]
    public function withoutAnObjectCacheThereAreNoCacheCounts(): void
    {
        unset($GLOBALS['wp_object_cache']);
        $GLOBALS['wpdb'] = self::connection(1);

        $this->shutdown();

        $this->assertFalse($this->root->getAttributes()->has('wp.object_cache.hits'));
        $this->assertFalse($this->root->getAttributes()->has('wp.object_cache.misses'));
        $this->assertSame(1, $this->root->getAttributes()->get('wp.db.num_queries'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function notCacheCounts(): iterable
    {
        yield 'not an object' => ['cache'];
        yield 'no counts' => [new \stdClass()];
        yield 'numeric strings' => [self::objectCache('120', '7')];
        yield 'floats' => [self::objectCache(120.0, 7.0)];
        yield 'nulls' => [self::objectCache(null, null)];
        yield 'protected counts' => [
            new class {
                protected int $cache_hits = 3; // phpcs:ignore Syde.NamingConventions.VariableName.SnakeCaseVar -- WP_Object_Cache's property name.

                protected int $cache_misses = 1; // phpcs:ignore Syde.NamingConventions.VariableName.SnakeCaseVar -- WP_Object_Cache's property name.
            },
        ];
    }

    #[Test]
    #[DataProvider('notCacheCounts')]
    public function anObjectCacheWithoutIntegerCountsGivesNoCacheCounts(mixed $cache): void
    {
        $GLOBALS['wp_object_cache'] = $cache;

        $this->shutdown();

        $this->assertFalse($this->root->getAttributes()->has('wp.object_cache.hits'));
        $this->assertFalse($this->root->getAttributes()->has('wp.object_cache.misses'));
        $this->assertTrue($this->root->getAttributes()->has('php.memory.peak_bytes'));
    }

    #[Test]
    public function eachCacheCountIsReadOnItsOwn(): void
    {
        $GLOBALS['wp_object_cache'] = self::objectCache(5, null);
        $this->shutdown();
        $this->assertSame(5, $this->root->getAttributes()->get('wp.object_cache.hits'));
        $this->assertFalse($this->root->getAttributes()->has('wp.object_cache.misses'));
    }

    #[Test]
    public function aMissCountAloneIsRead(): void
    {
        $GLOBALS['wp_object_cache'] = self::objectCache('many', 9);

        $this->shutdown();

        $this->assertFalse($this->root->getAttributes()->has('wp.object_cache.hits'));
        $this->assertSame(9, $this->root->getAttributes()->get('wp.object_cache.misses'));
    }

    /** A drop-in may keep its counts behind magic accessors, as core's class does for its other properties. */
    #[Test]
    public function countsBehindMagicAccessorsAreRead(): void
    {
        $GLOBALS['wp_object_cache'] = new class {
            public function __isset(string $name): bool
            {
                return \in_array($name, ['cache_hits', 'cache_misses'], true);
            }

            public function __get(string $name): int
            {
                return $name === 'cache_hits' ? 30 : 4;
            }
        };

        $this->shutdown();

        $this->assertSame(30, $this->root->getAttributes()->get('wp.object_cache.hits'));
        $this->assertSame(4, $this->root->getAttributes()->get('wp.object_cache.misses'));
    }

    /** The object cache is read last: a drop-in that throws from its accessors costs its own counts only. */
    #[Test]
    public function anObjectCacheThatThrowsLeavesTheOtherCounters(): void
    {
        $GLOBALS['wpdb'] = self::connection(8);
        $limit = new SpansLimit(0);
        $limit->consume('http');
        $GLOBALS['wp_object_cache'] = new class {
            public function __isset(string $name): bool
            {
                throw new \RuntimeException('object cache failure');
            }
        };

        try {
            $this->shutdown($limit);
            $this->fail('the failure reaches the hook seam, which contains it');
        } catch (\RuntimeException $exception) {
            $this->assertSame('object cache failure', $exception->getMessage());
        }

        $this->assertSame(8, $this->root->getAttributes()->get('wp.db.num_queries'));
        $this->assertSame(1, $this->root->getAttributes()->get('wp.http.dropped_spans_count'));
        $this->assertTrue($this->root->getAttributes()->has('php.memory.peak_bytes'));
        $this->assertFalse($this->root->getAttributes()->has('wp.object_cache.hits'));
    }

    /**
     * A reading shaped like getrusage()'s, with only the four keys the collector reads.
     *
     * @return array<string, int>
     */
    private static function usage(int $userSeconds, int $userMicroseconds, int $systemSeconds, int $systemMicroseconds): array
    {
        return [
            'ru_utime.tv_sec' => $userSeconds,
            'ru_utime.tv_usec' => $userMicroseconds,
            'ru_stime.tv_sec' => $systemSeconds,
            'ru_stime.tv_usec' => $systemMicroseconds,
        ];
    }

    /**
     * Registers a collector given $start as the boot's reading and a reader answering $end, the readings it took kept
     * in $this->readings.
     *
     * @param array<mixed>|false|null $start
     * @param array<mixed>|false $end
     */
    private function registerCpuTime(array|false|null $start, array|false $end): void
    {
        $getrusage = function () use ($end): array|false {
            ++$this->readings;

            return $end;
        };
        (new OverviewCollector($this->hooks, new SpansLimit(), $getrusage, $start))->register($this->tracer);
    }

    #[Test]
    public function theCpuTimeIsTheUserAndSystemTimeSinceTheBootInMilliseconds(): void
    {
        // 2.25 s of user time and 1.000001 s of system time at the boot; 4.5 s and 3.5 s at the end.
        $this->registerCpuTime(self::usage(2, 250_000, 1, 1), self::usage(4, 500_000, 3, 500_000));

        $this->assertSame(0, $this->readings, 'nothing read before shutdown');
        $this->hooks->fire('shutdown');

        $this->assertSame(1, $this->readings, 'one reading at the end');
        // 8,000,000 microseconds at the end, less 3,250,001 at the boot.
        $cpuTime = $this->root->getAttributes()->get('php.cpu.time_ms');
        $this->assertIsFloat($cpuTime);
        $this->assertEqualsWithDelta(4_749.999, $cpuTime, \PHP_FLOAT_EPSILON);
    }

    /** @return iterable<string, array{array<string, int>, array<string, int>, float}> the boot's reading, the end's, the milliseconds */
    public static function cpuTimes(): iterable
    {
        $start = self::usage(1, 0, 1, 0);
        yield 'a microsecond of user time' => [$start, self::usage(1, 1, 1, 0), 0.001];
        yield 'a second of user time' => [$start, self::usage(2, 0, 1, 0), 1_000.0];
        yield 'a microsecond of system time' => [$start, self::usage(1, 0, 1, 1), 0.001];
        yield 'a second of system time' => [$start, self::usage(1, 0, 2, 0), 1_000.0];
        yield 'microseconds carried into a second' => [self::usage(0, 999_999, 0, 999_999), self::usage(1, 0, 1, 0), 0.002];
        yield 'no time at all: a true zero' => [$start, $start, 0.0];
    }

    /**
     * @param array<string, int> $start
     * @param array<string, int> $end
     */
    #[Test]
    #[DataProvider('cpuTimes')]
    public function eachPartOfTheReadingCounts(array $start, array $end, float $milliseconds): void
    {
        $this->registerCpuTime($start, $end);

        $this->hooks->fire('shutdown');

        $this->assertSame($milliseconds, $this->root->getAttributes()->get('php.cpu.time_ms'));
    }

    /** @return iterable<string, array{array<mixed>|false|null, array<mixed>|false}> */
    public static function readingsThatGiveNoCpuTime(): iterable
    {
        $reading = self::usage(1, 0, 1, 0);
        $later = self::usage(2, 0, 2, 0);
        yield 'no reading at the boot' => [null, $later];
        yield 'the boot\'s reading failed' => [false, $later];
        yield 'the end\'s reading failed' => [$reading, false];
        foreach (\array_keys($reading) as $key) {
            $partial = $reading;
            unset($partial[$key]);
            yield "the boot's reading without {$key}" => [$partial, $later];
            $partial = $later;
            unset($partial[$key]);
            yield "the end's reading without {$key}" => [$reading, $partial];
            yield "the end's {$key} not an integer" => [$reading, [...$later, $key => '2']];
            yield "the boot's {$key} not an integer" => [[...$reading, $key => 1.0], $later];
        }
        yield 'an empty reading' => [[], $later];
        yield 'the end below the boot' => [$later, self::usage(2, 0, 1, 999_999)];
    }

    /**
     * @param array<mixed>|false|null $start
     * @param array<mixed>|false $end
     */
    #[Test]
    #[DataProvider('readingsThatGiveNoCpuTime')]
    public function aReadingThatCannotGiveTheCpuTimeWritesNoneRatherThanAWrongOne(array|false|null $start, array|false $end): void
    {
        $this->registerCpuTime($start, $end);

        $this->hooks->fire('shutdown');

        $this->assertFalse($this->root->getAttributes()->has('php.cpu.time_ms'));
        $this->assertTrue($this->root->getAttributes()->has('php.memory.peak_bytes'), 'the other counters still written');
    }

    #[Test]
    public function withoutAReaderThereIsNoCpuTime(): void
    {
        // A thread-safe PHP, or getrusage() missing or disabled: Bootstrap gives no reader, whatever the boot's reading.
        (new OverviewCollector($this->hooks, new SpansLimit(), null, self::usage(1, 0, 1, 0)))->register($this->tracer);

        $this->hooks->fire('shutdown');

        $this->assertFalse($this->root->getAttributes()->has('php.cpu.time_ms'));
    }

    #[Test]
    public function aShutdownFiredAgainTakesTheLaterCpuTime(): void
    {
        $end = self::usage(1, 0, 1, 0);
        $getrusage = static function () use (&$end): array {
            return $end;
        };
        (new OverviewCollector($this->hooks, new SpansLimit(), $getrusage, self::usage(0, 0, 0, 0)))->register($this->tracer);
        $this->hooks->fire('shutdown');
        $this->assertEqualsWithDelta(2_000.0, $this->root->getAttributes()->get('php.cpu.time_ms'), \PHP_FLOAT_EPSILON);

        $end = self::usage(2, 0, 1, 0);
        $this->hooks->fire('shutdown');

        $this->assertEqualsWithDelta(3_000.0, $this->root->getAttributes()->get('php.cpu.time_ms'), \PHP_FLOAT_EPSILON);
    }

    #[Test]
    public function anEndedRootReadsNoCpuTime(): void
    {
        $this->registerCpuTime(self::usage(0, 0, 0, 0), self::usage(1, 0, 1, 0));
        $this->tracer->end();

        $this->hooks->fire('shutdown');

        $this->assertSame(0, $this->readings, 'getrusage() not called for nothing');
        $this->assertFalse($this->root->getAttributes()->has('php.cpu.time_ms'));
    }

    #[Test]
    public function aRootEndedThroughTheTracerTakesNothing(): void
    {
        $GLOBALS['wpdb'] = self::connection(1);
        $this->tracer->end();

        $this->shutdown();

        $this->assertFalse($this->root->getAttributes()->has('php.memory.peak_bytes'));
    }

    #[Test]
    public function aRootEndedDirectlyTakesNothing(): void
    {
        $GLOBALS['wpdb'] = self::connection(1);
        $this->root->end();

        $this->shutdown();

        $this->assertFalse($this->tracer->hasEnded());
        $this->assertFalse($this->root->getAttributes()->has('php.memory.peak_bytes'));
    }
}
