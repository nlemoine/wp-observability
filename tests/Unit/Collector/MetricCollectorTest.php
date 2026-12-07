<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\MetricCollector;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Metrics\CustomMeter;
use n5s\WpObservability\Metrics\Data\Histogram as HistogramData;
use n5s\WpObservability\Metrics\Data\HistogramDataPoint;
use n5s\WpObservability\Metrics\Data\Metric;
use n5s\WpObservability\Metrics\Data\NumberDataPoint;
use n5s\WpObservability\Metrics\Data\Sum;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Trace\AttributesFactory;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MetricCollectorTest extends TestCase
{
    private const string COUNTER = 'wp_observability/counter';

    private const string HISTOGRAM = 'wp_observability/histogram';

    private RecordingHooks $hooks;

    private Meter $meter;

    private TestLogger $logged;

    protected function setUp(): void
    {
        $this->hooks = new RecordingHooks();
        $this->meter = new Meter(new TestClock(1));
        $this->logged = new TestLogger();
        $rescue = new Rescue($this->logged);
        $custom = new CustomMeter($this->meter, new AttributesFactory(), $rescue);
        (new MetricCollector($this->hooks, $custom))->register(new Tracer(new TestClock(1), TraceId::generate(), true));
    }

    /** @return list<Metric> */
    private function collect(): array
    {
        return $this->meter->collect();
    }

    private function sumPoint(): NumberDataPoint
    {
        $metrics = $this->collect();
        $this->assertCount(1, $metrics);
        $this->assertInstanceOf(Sum::class, $metrics[0]->data);
        $this->assertCount(1, $metrics[0]->data->dataPoints);

        return $metrics[0]->data->dataPoints[0];
    }

    private function histogramPoint(): HistogramDataPoint
    {
        $metrics = $this->collect();
        $this->assertCount(1, $metrics);
        $this->assertInstanceOf(HistogramData::class, $metrics[0]->data);
        $this->assertCount(1, $metrics[0]->data->dataPoints);

        return $metrics[0]->data->dataPoints[0];
    }

    private function assertNothing(): void
    {
        $this->assertSame([], $this->collect(), 'nothing recorded');
        $this->assertSame([], $this->logged->records, 'nothing logged');
    }

    #[Test]
    public function itListensFirstOnBothActionsWithTheirArguments(): void
    {
        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities(self::COUNTER));
        $this->assertSame([4], $this->hooks->acceptedArgs(self::COUNTER));
        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities(self::HISTOGRAM));
        $this->assertSame([5], $this->hooks->acceptedArgs(self::HISTOGRAM));
    }

    #[Test]
    public function aCounterCallIsOneAddWithItsAttributesAndUnit(): void
    {
        $this->hooks->fire(self::COUNTER, null, 'mails.sent', 3, ['newsletter' => 'weekly'], '{mail}');

        $metric = $this->collect()[0];
        $this->assertSame(['mails.sent', '{mail}', null], [$metric->name, $metric->unit, $metric->description]);
        $this->assertInstanceOf(Sum::class, $metric->data);
        $this->assertSame(3, $metric->data->dataPoints[0]->value);
        $this->assertSame(['newsletter' => 'weekly'], $metric->data->dataPoints[0]->attributes->toArray());
        $this->assertSame([], $this->logged->records);
    }

    #[Test]
    public function aCounterCallWithTheNameAloneAddsOne(): void
    {
        $this->hooks->fire(self::COUNTER, null, 'mails.sent');
        $this->hooks->fire(self::COUNTER, null, 'mails.sent');

        $point = $this->sumPoint();
        $this->assertSame(2, $point->value);
        $this->assertSame([], $point->attributes->toArray());
    }

    #[Test]
    public function aHistogramCallIsOneRecordWithItsBoundaries(): void
    {
        $this->hooks->fire(self::HISTOGRAM, null, 'import.duration', 42.5, ['source' => 'csv'], 's', [10, 60]);

        $metric = $this->collect()[0];
        $this->assertSame(['import.duration', 's'], [$metric->name, $metric->unit]);
        $this->assertInstanceOf(HistogramData::class, $metric->data);
        $point = $metric->data->dataPoints[0];
        $this->assertSame([[10, 60], [0, 1, 0], 42.5], [$point->explicitBounds, $point->bucketCounts, $point->sum]);
        $this->assertSame(['source' => 'csv'], $point->attributes->toArray());
    }

    #[Test]
    public function aHistogramCallWithoutBoundariesGetsTheDefault(): void
    {
        $this->hooks->fire(self::HISTOGRAM, null, 'h', 7);

        $this->assertSame(CustomMeter::DEFAULT_EXPLICIT_BUCKET_BOUNDARIES, $this->histogramPoint()->explicitBounds);
    }

    #[Test]
    public function extraArgumentsAreNotRead(): void
    {
        $this->hooks->fire(self::COUNTER, null, 'c', 1, [], null, 'a fifth');
        $this->hooks->fire(self::HISTOGRAM, null, 'h', 1, [], null, [1], 'a sixth');

        $this->assertCount(2, $this->collect());
    }

    /** @return iterable<string, list<mixed>> */
    public static function callsWithoutAName(): iterable
    {
        yield 'no argument' => [];
        // do_action() without an argument passes an empty string as the first one.
        yield 'the empty string do_action() passes' => [''];
        yield 'null' => [null, 1];
        yield 'an integer' => [42, 1];
        yield 'an array' => [['c'], 1];
        yield 'a Stringable' => [new class () implements \Stringable {
            public function __toString(): string
            {
                return 'c';
            }
        }, 1,];
    }

    /** @param list<mixed> $arguments */
    #[Test]
    #[DataProvider('callsWithoutAName')]
    public function aCallWithoutANameDoesNothing(mixed ...$arguments): void
    {
        $this->hooks->fire(self::COUNTER, null, ...$arguments);
        $this->hooks->fire(self::HISTOGRAM, null, ...$arguments);

        $this->assertNothing();
    }

    /** @return iterable<string, array{mixed}> */
    public static function badAmounts(): iterable
    {
        yield 'negative' => [-1];
        yield 'a negative float' => [-0.1];
        yield 'NAN' => [\NAN];
        yield 'INF' => [\INF];
        yield '-INF' => [-\INF];
        yield 'a numeric string' => ['3'];
        yield 'null' => [null];
        yield 'a bool' => [true];
        yield 'an array' => [[1]];
        yield 'an object' => [new \stdClass()];
    }

    #[Test]
    #[DataProvider('badAmounts')]
    public function aBadAmountDoesNothingWithoutALog(mixed $amount): void
    {
        $this->hooks->fire(self::COUNTER, null, 'c', $amount);
        $this->hooks->fire(self::HISTOGRAM, null, 'h', $amount);

        $this->assertNothing();
    }

    #[Test]
    public function aHistogramCallWithoutAnAmountDoesNothing(): void
    {
        $this->hooks->fire(self::HISTOGRAM, null, 'h');

        $this->assertNothing();
    }

    #[Test]
    public function zeroIsAnAmount(): void
    {
        $this->hooks->fire(self::COUNTER, null, 'c', 0);
        $this->hooks->fire(self::COUNTER, null, 'c', 0.0);

        $value = $this->sumPoint()->value;
        $this->assertIsFloat($value, 'a float amount makes the sum a float');
        $this->assertEqualsWithDelta(0.0, $value, \PHP_FLOAT_EPSILON);
    }

    /** @return iterable<string, array{mixed}> */
    public static function attributesThatAreNoArray(): iterable
    {
        yield 'null' => [null];
        yield 'a string' => ['k=v'];
        yield 'an object' => [new \ArrayObject(['k' => 'v'])];
        yield 'an integer' => [1];
    }

    #[Test]
    #[DataProvider('attributesThatAreNoArray')]
    public function attributesThatAreNoArrayCountAsNone(mixed $attributes): void
    {
        $this->hooks->fire(self::COUNTER, null, 'c', 1, $attributes);

        $this->assertSame([], $this->sumPoint()->attributes->toArray());
        $this->assertSame([], $this->logged->records);
    }

    #[Test]
    public function theAttributeRuleApplies(): void
    {
        $this->hooks->fire(self::COUNTER, null, 'c', 1, ['url.query' => 'token=1', 'k' => 'v', 'object' => new \stdClass(), 7 => 'integer key']);

        $this->assertSame(['k' => 'v'], $this->sumPoint()->attributes->toArray());
    }

    /** @return iterable<string, array{mixed}> */
    public static function unitsThatAreNoString(): iterable
    {
        yield 'an integer' => [1];
        yield 'an array' => [['s']];
        yield 'a Stringable' => [new class () implements \Stringable {
            public function __toString(): string
            {
                return 's';
            }
        },];
    }

    #[Test]
    #[DataProvider('unitsThatAreNoString')]
    public function aUnitThatIsNoStringCountsAsNotGiven(mixed $unit): void
    {
        $this->hooks->fire(self::COUNTER, null, 'c', 1, [], $unit);
        $this->hooks->fire(self::HISTOGRAM, null, 'h', 1, [], $unit);

        $metrics = $this->collect();
        $this->assertSame([null, null], [$metrics[0]->unit, $metrics[1]->unit]);
        $this->assertSame([], $this->logged->records);
    }

    #[Test]
    public function boundariesThatAreNoArrayCountAsNotGiven(): void
    {
        $this->hooks->fire(self::HISTOGRAM, null, 'h', 7, [], null, '1,2');

        $this->assertSame(CustomMeter::DEFAULT_EXPLICIT_BUCKET_BOUNDARIES, $this->histogramPoint()->explicitBounds);
        $this->assertSame([], $this->logged->records);
    }

    /** @return iterable<string, array{string, list<mixed>, string}> the action, its arguments, the logged message */
    public static function refusedByTheMeter(): iterable
    {
        yield 'a counter name outside the syntax' => [self::COUNTER, ['orders placed'], 'An instrument name starts with a letter'];
        yield 'a histogram name outside the syntax' => [self::HISTOGRAM, ['9lives', 1], 'An instrument name starts with a letter'];
        yield 'a unit that is not ASCII' => [self::COUNTER, ['c', 1, [], "\u{b5}s"], 'The unit of "c" is ASCII'];
        yield 'boundaries that go down' => [self::HISTOGRAM, ['h', 1, [], null, [5, 1]], 'The bucket boundaries of "h" must increase strictly.'];
        yield 'boundaries that are not numbers' => [self::HISTOGRAM, ['h', 1, [], null, ['1', '2']], 'The bucket boundaries of "h" must be finite numbers.'];
        yield 'boundaries that are a map' => [self::HISTOGRAM, ['h', 1, [], null, ['a' => 1]], 'The bucket boundaries of "h" must be a list.'];
    }

    /** @param list<mixed> $arguments */
    #[Test]
    #[DataProvider('refusedByTheMeter')]
    public function whatOnlyTheMeterCanRefuseIsLogged(string $action, array $arguments, string $message): void
    {
        $this->hooks->fire($action, null, ...$arguments);

        $this->assertSame([], $this->collect());
        $this->assertCount(1, $this->logged->records);
        $this->assertStringContainsString($message, (string) $this->logged->records[0]['message']);
    }

    #[Test]
    public function theSameBoundariesAsIntsAndAsFloatsAreOneHistogram(): void
    {
        $this->hooks->fire(self::HISTOGRAM, null, 'h', 2, [], 's', [1, 5, 15]);
        $this->hooks->fire(self::HISTOGRAM, null, 'h', 7, [], 's', [1.0, 5.0, 15.0]);

        $point = $this->histogramPoint();
        $this->assertSame([2, [1, 5, 15]], [$point->count, $point->explicitBounds]);
        $this->assertSame([], $this->logged->records);
    }

    /** Under withRethrow() what only the meter can refuse reaches the caller, logged first; a bad amount stays silent. */
    #[Test]
    public function underRethrowARefusalIsThrownAndABadAmountIsNot(): void
    {
        $hooks = new RecordingHooks();
        $rescue = new Rescue($this->logged, true);
        (new MetricCollector($hooks, new CustomMeter($this->meter, new AttributesFactory(), $rescue)))->register(new Tracer(new TestClock(1), TraceId::generate(), true));

        $hooks->fire(self::COUNTER, null, 'c', -1);
        $hooks->fire(self::HISTOGRAM, null, 'h', \NAN);
        $this->assertSame([], $this->logged->records, 'a bad amount: silent');

        try {
            $hooks->fire(self::COUNTER, null, 'orders placed');
            $this->fail('nothing was thrown');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringStartsWith('An instrument name starts with a letter', $exception->getMessage());
        }
        $this->assertCount(1, $this->logged->records, 'logged before it is thrown');
    }

    #[Test]
    public function theOtherKindIsRefusedAndLoggedOnce(): void
    {
        $this->hooks->fire(self::COUNTER, null, 'orders', 1);
        $this->hooks->fire(self::HISTOGRAM, null, 'orders', 1);
        $this->hooks->fire(self::HISTOGRAM, null, 'ORDERS', 2);

        $this->assertSame(1, $this->sumPoint()->value, 'the counter kept its measurement, and only it');
        $this->assertCount(1, $this->logged->records, 'the first failure logged, the second counted');
        $this->assertStringContainsString('Instrument "orders" already exists with another type, unit or bucket boundaries.', (string) $this->logged->records[0]['message']);
    }

    /** The shorthand on a counter that has a unit, as a site writes it: the first definition is kept, nothing said. */
    #[Test]
    public function theShorthandAddsOneToACounterThatHasAUnit(): void
    {
        $this->hooks->fire(self::COUNTER, null, 'mails.sent', 3, [], '{mail}');
        $this->hooks->fire(self::COUNTER, null, 'mails.sent');

        $metric = $this->collect()[0];
        $this->assertSame('{mail}', $metric->unit);
        $this->assertInstanceOf(Sum::class, $metric->data);
        $this->assertSame(4, $metric->data->dataPoints[0]->value);
        $this->assertSame([], $this->logged->records);
    }

    /** Another unit or other boundaries given later are ignored with one warning per name; the call records. */
    #[Test]
    public function anotherDefinitionGivenLaterRecordsWithOneWarningPerName(): void
    {
        $this->hooks->fire(self::COUNTER, null, 'mails.sent', 1, [], '{mail}');
        $this->hooks->fire(self::COUNTER, null, 'mails.sent', 1, [], 'By');
        $this->hooks->fire(self::COUNTER, null, 'mails.sent', 1, [], 'KiBy');
        $this->hooks->fire(self::HISTOGRAM, null, 'h', 1, [], 's', [1, 5]);
        $this->hooks->fire(self::HISTOGRAM, null, 'h', 2, [], 's', [10]);
        $this->hooks->fire(self::HISTOGRAM, null, 'h', 3);

        $metrics = $this->collect();
        $this->assertInstanceOf(Sum::class, $metrics[0]->data);
        $this->assertSame(3, $metrics[0]->data->dataPoints[0]->value);
        $this->assertInstanceOf(HistogramData::class, $metrics[1]->data);
        $this->assertSame([3, [1, 5]], [$metrics[1]->data->dataPoints[0]->count, $metrics[1]->data->dataPoints[0]->explicitBounds]);
        $this->assertSame(['warning', 'warning'], \array_column($this->logged->records, 'level'), 'one per name');
    }

    #[Test]
    public function aCounterAndAHistogramShareNothingButTheirNamesRule(): void
    {
        $this->hooks->fire(self::COUNTER, null, 'c', 1);
        $this->hooks->fire(self::HISTOGRAM, null, 'h', 2);

        $this->assertSame(['c', 'h'], \array_map(static fn (Metric $metric): string => $metric->name, $this->collect()));
    }
}
