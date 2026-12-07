<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\OpenTelemetry;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\CustomCollector;
use n5s\WpObservability\Metrics\CustomMeter;
use n5s\WpObservability\Metrics\Data\Histogram as HistogramData;
use n5s\WpObservability\Metrics\Data\HistogramDataPoint;
use n5s\WpObservability\Metrics\Data\Metric;
use n5s\WpObservability\Metrics\Data\NumberDataPoint;
use n5s\WpObservability\Metrics\Data\Sum;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\OpenTelemetry\Configurator;
use n5s\WpObservability\OpenTelemetry\Meter as BridgeMeter;
use n5s\WpObservability\OpenTelemetry\MeterProvider;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\OpenTelemetryState;
use n5s\WpObservability\Trace\AttributesFactory;
use n5s\WpObservability\Trace\InstrumentationScope;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Metrics as API;
use OpenTelemetry\API\Metrics\Noop\NoopGauge;
use OpenTelemetry\API\Metrics\Noop\NoopObservableCallback;
use OpenTelemetry\API\Metrics\Noop\NoopObservableCounter;
use OpenTelemetry\API\Metrics\Noop\NoopObservableGauge;
use OpenTelemetry\API\Metrics\Noop\NoopObservableUpDownCounter;
use OpenTelemetry\API\Metrics\Noop\NoopUpDownCounter;
use OpenTelemetry\API\Metrics\ObserverInterface;
use OpenTelemetry\Context\Context;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The bridge's meter side against the real API: from Globals::meterProvider() to a point of the site's meter.
 */
final class MeterTest extends TestCase
{
    private TestClock $clock;

    private Meter $meter;

    private TestLogger $logger;

    protected function setUp(): void
    {
        $this->clock = new TestClock(10_000_000_000);
        $this->meter = new Meter($this->clock);
        $this->logger = new TestLogger();
    }

    protected function tearDown(): void
    {
        OpenTelemetryState::reset();
    }

    /** Activates the bridge for a boot that exports metrics, and returns the provider the API answers with. */
    private function activate(bool $rethrow = false, bool $sampled = true, bool $metrics = true): API\MeterProviderInterface
    {
        $tracer = new Tracer($this->clock, TraceId::generate(), $sampled);
        $tracer->startSpan('GET', SpanKind::Server);
        $rescue = new Rescue($this->logger, $rethrow);
        $collector = null;
        if ($sampled) {
            $collector = new CustomCollector(new Marks(), $this->clock, new SpansLimit(), new BacktraceFactory());
            $collector->register($tracer);
        }
        $custom = $metrics ? new CustomMeter($this->meter, new AttributesFactory(), $rescue) : null;
        (new Configurator($tracer, $collector, $this->clock, $rescue, meter: $custom))->activate();

        return Globals::meterProvider();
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

        return $metrics[0]->data->dataPoints[0];
    }

    /** @return array{?string, ?string} the name and version of a metric's scope, null and null for the package's */
    private static function scope(Metric $metric): array
    {
        return [$metric->instrumentationScope?->name, $metric->instrumentationScope?->version];
    }

    #[Test]
    public function aCounterFromGlobalsRecordsAPointUnderItsMetersScope(): void
    {
        $provider = $this->activate();

        $counter = $provider->getMeter('acme/shop', '1.2.0', 'https://opentelemetry.io/schemas/1.30.0', ['scope.attribute' => 'ignored'])->createCounter('orders.placed', '{order}', 'Orders placed.');
        $counter->add(2, ['payment.method' => 'card']);
        $counter->add(1, ['payment.method' => 'card']);

        $this->assertInstanceOf(MeterProvider::class, $provider);
        $this->assertTrue($counter->isEnabled());
        $metric = $this->collect()[0];
        $this->assertSame(['orders.placed', '{order}', 'Orders placed.'], [$metric->name, $metric->unit, $metric->description]);
        $this->assertSame(['acme/shop', '1.2.0'], self::scope($metric));
        $this->assertInstanceOf(Sum::class, $metric->data);
        $this->assertSame(3, $metric->data->dataPoints[0]->value);
        $this->assertSame(['payment.method' => 'card'], $metric->data->dataPoints[0]->attributes->toArray(), 'no otel.scope.* attribute');
        $this->assertSame([], $this->logger->records);
    }

    #[Test]
    public function aMeterWithoutAVersionHasAScopeWithoutOne(): void
    {
        $this->activate()->getMeter('acme/shop')->createCounter('c')->add(1);

        $metric = $this->collect()[0];
        $this->assertSame(['acme/shop', null], self::scope($metric));
        $this->assertInstanceOf(Sum::class, $metric->data);
        $this->assertSame([], $metric->data->dataPoints[0]->attributes->toArray());
    }

    #[Test]
    public function anEmptyVersionIsKeptAsGiven(): void
    {
        $this->activate()->getMeter('acme/shop', '')->createCounter('c')->add(1);

        $this->assertSame(['acme/shop', ''], self::scope($this->collect()[0]));
    }

    /** The scope is the model's, never an attribute: a caller's own otel.scope.name stays his and changes no scope. */
    #[Test]
    public function aCallersOwnScopeAttributeStaysHis(): void
    {
        $this->activate()->getMeter('acme/shop')->createCounter('c')->add(1, ['otel.scope.name' => 'mine']);

        $metric = $this->collect()[0];
        $this->assertSame(['acme/shop', null], self::scope($metric));
        $this->assertInstanceOf(Sum::class, $metric->data);
        $this->assertSame(['otel.scope.name' => 'mine'], $metric->data->dataPoints[0]->attributes->toArray());
    }

    /** A null the caller gives under a scope key is no value, as any null: the scope is the meter's. */
    #[Test]
    public function aNullUnderAScopeKeyIsNoValue(): void
    {
        $this->activate()->getMeter('acme/lib', '1.0')->createCounter('c')->add(1, ['otel.scope.name' => null, 'otel.scope.version' => null, 5 => 'x', 'k' => null, 'kept' => 1]);

        $metric = $this->collect()[0];
        $this->assertSame(['acme/lib', '1.0'], self::scope($metric));
        $this->assertInstanceOf(Sum::class, $metric->data);
        $this->assertSame(['kept' => 1], $metric->data->dataPoints[0]->attributes->toArray());
    }

    #[Test]
    public function aHistogramReadsItsBoundariesFromTheAdvisory(): void
    {
        $histogram = $this->activate()->getMeter('acme')->createHistogram('import.duration', 's', null, ['ExplicitBucketBoundaries' => [1, 10, 60]]);
        $histogram->record(42.5, ['source' => 'csv']);

        $point = $this->histogramPoint();
        $this->assertTrue($histogram->isEnabled());
        $this->assertSame([1, 10, 60], $point->explicitBounds);
        $this->assertSame([0, 0, 1, 0], $point->bucketCounts);
        $this->assertSame(['source' => 'csv'], $point->attributes->toArray());
    }

    /** One library giving the same advice twice, once with ints and once with floats, gets one histogram. */
    #[Test]
    public function theSameAdviceAsIntsAndAsFloatsIsOneHistogram(): void
    {
        $provider = $this->activate();
        $provider->getMeter('plugin-a')->createHistogram('h', 's', null, ['ExplicitBucketBoundaries' => [1, 10, 60]])->record(5);
        $histogram = $provider->getMeter('plugin-a')->createHistogram('h', 's', null, ['ExplicitBucketBoundaries' => [1.0, 10.0, 60.0]]);
        $histogram->record(5);

        $this->assertTrue($histogram->isEnabled());
        $metrics = $this->collect();
        $this->assertCount(1, $metrics, 'two meters of one name and version are one scope');
        $this->assertInstanceOf(HistogramData::class, $metrics[0]->data);
        $this->assertSame([[1, 10, 60], 2], [$metrics[0]->data->dataPoints[0]->explicitBounds, $metrics[0]->data->dataPoints[0]->count]);
        $this->assertSame([], $this->logger->records);
    }

    /**
     * Inside one scope a later definition records into the first, with one warning per scope and name; the same
     * advice, or none, says nothing. Another scope gets an instrument of its own, and warns for itself.
     */
    #[Test]
    public function aLaterDefinitionInOneScopeRecordsIntoTheFirstWithOneWarning(): void
    {
        $provider = $this->activate(rethrow: true);
        $provider->getMeter('plugin-a')->createCounter('jobs.done', '{job}')->add(1);
        $provider->getMeter('plugin-a')->createCounter('jobs.done', 'By')->add(1);
        $provider->getMeter('plugin-a')->createCounter('jobs.done', 'ms')->add(1);
        $provider->getMeter('plugin-a')->createCounter('jobs.done')->add(1);
        $provider->getMeter('plugin-b')->createCounter('jobs.done', 'By')->add(1);
        $provider->getMeter('plugin-b')->createCounter('jobs.done', '{job}')->add(1);
        $provider->getMeter('plugin-a')->createHistogram('h', 's', null, ['ExplicitBucketBoundaries' => [1, 10]])->record(5);
        $provider->getMeter('plugin-a')->createHistogram('h', 's')->record(5);
        $provider->getMeter('plugin-a')->createHistogram('h', 's', null, ['ExplicitBucketBoundaries' => [2]])->record(5);

        $metrics = $this->collect();
        $this->assertSame(
            [['jobs.done', '{job}', 'plugin-a'], ['jobs.done', 'By', 'plugin-b'], ['h', 's', 'plugin-a']],
            \array_map(static fn (Metric $metric): array => [$metric->name, $metric->unit, $metric->instrumentationScope?->name], $metrics),
        );
        $this->assertInstanceOf(Sum::class, $metrics[0]->data);
        $this->assertSame(4, $metrics[0]->data->dataPoints[0]->value);
        $this->assertInstanceOf(HistogramData::class, $metrics[2]->data);
        $this->assertSame([[1, 10], 3], [$metrics[2]->data->dataPoints[0]->explicitBounds, $metrics[2]->data->dataPoints[0]->count]);
        $this->assertSame(['warning', 'warning', 'warning'], \array_column($this->logger->records, 'level'), 'one per scope and name');
        $this->assertStringContainsString('Instrument "jobs.done" keeps its first definition (the unit "By")', (string) $this->logger->records[1]['message'], 'plugin-b warns for itself');
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function advisoriesWithoutBoundaries(): iterable
    {
        yield 'none' => [[]];
        yield 'another advice' => [['Attributes' => ['k']]];
        yield 'boundaries that are no array' => [['ExplicitBucketBoundaries' => '1,10']];
    }

    /** @param array<mixed> $advisory */
    #[Test]
    #[DataProvider('advisoriesWithoutBoundaries')]
    public function aHistogramWithoutBoundariesGetsTheDefault(array $advisory): void
    {
        $this->activate()->getMeter('acme')->createHistogram('h', null, null, $advisory)->record(7);

        $this->assertSame(CustomMeter::DEFAULT_EXPLICIT_BUCKET_BOUNDARIES, $this->histogramPoint()->explicitBounds);
        $this->assertSame([], $this->logger->records);
    }

    #[Test]
    public function boundariesTheModelRefusesGiveAnInertHistogramAndOneLog(): void
    {
        $histogram = $this->activate()->getMeter('acme')->createHistogram('h', null, null, ['ExplicitBucketBoundaries' => [10, 1]]);
        $histogram->record(1);

        $this->assertFalse($histogram->isEnabled());
        $this->assertSame([], $this->collect());
        $this->assertCount(1, $this->logger->records);
        $this->assertStringContainsString('The bucket boundaries of "h" must increase strictly.', (string) $this->logger->records[0]['message']);
    }

    #[Test]
    public function anIterableIsReadNoFurtherThanTheAttributeLimit(): void
    {
        $read = 0;
        $attributes = (static function () use (&$read): \Generator {
            for ($i = 0; $i < 1000; ++$i) {
                ++$read;
                yield 'k' . $i => $i;
            }
        })();

        $this->activate()->getMeter('acme')->createCounter('c')->add(1, $attributes);

        $kept = $this->sumPoint()->attributes->toArray();
        $this->assertSame(AttributesFactory::ATTRIBUTE_COUNT_LIMIT + 1, $read, 'the 128 entries read, the 129th produced and left: not read to its end');
        $this->assertCount(AttributesFactory::ATTRIBUTE_COUNT_LIMIT, $kept, 'the first entries, all of them: the scope takes none');
        $this->assertArrayHasKey('k0', $kept);
        $this->assertArrayHasKey('k127', $kept);
        $this->assertArrayNotHasKey('k128', $kept);
    }

    /** 130 caller entries: the caller keeps his first 128, every one. */
    #[Test]
    public function theCallerKeepsHisFirst128Entries(): void
    {
        $attributes = [];
        for ($i = 0; $i < 130; ++$i) {
            $attributes['k' . $i] = $i;
        }

        $this->activate()->getMeter('acme/lib', '1.0')->createCounter('c')->add(1, $attributes);

        $this->assertSame(\array_slice($attributes, 0, AttributesFactory::ATTRIBUTE_COUNT_LIMIT), $this->sumPoint()->attributes->toArray());
    }

    #[Test]
    public function aNullValueIsNoValueAndAKeyThatIsNoStringIsLeftOut(): void
    {
        $this->activate()->getMeter('acme')->createCounter('c')->add(1, ['gone' => null, 'kept' => 'v', 7 => 'integer key']);

        $this->assertSame(['kept' => 'v'], $this->sumPoint()->attributes->toArray());
    }

    #[Test]
    public function anIterableThatThrowsGivesNoAttribute(): void
    {
        $attributes = (static function (): \Generator {
            yield 'k' => 'v';

            throw new \RuntimeException('the caller\'s iterable failed');
        })();

        $this->activate(rethrow: true)->getMeter('acme', '1.0')->createCounter('c')->add(1, $attributes);

        $this->assertSame([], $this->sumPoint()->attributes->toArray());
        $this->assertSame([], $this->logger->records, 'a caller\'s mistake, not reported');
    }

    #[Test]
    public function attributesThatAreNoIterableGiveNoAttribute(): void
    {
        $counter = (new BridgeMeter(new CustomMeter($this->meter), new InstrumentationScope('acme', '1.0')))->createCounter('c');

        $counter->add(1, 'k=v');

        $this->assertSame([], $this->sumPoint()->attributes->toArray());
    }

    #[Test]
    public function aHistogramKeepsItsUnitAndDescriptionAndLeavesOutWhatIsNoString(): void
    {
        $meter = new BridgeMeter(new CustomMeter($this->meter), new InstrumentationScope('acme'));

        $meter->createHistogram('h', 's', 'Durations.')->record(1);
        $meter->createHistogram('i', 5, ['no description'])->record(1);

        $metrics = $this->collect();
        $this->assertSame([['h', 's', 'Durations.'], ['i', null, null]], \array_map(static fn (Metric $metric): array => [$metric->name, $metric->unit, $metric->description], $metrics));
    }

    #[Test]
    public function anAmountThatIsNoNumberRecordsNothing(): void
    {
        $meter = new BridgeMeter(new CustomMeter($this->meter), new InstrumentationScope('acme'));

        $meter->createCounter('c')->add('3');
        $meter->createHistogram('h')->record(null);

        $this->assertSame([], $this->collect());
    }

    /** @return iterable<string, array{\Closure(API\MeterInterface): void, string}> */
    public static function refusals(): iterable
    {
        yield 'a name outside the syntax' => [static function (API\MeterInterface $meter): void {
            $meter->createCounter('orders placed')->add(1);
        }, 'An instrument name starts with a letter',];
        yield 'a histogram name outside the syntax' => [static function (API\MeterInterface $meter): void {
            $meter->createHistogram('9lives')->record(1);
        }, 'An instrument name starts with a letter',];
        yield 'a negative amount' => [static function (API\MeterInterface $meter): void {
            $meter->createCounter('c')->add(-1);
        }, 'An amount is a finite number, zero or more',];
        yield 'NAN' => [static function (API\MeterInterface $meter): void {
            $meter->createHistogram('h')->record(\NAN);
        }, 'An amount is a finite number, zero or more',];
        yield 'a name taken by another kind' => [static function (API\MeterInterface $meter): void {
            $meter->createCounter('c');
            $meter->createHistogram('c');
        }, 'Instrument "c" of the scope "acme" already exists',];
    }

    /** @param \Closure(API\MeterInterface): void $call */
    #[Test]
    #[DataProvider('refusals')]
    public function nothingIsThrownUnderRethrowAndTheRefusalIsLoggedOnce(\Closure $call, string $message): void
    {
        $call($this->activate(rethrow: true)->getMeter('acme'));

        $this->assertCount(1, $this->logger->records);
        $this->assertStringContainsString($message, (string) $this->logger->records[0]['message']);
    }

    /** @return iterable<string, array{\Closure(API\MeterInterface, callable): object, class-string}> */
    public static function otherKinds(): iterable
    {
        yield 'an up-down counter' => [static fn (API\MeterInterface $meter, callable $callback): object => $meter->createUpDownCounter('u'), NoopUpDownCounter::class];
        yield 'a gauge' => [static fn (API\MeterInterface $meter, callable $callback): object => $meter->createGauge('g'), NoopGauge::class];
        yield 'an observable counter' => [static fn (API\MeterInterface $meter, callable $callback): object => $meter->createObservableCounter('oc', null, null, [], $callback), NoopObservableCounter::class];
        yield 'an observable counter, the callback as the advisory' => [static fn (API\MeterInterface $meter, callable $callback): object => $meter->createObservableCounter('oc', null, null, $callback), NoopObservableCounter::class];
        yield 'an observable gauge' => [static fn (API\MeterInterface $meter, callable $callback): object => $meter->createObservableGauge('og', null, null, [], $callback), NoopObservableGauge::class];
        yield 'an observable up-down counter' => [static fn (API\MeterInterface $meter, callable $callback): object => $meter->createObservableUpDownCounter('ou', null, null, [], $callback), NoopObservableUpDownCounter::class];
    }

    /**
     * The other kinds are the API's own no-ops, disabled; their callbacks never run, also once the site's meter is
     * collected, and nothing reaches it.
     *
     * @param \Closure(API\MeterInterface, callable): object $create
     * @param class-string $class
     */
    #[Test]
    #[DataProvider('otherKinds')]
    public function theOtherKindsAreTheApisNoOpsAndTheirCallbacksNeverRun(\Closure $create, string $class): void
    {
        $calls = 0;
        $callback = static function (ObserverInterface $observer) use (&$calls): void {
            ++$calls;
            $observer->observe(1);
        };

        $instrument = $create($this->activate()->getMeter('acme'), $callback);
        if ($instrument instanceof API\UpDownCounterInterface) {
            $instrument->add(-1);
        }
        if ($instrument instanceof API\GaugeInterface) {
            $instrument->record(420);
        }

        $this->assertInstanceOf($class, $instrument);
        $this->assertInstanceOf(API\Instrument::class, $instrument);
        $this->assertFalse($instrument->isEnabled());
        $this->assertSame([], $this->collect());
        $this->assertSame(0, $calls);
        $this->assertSame([], $this->logger->records);
    }

    #[Test]
    public function batchObserveIsTheApisNoOpAndItsCallbackNeverRuns(): void
    {
        $calls = 0;
        $meter = $this->activate()->getMeter('acme');

        $token = $meter->batchObserve(static function () use (&$calls): void {
            ++$calls;
        }, $meter->createObservableCounter('oc'), $meter->createObservableGauge('og'));
        $token->detach();
        $this->collect();

        $this->assertInstanceOf(NoopObservableCallback::class, $token);
        $this->assertSame(0, $calls);
    }

    #[Test]
    public function withMetricsOffNoMeterProviderIsInstalled(): void
    {
        $provider = $this->activate(metrics: false);

        $this->assertNotInstanceOf(MeterProvider::class, $provider);
        $this->assertFalse($provider->getMeter('acme')->createCounter('c')->isEnabled(), 'the API\'s no-op');
    }

    #[Test]
    public function anUnsampledRequestRecords(): void
    {
        $this->activate(sampled: false)->getMeter('acme')->createCounter('c')->add(5);

        $this->assertSame(5, $this->sumPoint()->value);
    }

    #[Test]
    public function aMeasurementIgnoresTheContextGiven(): void
    {
        $meter = $this->activate()->getMeter('acme');

        $meter->createCounter('c')->add(1, [], Context::getCurrent());
        $meter->createCounter('c')->add(1, [], false);

        $this->assertSame(2, $this->sumPoint()->value);
    }

    /** Two libraries using one name have two metrics of that name, each with its own unit, and no warning. */
    #[Test]
    public function twoMetersOfOneNameGiveTwoMetricsEachWithItsUnit(): void
    {
        $provider = $this->activate(rethrow: true);
        $provider->getMeter('plugin-a')->createCounter('jobs.done', '{job}')->add(1);
        $provider->getMeter('plugin-b', '2.0')->createCounter('jobs.done', 'By')->add(2);

        $metrics = $this->collect();

        $this->assertSame(
            [['jobs.done', '{job}', ['plugin-a', null]], ['jobs.done', 'By', ['plugin-b', '2.0']]],
            \array_map(static fn (Metric $metric): array => [$metric->name, $metric->unit, self::scope($metric)], $metrics),
        );
        $this->assertInstanceOf(Sum::class, $metrics[1]->data);
        $this->assertSame([2, []], [$metrics[1]->data->dataPoints[0]->value, $metrics[1]->data->dataPoints[0]->attributes->toArray()]);
        $this->assertSame([], $this->logger->records);
    }

    /** A counter in one scope and a histogram of the same name in another both record. */
    #[Test]
    public function aCounterAndAHistogramOfOneNameInTwoScopesBothRecord(): void
    {
        $provider = $this->activate(rethrow: true);
        $counter = $provider->getMeter('plugin-a')->createCounter('jobs');
        $histogram = $provider->getMeter('plugin-b')->createHistogram('jobs', 's', null, ['ExplicitBucketBoundaries' => [1]]);
        $counter->add(3);
        $histogram->record(0.5);

        $this->assertTrue($histogram->isEnabled());
        $metrics = $this->collect();
        $this->assertInstanceOf(Sum::class, $metrics[0]->data);
        $this->assertInstanceOf(HistogramData::class, $metrics[1]->data);
        $this->assertSame([['plugin-a', null], ['plugin-b', null]], [self::scope($metrics[0]), self::scope($metrics[1])]);
        $this->assertSame(3, $metrics[0]->data->dataPoints[0]->value);
        $point = $metrics[1]->data->dataPoints[0];
        $this->assertSame([1, 0.5, [1], [1, 0]], [$point->count, $point->sum, $point->explicitBounds, $point->bucketCounts]);
        $this->assertSame([], $this->logger->records);
    }

    /**
     * Through the bridge a name the package uses is a new instrument under the caller's scope: the package's histogram
     * keeps its own definition and points, and the caller's counter of that name records.
     */
    #[Test]
    public function theBridgesHttpClientRequestDurationIsNotThePackages(): void
    {
        $package = $this->meter->createHistogram('http.client.request.duration', [0.1, 1], 's');
        $package->record(0.2);
        $counter = $this->activate(rethrow: true)->getMeter('acme/guzzle')->createCounter('http.client.request.duration');
        $counter->add(7);

        $this->assertTrue($counter->isEnabled());
        $metrics = $this->collect();
        $this->assertSame([[null, null], ['acme/guzzle', null]], [self::scope($metrics[0]), self::scope($metrics[1])]);
        $this->assertInstanceOf(HistogramData::class, $metrics[0]->data);
        $this->assertSame(1, $metrics[0]->data->dataPoints[0]->count);
        $this->assertInstanceOf(Sum::class, $metrics[1]->data);
        $this->assertSame(7, $metrics[1]->data->dataPoints[0]->value);
        $this->assertSame([], $this->logger->records);
    }

    #[Test]
    public function aNameThatIsNoStringIsRefusedAndAMeterNameThatIsNoneGivesTheEmptyName(): void
    {
        $custom = new CustomMeter($this->meter, new AttributesFactory(), new Rescue($this->logger));
        // The provider's own class, whose parameters are wider than the interface's.
        $meter = (new MeterProvider($custom))->getMeter(42, 1);

        $meter->createCounter(null)->add(1);
        $meter->createCounter('c')->add(1, ['k' => 'v']);

        $metric = $this->collect()[0];
        $this->assertSame(['', null], self::scope($metric), 'a version that is no string is none');
        $this->assertInstanceOf(Sum::class, $metric->data);
        $this->assertSame(['k' => 'v'], $metric->data->dataPoints[0]->attributes->toArray());
        $this->assertCount(1, $this->logger->records, 'the name that is no string, refused');
    }

    /** A meter named '' and one whose name is no string are one scope, apart from the package's. */
    #[Test]
    public function anEmptyNameAndANameThatIsNoStringAreOneScope(): void
    {
        $custom = new CustomMeter($this->meter);
        $custom->createCounter('c')->add(5);
        $provider = new MeterProvider($custom);
        $provider->getMeter('')->createCounter('c')->add(1);
        $provider->getMeter()->createCounter('c')->add(1);

        $metrics = $this->collect();
        $this->assertSame([[null, null], ['', null]], [self::scope($metrics[0]), self::scope($metrics[1])]);
        $this->assertInstanceOf(Sum::class, $metrics[1]->data);
        $this->assertSame(2, $metrics[1]->data->dataPoints[0]->value);
    }

    #[Test]
    public function aUnitAndADescriptionThatAreNoStringCountAsNotGiven(): void
    {
        // The bridge's own class, whose parameters are wider than the interface's.
        (new BridgeMeter(new CustomMeter($this->meter), new InstrumentationScope('')))->createCounter('c', 5, ['not a description'])->add(1);

        $metric = $this->collect()[0];
        $this->assertSame([null, null], [$metric->unit, $metric->description]);
        $this->assertSame(['', null], self::scope($metric));
    }
}
