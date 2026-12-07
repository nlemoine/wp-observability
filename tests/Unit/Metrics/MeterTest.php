<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Metrics;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Exception\RuntimeException;
use n5s\WpObservability\Metrics\Counter;
use n5s\WpObservability\Metrics\Data;
use n5s\WpObservability\Metrics\Data\Metric;
use n5s\WpObservability\Metrics\Data\NumberDataPoint;
use n5s\WpObservability\Metrics\Data\Sum;
use n5s\WpObservability\Metrics\Histogram;
use n5s\WpObservability\Metrics\Instrument;
use n5s\WpObservability\Metrics\InstrumentType;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\Metrics\MetricAggregator;
use n5s\WpObservability\Metrics\MetricLimits;
use n5s\WpObservability\Tests\Support\RecordingMetricExporter;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\InstrumentationScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MeterTest extends TestCase
{
    private const int START = 1_795_000_000_000_000_000;

    private TestClock $clock;

    private Meter $meter;

    protected function setUp(): void
    {
        $this->clock = new TestClock(self::START);
        $this->meter = new Meter($this->clock);
    }

    /** @return list<int|float|null> the start and the end of every point of the metrics, in order */
    private function times(Metric ...$metrics): array
    {
        $times = [];
        foreach ($metrics as $metric) {
            foreach ($metric->data->dataPoints as $point) {
                $times[] = $point->startEpochNanos;
                $times[] = $point->epochNanos;
            }
        }

        return $times;
    }

    #[Test]
    public function aCounterAndAHistogramAreCreatedWithTheirInstrument(): void
    {
        $counter = $this->meter->createCounter('c', '{hit}', 'Hits.');
        $histogram = $this->meter->createHistogram('h', [0.1, 1], 's', 'Durations.');

        $this->assertSame([InstrumentType::Counter, 'c', '{hit}', 'Hits.', null], [$counter->instrument->type, $counter->instrument->name, $counter->instrument->unit, $counter->instrument->description, $counter->instrument->explicitBucketBoundaries]);
        $this->assertSame([InstrumentType::Histogram, 'h', 's', 'Durations.', [0.1, 1]], [$histogram->instrument->type, $histogram->instrument->name, $histogram->instrument->unit, $histogram->instrument->description, $histogram->instrument->explicitBucketBoundaries]);
    }

    #[Test]
    public function theUnitAndTheDescriptionDefaultToNone(): void
    {
        $this->assertNull($this->meter->createCounter('c')->instrument->unit);
        $this->assertNull($this->meter->createCounter('d')->instrument->description);
        $this->assertNull($this->meter->createHistogram('h', [1])->instrument->unit);
        $this->assertNull($this->meter->createHistogram('i', [1])->instrument->description);
    }

    #[Test]
    public function theSameRequestTwiceReturnsTheSameInstrument(): void
    {
        $this->assertSame($this->meter->createCounter('c', '{hit}'), $this->meter->createCounter('c', '{hit}'));
        $this->assertSame($this->meter->createHistogram('h', [1, 2], 's'), $this->meter->createHistogram('h', [1, 2], 's'));
        $this->assertSame($this->meter->createCounter('n'), $this->meter->createCounter('n'), 'no unit twice');
    }

    #[Test]
    public function anotherDescriptionReturnsTheFirstInstrumentWithItsDescription(): void
    {
        $first = $this->meter->createCounter('c', null, 'First.');
        $histogram = $this->meter->createHistogram('h', [1], null, 'First.');

        $this->assertSame($first, $this->meter->createCounter('c', null, 'Second.'));
        $this->assertSame($first, $this->meter->createCounter('c'));
        $this->assertSame($histogram, $this->meter->createHistogram('h', [1], null, 'Second.'));
        $first->add(1);
        $this->assertSame('First.', $this->meter->collect()[0]->description);
    }

    /** @return iterable<string, array{\Closure(Meter): mixed}> */
    public static function conflicts(): iterable
    {
        yield 'a histogram after a counter' => [static fn (Meter $meter): Histogram => $meter->createHistogram('c', [1], 'u')];
        yield 'another unit' => [static fn (Meter $meter): Counter => $meter->createCounter('c', 'v')];
        yield 'no unit after a unit' => [static fn (Meter $meter): Counter => $meter->createCounter('c')];
        yield 'a counter after a histogram' => [static fn (Meter $meter): Counter => $meter->createCounter('h', 's')];
        yield 'other boundaries' => [static fn (Meter $meter): Histogram => $meter->createHistogram('h', [1, 3], 's')];
        yield 'fewer boundaries' => [static fn (Meter $meter): Histogram => $meter->createHistogram('h', [1], 's')];
        yield 'boundaries equal to all but the last' => [static fn (Meter $meter): Histogram => $meter->createHistogram('h', [1.0, 2.5], 's')];
        yield 'the histogram under another unit' => [static fn (Meter $meter): Histogram => $meter->createHistogram('h', [1, 2], 'ms')];
    }

    /** @param \Closure(Meter): mixed $create */
    #[Test]
    #[DataProvider('conflicts')]
    public function theSameNameWithAnotherTypeUnitOrBoundariesIsALogicException(\Closure $create): void
    {
        $this->meter->createCounter('c', 'u');
        $this->meter->createHistogram('h', [1, 2], 's');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('/^Instrument "[ch]" already exists with another type, unit or bucket boundaries\.$/');

        $create($this->meter);
    }

    /** Boundaries are compared as numbers: [1, 2] and [1.0, 2.0] are one definition, the first one's values kept. */
    #[Test]
    public function theSameBoundariesAsFloatsAreTheSameInstrumentWithTheFirstValues(): void
    {
        $histogram = $this->meter->createHistogram('h', [1, 2.5, 10], 's');

        $this->assertSame($histogram, $this->meter->createHistogram('h', [1.0, 2.5, 10.0], 's'));
        $this->assertSame($histogram, $this->meter->createHistogram('H', [1.0, 2.5, 10], 's'));
        $this->meter->createHistogram('h', [1.0, 2.5, 10.0], 's')->record(2);
        $data = $this->meter->collect()[0]->data;
        $this->assertInstanceOf(Data\Histogram::class, $data);
        $this->assertSame([1, 2.5, 10], $data->dataPoints[0]->explicitBounds, 'the first definition\'s values, ints included');
    }

    #[Test]
    public function theFloatsFirstKeepTheirValues(): void
    {
        $histogram = $this->meter->createHistogram('h', [1.0, 5.0], 's');

        $this->assertSame($histogram, $this->meter->createHistogram('h', [1, 5], 's'));
        $this->assertSame([1.0, 5.0], $histogram->instrument->explicitBucketBoundaries);
    }

    #[Test]
    public function aConflictLeavesTheFirstInstrumentInPlace(): void
    {
        $counter = $this->meter->createCounter('c');
        try {
            $this->meter->createHistogram('c', [1]);
            $this->fail('no conflict');
        } catch (LogicException) {
        }
        $counter->add(1);

        $metrics = $this->meter->collect();

        $this->assertCount(1, $metrics);
        $this->assertInstanceOf(Sum::class, $metrics[0]->data);
    }

    #[Test]
    public function anInvalidInstrumentIsRefusedBeforeTheNameIsLookedUp(): void
    {
        $this->meter->createHistogram('h', [1]);

        $this->expectException(InvalidArgumentException::class);

        $this->meter->createHistogram('h', [2, 1]);
    }

    #[Test]
    public function twoSpellingsOfANameAreOneInstrumentUnderTheFirstSpelling(): void
    {
        $lower = $this->meter->createCounter('wp.db.queries', '{query}');
        $upper = $this->meter->createCounter('WP.DB.Queries', '{query}');
        $histogram = $this->meter->createHistogram('Import.Duration', [1], 's');
        $lower->add(1);
        $upper->add(2);
        $this->meter->createHistogram('import.duration', [1], 's')->record(1);

        $this->assertSame($lower, $upper);
        $this->assertSame($histogram, $this->meter->createHistogram('IMPORT.DURATION', [1], 's'));
        $metrics = $this->meter->collect();
        $this->assertSame(['wp.db.queries', 'Import.Duration'], \array_map(static fn (Metric $metric): string => $metric->name, $metrics));
        $this->assertInstanceOf(Sum::class, $metrics[0]->data);
        $this->assertSame(3, $metrics[0]->data->dataPoints[0]->value);
    }

    #[Test]
    public function anotherSpellingWithAnotherDefinitionIsAConflict(): void
    {
        $this->meter->createCounter('orders');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Instrument "ORDERS" already exists with another type, unit or bucket boundaries.');

        $this->meter->createHistogram('ORDERS', [1]);
    }

    #[Test]
    public function anEmptyUnitAndNoUnitAreOneInstrument(): void
    {
        $this->assertSame($this->meter->createCounter('c'), $this->meter->createCounter('c', ''));
        $this->assertSame($this->meter->createHistogram('h', [1], ''), $this->meter->createHistogram('h', [1]));
    }

    #[Test]
    public function oneNameUnderTwoScopesIsTwoInstrumentsEachWithItsDefinition(): void
    {
        $redis = new InstrumentationScope('Redis', '6.3.0');
        $shop = new InstrumentationScope('acme/shop');

        $package = $this->meter->createCounter('jobs', '{job}');
        $counter = $this->meter->createCounter('jobs', 'By', null, $redis);
        $histogram = $this->meter->createHistogram('jobs', [1, 2], 's', null, $shop);

        $this->assertNotSame($package, $counter);
        $this->assertSame([null, 'By', $redis], [$package->instrument->instrumentationScope, $counter->instrument->unit, $counter->instrument->instrumentationScope]);
        $this->assertSame(['s', [1, 2], $shop], [$histogram->instrument->unit, $histogram->instrument->explicitBucketBoundaries, $histogram->instrument->instrumentationScope]);
    }

    #[Test]
    public function equalScopesFromTwoObjectsAreOneInstrument(): void
    {
        $this->assertSame(
            $this->meter->createCounter('jobs', null, null, new InstrumentationScope('Redis', '6.3.0')),
            $this->meter->createCounter('jobs', null, null, new InstrumentationScope('Redis', '6.3.0')),
        );
        $this->assertSame(
            $this->meter->createCounter('k', null, null, new InstrumentationScope('acme')),
            $this->meter->createCounter('k', null, null, new InstrumentationScope('acme', '')),
            'a null and an empty version are one scope',
        );
    }

    #[Test]
    public function twoSpellingsOfANameAreOneInstrumentInsideAScope(): void
    {
        $scope = new InstrumentationScope('Redis');

        $this->assertSame($this->meter->createCounter('Jobs.Done', null, null, $scope), $this->meter->createCounter('jobs.done', null, null, $scope));
    }

    /** Another definition is a conflict inside one scope only. */
    #[Test]
    public function theConflictIsRaisedInsideAScopeOnly(): void
    {
        $scope = new InstrumentationScope('Redis');
        $this->meter->createCounter('jobs');
        $this->meter->createHistogram('jobs', [1], null, null, $scope);

        $this->expectException(LogicException::class);
        $this->meter->createCounter('jobs', null, null, $scope);
    }

    #[Test]
    public function getFindsAnInstrumentInItsScopeOnly(): void
    {
        $scope = new InstrumentationScope('Redis');
        $scoped = $this->meter->createCounter('jobs', null, null, $scope);

        $this->assertNull($this->meter->get('jobs'), 'the package\'s scope finds no scoped instrument');
        $this->assertSame($scoped, $this->meter->get('JOBS', new InstrumentationScope('Redis', '')));
        $this->assertNull($this->meter->get('jobs', new InstrumentationScope('redis')));
        $package = $this->meter->createCounter('jobs');
        $this->assertSame($package, $this->meter->get('jobs'));
        $this->assertSame($scoped, $this->meter->get('jobs', $scope));
    }

    /**
     * A name that a scope's key could be confused with is no name: the package's "jobs" and a scope's "jobs" never share
     * a place in the registry, whatever the scope is named.
     */
    #[Test]
    public function aScopesKeyNeverFilesAnInstrumentUnderAPackageName(): void
    {
        $scope = new InstrumentationScope('');
        $scoped = $this->meter->createCounter('jobs', null, null, $scope);

        $this->assertNotSame($scoped, $this->meter->createCounter('jobs'));
        $this->assertNull($this->meter->get($scope->getKey() . 'jobs'), 'a name spelled as a scope\'s key and a name');
        $this->assertNull($this->meter->get("\0jobs", $scope), 'a name spelled as the package\'s prefix and a name');
    }

    #[Test]
    public function collectGivesEachMetricItsScopeInOrderOfCreation(): void
    {
        $redis = new InstrumentationScope('Redis', '6.3.0');
        $this->meter->createCounter('b', null, null, $redis)->add(1);
        $this->meter->createCounter('a')->add(1);
        $this->meter->createCounter('a', null, null, $redis)->add(2);

        $metrics = $this->meter->collect();

        $this->assertSame(
            [['b', $redis], ['a', null], ['a', $redis]],
            \array_map(static fn (Metric $metric): array => [$metric->name, $metric->instrumentationScope], $metrics),
        );
    }

    /** A scope too large for what is left of the budget refuses its instrument; a scope with no instrument costs nothing. */
    #[Test]
    public function aScopeIsCountedInTheBudgetOnlyWithAnInstrument(): void
    {
        $scope = new InstrumentationScope('Redis', '6.3.0');
        $held = 10 + \strlen($scope->getKey());
        $size = (new MetricAggregator(new Instrument(InstrumentType::Counter, 'c')))->getSize();
        $limits = new MetricLimits($size + $held);
        $meter = new Meter($this->clock, $limits);

        $this->assertNull($meter->get('c', new InstrumentationScope(\str_repeat('n', 1 << 20))), 'a lookup takes nothing');
        $meter->createCounter('c', null, null, $scope);
        $this->assertTrue($limits->isFull(1), 'the scope took its bytes as held');

        $refused = new Meter($this->clock, new MetricLimits($size + $held - 1));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Instrument "c" of the scope "Redis" version "6.3.0" is refused: the meter reached its size limit.');
        $refused->createCounter('c', null, null, $scope);
    }

    /**
     * The budget follows what a scope holds: 400 instruments, each under a scope of 64 KiB built for it, hold about the
     * 4 MiB budget, not three times it (the name, the key, and before the index shared the key, a copy of it).
     */
    #[Test]
    public function scopesOfManyKilobytesHoldAboutTheBudget(): void
    {
        $limits = new MetricLimits();
        $meter = new Meter($this->clock, $limits);
        \gc_collect_cycles();
        $before = \memory_get_usage();

        $created = 0;
        for ($index = 0; $index < 400; ++$index) {
            try {
                $meter->createCounter('m' . $index, null, null, new InstrumentationScope(\str_repeat('x', 65_528) . \sprintf('%08d', $index)))->add(1);
                ++$created;
            } catch (RuntimeException) {
                // Refused once the budget is spent.
            }
        }
        \gc_collect_cycles();
        $held = \memory_get_usage() - $before;

        $this->assertGreaterThan(20, $created);
        $this->assertLessThan(400, $created);
        $this->assertLessThan((int) (1.15 * MetricLimits::SIZE_LIMIT), $held);
    }

    /** @return iterable<string, array{?InstrumentationScope, string}> a scope, and how the refusal lines name the instrument */
    public static function refusalNames(): iterable
    {
        yield 'the package\'s scope' => [null, 'Instrument "jobs"'];
        yield 'a scope with a version' => [new InstrumentationScope('acme/shop', '1.2.0'), 'Instrument "jobs" of the scope "acme/shop" version "1.2.0"'];
        yield 'a scope without a version' => [new InstrumentationScope('acme/shop'), 'Instrument "jobs" of the scope "acme/shop"'];
        yield 'an empty version' => [new InstrumentationScope('acme/shop', ''), 'Instrument "jobs" of the scope "acme/shop"'];
        yield 'an empty name' => [new InstrumentationScope(''), 'Instrument "jobs" of the scope ""'];
        yield 'a long name and version, cut as an instrument name is' => [new InstrumentationScope(\str_repeat('n', 5000), \str_repeat('v', 5000)), \sprintf('Instrument "jobs" of the scope "%s" version "%s"', \str_repeat('n', 255), \str_repeat('v', 255))];
    }

    /** The two refusal lines say which scope the instrument is in, when it has one. */
    #[Test]
    #[DataProvider('refusalNames')]
    public function theRefusalsNameTheScope(?InstrumentationScope $scope, string $named): void
    {
        $this->meter->createCounter('jobs', null, null, $scope);
        try {
            $this->meter->createHistogram('jobs', [1], null, null, $scope);
            $this->fail('the other kind was created');
        } catch (LogicException $exception) {
            $this->assertSame($named . ' already exists with another type, unit or bucket boundaries.', $exception->getMessage());
        }

        $refused = new Meter($this->clock, new MetricLimits(0));
        try {
            $refused->createCounter('jobs', null, null, $scope);
            $this->fail('the counter was created');
        } catch (RuntimeException $exception) {
            $this->assertSame($named . ' is refused: the meter reached its size limit.', $exception->getMessage());
        }
    }

    /** The 2,000 attribute sets are per scope and name: one scope past them leaves another scope's instrument alone. */
    #[Test]
    public function theCardinalityLimitIsPerScopeAndName(): void
    {
        $a = $this->meter->createCounter('jobs', null, null, new InstrumentationScope('lib-a'));
        $b = $this->meter->createCounter('jobs', null, null, new InstrumentationScope('lib-b'));
        for ($index = 0; $index < 2_100; ++$index) {
            $a->add(1, Attributes::create(['k' => $index]));
        }
        for ($index = 0; $index < 5; ++$index) {
            $b->add(1, Attributes::create(['k' => $index]));
        }

        [$first, $second] = $this->meter->collect();
        $this->assertInstanceOf(Sum::class, $first->data);
        $this->assertInstanceOf(Sum::class, $second->data);
        $this->assertCount(MetricAggregator::CARDINALITY_LIMIT, $first->data->dataPoints);
        $overflow = $first->data->dataPoints[MetricAggregator::CARDINALITY_LIMIT - 1];
        $this->assertSame([['otel.metric.overflow' => true], 101], [$overflow->attributes->toArray(), $overflow->value]);
        $this->assertSame([[0, 1], [1, 1], [2, 1], [3, 1], [4, 1]], \array_map(static fn (NumberDataPoint $point): array => [$point->attributes->get('k'), $point->value], $second->data->dataPoints));
    }

    #[Test]
    public function aCreationPastTheBudgetIsRefusedAndHoldsNothing(): void
    {
        $limits = new MetricLimits(4000);
        $meter = new Meter($this->clock, $limits);
        // A counter named "c" holds INSTRUMENT_SIZE + 1 for itself and the room of its overflow point.
        $size = (new MetricAggregator(new Instrument(InstrumentType::Counter, 'c')))->getSize();
        $meter->createCounter('c');
        $this->assertFalse($limits->isFull(4000 - $size), 'the counter took its size');
        $this->assertTrue($limits->isFull(4000 - $size + 1));

        try {
            $meter->createHistogram('h', \range(1, 40));
            $this->fail('the histogram was created');
        } catch (RuntimeException $exception) {
            $this->assertSame('Instrument "h" is refused: the meter reached its size limit.', $exception->getMessage());
        }

        $this->assertFalse($limits->isFull(4000 - $size), 'the refusal took nothing');
        $this->assertSame($meter->createCounter('c'), $meter->createCounter('c'), 'an instrument that exists is still found');
        $meter->createCounter('c')->add(1);
        $this->assertSame(['c'], \array_map(static fn (Metric $metric): string => $metric->name, $meter->collect()), 'nothing of the refused instrument is kept');
    }

    #[Test]
    public function anInstrumentThatFitsExactlyIsCreated(): void
    {
        $size = (new MetricAggregator(new Instrument(InstrumentType::Counter, 'c')))->getSize();
        $meter = new Meter($this->clock, new MetricLimits($size));

        $meter->createCounter('c')->add(1);

        $this->assertCount(1, $meter->collect());
        $this->expectException(RuntimeException::class);
        $meter->createCounter('d');
    }

    /**
     * The limit and the budget together: a set past an instrument's 1,999 own series goes to its overflow point without
     * taking any budget, so another instrument's new set still finds room, and the budget taken is what 1,999 series
     * cost.
     */
    #[Test]
    public function aSetPastTheCardinalityLimitTakesNoBudget(): void
    {
        $limits = new MetricLimits(4_000_000);
        $meter = new Meter($this->clock, $limits);
        $a = $meter->createCounter('a');
        $b = $meter->createCounter('b');
        for ($i = 0; $i < 2500; ++$i) {
            $a->add(1, Attributes::create(['k' => $i]));
        }
        $b->add(1, Attributes::create(['k' => 'x']));

        $taken = (new MetricAggregator(new Instrument(InstrumentType::Counter, 'a')))->getSize() * 2 + $limits->size(Attributes::create(['k' => 'x']), null);
        for ($i = 0; $i < MetricAggregator::CARDINALITY_LIMIT - 1; ++$i) {
            $taken += $limits->size(Attributes::create(['k' => $i]), null);
        }
        $this->assertFalse($limits->isFull(4_000_000 - $taken), 'what 1,999 series of a and one of b took');
        $this->assertTrue($limits->isFull(4_000_000 - $taken + 1));
        $metrics = $meter->collect();
        $this->assertInstanceOf(Sum::class, $metrics[1]->data);
        $this->assertSame([['k' => 'x']], \array_map(static fn (NumberDataPoint $point): array => $point->attributes->toArray(), $metrics[1]->data->dataPoints), 'b keeps its attributes');
        $this->assertInstanceOf(Sum::class, $metrics[0]->data);
        $this->assertSame(2500, \array_sum(\array_map(static fn (NumberDataPoint $point): int|float => $point->value, $metrics[0]->data->dataPoints)));
    }

    /** A collection gives the room back: a new series recorded after it lands in a point of its own. */
    #[Test]
    public function aNewSeriesAfterACollectionLandsInItsOwnPoint(): void
    {
        // Two sets of one size.
        $first = Attributes::create(['k' => 'one']);
        $second = Attributes::create(['k' => 'two']);
        $instrument = (new MetricAggregator(new Instrument(InstrumentType::Counter, 'c')))->getSize();
        // Room for the instrument and one series.
        $meter = new Meter($this->clock, new MetricLimits($instrument + (new MetricLimits())->size($first, null)));
        $counter = $meter->createCounter('c');
        $counter->add(1, $first);
        $counter->add(1, $second);
        $meter->collect();

        $counter->add(1, $second);

        $data = $meter->collect()[0]->data;
        $this->assertInstanceOf(Sum::class, $data);
        $this->assertSame([['k' => 'two']], \array_map(static fn (NumberDataPoint $point): array => $point->attributes->toArray(), $data->dataPoints), 'its own point, not the overflow');
    }

    #[Test]
    public function aCollectionGivesTheSeriesRoomBackAndKeepsTheInstruments(): void
    {
        $limits = new MetricLimits();
        $meter = new Meter($this->clock, $limits);
        $counter = $meter->createCounter('c');
        $kept = MetricLimits::SIZE_LIMIT - (new MetricAggregator(new Instrument(InstrumentType::Counter, 'c')))->getSize();
        $this->assertFalse($limits->isFull($kept));
        $counter->add(1, Attributes::create(['k' => 'v']));
        $this->assertTrue($limits->isFull($kept), 'the series took its size');

        $meter->collect();

        $this->assertFalse($limits->isFull($kept), 'the series gave it back');
        $this->assertTrue($limits->isFull($kept + 1), 'the instrument kept its own');
    }

    #[Test]
    public function collectReturnsOneMetricPerInstrumentThatRecordedInOrderOfCreation(): void
    {
        $histogram = $this->meter->createHistogram('h', [1], 's', 'Durations.');
        $unused = $this->meter->createCounter('unused');
        $counter = $this->meter->createCounter('c', '{hit}', 'Hits.');
        $counter->add(1);
        $histogram->record(0.5);

        $metrics = $this->meter->collect();

        $this->assertSame([['h', 's', 'Durations.'], ['c', '{hit}', 'Hits.']], \array_map(static fn (Metric $metric): array => [$metric->name, $metric->unit, $metric->description], $metrics));
        $this->assertInstanceOf(Data\Histogram::class, $metrics[0]->data);
        $this->assertInstanceOf(Sum::class, $metrics[1]->data);
        $this->assertSame('unused', $unused->instrument->name);
    }

    #[Test]
    public function aMeterThatRecordedNothingReturnsAnEmptyList(): void
    {
        $this->assertSame([], $this->meter->collect());

        $meter = new Meter($this->clock);
        $meter->createCounter('c');
        $meter->createHistogram('h', [1]);
        $this->assertSame([], $meter->collect(), 'instruments that recorded nothing');
    }

    #[Test]
    public function aFirstCollectionsPointsHaveNoStart(): void
    {
        $this->meter->createCounter('c')->add(1);
        $this->meter->createHistogram('h', [1])->record(1);
        $this->clock->advance(184_000_000);

        $metrics = $this->meter->collect();

        $this->assertSame([null, self::START + 184_000_000, null, self::START + 184_000_000], $this->times(...$metrics));
    }

    #[Test]
    public function aSecondCollectionsPointsStartAtTheFirstsInstantAndEndAtTheSeconds(): void
    {
        $counter = $this->meter->createCounter('c');
        $counter->add(1);
        $this->clock->advance(10);
        $this->meter->collect();
        $counter->add(1);
        $this->clock->advance(20);

        $this->assertSame([self::START + 10, self::START + 30], $this->times(...$this->meter->collect()));
    }

    #[Test]
    public function anEmptyFirstCollectionStillSetsTheNextStart(): void
    {
        $counter = $this->meter->createCounter('c');
        $this->clock->advance(10);
        $this->assertSame([], $this->meter->collect());
        $counter->add(1);
        $this->clock->advance(5);
        $this->meter->collect();
        $this->clock->advance(7);
        $this->assertSame([], $this->meter->collect(), 'an empty second collection');
        $counter->add(1);
        $this->clock->advance(3);

        $this->assertSame([self::START + 22, self::START + 25], $this->times(...$this->meter->collect()));
    }

    #[Test]
    public function everythingIsForgottenAfterACollection(): void
    {
        $counter = $this->meter->createCounter('c');
        $histogram = $this->meter->createHistogram('h', [1]);
        $counter->add(5);
        $histogram->record(2);
        $this->meter->collect();
        $counter->add(1);

        $metrics = $this->meter->collect();

        $this->assertCount(1, $metrics, 'the histogram recorded nothing since');
        $this->assertInstanceOf(Sum::class, $metrics[0]->data);
        $this->assertSame(1, $metrics[0]->data->dataPoints[0]->value, 'a point of its own, not a running total');
    }

    #[Test]
    public function everyPointOfOneCollectionCarriesTheSameEndTheClockReadOnce(): void
    {
        $clock = new class (self::START) implements ClockInterface {
            public int $reads = 0;

            public function __construct(private int $now)
            {
            }

            public function now(): int
            {
                ++$this->reads;

                return $this->now++;
            }
        };
        $meter = new Meter($clock);
        $meter->createCounter('c')->add(1, Attributes::create(['k' => 1]));
        $meter->createCounter('c')->add(1, Attributes::create(['k' => 2]));
        $meter->createHistogram('h', [1])->record(1);

        $metrics = $meter->collect();

        $this->assertSame(1, $clock->reads);
        $this->assertSame([null, self::START, null, self::START, null, self::START], $this->times(...$metrics));
        $meter->collect();
        $this->assertSame(2, $clock->reads, 'once per collection, recorded or not');
    }

    #[Test]
    public function anInstrumentCreatedAfterACollection(): void
    {
        $this->meter->createCounter('c')->add(1);
        $this->clock->advance(10);
        $this->meter->collect();
        $late = $this->meter->createHistogram('late', [1]);
        $late->record(3);
        $this->clock->advance(10);

        $metrics = $this->meter->collect();

        $this->assertSame(['late'], \array_map(static fn (Metric $metric): string => $metric->name, $metrics));
        $this->assertSame([self::START + 10, self::START + 20], $this->times(...$metrics), 'its first points start where the meter last collected');
    }

    #[Test]
    public function theExportersAreHeldInTheOrderTheyWereAdded(): void
    {
        $this->assertSame([], $this->meter->getMetricExporters());
        $first = new RecordingMetricExporter();
        $second = new RecordingMetricExporter();

        $this->meter->addMetricExporter($first);
        $this->meter->addMetricExporter($second);
        $this->meter->addMetricExporter($first);

        $this->assertSame([$first, $second, $first], $this->meter->getMetricExporters());
        $this->assertSame([], $first->batches, 'holding an exporter sends it nothing');
    }
}
