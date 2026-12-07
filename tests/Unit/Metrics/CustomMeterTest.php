<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Metrics;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Exception\RuntimeException;
use n5s\WpObservability\Metrics\CustomMeter;
use n5s\WpObservability\Metrics\Data\Histogram as HistogramData;
use n5s\WpObservability\Metrics\Data\HistogramDataPoint;
use n5s\WpObservability\Metrics\Data\Metric;
use n5s\WpObservability\Metrics\Data\NumberDataPoint;
use n5s\WpObservability\Metrics\Data\Sum;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\Metrics\MetricLimits;
use n5s\WpObservability\Metrics\SpanMetricsProcessor;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\AttributesFactory;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use n5s\WpObservability\Trace\InstrumentationScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CustomMeterTest extends TestCase
{
    private TestLogger $logged;

    private Meter $meter;

    protected function setUp(): void
    {
        $this->logged = new TestLogger();
        $this->meter = new Meter(new TestClock(1));
    }

    private function custom(bool $rethrow = false, ?Meter $meter = null): CustomMeter
    {
        $rescue = new Rescue($this->logged, $rethrow);

        return new CustomMeter($meter ?? $this->meter, new AttributesFactory(), $rescue);
    }

    /** @return list<Metric> */
    private function collect(): array
    {
        return $this->meter->collect();
    }

    /** @return list<NumberDataPoint> */
    private function sumPoints(Metric $metric): array
    {
        $this->assertInstanceOf(Sum::class, $metric->data);

        return $metric->data->dataPoints;
    }

    /** @return list<HistogramDataPoint> */
    private function histogramPoints(Metric $metric): array
    {
        $this->assertInstanceOf(HistogramData::class, $metric->data);

        return $metric->data->dataPoints;
    }

    /** @return list<string> */
    private function messages(): array
    {
        return \array_map(static fn (array $record): string => \is_string($record['message']) ? $record['message'] : '', $this->logged->records);
    }

    /** @return iterable<string, array{\Closure(CustomMeter): void}> */
    public static function calls(): iterable
    {
        yield 'a counter added to' => [static function (CustomMeter $meter): void {
            $meter->createCounter('orders', '{order}', 'Orders.')->add(1, ['k' => 'v']);
        },];
        yield 'a histogram recorded' => [static function (CustomMeter $meter): void {
            $meter->createHistogram('import.duration', 's', null, [1, 2])->record(1.5);
        },];
        yield 'an invalid name' => [static function (CustomMeter $meter): void {
            $meter->createCounter('0 bad')->add(1);
        },];
        yield 'invalid boundaries' => [static function (CustomMeter $meter): void {
            $meter->createHistogram('h', null, null, [2, 1])->record(1);
        },];
        yield 'a negative amount' => [static function (CustomMeter $meter): void {
            $meter->createCounter('c')->add(-1);
        },];
        yield 'NAN' => [static function (CustomMeter $meter): void {
            $meter->createHistogram('h')->record(\NAN);
        },];
        yield 'a counter then a histogram of one name' => [static function (CustomMeter $meter): void {
            $meter->createCounter('c');
            $meter->createHistogram('c');
        },];
        yield 'attributes the model refuses' => [static function (CustomMeter $meter): void {
            $meter->createCounter('c')->add(1, [1 => new \stdClass(), 'k' => null]);
        },];
    }

    #[Test]
    public function theScopeReachesTheInstrument(): void
    {
        $scope = new InstrumentationScope('acme/shop', '1.2.0');
        $custom = $this->custom(rethrow: true);

        $custom->createCounter('orders', null, null, $scope)->add(1);
        $custom->createHistogram('import.duration', 's', null, [1], $scope)->record(1);
        $custom->createCounter('mails')->add(1);

        $this->assertSame([$scope, $scope, null], \array_map(static fn (Metric $metric): ?InstrumentationScope => $metric->instrumentationScope, $this->collect()));
    }

    /** The first definition wins per scope: another scope's definition of the name is an instrument of its own. */
    #[Test]
    public function theFirstDefinitionWinsPerScope(): void
    {
        $a = new InstrumentationScope('plugin-a');
        $b = new InstrumentationScope('plugin-b');
        $custom = $this->custom(rethrow: true);

        $custom->createHistogram('jobs', 's', null, [1, 2], $a)->record(1);
        $custom->createHistogram('jobs', 'ms', null, [5], $b)->record(1);
        $custom->createHistogram('jobs', null, null, null, $a)->record(1);

        $metrics = $this->collect();
        $this->assertSame([['s', [1, 2], 2], ['ms', [5], 1]], \array_map(fn (Metric $metric): array => [$metric->unit, $this->histogramPoints($metric)[0]->explicitBounds, $this->histogramPoints($metric)[0]->count], $metrics));
        $this->assertSame([], $this->messages());
    }

    /** A differing unit warns once per scope and name; a second scope warns for itself, the package's scope too. */
    #[Test]
    public function aDifferingUnitWarnsOncePerScopeAndName(): void
    {
        $a = new InstrumentationScope('plugin-a');
        $b = new InstrumentationScope('plugin-b');
        $custom = $this->custom(rethrow: true);

        foreach ([$a, $b, null] as $scope) {
            $custom->createCounter('jobs', '{job}', null, $scope)->add(1);
            $custom->createCounter('jobs', 'By', null, $scope)->add(1);
            $custom->createCounter('jobs', 'ms', null, $scope)->add(1);
        }
        $custom->createCounter('jobs', 'By', null, new InstrumentationScope('plugin-a', ''))->add(1);

        $warning = '[wp-observability] Instrument "jobs" keeps its first definition (the unit "{job}"): the other unit or bucket boundaries given later are ignored.';
        $this->assertSame([$warning, $warning, $warning], $this->messages());
        $this->assertSame([4, 3, 3], \array_map(fn (Metric $metric): int|float => $this->sumPoints($metric)[0]->value, $this->collect()));
    }

    /** The other kind is refused inside the scope that has the name, and accepted in another. */
    #[Test]
    public function theOtherKindIsRefusedInTheSameScopeAndAcceptedInAnother(): void
    {
        $a = new InstrumentationScope('plugin-a');
        $custom = $this->custom();
        $custom->createCounter('jobs', null, null, $a)->add(1);

        $refused = $custom->createHistogram('jobs', null, null, null, $a);
        $accepted = $custom->createHistogram('jobs', null, null, null, new InstrumentationScope('plugin-b'));
        $package = $custom->createHistogram('jobs');

        $this->assertSame([false, true, true], [$refused->isEnabled(), $accepted->isEnabled(), $package->isEnabled()]);
        $this->assertCount(1, $this->logged->records);
        $this->assertStringContainsString('Instrument "jobs" of the scope "plugin-a" already exists', $this->messages()[0]);
    }

    /** Without a scope a name the package uses is the package's instrument; with one, a new instrument. */
    #[Test]
    public function aPackageNameIsThePackagesInstrumentWithoutAScopeOnly(): void
    {
        $package = $this->meter->createHistogram('http.client.request.duration', [0.1, 1], 's');
        $custom = $this->custom(rethrow: true);

        $custom->createHistogram('http.client.request.duration')->record(0.5);
        $custom->createHistogram('http.client.request.duration', null, null, null, new InstrumentationScope('acme/guzzle'))->record(0.5);

        $metrics = $this->collect();
        $this->assertCount(2, $metrics);
        $this->assertSame([[0.1, 1], 1, null], [$this->histogramPoints($metrics[0])[0]->explicitBounds, $this->histogramPoints($metrics[0])[0]->count, $metrics[0]->instrumentationScope]);
        $this->assertSame(CustomMeter::DEFAULT_EXPLICIT_BUCKET_BOUNDARIES, $this->histogramPoints($metrics[1])[0]->explicitBounds);
        $this->assertSame('acme/guzzle', $metrics[1]->instrumentationScope?->name);
        $this->assertSame($package, $this->meter->get('http.client.request.duration'));
    }

    /**
     * A caller that multiplies scopes is bounded by the one budget, as one that multiplies names: past it a creation
     * is refused and logged, whatever its scope.
     */
    #[Test]
    public function multiplyingScopesSpendsTheOneBudget(): void
    {
        $meter = new Meter(new TestClock(1), new MetricLimits(64 * 1024));
        $custom = $this->custom(meter: $meter);

        $enabled = 0;
        for ($index = 0; $index < 100; ++$index) {
            $enabled += $custom->createCounter('jobs', null, null, new InstrumentationScope('lib-' . $index))->isEnabled() ? 1 : 0;
        }

        $this->assertGreaterThan(20, $enabled);
        $this->assertLessThan(100, $enabled, 'the budget refused the rest');
        $this->assertCount(1, $this->logged->records, 'the first refusal logged, the rest counted');
        $this->assertStringContainsString('the meter reached its size limit', $this->messages()[0]);
    }

    /** @param \Closure(CustomMeter): void $call */
    #[Test]
    #[DataProvider('calls')]
    public function withoutAMeterNothingIsThrownOrLoggedForAnyInput(\Closure $call): void
    {
        $rescue = new Rescue($this->logged, true);
        $call(new CustomMeter(null, new AttributesFactory(), $rescue));
        $call(new CustomMeter());

        $this->assertSame([], $this->logged->records);
    }

    #[Test]
    public function aCounterRecordsIntoTheMeter(): void
    {
        $counter = $this->custom()->createCounter('orders', '{order}', 'Orders placed.');
        $counter->add(2, ['payment.method' => 'card']);
        $counter->add(1.5, ['payment.method' => 'card']);
        $counter->add(1);

        $metrics = $this->collect();

        $this->assertSame(['orders', '{order}', 'Orders placed.'], [$metrics[0]->name, $metrics[0]->unit, $metrics[0]->description]);
        $points = $this->sumPoints($metrics[0]);
        $this->assertSame([3.5, 1], [$points[0]->value, $points[1]->value]);
        $this->assertSame([['payment.method' => 'card'], []], [$points[0]->attributes->toArray(), $points[1]->attributes->toArray()]);
        $this->assertSame([], $this->logged->records);
    }

    #[Test]
    public function aHistogramRecordsIntoTheMeterWithItsBoundaries(): void
    {
        $histogram = $this->custom()->createHistogram('import.duration', 's', 'Imports.', [1, 10]);
        $histogram->record(0.5, ['source' => 'csv']);
        $histogram->record(20, ['source' => 'csv']);

        $metrics = $this->collect();

        $this->assertSame(['import.duration', 's', 'Imports.'], [$metrics[0]->name, $metrics[0]->unit, $metrics[0]->description]);
        $point = $this->histogramPoints($metrics[0])[0];
        $this->assertSame([1, 10], $point->explicitBounds);
        $this->assertSame([1, 0, 1], $point->bucketCounts);
        $this->assertSame(['source' => 'csv'], $point->attributes->toArray());
    }

    #[Test]
    public function aHistogramWithoutBoundariesGetsTheSpecificationsDefault(): void
    {
        $this->custom()->createHistogram('h')->record(7);

        $point = $this->histogramPoints($this->collect()[0])[0];

        $this->assertSame([0, 5, 10, 25, 50, 75, 100, 250, 500, 750, 1000, 2500, 5000, 7500, 10000], CustomMeter::DEFAULT_EXPLICIT_BUCKET_BOUNDARIES);
        $this->assertSame(CustomMeter::DEFAULT_EXPLICIT_BUCKET_BOUNDARIES, $point->explicitBounds);
        $this->assertSame(1, $point->bucketCounts[2], '7 falls in (5, 10]');
    }

    #[Test]
    public function anEmptyListOfBoundariesIsOneBucket(): void
    {
        $this->custom()->createHistogram('h', null, null, [])->record(7);

        $point = $this->histogramPoints($this->collect()[0])[0];

        $this->assertSame([], $point->explicitBounds);
        $this->assertSame([1], $point->bucketCounts);
    }

    #[Test]
    public function aNameIsGetOrCreatedSoACallMayBeChained(): void
    {
        $custom = $this->custom();
        $custom->createCounter('mails.sent')->add(1);
        $custom->createCounter('mails.sent')->add(1);
        $custom->createCounter('Mails.Sent')->add(1);
        $custom->createHistogram('h')->record(1);
        $custom->createHistogram('h')->record(2);

        $metrics = $this->collect();

        $this->assertCount(2, $metrics);
        $this->assertSame(3, $this->sumPoints($metrics[0])[0]->value);
        $this->assertSame(2, $this->histogramPoints($metrics[1])[0]->count);
    }

    #[Test]
    public function aPackageInstrumentAskedForWithItsDefinitionIsRecordedInto(): void
    {
        // As SpanMetricsProcessor creates them.
        $queries = $this->meter->createCounter('wp.db.queries', '{query}', 'Database queries run through wpdb.');
        $duration = $this->meter->createHistogram('http.server.request.duration', SpanMetricsProcessor::EXPLICIT_BUCKET_BOUNDARIES, 's');
        $queries->add(20, Attributes::create(['wp.context' => 'front']));
        $duration->record(0.1, Attributes::create(['wp.context' => 'front']));

        $this->custom()->createCounter('wp.db.queries', '{query}')->add(4, ['wp.context' => 'front']);
        $this->custom()->createHistogram('http.server.request.duration', 's', null, SpanMetricsProcessor::EXPLICIT_BUCKET_BOUNDARIES)->record(0.2, ['wp.context' => 'front']);

        $metrics = $this->collect();
        $this->assertSame(['wp.db.queries', 'http.server.request.duration'], \array_map(static fn (Metric $metric): string => $metric->name, $metrics));
        $this->assertSame([24], \array_map(static fn (NumberDataPoint $point): int|float => $point->value, $this->sumPoints($metrics[0])), 'one series: the site\'s 4 in the package\'s');
        $this->assertSame([2], \array_map(static fn (HistogramDataPoint $point): int => $point->count, $this->histogramPoints($metrics[1])));
        $this->assertSame([], $this->logged->records);
    }

    /**
     * The convention's boundaries typed as floats (decoded from JSON, an option) are the package's definition: a site
     * histogram joins http.server.request.duration, whose constant mixes ints and floats.
     */
    #[Test]
    public function aPackageHistogramAskedForWithItsBoundariesAsFloatsIsJoined(): void
    {
        $package = $this->meter->createHistogram('http.server.request.duration', SpanMetricsProcessor::EXPLICIT_BUCKET_BOUNDARIES, 's');
        $floats = \array_map(\floatval(...), SpanMetricsProcessor::EXPLICIT_BUCKET_BOUNDARIES);
        $package->record(0.2);

        $this->custom()->createHistogram('http.server.request.duration', 's', null, $floats)->record(0.3);

        $point = $this->histogramPoints($this->collect()[0])[0];
        $this->assertSame(2, $point->count, 'one series: the site\'s value with the package\'s');
        $this->assertSame(SpanMetricsProcessor::EXPLICIT_BUCKET_BOUNDARIES, $point->explicitBounds);
        $this->assertSame([], $this->logged->records);
    }

    /** The other kind under a package instrument's name is refused; the package's instrument still records. */
    #[Test]
    public function aPackageInstrumentAskedForAsTheOtherKindIsRefused(): void
    {
        $package = $this->meter->createCounter('wp.db.queries', '{query}');

        $this->custom()->createHistogram('wp.db.queries', '{query}')->record(1);

        $this->assertSame([], $this->collect(), 'nothing recorded');
        $this->assertCount(1, $this->logged->records);
        $this->assertStringContainsString('LogicException: Instrument "wp.db.queries" already exists with another type, unit or bucket boundaries.', $this->messages()[0]);
        $package->add(1);
        $this->assertCount(1, $this->collect(), 'the package\'s instrument still records');
    }

    /** A site histogram under a package histogram's name with other boundaries records into the package's series. */
    #[Test]
    public function aPackageHistogramAskedForWithOtherBoundariesIsJoinedWithOneWarning(): void
    {
        $this->meter->createHistogram('http.server.request.duration', SpanMetricsProcessor::EXPLICIT_BUCKET_BOUNDARIES, 's')->record(0.2);

        $this->custom()->createHistogram('http.server.request.duration', 's', null, [1, 2, 3])->record(0.3);
        $this->custom()->createHistogram('http.server.request.duration')->record(0.4);

        $point = $this->histogramPoints($this->collect()[0])[0];
        $this->assertSame([3, SpanMetricsProcessor::EXPLICIT_BUCKET_BOUNDARIES], [$point->count, $point->explicitBounds]);
        $this->assertSame(['warning'], \array_column($this->logged->records, 'level'));
        $this->assertStringStartsWith('[wp-observability] Instrument "http.server.request.duration" keeps its first definition (the unit "s", the bucket boundaries [0.005, ', $this->messages()[0]);
    }

    /** @return iterable<string, array{\Closure(CustomMeter): void, int|float, list<string>}> the later calls, the value, the levels logged */
    public static function laterCounterCalls(): iterable
    {
        yield 'without a unit' => [static function (CustomMeter $meter): void {
            $meter->createCounter('mails.sent')->add(1);
        }, 3, [],];
        yield 'with the same unit' => [static function (CustomMeter $meter): void {
            $meter->createCounter('Mails.Sent', '{mail}')->add(1);
        }, 3, [],];
        yield 'with an empty unit' => [static function (CustomMeter $meter): void {
            $meter->createCounter('mails.sent', '')->add(1);
        }, 3, [],];
        yield 'with another description' => [static function (CustomMeter $meter): void {
            $meter->createCounter('mails.sent', '{mail}', 'Another.')->add(1);
        }, 3, [],];
        yield 'with another unit, twice' => [static function (CustomMeter $meter): void {
            $meter->createCounter('mails.sent', 'By')->add(1);
            $meter->createCounter('MAILS.SENT', 'KiBy')->add(1);
        }, 4, ['warning'],];
        yield 'with a unit that is not ASCII' => [static function (CustomMeter $meter): void {
            $meter->createCounter('mails.sent', "\u{b5}")->add(1);
        }, 3, ['warning'],];
    }

    /**
     * The first definition of a counter wins: a later call records into it, a unit left out says nothing, another unit is
     * one warning per name and request.
     *
     * @param \Closure(CustomMeter): void $calls
     * @param list<string> $levels
     */
    #[Test]
    #[DataProvider('laterCounterCalls')]
    public function aLaterCallOfACounterRecordsIntoItsFirstDefinition(\Closure $calls, int|float $value, array $levels): void
    {
        $custom = $this->custom(rethrow: true);
        $custom->createCounter('mails.sent', '{mail}', 'Mails sent.')->add(2);

        $calls($custom);

        $metric = $this->collect()[0];
        $this->assertSame(['mails.sent', '{mail}', 'Mails sent.'], [$metric->name, $metric->unit, $metric->description]);
        $this->assertSame($value, $this->sumPoints($metric)[0]->value);
        $this->assertSame($levels, \array_column($this->logged->records, 'level'));
        if ($levels !== []) {
            $this->assertSame('[wp-observability] Instrument "mails.sent" keeps its first definition (the unit "{mail}"): the other unit or bucket boundaries given later are ignored.', $this->messages()[0]);
        }
    }

    /** @return iterable<string, array{\Closure(CustomMeter): void, int, list<string>}> the later calls, the count, the levels logged */
    public static function laterHistogramCalls(): iterable
    {
        yield 'without a unit or boundaries' => [static function (CustomMeter $meter): void {
            $meter->createHistogram('import.duration')->record(1);
        }, 2, [],];
        yield 'with the same boundaries as floats' => [static function (CustomMeter $meter): void {
            $meter->createHistogram('import.duration', 's', null, [1.0, 5.0, 15.0])->record(1);
        }, 2, [],];
        yield 'with other boundaries, twice' => [static function (CustomMeter $meter): void {
            $meter->createHistogram('import.duration', null, null, [1, 2])->record(1);
            $meter->createHistogram('import.duration', null, null, [3])->record(1);
        }, 3, ['warning'],];
        yield 'with the boundaries as numeric strings' => [static function (CustomMeter $meter): void {
            $meter->createHistogram('import.duration', null, null, ['1', '5', '15'])->record(1);
        }, 2, ['warning'],];
        yield 'with boundaries the model would refuse' => [static function (CustomMeter $meter): void {
            $meter->createHistogram('import.duration', null, null, [5, 1])->record(1);
        }, 2, ['warning'],];
        yield 'with another unit, then other boundaries' => [static function (CustomMeter $meter): void {
            $meter->createHistogram('import.duration', 'ms')->record(1);
            $meter->createHistogram('import.duration', null, null, [1])->record(1);
        }, 3, ['warning'],];
    }

    /**
     * @param \Closure(CustomMeter): void $calls
     * @param list<string> $levels
     */
    #[Test]
    #[DataProvider('laterHistogramCalls')]
    public function aLaterCallOfAHistogramRecordsIntoItsFirstDefinition(\Closure $calls, int $count, array $levels): void
    {
        $custom = $this->custom(rethrow: true);
        $custom->createHistogram('import.duration', 's', null, [1, 5, 15])->record(2);

        $calls($custom);

        $metric = $this->collect()[0];
        $point = $this->histogramPoints($metric)[0];
        $this->assertSame(['s', [1, 5, 15], $count], [$metric->unit, $point->explicitBounds, $point->count]);
        $this->assertSame($levels, \array_column($this->logged->records, 'level'));
        if ($levels !== []) {
            $this->assertSame('[wp-observability] Instrument "import.duration" keeps its first definition (the unit "s", the bucket boundaries [1, 5, 15]): the other unit or bucket boundaries given later are ignored.', $this->messages()[0]);
        }
    }

    #[Test]
    public function withoutARescueAnotherDefinitionStillRecordsSilently(): void
    {
        $custom = new CustomMeter($this->meter);
        $custom->createCounter('c', 'By')->add(1);
        $custom->createCounter('c', 'KiBy')->add(1);

        $this->assertSame(2, $this->sumPoints($this->collect()[0])[0]->value);
    }

    #[Test]
    public function theAttributeRuleApplies(): void
    {
        $attributes = ['db.query.text' => 'SELECT 1', 'url.full' => 'https://u:p@example.com/?token=secret', 'long' => \str_repeat('a', 3000), 'object' => new \stdClass(), 'null' => null];
        for ($i = 0; $i < 130; ++$i) {
            $attributes['k' . $i] = $i;
        }

        $this->custom()->createCounter('c')->add(1, $attributes);

        $kept = $this->sumPoints($this->collect()[0])[0]->attributes->toArray();
        $this->assertArrayNotHasKey('db.query.text', $kept, 'a statement is dropped');
        $this->assertSame('https://REDACTED:REDACTED@example.com/?token=REDACTED', $kept['url.full']);
        $this->assertSame(\str_repeat('a', ExceptionMessageSanitizer::MAX_TEXT_LENGTH), $kept['long'], 'a text is cut');
        $this->assertArrayNotHasKey('object', $kept);
        $this->assertArrayNotHasKey('null', $kept);
        $this->assertCount(AttributesFactory::ATTRIBUTE_COUNT_LIMIT, $kept);
        $this->assertArrayHasKey('k125', $kept, 'the 128th entry kept');
        $this->assertArrayNotHasKey('k126', $kept, 'the 129th entry dropped');
    }

    #[Test]
    public function aDescriptionIsCut(): void
    {
        $this->custom()->createCounter('c', null, \str_repeat('d', 5000))->add(1);

        $this->assertSame(\str_repeat('d', 1023), $this->collect()[0]->description);
    }

    /** @return iterable<string, array{\Closure(CustomMeter): void, class-string<\Throwable>, string}> */
    public static function refusedCreations(): iterable
    {
        yield 'a name outside the syntax' => [
            static function (CustomMeter $meter): void {
                $meter->createCounter('42 orders')->add(1);
            },
            InvalidArgumentException::class,
            'An instrument name starts with a letter',
        ];
        yield 'a unit that is not ASCII' => [
            static function (CustomMeter $meter): void {
                $meter->createHistogram('h', "\u{b5}s")->record(1);
            },
            InvalidArgumentException::class,
            'The unit of "h" is ASCII',
        ];
        yield 'boundaries that go down' => [
            static function (CustomMeter $meter): void {
                $meter->createHistogram('h', null, null, [10, 1])->record(1);
            },
            InvalidArgumentException::class,
            'The bucket boundaries of "h" must increase strictly.',
        ];
        yield 'a name taken by another kind' => [
            static function (CustomMeter $meter): void {
                $meter->createCounter('c');
                $meter->createHistogram('c')->record(1);
            },
            LogicException::class,
            'Instrument "c" already exists',
        ];
        yield 'a name taken by a histogram' => [
            static function (CustomMeter $meter): void {
                $meter->createHistogram('h');
                $meter->createCounter('H', 'By')->add(1);
            },
            LogicException::class,
            'Instrument "H" already exists',
        ];
    }

    /**
     * @param \Closure(CustomMeter): void $call
     * @param class-string<\Throwable> $class
     */
    #[Test]
    #[DataProvider('refusedCreations')]
    public function aRefusedCreationGivesAnInertInstrumentAndOneLog(\Closure $call, string $class, string $message): void
    {
        $call($this->custom());

        $this->assertCount(1, $this->logged->records);
        $this->assertSame('error', $this->logged->records[0]['level']);
        $this->assertStringContainsString('[wp-observability] ' . $class . ': ' . $message, $this->messages()[0]);
        $this->assertSame([], $this->collect(), 'the inert instrument recorded nothing');
    }

    /**
     * @param \Closure(CustomMeter): void $call
     * @param class-string<\Throwable> $class
     */
    #[Test]
    #[DataProvider('refusedCreations')]
    public function aRefusedCreationIsThrownUnderRethrow(\Closure $call, string $class, string $message): void
    {
        $this->expectException($class);
        $this->expectExceptionMessage($message);

        try {
            $call($this->custom(true));
        } finally {
            $this->assertCount(1, $this->logged->records, 'logged before it is thrown');
        }
    }

    #[Test]
    public function aCreationPastTheBudgetGivesAnInertInstrument(): void
    {
        $meter = new Meter(new TestClock(1), new MetricLimits(0));

        $this->custom(false, $meter)->createCounter('c')->add(1);

        $this->assertSame([], $meter->collect());
        $this->assertStringContainsString(RuntimeException::class . ': Instrument "c" is refused: the meter reached its size limit.', $this->messages()[0]);
    }

    /** @return iterable<string, array{int|float}> */
    public static function refusedAmounts(): iterable
    {
        yield 'negative' => [-1];
        yield 'a negative float' => [-0.5];
        yield 'NAN' => [\NAN];
        yield 'INF' => [\INF];
        yield '-INF' => [-\INF];
    }

    #[Test]
    #[DataProvider('refusedAmounts')]
    public function aRefusedAmountRecordsNothingAndIsLogged(int|float $amount): void
    {
        $custom = $this->custom();
        $counter = $custom->createCounter('c');
        $histogram = $custom->createHistogram('h');

        $counter->add($amount);
        $histogram->record($amount);
        $counter->add(1);

        $metrics = $this->collect();
        $this->assertSame(['c'], \array_map(static fn (Metric $metric): string => $metric->name, $metrics));
        $this->assertSame(1, $this->sumPoints($metrics[0])[0]->value, 'the refused amount left the series alone');
        $this->assertCount(1, $this->logged->records, 'the first failure logged, the second counted');
        $this->assertStringContainsString(InvalidArgumentException::class . ': An amount is a finite number, zero or more: "c" was given', $this->messages()[0]);
    }

    #[Test]
    #[DataProvider('refusedAmounts')]
    public function aRefusedAmountIsThrownUnderRethrow(int|float $amount): void
    {
        $counter = $this->custom(true)->createCounter('c');

        $this->expectException(InvalidArgumentException::class);

        $counter->add($amount);
    }

    #[Test]
    public function aSecondFailureIsCountedNotLogged(): void
    {
        $logger = new TestLogger();
        $rescue = new Rescue($logger);
        $custom = new CustomMeter($this->meter, new AttributesFactory(), $rescue);

        $custom->createCounter('0');
        $custom->createCounter('c')->add(-1);
        $custom->createHistogram('c');
        $rescue->reportDropped();

        $this->assertCount(2, $logger->records);
        $this->assertSame('[wp-observability] 2 further failure(s) dropped in this request.', $logger->records[1]['message']);
    }

    #[Test]
    public function theInertInstrumentOfARefusedCreationFailsNothingMoreWhenUsed(): void
    {
        $logger = new TestLogger();
        $rescue = new Rescue($logger);
        $custom = new CustomMeter($this->meter, new AttributesFactory(), $rescue);

        $counter = $custom->createCounter('0');
        $histogram = $custom->createHistogram('0');
        $counter->add(1);
        $histogram->record(1);
        $rescue->reportDropped();

        $this->assertFalse($counter->isEnabled());
        $this->assertFalse($histogram->isEnabled());
        $this->assertCount(2, $logger->records);
        $this->assertSame('[wp-observability] 1 further failure(s) dropped in this request.', $logger->records[1]['message'], 'the two refusals, nothing for their use');
    }

    #[Test]
    public function anInstrumentThatRecordsIsEnabledAndAnInertOneIsNot(): void
    {
        $this->assertTrue($this->custom()->createCounter('c')->isEnabled());
        $this->assertTrue($this->custom()->createHistogram('h')->isEnabled());
        $this->assertFalse((new CustomMeter())->createCounter('c')->isEnabled());
        $this->assertFalse((new CustomMeter())->createHistogram('h')->isEnabled());
    }

    #[Test]
    public function withoutARescueAFailureReachesTheCaller(): void
    {
        $custom = new CustomMeter($this->meter);

        $this->expectException(InvalidArgumentException::class);

        $custom->createCounter('0');
    }

    #[Test]
    public function aZeroAmountIsAMeasurement(): void
    {
        $custom = $this->custom();
        $custom->createCounter('c')->add(0);
        $custom->createHistogram('h', null, null, [1])->record(0);

        $metrics = $this->collect();

        $this->assertSame(0, $this->sumPoints($metrics[0])[0]->value);
        $this->assertSame(1, $this->histogramPoints($metrics[1])[0]->count);
    }
}
