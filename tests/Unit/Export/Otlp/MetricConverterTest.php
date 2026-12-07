<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Export\Otlp;

use n5s\WpObservability\Export\Otlp\MetricConverter;
use n5s\WpObservability\Metrics\Data\Histogram;
use n5s\WpObservability\Metrics\Data\HistogramDataPoint;
use n5s\WpObservability\Metrics\Data\Metric;
use n5s\WpObservability\Metrics\Data\NumberDataPoint;
use n5s\WpObservability\Metrics\Data\Sum;
use n5s\WpObservability\Metrics\Data\Temporality;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\InstrumentationScope;
use n5s\WpObservability\Trace\ResourceInfo;
use Opentelemetry\Proto\Collector\Metrics\V1\ExportMetricsServiceRequest;
use Opentelemetry\Proto\Metrics\V1\AggregationTemporality;
use Opentelemetry\Proto\Metrics\V1\HistogramDataPoint as ProtoHistogramDataPoint;
use Opentelemetry\Proto\Metrics\V1\NumberDataPoint as ProtoNumberDataPoint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MetricConverterTest extends TestCase
{
    private const int END = 1_795_000_000_184_000_000;

    private const int START = 1_795_000_000_000_000_000;

    /** The fourteen boundaries of http.server.request.duration, in seconds. */
    private const array BOUNDS = [0.005, 0.01, 0.025, 0.05, 0.075, 0.1, 0.25, 0.5, 0.75, 1, 2.5, 5, 7.5, 10];

    /** @return list<Metric> the fixture's batch: one histogram, one integer sum, one float sum */
    private static function batch(): array
    {
        return [
            new Metric('http.server.request.duration', 's', 'Duration of HTTP server requests.', new Histogram([
                new HistogramDataPoint(
                    1,
                    0.183,
                    0.183,
                    0.183,
                    [0, 0, 0, 0, 0, 0, 1, 0, 0, 0, 0, 0, 0, 0, 0],
                    self::BOUNDS,
                    Attributes::create(['http.request.method' => 'GET', 'http.response.status_code' => 200, 'wp.context' => 'front']),
                    null,
                    self::END,
                ),
            ], Temporality::Delta)),
            new Metric('wp.db.queries', '{query}', null, new Sum([
                new NumberDataPoint(12, Attributes::create(['wp.context' => 'front']), null, self::END),
                new NumberDataPoint(3, Attributes::create(['wp.context' => 'admin']), self::START, self::END),
            ], Temporality::Delta, true)),
            new Metric('shop.order.amount', null, null, new Sum([
                new NumberDataPoint(12.5, Attributes::create(), null, self::END),
            ], Temporality::Delta, true)),
        ];
    }

    /**
     * @param iterable<Metric> $batch
     * @return array<string, mixed>
     */
    private function convert(iterable $batch): array
    {
        return (new MetricConverter())->convert(ResourceInfo::defaultResource('shop', '1.2.3'), new InstrumentationScope(ResourceInfo::PACKAGE, '1.2.3'), $batch);
    }

    /**
     * The request as the wire carries it, decoded back.
     *
     * @param iterable<Metric> $batch
     * @return array<string, mixed>
     */
    private function wire(iterable $batch): array
    {
        $converter = new MetricConverter();

        return \json_decode($converter->toJson($this->convert($batch)), true, 512, \JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> the one metric of a batch, as the wire carries it */
    private function metric(Metric $metric): array
    {
        return $this->wire([$metric])['resourceMetrics'][0]['scopeMetrics'][0]['metrics'][0];
    }

    /** @return array<string, mixed> the first point of the one metric of a batch, as the wire carries it */
    private function point(Metric $metric): array
    {
        $encoded = $this->metric($metric);

        return ($encoded['sum'] ?? $encoded['histogram'])['dataPoints'][0];
    }

    /** @param iterable<Metric> $batch */
    private function proto(iterable $batch): ExportMetricsServiceRequest
    {
        $request = new ExportMetricsServiceRequest();
        $request->mergeFromJsonString((new MetricConverter())->toJson($this->convert($batch)));

        return $request;
    }

    /** @return iterable<string, array{?string}> */
    public static function emptyVersions(): iterable
    {
        yield 'null' => [null];
        yield 'empty string' => [''];
    }

    /** The version key is written only for a non-empty version: null and '' are one scope, as for spans. */
    #[Test]
    #[DataProvider('emptyVersions')]
    public function anExportersScopeWithoutAVersionWritesNoVersionKey(?string $version): void
    {
        $request = (new MetricConverter())->convert(ResourceInfo::defaultResource('shop', '1.2.3'), new InstrumentationScope(ResourceInfo::PACKAGE, $version), self::batch());

        $this->assertSame(['name' => 'n5s/wp-observability'], $request['resourceMetrics'][0]['scopeMetrics'][0]['scope']);
    }

    /** A version of '0' is a version, and a name of '0' a name: neither is taken for an empty one. */
    #[Test]
    public function aVersionOrANameOf0IsWritten(): void
    {
        $request = (new MetricConverter())->convert(ResourceInfo::defaultResource('shop', '1.2.3'), new InstrumentationScope(ResourceInfo::PACKAGE, '0'), [
            $this->scoped('a', null),
            $this->scoped('b', new InstrumentationScope('x', '0')),
            $this->scoped('c', new InstrumentationScope('x')),
            $this->scoped('d', new InstrumentationScope('0', '0')),
        ]);

        $this->assertSame(
            [['name' => ResourceInfo::PACKAGE, 'version' => '0'], ['name' => 'x', 'version' => '0'], ['name' => 'x'], ['name' => '0', 'version' => '0']],
            \array_column($request['resourceMetrics'][0]['scopeMetrics'], 'scope'),
        );
    }

    #[Test]
    public function anExportersScopeWithAVersionWritesIt(): void
    {
        $this->assertSame(['name' => 'n5s/wp-observability', 'version' => '1.2.3'], $this->wire(self::batch())['resourceMetrics'][0]['scopeMetrics'][0]['scope']);
    }

    private function sum(int|float $value, ?int $start = null, ?Attributes $attributes = null): Metric
    {
        return new Metric('n', null, null, new Sum([new NumberDataPoint($value, $attributes ?? Attributes::create(), $start, self::END)], Temporality::Delta, true));
    }

    private function histogram(int|float $sum, int|float $min, int|float $max, ?int $start = null): Metric
    {
        return new Metric('n', 's', null, new Histogram([new HistogramDataPoint(2, $sum, $min, $max, [1, 1, 0], [0.5, 1], Attributes::create(), $start, self::END)], Temporality::Delta));
    }

    #[Test]
    public function itMatchesTheOtlpJsonFixture(): void
    {
        $expected = \json_decode((string) \file_get_contents(__DIR__ . '/../../../fixtures/otlp/metrics.json'), true, 512, \JSON_THROW_ON_ERROR);

        $this->assertSame($expected, $this->convert(self::batch()));
    }

    #[Test]
    public function theWireCarriesTheFixtureAsWritten(): void
    {
        $expected = \json_decode((string) \file_get_contents(__DIR__ . '/../../../fixtures/otlp/metrics.json'), true, 512, \JSON_THROW_ON_ERROR);

        $this->assertSame($expected, $this->wire(self::batch()));
    }

    #[Test]
    public function aGeneratorIsConvertedAsAList(): void
    {
        $generator = (static function (): \Generator {
            yield from self::batch();
        })();

        $this->assertSame($this->convert(self::batch()), $this->convert($generator));
    }

    #[Test]
    public function theOfficialProtobufClassesReadTheFixtureBack(): void
    {
        $request = $this->proto(self::batch());

        $this->assertCount(1, $request->getResourceMetrics());
        $resourceMetrics = $request->getResourceMetrics()[0];
        $this->assertSame('shop', $resourceMetrics->getResource()?->getAttributes()[0]->getValue()?->getStringValue());
        $this->assertCount(1, $resourceMetrics->getScopeMetrics());
        $scopeMetrics = $resourceMetrics->getScopeMetrics()[0];
        $this->assertSame([ResourceInfo::PACKAGE, '1.2.3'], [$scopeMetrics->getScope()?->getName(), $scopeMetrics->getScope()?->getVersion()]);
        $metrics = $scopeMetrics->getMetrics();
        $this->assertCount(3, $metrics);
        $this->assertSame(['http.server.request.duration', 'wp.db.queries', 'shop.order.amount'], [$metrics[0]->getName(), $metrics[1]->getName(), $metrics[2]->getName()]);

        $duration = $metrics[0];
        $this->assertSame(['s', 'Duration of HTTP server requests.'], [$duration->getUnit(), $duration->getDescription()]);
        $this->assertSame('histogram', $duration->getData());
        $histogram = $duration->getHistogram();
        $this->assertInstanceOf(\Opentelemetry\Proto\Metrics\V1\Histogram::class, $histogram);
        $this->assertSame(AggregationTemporality::AGGREGATION_TEMPORALITY_DELTA, $histogram->getAggregationTemporality());
        $this->assertCount(1, $histogram->getDataPoints());
        $point = $histogram->getDataPoints()[0];
        $this->assertInstanceOf(ProtoHistogramDataPoint::class, $point);
        $this->assertSame('0', (string) $point->getStartTimeUnixNano(), 'no start: the proto reads it as unknown');
        $this->assertSame('1795000000184000000', (string) $point->getTimeUnixNano());
        $this->assertSame('1', (string) $point->getCount());
        $this->assertEqualsWithDelta(0.183, $point->getSum(), \PHP_FLOAT_EPSILON);
        $this->assertTrue($point->hasSum());
        $this->assertSame([true, 0.183, true, 0.183], [$point->hasMin(), $point->getMin(), $point->hasMax(), $point->getMax()]);
        $this->assertSame(['0', '0', '0', '0', '0', '0', '1', '0', '0', '0', '0', '0', '0', '0', '0'], \array_map(\strval(...), \iterator_to_array($point->getBucketCounts())));
        $this->assertSame([0.005, 0.01, 0.025, 0.05, 0.075, 0.1, 0.25, 0.5, 0.75, 1.0, 2.5, 5.0, 7.5, 10.0], \iterator_to_array($point->getExplicitBounds()));
        $this->assertCount(3, $point->getAttributes());
        $this->assertSame('GET', $point->getAttributes()[0]->getValue()?->getStringValue());
        $this->assertSame('200', (string) $point->getAttributes()[1]->getValue()?->getIntValue());

        $queries = $metrics[1];
        $this->assertSame(['{query}', ''], [$queries->getUnit(), $queries->getDescription()]);
        $sum = $queries->getSum();
        $this->assertInstanceOf(\Opentelemetry\Proto\Metrics\V1\Sum::class, $sum);
        $this->assertSame([AggregationTemporality::AGGREGATION_TEMPORALITY_DELTA, true], [$sum->getAggregationTemporality(), $sum->getIsMonotonic()]);
        $this->assertCount(2, $sum->getDataPoints());
        $first = $sum->getDataPoints()[0];
        $second = $sum->getDataPoints()[1];
        $this->assertInstanceOf(ProtoNumberDataPoint::class, $first);
        $this->assertInstanceOf(ProtoNumberDataPoint::class, $second);
        $this->assertSame(['as_int', '12', '0'], [$first->getValue(), (string) $first->getAsInt(), (string) $first->getStartTimeUnixNano()]);
        $this->assertSame(['as_int', '3', '1795000000000000000'], [$second->getValue(), (string) $second->getAsInt(), (string) $second->getStartTimeUnixNano()]);
        $this->assertSame('admin', $second->getAttributes()[0]->getValue()?->getStringValue());

        $amount = $metrics[2]->getSum();
        $this->assertInstanceOf(\Opentelemetry\Proto\Metrics\V1\Sum::class, $amount);
        $point = $amount->getDataPoints()[0];
        $this->assertInstanceOf(ProtoNumberDataPoint::class, $point);
        $this->assertSame(['as_double', 12.5], [$point->getValue(), $point->getAsDouble()]);
        $this->assertCount(0, $point->getAttributes());
    }

    #[Test]
    public function theTemporalityAndTheMonotonicFlagAreTheModels(): void
    {
        $cumulative = new Metric('n', null, null, new Sum([new NumberDataPoint(1, Attributes::create(), null, self::END)], Temporality::Cumulative, false));
        $histogram = new Metric('n', null, null, new Histogram([new HistogramDataPoint(1, 1, 1, 1, [1], [], Attributes::create(), null, self::END)], Temporality::Cumulative));

        $this->assertSame([2, false], [$this->metric($cumulative)['sum']['aggregationTemporality'], $this->metric($cumulative)['sum']['isMonotonic']]);
        $this->assertSame(2, $this->metric($histogram)['histogram']['aggregationTemporality']);
        $sum = $this->proto([$cumulative])->getResourceMetrics()[0]->getScopeMetrics()[0]->getMetrics()[0]->getSum();
        $this->assertInstanceOf(\Opentelemetry\Proto\Metrics\V1\Sum::class, $sum);
        $this->assertSame([AggregationTemporality::AGGREGATION_TEMPORALITY_CUMULATIVE, false], [$sum->getAggregationTemporality(), $sum->getIsMonotonic()]);
    }

    #[Test]
    public function anIntegerSumIsAStringAndAFloatSumANumber(): void
    {
        $this->assertSame(['timeUnixNano' => '1795000000184000000', 'asInt' => '7', 'attributes' => []], $this->point($this->sum(7)));
        $this->assertSame(['timeUnixNano' => '1795000000184000000', 'asInt' => '0', 'attributes' => []], $this->point($this->sum(0)));
        $this->assertSame(['asDouble' => 7.0], \array_intersect_key($this->convert([$this->sum(7.0)])['resourceMetrics'][0]['scopeMetrics'][0]['metrics'][0]['sum']['dataPoints'][0], ['asDouble' => 0, 'asInt' => 0]));
        // As the two other converters write a float: json_encode() without JSON_PRESERVE_ZERO_FRACTION, the key keeps the type.
        $this->assertStringContainsString('"asDouble":7,', (new MetricConverter())->toJson($this->convert([$this->sum(7.0)])));
        $point = $this->proto([$this->sum(7.0)])->getResourceMetrics()[0]->getScopeMetrics()[0]->getMetrics()[0]->getSum()?->getDataPoints()[0];
        $this->assertInstanceOf(ProtoNumberDataPoint::class, $point);
        $this->assertSame(['as_double', 7.0], [$point->getValue(), $point->getAsDouble()]);
    }

    /** @return iterable<string, array{int}> */
    public static function largeIntegers(): iterable
    {
        yield '2^53 + 1' => [9_007_199_254_740_993];
        yield 'PHP_INT_MAX' => [\PHP_INT_MAX];
    }

    #[Test]
    #[DataProvider('largeIntegers')]
    public function anIntegerPastTwoToTheFiftyThirdIsKeptExact(int $value): void
    {
        $this->assertSame((string) $value, $this->point($this->sum($value))['asInt']);
        $point = $this->proto([$this->sum($value)])->getResourceMetrics()[0]->getScopeMetrics()[0]->getMetrics()[0]->getSum()?->getDataPoints()[0];
        $this->assertInstanceOf(ProtoNumberDataPoint::class, $point);
        $this->assertSame((string) $value, (string) $point->getAsInt());
    }

    #[Test]
    public function aHistogramWritesItsCountsAsStringsAndItsValuesAsNumbers(): void
    {
        $point = $this->point(new Metric('n', null, null, new Histogram([
            new HistogramDataPoint(\PHP_INT_MAX, 1.5, 0.25, 1.25, [\PHP_INT_MAX, 0, 0], [0.5, 1], Attributes::create(), self::START, self::END),
        ], Temporality::Delta)));

        $this->assertSame([
            'startTimeUnixNano' => '1795000000000000000',
            'timeUnixNano' => '1795000000184000000',
            'count' => '9223372036854775807',
            'sum' => 1.5,
            'min' => 0.25,
            'max' => 1.25,
            'bucketCounts' => ['9223372036854775807', '0', '0'],
            'explicitBounds' => [0.5, 1],
            'attributes' => [],
        ], $point);
    }

    #[Test]
    public function integerValuesOfAHistogramAreNumbers(): void
    {
        $this->assertSame([3, 1, 2], \array_values(\array_intersect_key($this->point($this->histogram(3, 1, 2)), ['sum' => 0, 'min' => 0, 'max' => 0])));
        $point = $this->proto([$this->histogram(3, 1, 2)])->getResourceMetrics()[0]->getScopeMetrics()[0]->getMetrics()[0]->getHistogram()?->getDataPoints()[0];
        $this->assertInstanceOf(ProtoHistogramDataPoint::class, $point);
        $this->assertSame([3.0, 1.0, 2.0], [$point->getSum(), $point->getMin(), $point->getMax()]);
    }

    #[Test]
    public function aPointWithoutAStartHasNoStartKey(): void
    {
        $this->assertArrayNotHasKey('startTimeUnixNano', $this->point($this->sum(1)));
        $this->assertArrayNotHasKey('startTimeUnixNano', $this->point($this->histogram(1, 1, 1)));
        $this->assertStringNotContainsString('startTimeUnixNano', (new MetricConverter())->toJson($this->convert([$this->sum(1), $this->histogram(1, 1, 1)])));
    }

    #[Test]
    public function aPointWithAStartHasItAsAString(): void
    {
        $this->assertSame('1795000000000000000', $this->point($this->sum(1, self::START))['startTimeUnixNano']);
        $this->assertSame('1795000000000000000', $this->point($this->histogram(1, 1, 1, self::START))['startTimeUnixNano']);
        // Zero is a start like any other: only null is unknown.
        $this->assertSame('0', $this->point($this->sum(1, 0))['startTimeUnixNano']);
    }

    #[Test]
    public function aNullUnitAndANullDescriptionWriteNoKey(): void
    {
        $this->assertSame(['name', 'sum'], \array_keys($this->metric($this->sum(1))));
        $this->assertSame(['name', 'unit', 'histogram'], \array_keys($this->metric($this->histogram(1, 1, 1))));
        $this->assertSame(['name', 'description', 'sum'], \array_keys($this->metric(new Metric('n', null, 'd', $this->sum(1)->data))));
        // An empty string is a value the model was given, and the proto's default.
        $this->assertSame(['name' => 'n', 'unit' => '', 'description' => ''], \array_intersect_key($this->metric(new Metric('n', '', '', $this->sum(1)->data)), ['name' => 0, 'unit' => 0, 'description' => 0]));
    }

    #[Test]
    public function invalidUtf8IsSubstituted(): void
    {
        $metric = new Metric("caf\xE9", "\xE9", "d\xE9", new Sum([new NumberDataPoint(1, Attributes::create(['wp.transaction.name' => "GET caf\xE9", "k\xE9" => ["\xE9"]]), null, self::END)], Temporality::Delta, true));

        $encoded = $this->metric($metric);

        $this->assertSame(["caf\u{FFFD}", "\u{FFFD}", "d\u{FFFD}"], [$encoded['name'], $encoded['unit'], $encoded['description']]);
        $this->assertSame([
            ['key' => 'wp.transaction.name', 'value' => ['stringValue' => "GET caf\u{FFFD}"]],
            ['key' => "k\u{FFFD}", 'value' => ['arrayValue' => ['values' => [['stringValue' => "\u{FFFD}"]]]]],
        ], $encoded['sum']['dataPoints'][0]['attributes']);
        $this->assertCount(1, $this->proto([$metric])->getResourceMetrics()[0]->getScopeMetrics()[0]->getMetrics());
    }

    /** @return iterable<string, array{float, string}> */
    public static function nonFiniteValues(): iterable
    {
        yield 'NaN' => [\NAN, 'NaN'];
        yield 'infinity' => [\INF, 'Infinity'];
        yield 'minus infinity' => [-\INF, '-Infinity'];
    }

    /** A float sum that overflowed is infinite: proto3 JSON writes it as a string, which json_encode() cannot refuse. */
    #[Test]
    #[DataProvider('nonFiniteValues')]
    public function aNonFiniteValueIsTheProto3String(float $value, string $expected): void
    {
        $histogram = new Metric('n', null, null, new Histogram([new HistogramDataPoint(1, $value, $value, $value, [0, 1], [$value], Attributes::create(['v' => $value]), null, self::END)], Temporality::Delta));

        $this->assertSame($expected, $this->point($this->sum($value))['asDouble']);
        $point = $this->point($histogram);
        $this->assertSame([$expected, $expected, $expected, [$expected]], [$point['sum'], $point['min'], $point['max'], $point['explicitBounds']]);
        $this->assertSame([['key' => 'v', 'value' => ['doubleValue' => $expected]]], $point['attributes']);

        $request = $this->proto([$this->sum($value), $histogram]);
        $metrics = $request->getResourceMetrics()[0]->getScopeMetrics()[0]->getMetrics();
        $number = $metrics[0]->getSum()?->getDataPoints()[0];
        $this->assertInstanceOf(ProtoNumberDataPoint::class, $number);
        $bucketed = $metrics[1]->getHistogram()?->getDataPoints()[0];
        $this->assertInstanceOf(ProtoHistogramDataPoint::class, $bucketed);
        // Read by the PHP value it holds: PHP 8.5 warns when NAN is cast to a string.
        $this->assertSame([$expected, $expected], [$this->spelling($number->getAsDouble()), $this->spelling($bucketed->getSum())]);
    }

    /** The proto3 JSON name of a non-finite double. */
    private function spelling(float $value): string
    {
        return match (true) {
            \is_nan($value) => 'NaN',
            $value === \INF => 'Infinity',
            $value === -\INF => '-Infinity',
            default => 'finite',
        };
    }

    /** The overflow point of the limit on attribute sets carries otel.metric.overflow, a boolean. */
    #[Test]
    public function aBooleanAttributeIsABoolValue(): void
    {
        $metric = $this->sum(3, null, Attributes::create(['otel.metric.overflow' => true, 'f' => false]));

        $this->assertSame([
            ['key' => 'otel.metric.overflow', 'value' => ['boolValue' => true]],
            ['key' => 'f', 'value' => ['boolValue' => false]],
        ], $this->point($metric)['attributes']);
        $this->assertStringContainsString('{"key":"otel.metric.overflow","value":{"boolValue":true}}', (new MetricConverter())->toJson($this->convert([$metric])));
        $point = $this->proto([$metric])->getResourceMetrics()[0]->getScopeMetrics()[0]->getMetrics()[0]->getSum()?->getDataPoints()[0];
        $this->assertInstanceOf(ProtoNumberDataPoint::class, $point);
        $attributes = $point->getAttributes();
        $this->assertCount(2, $attributes);
        $this->assertSame(['otel.metric.overflow', 'bool_value', true], [$attributes[0]->getKey(), $attributes[0]->getValue()?->getValue(), $attributes[0]->getValue()?->getBoolValue()]);
        $this->assertSame(['f', 'bool_value', false], [$attributes[1]->getKey(), $attributes[1]->getValue()?->getValue(), $attributes[1]->getValue()?->getBoolValue()]);
    }

    #[Test]
    public function severalPointsOfOneMetricKeepTheirOrder(): void
    {
        $points = [];
        foreach (['a', 'b', 'c'] as $index => $context) {
            $points[] = new NumberDataPoint($index, Attributes::create(['wp.context' => $context]), null, self::END);
        }

        $encoded = $this->metric(new Metric('n', null, null, new Sum($points, Temporality::Delta, true)));

        $this->assertSame(['0', '1', '2'], \array_column($encoded['sum']['dataPoints'], 'asInt'));
        $this->assertSame(['a', 'b', 'c'], \array_map(static fn (array $point): string => $point['attributes'][0]['value']['stringValue'], $encoded['sum']['dataPoints']));
    }

    #[Test]
    public function aMetricWithoutPointsIsWrittenWithAnEmptyList(): void
    {
        $metric = new Metric('n', null, null, new Histogram([], Temporality::Delta));

        $this->assertSame(['name' => 'n', 'histogram' => ['aggregationTemporality' => 1, 'dataPoints' => []]], $this->metric($metric));
        $this->assertCount(1, $this->proto([$metric])->getResourceMetrics()[0]->getScopeMetrics()[0]->getMetrics());
    }

    #[Test]
    public function anEmptyBatchGivesABodyTheProtoAccepts(): void
    {
        $this->assertSame([
            'resourceMetrics' => [
                [
                    'resource' => ['attributes' => [
                        ['key' => 'service.name', 'value' => ['stringValue' => 'shop']],
                        ['key' => 'telemetry.sdk.name', 'value' => ['stringValue' => 'n5s/wp-observability']],
                        ['key' => 'telemetry.sdk.language', 'value' => ['stringValue' => 'php']],
                        ['key' => 'telemetry.sdk.version', 'value' => ['stringValue' => '1.2.3']],
                    ],],
                    'scopeMetrics' => [],
                ],
            ],
        ], $this->convert([]), 'no scope without a metric, as for spans and log records');
        $this->assertCount(0, $this->proto([])->getResourceMetrics()[0]->getScopeMetrics());
    }

    /** @return list<Metric> the metrics of the scoped fixture: the acme/shop counter, the importer's histogram, then the package's counter of the same name */
    private function threeScopes(): array
    {
        return [
            new Metric('shop.orders.placed', 'By', null, new Sum([new NumberDataPoint(5, Attributes::create(['payment.method' => 'card']), null, self::END)], Temporality::Delta, true), new InstrumentationScope('acme/shop', '1.2.0')),
            new Metric('import.duration', 's', null, new Histogram([new HistogramDataPoint(1, 42.5, 42.5, 42.5, [0, 0, 1, 0], [1, 10, 60], Attributes::create(), null, self::END)], Temporality::Delta), new InstrumentationScope('acme/importer')),
            new Metric('shop.orders.placed', '{order}', null, new Sum([new NumberDataPoint(2, Attributes::create(), null, self::END)], Temporality::Delta, true)),
        ];
    }

    /** A metric named apart, of one point, made under $scope: null for the package's. */
    private function scoped(string $name, ?InstrumentationScope $scope): Metric
    {
        return new Metric($name, null, null, new Sum([new NumberDataPoint(1, Attributes::create(), null, self::END)], Temporality::Delta, true), $scope);
    }

    /**
     * @param list<Metric> $batch
     * @return list<array{scope: array<string, mixed>, names: list<string>}> each scopeMetrics entry of the request
     */
    private function scopes(array $batch): array
    {
        return \array_map(
            static fn (array $scopeMetrics): array => ['scope' => $scopeMetrics['scope'], 'names' => \array_column($scopeMetrics['metrics'], 'name')],
            $this->wire($batch)['resourceMetrics'][0]['scopeMetrics'],
        );
    }

    #[Test]
    public function itMatchesTheOtlpJsonFixtureWithScopes(): void
    {
        $expected = \json_decode((string) \file_get_contents(__DIR__ . '/../../../fixtures/otlp/metrics-three-scopes.json'), true, 512, \JSON_THROW_ON_ERROR);

        $this->assertSame($expected, $this->convert($this->threeScopes()));
    }

    #[Test]
    public function theExportersScopeComesFirstThenEachScopeInOrderOfFirstAppearance(): void
    {
        $redis = new InstrumentationScope('Redis', '6.3.0');
        $shop = new InstrumentationScope('acme/shop');

        $this->assertSame([
            ['scope' => ['name' => 'n5s/wp-observability', 'version' => '1.2.3'], 'names' => ['b', 'e']],
            ['scope' => ['name' => 'Redis', 'version' => '6.3.0'], 'names' => ['a', 'd']],
            ['scope' => ['name' => 'acme/shop'], 'names' => ['c', 'f']],
        ], $this->scopes([
            $this->scoped('a', $redis),
            $this->scoped('b', null),
            $this->scoped('c', $shop),
            $this->scoped('d', $redis),
            $this->scoped('e', null),
            $this->scoped('f', $shop),
        ]));
    }

    #[Test]
    public function theExportersScopeIsAbsentWhenEveryMetricCarriesOne(): void
    {
        $this->assertSame([['scope' => ['name' => 'acme'], 'names' => ['a']]], $this->scopes([$this->scoped('a', new InstrumentationScope('acme'))]));
    }

    /** The scope key's cases, as for spans: versions by bytes, null and '' alike, separators, integer-like and empty names. */
    #[Test]
    public function scopesAreComparedByTheirKey(): void
    {
        $this->assertSame([
            ['scope' => ['name' => 'Redis', 'version' => '6.3.0'], 'names' => ['a', 'c']],
            ['scope' => ['name' => 'Redis', 'version' => '6.3'], 'names' => ['b']],
            ['scope' => ['name' => 'acme'], 'names' => ['d', 'e']],
            ['scope' => ['name' => 'a', 'version' => "b\0c"], 'names' => ['f']],
            ['scope' => ['name' => "a\0b", 'version' => 'c'], 'names' => ['g']],
            ['scope' => ['name' => '0'], 'names' => ['h']],
            ['scope' => ['name' => ''], 'names' => ['i']],
            ['scope' => ['name' => 'n5s/wp-observability', 'version' => '1.2.3'], 'names' => ['j']],
        ], $this->scopes([
            $this->scoped('a', new InstrumentationScope('Redis', '6.3.0')),
            $this->scoped('b', new InstrumentationScope('Redis', '6.3')),
            $this->scoped('c', new InstrumentationScope('Redis', '6.3.0')),
            $this->scoped('d', new InstrumentationScope('acme')),
            $this->scoped('e', new InstrumentationScope('acme', '')),
            $this->scoped('f', new InstrumentationScope('a', "b\0c")),
            $this->scoped('g', new InstrumentationScope("a\0b", 'c')),
            $this->scoped('h', new InstrumentationScope('0')),
            $this->scoped('i', new InstrumentationScope('')),
            $this->scoped('j', new InstrumentationScope(ResourceInfo::PACKAGE, '1.2.3')),
        ]));
    }

    #[Test]
    public function theOfficialProtobufClassesReadTheScopesBack(): void
    {
        $scopes = [];
        foreach ($this->proto([...$this->threeScopes(), $this->scoped('nameless', new InstrumentationScope(''))])->getResourceMetrics()[0]->getScopeMetrics() as $scopeMetrics) {
            $names = [];
            foreach ($scopeMetrics->getMetrics() as $metric) {
                $names[] = $metric->getName();
            }
            $scopes[] = [$scopeMetrics->getScope()?->getName(), $scopeMetrics->getScope()?->getVersion(), $names];
        }

        $this->assertSame([
            ['n5s/wp-observability', '1.2.3', ['shop.orders.placed']],
            ['acme/shop', '1.2.0', ['shop.orders.placed']],
            ['acme/importer', '', ['import.duration']],
            ['', '', ['nameless']],
        ], $scopes);
    }

    #[Test]
    public function theContentTypeIsJson(): void
    {
        $this->assertSame('application/json', MetricConverter::CONTENT_TYPE);
    }
}
