<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Export\Otlp;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Export\Otlp\ExportRequest;
use n5s\WpObservability\Export\Otlp\MetricConverter;
use n5s\WpObservability\Export\Otlp\RequestMerger;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\Metrics\MetricAggregator;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\InstrumentationScope;
use n5s\WpObservability\Trace\ResourceInfo;
use Opentelemetry\Proto\Collector\Metrics\V1\ExportMetricsServiceRequest;
use Opentelemetry\Proto\Metrics\V1\Histogram;
use Opentelemetry\Proto\Metrics\V1\HistogramDataPoint;
use Opentelemetry\Proto\Metrics\V1\NumberDataPoint;
use Opentelemetry\Proto\Metrics\V1\Sum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** The metrics half of RequestMerger, through mergeMetrics(). */
final class MetricsMergerTest extends TestCase
{
    private const int START = 1_795_000_020_000_000_000;

    private const int END = 1_795_000_080_000_000_000;

    private const array BOUNDS = [0.005, 0.01, 0.025, 0.05, 0.075, 0.1, 0.25, 0.5, 0.75, 1, 2.5, 5, 7.5, 10];

    /**
     * What one request records, as the package writes it: a Meter on its own clock, collected once.
     *
     * @param \Closure(Meter): void $record
     */
    private static function request(\Closure $record, string $service = 'shop', int $now = 1_795_000_030_000_000_000): string
    {
        $meter = new Meter(new TestClock($now));
        $record($meter);
        $converter = new MetricConverter();

        return $converter->toJson($converter->convert(ResourceInfo::defaultResource($service, '1.2.3'), new InstrumentationScope(ResourceInfo::PACKAGE, '1.2.3'), $meter->collect()));
    }

    /** A request with one sum point, written by hand: $value as it stands in the JSON. */
    private static function sum(string $value, string $attributes = '[{"key":"wp.context","value":{"stringValue":"front"}}]', string $name = 'c', string $more = ''): string
    {
        return '{"resourceMetrics":[{"resource":{"attributes":[]},"scopeMetrics":[{"scope":{"name":"s"},"metrics":[{"name":"' . $name . '","sum":{"aggregationTemporality":1,"isMonotonic":true,"dataPoints":[{"timeUnixNano":"1",' . $value . ',"attributes":' . $attributes . $more . '}]}}]}]}]}';
    }

    /** A request with one histogram point, written by hand: $point holds every key but the time and the attributes. */
    private static function histogram(string $point, string $attributes = '[]'): string
    {
        return '{"resourceMetrics":[{"resource":{"attributes":[]},"scopeMetrics":[{"scope":{"name":"s"},"metrics":[{"name":"h","histogram":{"aggregationTemporality":1,"dataPoints":[{"timeUnixNano":"1",' . $point . ',"attributes":' . $attributes . '}]}}]}]}]}';
    }

    /** @param iterable<string> $entries */
    private function merge(iterable $entries): ?ExportRequest
    {
        $requests = \iterator_to_array((new RequestMerger())->mergeMetrics($entries, self::START, self::END), false);
        $this->assertLessThanOrEqual(1, \count($requests));

        return $requests[0] ?? null;
    }

    /** @param iterable<string> $entries */
    private function body(iterable $entries): string
    {
        $request = $this->merge($entries);
        $this->assertInstanceOf(ExportRequest::class, $request);

        return $request->body;
    }

    /** @return array<string, mixed> */
    private function decode(string $json): array
    {
        $decoded = \json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * Every metric of a request, its resource and scope beside it; normalized, its points sorted by attributes and
     * without their times: what two requests must share to say the same.
     *
     * @return list<array<mixed>>
     */
    private function metrics(string $json, bool $isNormalized = true): array
    {
        $metrics = [];
        foreach ($this->scopes($json) as [$resource, $scope, $scopeMetrics]) {
            foreach ($scopeMetrics as $metric) {
                $this->assertIsArray($metric);
                $metrics[] = ['resource' => $resource, 'scope' => $scope] + ($isNormalized ? $this->normalize($metric) : $metric);
            }
        }

        return $metrics;
    }

    /**
     * Each scope of a request: its resource, its scope and its metrics.
     *
     * @return list<array{mixed, mixed, array<mixed>}>
     */
    private function scopes(string $json): array
    {
        $scopes = [];
        $request = $this->decode($json);
        $this->assertIsArray($request['resourceMetrics']);
        foreach ($request['resourceMetrics'] as $resource) {
            $this->assertIsArray($resource);
            $this->assertIsArray($resource['scopeMetrics']);
            foreach ($resource['scopeMetrics'] as $scope) {
                $this->assertIsArray($scope);
                $this->assertIsArray($scope['metrics']);
                $scopes[] = [$resource['resource'] ?? null, $scope['scope'] ?? null, $scope['metrics']];
            }
        }

        return $scopes;
    }

    /**
     * @param array<mixed> $metric
     * @return array<mixed>
     */
    private function normalize(array $metric): array
    {
        foreach (['sum', 'histogram'] as $kind) {
            if (!isset($metric[$kind])) {
                continue;
            }
            $this->assertIsArray($metric[$kind]);
            $this->assertIsArray($metric[$kind]['dataPoints']);
            $points = [];
            foreach ($metric[$kind]['dataPoints'] as $point) {
                $this->assertIsArray($point);
                unset($point['startTimeUnixNano'], $point['timeUnixNano']);
                $points[] = $point;
            }
            \usort($points, static fn (array $a, array $b): int => \strcmp(\serialize($a['attributes'] ?? []), \serialize($b['attributes'] ?? [])));
            $metric[$kind]['dataPoints'] = $points;
        }

        return $metric;
    }

    /**
     * The points of the metric named $name, in order.
     *
     * @return list<array<string, mixed>>
     */
    private function points(string $json, string $name): array
    {
        $points = [];
        foreach ($this->metrics($json, false) as $metric) {
            if ($metric['name'] !== $name) {
                continue;
            }
            $data = $metric['sum'] ?? $metric['histogram'];
            $this->assertIsArray($data);
            $this->assertIsArray($data['dataPoints']);
            foreach ($data['dataPoints'] as $point) {
                $this->assertIsArray($point);
                $points[] = $point;
            }
        }

        return $points;
    }

    /** @return iterable<string, array{list<\Closure(Meter): void>}> the requests of one window */
    public static function windows(): iterable
    {
        $context = static fn (string $context): Attributes => Attributes::create(['wp.context' => $context]);
        yield 'integer sums' => [[
            static fn (Meter $meter) => $meter->createCounter('wp.db.queries', '{query}')->add(12, $context('front')),
            static fn (Meter $meter) => $meter->createCounter('wp.db.queries', '{query}')->add(3, $context('admin')),
            static fn (Meter $meter) => $meter->createCounter('wp.db.queries', '{query}')->add(7, $context('front')),
        ],];
        yield 'float sums' => [[
            static fn (Meter $meter) => $meter->createCounter('shop.order.amount')->add(12.5),
            static fn (Meter $meter) => $meter->createCounter('shop.order.amount')->add(0.25),
        ],];
        yield 'an integer and a float in one series' => [[
            static fn (Meter $meter) => $meter->createCounter('shop.order.amount')->add(12),
            static fn (Meter $meter) => $meter->createCounter('shop.order.amount')->add(0.5),
            static fn (Meter $meter) => $meter->createCounter('shop.order.amount')->add(3),
        ],];
        yield 'an integer sum past the integer range' => [[
            static fn (Meter $meter) => $meter->createCounter('c')->add(\PHP_INT_MAX),
            static fn (Meter $meter) => $meter->createCounter('c')->add(1),
        ],];
        yield 'histograms' => [[
            static function (Meter $meter) use ($context): void {
                $histogram = $meter->createHistogram('http.server.request.duration', self::BOUNDS, 's');
                $histogram->record(0.183, $context('front'));
                $histogram->record(0.01, $context('front'));
            },
            static fn (Meter $meter) => $meter->createHistogram('http.server.request.duration', self::BOUNDS, 's')->record(12, $context('front')),
            static fn (Meter $meter) => $meter->createHistogram('http.server.request.duration', self::BOUNDS, 's')->record(0, $context('admin')),
            static fn (Meter $meter) => $meter->createHistogram('http.server.request.duration', self::BOUNDS, 's')->record(0.005, $context('front')),
        ],];
        yield 'integer histograms' => [[
            static fn (Meter $meter) => $meter->createHistogram('h', [1, 10])->record(3),
            static fn (Meter $meter) => $meter->createHistogram('h', [1, 10])->record(10),
        ],];
        yield 'the same attributes in another order' => [[
            static fn (Meter $meter) => $meter->createCounter('c')->add(1, Attributes::create(['a' => 1, 'b' => 'x'])),
            static fn (Meter $meter) => $meter->createCounter('c')->add(2, Attributes::create(['b' => 'x', 'a' => 1])),
            static fn (Meter $meter) => $meter->createCounter('c')->add(4, Attributes::create(['b' => 'y', 'a' => 1])),
            static fn (Meter $meter) => $meter->createCounter('c')->add(8, Attributes::create(['a' => '1', 'b' => 'x'])),
            static fn (Meter $meter) => $meter->createCounter('c')->add(16, Attributes::create(['a' => 1.0, 'b' => 'x'])),
        ],];
        yield 'several metrics in a request' => [[
            static function (Meter $meter) use ($context): void {
                $meter->createHistogram('http.server.request.duration', self::BOUNDS, 's', 'Duration of HTTP server requests.')->record(0.2, $context('front'));
                $meter->createCounter('wp.object_cache.hits', '{hit}')->add(40, $context('front'));
                $meter->createCounter('wp.object_cache.misses', '{miss}')->add(2, $context('front'));
            },
            static function (Meter $meter) use ($context): void {
                $meter->createCounter('wp.object_cache.misses', '{miss}')->add(5, $context('front'));
                $meter->createHistogram('http.server.request.duration', self::BOUNDS, 's', 'Duration of HTTP server requests.')->record(1.2, $context('rest'));
            },
        ],];
        // The overflow series is not one of the limit less one, whoever wrote it first: the last set overflows in both.
        $sets = static fn (string $prefix): \Closure => static function (Meter $meter) use ($prefix): void {
            $counter = $meter->createCounter('c');
            if ($prefix === 'a') {
                $counter->add(1, Attributes::create(['otel.metric.overflow' => true]));
            }
            for ($index = 0; $index < MetricAggregator::CARDINALITY_LIMIT / 2; ++$index) {
                $counter->add(1, Attributes::create(['k' => $prefix . $index]));
            }
        };
        yield 'an overflow series first, then more sets than the limit' => [[$sets('a'), $sets('b')]];
    }

    /** @param list<\Closure(Meter): void> $records */
    #[Test]
    #[DataProvider('windows')]
    public function aWindowAddsUpAsOneRequestRecordingEverything(array $records): void
    {
        $entries = \array_map(static fn (\Closure $record): string => self::request($record), $records);
        $one = self::request(static function (Meter $meter) use ($records): void {
            foreach ($records as $record) {
                $record($meter);
            }
        });

        $request = $this->merge($entries);

        $this->assertInstanceOf(ExportRequest::class, $request);
        $this->assertEquals($this->metrics($one), $this->metrics($request->body));
        $this->assertSame(\array_keys($entries), $request->offsets);
        $this->assertSame(\count($entries), $request->nextOffset);
        $this->assertSame(0, $request->unreadableCount);
        $pointCount = 0;
        foreach ($this->metrics($request->body) as $metric) {
            $data = $metric['sum'] ?? $metric['histogram'];
            $this->assertIsArray($data);
            $this->assertIsArray($data['dataPoints']);
            $pointCount += \count($data['dataPoints']);
        }
        $this->assertSame($pointCount, $request->itemCount);
    }

    #[Test]
    public function everyMergedPointHasTheWindowAsItsStartAndEnd(): void
    {
        $body = $this->body([
            self::request(static fn (Meter $meter) => $meter->createCounter('c')->add(1), now: 1_795_000_021_000_000_000),
            self::request(static fn (Meter $meter) => $meter->createHistogram('h', [1])->record(1), now: 1_795_000_079_000_000_000),
        ]);

        foreach (['c', 'h'] as $name) {
            [$point] = $this->points($body, $name);
            $this->assertSame((string) self::START, $point['startTimeUnixNano']);
            $this->assertSame((string) self::END, $point['timeUnixNano']);
        }
    }

    #[Test]
    public function mergedSumsKeepTheirKind(): void
    {
        $this->assertSame([['startTimeUnixNano' => (string) self::START, 'timeUnixNano' => (string) self::END, 'asInt' => '7', 'attributes' => [['key' => 'k', 'value' => ['stringValue' => 'v']]]]], $this->points($this->body([
            self::sum('"asInt":"3"', '[{"key":"k","value":{"stringValue":"v"}}]'),
            self::sum('"asInt":4', '[{"key":"k","value":{"stringValue":"v"}}]'),
        ]), 'c'));
        $this->assertSame([3.5], \array_map(static fn (array $point): mixed => $point['asDouble'], $this->points($this->body([self::sum('"asDouble":1.5'), self::sum('"asDouble":"2"')]), 'c')));
        // An integer first, then a float: the asInt key goes.
        $points = $this->points($this->body([self::sum('"asInt":"3"'), self::sum('"asDouble":0.5')]), 'c');
        $this->assertEqualsWithDelta(3.5, $points[0]['asDouble'], \PHP_FLOAT_EPSILON);
        $this->assertArrayNotHasKey('asInt', $points[0]);
    }

    /** @return iterable<string, array{list<string>, mixed}> the sum points' values, then the merged value as JSON writes it */
    public static function sums(): iterable
    {
        yield 'digits past the integer range' => [['"asInt":"99999999999999999999"', '"asInt":"1"'], 1.0E+20];
        yield 'a JSON integer past the range' => [['"asInt":99999999999999999999'], 1.0E+20];
        yield 'past the range by an addition' => [['"asInt":"9223372036854775807"', '"asInt":"1"'], 9.2233720368547758E+18];
        yield 'negative integers' => [['"asInt":"-5"', '"asInt":"2"'], '-3'];
        yield 'the smallest integer' => [['"asInt":"-9223372036854775808"', '"asInt":"0"'], '-9223372036854775808'];
        yield 'leading zeros' => [['"asInt":"007"'], '7'];
        yield 'NaN' => [['"asDouble":"NaN"', '"asDouble":1'], 'NaN'];
        yield 'Infinity' => [['"asDouble":"Infinity"', '"asInt":"1"'], 'Infinity'];
        yield 'both infinities' => [['"asDouble":"Infinity"', '"asDouble":"-Infinity"'], 'NaN'];
        yield 'minus infinity' => [['"asDouble":"-Infinity"'], '-Infinity'];
        // A float without a fraction is written without one, as the converters write it.
        yield 'a number in a string' => [['"asDouble":"1e3"', '"asDouble":" 2"'], 1002];
        yield 'a JSON float' => [['"asDouble":1.0E-7'], 1.0E-7];
        yield 'zero' => [['"asDouble":0', '"asDouble":-0.0'], 0];
    }

    /** @param list<string> $values */
    #[Test]
    #[DataProvider('sums')]
    public function sumPointsAddUp(array $values, mixed $expected): void
    {
        [$point] = $this->points($this->body(\array_map(static fn (string $value): string => self::sum($value), $values)), 'c');

        $this->assertSame($expected, $point['asInt'] ?? $point['asDouble']);
    }

    #[Test]
    public function histogramPointsAddUp(): void
    {
        $body = $this->body([
            self::histogram('"count":"2","sum":3.5,"min":0.5,"max":3,"bucketCounts":["1","0","1"],"explicitBounds":[1,2]'),
            self::histogram('"count":3,"sum":"1.5","min":0.25,"max":1,"bucketCounts":[3,0,"0"],"explicitBounds":[1.0,"2"]'),
        ]);

        [$point] = $this->points($body, 'h');
        $this->assertSame('5', $point['count']);
        // A float without a fraction is written without one, as the converters write it.
        $this->assertSame(5, $point['sum']);
        $this->assertEqualsWithDelta(0.25, $point['min'], \PHP_FLOAT_EPSILON);
        $this->assertSame(3, $point['max']);
        $this->assertSame(['4', '0', '1'], $point['bucketCounts']);
        // The first point's boundaries, as written.
        $this->assertSame([1, 2], $point['explicitBounds']);
    }

    #[Test]
    public function theFirstExtremeIsKeptOnATie(): void
    {
        $body = $this->body([
            self::histogram('"count":"1","sum":1,"min":1,"max":"NaN","bucketCounts":["1"],"explicitBounds":[]'),
            self::histogram('"count":"1","sum":1,"min":1.0,"max":5,"bucketCounts":["1"],"explicitBounds":[]'),
            self::histogram('"count":"1","sum":1,"min":"NaN","max":7,"bucketCounts":["1"],"explicitBounds":[]'),
        ]);

        [$point] = $this->points($body, 'h');
        $this->assertSame(1, $point['min']);
        // NAN compares false: the first stays.
        $this->assertSame('NaN', $point['max']);
    }

    #[Test]
    public function theFirstOfTwoEqualExtremesIsKept(): void
    {
        $body = $this->body([
            self::histogram('"count":"1","sum":0,"min":0,"max":-0.0,"bucketCounts":["1"],"explicitBounds":[]'),
            self::histogram('"count":"1","sum":0,"min":-0.0,"max":0,"bucketCounts":["1"],"explicitBounds":[]'),
        ]);

        $this->assertStringContainsString('"min":0,"max":-0,', $body);

        $body = $this->body([
            self::histogram('"count":"1","sum":0,"min":-0.0,"max":0,"bucketCounts":["1"],"explicitBounds":[]'),
            self::histogram('"count":"1","sum":0,"min":0,"max":-0.0,"bucketCounts":["1"],"explicitBounds":[]'),
        ]);

        $this->assertStringContainsString('"min":-0,"max":0,', $body);
    }

    #[Test]
    public function anEntryAsDeepAsJsonDecodeReadsIsMerged(): void
    {
        $nested = static fn (int $depth): string => self::sum('"asInt":"1"', '[]', 'c', ',"x":' . \str_repeat('[', $depth) . \str_repeat(']', $depth));

        $request = $this->merge([$nested(501), $nested(502)]);

        $this->assertInstanceOf(ExportRequest::class, $request);
        $this->assertSame([0], $request->offsets);
        $this->assertSame(1, $request->unreadableCount);
    }

    #[Test]
    public function anExtremeOrASumOnePointLacksIsUnknown(): void
    {
        $body = $this->body([
            self::histogram('"count":"1","sum":1,"min":1,"max":1,"bucketCounts":["0","1"],"explicitBounds":[1]'),
            self::histogram('"count":"1","bucketCounts":["1","0"],"explicitBounds":[1]'),
        ]);

        [$point] = $this->points($body, 'h');
        $this->assertArrayNotHasKey('sum', $point);
        $this->assertArrayNotHasKey('min', $point);
        $this->assertArrayNotHasKey('max', $point);
        $this->assertSame('2', $point['count']);
        $this->assertSame(['1', '1'], $point['bucketCounts']);

        // Present in every point, present in the merge: the first point may lack none of them for the series to keep them.
        [$kept] = $this->points($this->body([
            self::histogram('"count":"1","sum":2,"min":2,"max":2,"bucketCounts":["0","1"],"explicitBounds":[1]'),
            self::histogram('"count":"1","sum":"Infinity","min":"-Infinity","max":"Infinity","bucketCounts":["0","1"],"explicitBounds":[1]'),
        ]), 'h');
        $this->assertSame(['Infinity', '-Infinity', 'Infinity'], [$kept['sum'], $kept['min'], $kept['max']]);
    }

    /** @return iterable<string, array{string}> histogram points whose counts PHP cannot hold as integers */
    public static function countsPastTheIntegerRange(): iterable
    {
        yield 'a count' => ['"count":"9223372036854775808","bucketCounts":["0"],"explicitBounds":[]'];
        yield 'a bucket count' => ['"count":"1","bucketCounts":["9223372036854775808"],"explicitBounds":[]'];
        yield 'a count as a JSON number' => ['"count":18446744073709551615,"bucketCounts":["0"],"explicitBounds":[]'];
    }

    /** A count past PHP_INT_MAX would be a float, rounded and written as a uint64 it is not: its entry is unreadable. */
    #[Test]
    #[DataProvider('countsPastTheIntegerRange')]
    public function aCountPastTheIntegerRangeMakesItsEntryUnreadable(string $point): void
    {
        $request = $this->merge([self::histogram($point), self::histogram('"count":"1","bucketCounts":["1"],"explicitBounds":[]')]);

        $this->assertInstanceOf(ExportRequest::class, $request);
        $this->assertSame(1, $request->unreadableCount);
        $this->assertSame([1], $request->offsets);
        [$merged] = $this->points($request->body, 'h');
        $this->assertSame(['1', ['1']], [$merged['count'], $merged['bucketCounts']]);
    }

    /** @return iterable<string, array{string, string}> the counts a series holds, and an entry's */
    public static function overflowingAdditions(): iterable
    {
        yield 'the count' => ['"count":"9223372036854775807","bucketCounts":["0","1"],"explicitBounds":[1]', '"count":"1","bucketCounts":["1","0"],"explicitBounds":[1]'];
        yield 'a bucket count' => ['"count":"1","bucketCounts":["0","9223372036854775807"],"explicitBounds":[1]', '"count":"1","bucketCounts":["0","1"],"explicitBounds":[1]'];
    }

    /**
     * An entry whose counts would take a series' past PHP_INT_MAX is unreadable, whole: none of its metrics is added,
     * and the series keeps its counts.
     */
    #[Test]
    #[DataProvider('overflowingAdditions')]
    public function anEntryWhoseCountsWouldOverflowIsUnreadableWhole(string $held, string $added): void
    {
        $other = '{"name":"c","description":"later","sum":{"aggregationTemporality":1,"isMonotonic":true,"dataPoints":[{"asInt":"5"}]}}';
        $overflowing = \str_replace('"metrics":[{"name":"h"', '"metrics":[' . $other . ',{"name":"h"', self::histogram($added));

        $request = $this->merge([self::histogram($held), $overflowing, self::histogram('"count":"0","bucketCounts":["0","0"],"explicitBounds":[1]')]);

        $this->assertInstanceOf(ExportRequest::class, $request);
        $this->assertSame([1, [0, 2]], [$request->unreadableCount, $request->offsets]);
        $this->assertSame(['h'], \array_column($this->metrics($request->body), 'name'), 'nothing of the entry added');
        [$point] = $this->points($request->body, 'h');
        $expected = $this->points($this->body([self::histogram($held)]), 'h')[0];
        $this->assertSame([$expected['count'], $expected['bucketCounts']], [$point['count'], $point['bucketCounts']]);
    }

    /** The largest count that fits is added and written as its digits. */
    #[Test]
    public function countsUpToTheIntegerRangeAddUp(): void
    {
        [$point] = $this->points($this->body([
            self::histogram('"count":"9223372036854775806","bucketCounts":["9223372036854775806"],"explicitBounds":[]'),
            self::histogram('"count":"1","bucketCounts":["1"],"explicitBounds":[]'),
        ]), 'h');

        $this->assertSame('9223372036854775807', $point['count']);
        $this->assertSame(['9223372036854775807'], $point['bucketCounts']);
    }

    #[Test]
    public function otherBoundariesAreAnotherPointOfTheSameMetric(): void
    {
        $body = $this->body([
            self::request(static fn (Meter $meter) => $meter->createHistogram('h', [1, 2])->record(1.5)),
            self::request(static fn (Meter $meter) => $meter->createHistogram('h', [1, 5])->record(1.5)),
            self::request(static fn (Meter $meter) => $meter->createHistogram('h', [1, 2])->record(0.5)),
        ]);

        $metrics = $this->metrics($body);
        $this->assertCount(1, $metrics);
        $points = $this->points($body, 'h');
        $this->assertSame([[1, 2], [1, 5]], \array_map(static fn (array $point): mixed => $point['explicitBounds'], $points));
        $this->assertSame(['2', '1'], \array_map(static fn (array $point): mixed => $point['count'], $points));
    }

    /**
     * One name under two scopes, as the bridge's meters write it: two entries, each added up on its own and never across;
     * a histogram of the name under a third scope keeps its kind and boundaries.
     */
    #[Test]
    public function oneNameUnderTwoScopesIsAddedUpPerScope(): void
    {
        $acme = new InstrumentationScope('acme/shop', '1.2.0');
        $body = $this->body([
            self::request(static function (Meter $meter) use ($acme): void {
                $meter->createCounter('orders')->add(1);
                $meter->createCounter('orders', null, null, $acme)->add(2);
            }),
            self::request(static function (Meter $meter) use ($acme): void {
                $meter->createCounter('orders', null, null, new InstrumentationScope($acme->name, $acme->version))->add(3);
                $meter->createHistogram('orders', [1], 's', null, new InstrumentationScope(''))->record(0.5);
                $meter->createCounter('orders')->add(4);
            }),
        ]);

        $this->assertSame(
            [
                [['name' => ResourceInfo::PACKAGE, 'version' => '1.2.3'], ['5']],
                [['name' => 'acme/shop', 'version' => '1.2.0'], ['5']],
                [['name' => ''], ['1']],
            ],
            \array_map(static function (array $scope): array {
                $values = [];
                foreach ($scope[2] as $metric) {
                    \assert(\is_array($metric));
                    $data = $metric['sum'] ?? $metric['histogram'];
                    \assert(\is_array($data) && \is_array($data['dataPoints']) && \is_array($data['dataPoints'][0]));
                    $values[] = $data['dataPoints'][0]['asInt'] ?? $data['dataPoints'][0]['count'];
                }

                return [$scope[1], $values];
            }, $this->scopes($body)),
        );
        $histogram = $this->scopes($body)[2][2][0];
        $this->assertIsArray($histogram);
        $this->assertIsArray($histogram['histogram']);
        $this->assertIsArray($histogram['histogram']['dataPoints']);
        $this->assertIsArray($histogram['histogram']['dataPoints'][0]);
        $this->assertSame([[1], ['1', '0']], [$histogram['histogram']['dataPoints'][0]['explicitBounds'], $histogram['histogram']['dataPoints'][0]['bucketCounts']], 'its kind and boundaries kept');
        $request = new ExportMetricsServiceRequest();
        $request->mergeFromJsonString($body);
        $this->assertCount(3, $request->getResourceMetrics()[0]->getScopeMetrics());
    }

    /**
     * A body stored before the bridge carried a scope: its point under the package's scope, the scope written as two
     * attributes. It merges with a body of today's shape: the old point stays under the package's scope, a series of
     * its own, and the new one under its meter's scope; nothing is added across scopes.
     */
    #[Test]
    public function aBodyOfTheOldShapeMergesWithOneOfTheNewShape(): void
    {
        $old = '{"resourceMetrics":[{"resource":{"attributes":['
            . '{"key":"service.name","value":{"stringValue":"shop"}},{"key":"telemetry.sdk.name","value":{"stringValue":"n5s/wp-observability"}},'
            . '{"key":"telemetry.sdk.language","value":{"stringValue":"php"}},{"key":"telemetry.sdk.version","value":{"stringValue":"1.2.3"}}]},'
            . '"scopeMetrics":[{"scope":{"name":"n5s/wp-observability","version":"1.2.3"},"metrics":[{"name":"orders","sum":{"aggregationTemporality":1,'
            . '"isMonotonic":true,"dataPoints":[{"timeUnixNano":"1795000030000000000","asInt":"2","attributes":['
            . '{"key":"otel.scope.name","value":{"stringValue":"acme/shop"}},{"key":"otel.scope.version","value":{"stringValue":"1.2.0"}}]}]}}]}]}]}';
        $new = self::request(static function (Meter $meter): void {
            $meter->createCounter('orders', null, null, new InstrumentationScope('acme/shop', '1.2.0'))->add(3);
            $meter->createCounter('orders')->add(5);
        });

        $body = $this->body([$old, $new]);

        $scopes = $this->scopes($body);
        $this->assertSame([['name' => ResourceInfo::PACKAGE, 'version' => '1.2.3'], ['name' => 'acme/shop', 'version' => '1.2.0']], \array_column($scopes, 1));
        $this->assertSame(
            [['2', [['key' => 'otel.scope.name', 'value' => ['stringValue' => 'acme/shop']], ['key' => 'otel.scope.version', 'value' => ['stringValue' => '1.2.0']]]], ['5', []]],
            \array_map(static fn (array $point): array => [$point['asInt'], $point['attributes']], $this->points($this->encode([$scopes[0]]), 'orders')),
            'the old point a series of its own under the package\'s scope, with its attributes',
        );
        $this->assertSame(['3'], \array_map(static fn (array $point): mixed => $point['asInt'], $this->points($this->encode([$scopes[1]]), 'orders')));
        (new ExportMetricsServiceRequest())->mergeFromJsonString($body);
    }

    /**
     * A request holding the given scopes, to read one apart.
     *
     * @param list<array{mixed, mixed, array<mixed>}> $scopes
     */
    private function encode(array $scopes): string
    {
        return \json_encode(['resourceMetrics' => [['resource' => $scopes[0][0], 'scopeMetrics' => \array_map(static fn (array $scope): array => ['scope' => $scope[1], 'metrics' => $scope[2]], $scopes)]]], \JSON_THROW_ON_ERROR);
    }

    #[Test]
    public function twoResourcesStayTwo(): void
    {
        $body = $this->body([
            self::request(static fn (Meter $meter) => $meter->createCounter('c')->add(1), 'shop'),
            self::request(static fn (Meter $meter) => $meter->createCounter('c')->add(2), 'blog'),
            self::request(static fn (Meter $meter) => $meter->createCounter('c')->add(4), 'shop'),
        ]);

        $request = $this->decode($body);
        $this->assertIsArray($request['resourceMetrics']);
        $this->assertCount(2, $request['resourceMetrics']);
        $this->assertSame(['5', '2'], \array_map(static fn (array $point): mixed => $point['asInt'], $this->points($body, 'c')));
    }

    #[Test]
    public function aMetricIsItsNameUnitKindAndMonotonicFlag(): void
    {
        $sum = static fn (string $metric): string => '{"resourceMetrics":[{"resource":{},"scopeMetrics":[{"scope":{},"metrics":[' . $metric . ']}]}]}';
        $point = '"dataPoints":[{"timeUnixNano":"1","asInt":"1","attributes":[]}]';

        $body = $this->body([
            $sum('{"name":"c","sum":{"aggregationTemporality":1,"isMonotonic":true,' . $point . '}}'),
            $sum('{"name":"c","sum":{"aggregationTemporality":1,"isMonotonic":false,' . $point . '}}'),
            $sum('{"name":"c","sum":{"aggregationTemporality":1,' . $point . '}}'),
            $sum('{"name":"c","unit":"s","sum":{"aggregationTemporality":1,"isMonotonic":true,' . $point . '}}'),
            $sum('{"name":"c","unit":"","sum":{"aggregationTemporality":1,"isMonotonic":true,' . $point . '}}'),
            $sum('{"name":"d","sum":{"aggregationTemporality":1,"isMonotonic":true,' . $point . '}}'),
            $sum('{"sum":{"aggregationTemporality":1,"isMonotonic":true,' . $point . '}}'),
            $sum('{"name":"","sum":{"aggregationTemporality":1,"isMonotonic":true,' . $point . '}}'),
        ]);

        $this->assertSame(
            [['c', null, true, '2'], ['c', null, false, '2'], ['c', 's', true, '1'], ['d', null, true, '1'], [null, null, true, '2']],
            \array_map(static fn (array $metric): array => [
                $metric['name'] ?? null,
                $metric['unit'] ?? null,
                \is_array($metric['sum']) ? $metric['sum']['isMonotonic'] ?? false : null,
                \is_array($metric['sum']) && \is_array($metric['sum']['dataPoints']) && \is_array($metric['sum']['dataPoints'][0]) ? $metric['sum']['dataPoints'][0]['asInt'] : null,
            ], $this->metrics($body)),
        );
    }

    #[Test]
    public function aMetricKeepsTheFirstDescriptionItMeets(): void
    {
        $described = static fn (?string $description): string => self::request(static fn (Meter $meter) => $meter->createCounter('c', null, $description)->add(1));

        $metrics = $this->metrics($this->body([$described(null), $described('Second.'), $described('Third.')]));
        $this->assertSame('Second.', $metrics[0]['description']);

        $metrics = $this->metrics($this->body([$described('First.'), $described(null), $described('Third.')]));
        $this->assertSame('First.', $metrics[0]['description']);

        $metrics = $this->metrics($this->body([$described(null), $described(null)]));
        $this->assertArrayNotHasKey('description', $metrics[0]);
    }

    #[Test]
    public function aPointKeepsTheKeysOfItsSeriesFirstPoint(): void
    {
        [$point] = $this->points($this->body([
            self::sum('"asInt":"1"', '[]', 'c', ',"flags":1,"exemplars":[{"asInt":"1","timeUnixNano":"1"}]'),
            self::sum('"asInt":"2"', '[]', 'c', ',"flags":0,"future":{}'),
        ]), 'c');

        $this->assertSame(1, $point['flags']);
        $this->assertSame([['asInt' => '1', 'timeUnixNano' => '1']], $point['exemplars']);
        $this->assertArrayNotHasKey('future', $point);
        $this->assertSame('3', $point['asInt']);
    }

    #[Test]
    public function theCardinalityLimitAppliesAgainPerMetricAndBoundaries(): void
    {
        $limit = MetricAggregator::CARDINALITY_LIMIT;
        $attributes = static fn (int $index): string => '[{"key":"k","value":{"intValue":"' . $index . '"}}]';
        $points = static fn (string $name, array $indexes, string $value): string => \implode(',', \array_map(
            static fn (int $index): string => '{"timeUnixNano":"1",' . $value . ',"attributes":' . $attributes($index) . '}',
            $indexes,
        ));
        $metric = static fn (string $name, string $points): string => '{"name":"' . $name . '","sum":{"aggregationTemporality":1,"isMonotonic":true,"dataPoints":[' . $points . ']}}';
        $request = static fn (string ...$metrics): string => '{"resourceMetrics":[{"resource":{},"scopeMetrics":[{"scope":{},"metrics":[' . \implode(',', $metrics) . ']}]}]}';
        $overflow = '{"timeUnixNano":"1","asInt":"5","attributes":[{"key":"otel.metric.overflow","value":{"boolValue":true}}]}';

        $request = $this->merge([
            // A point a request folded already, then the limit less one set of their own: nothing folded yet.
            $request($metric('c', $overflow . ',' . $points('c', \range(1, $limit - 1), '"asInt":"1"')), $metric('d', $points('d', [1], '"asInt":"1"'))),
            // Three sets more, one already held, and another overflow point.
            $request($metric('c', $points('c', [$limit, $limit + 1, 1, $limit + 2], '"asInt":"2"') . ',' . $overflow)),
            // Another metric has a limit of its own.
            $request($metric('d', $points('d', \range(2, 10), '"asInt":"1"'))),
        ]);

        $this->assertInstanceOf(ExportRequest::class, $request);
        $c = $this->points($request->body, 'c');
        $this->assertCount($limit, $c);
        $this->assertSame($limit + 10, $request->itemCount);
        $values = [];
        foreach ($c as $point) {
            $this->assertIsArray($point['attributes']);
            $this->assertIsArray($point['attributes'][0]);
            $this->assertIsArray($point['attributes'][0]['value']);
            $values[\json_encode($point['attributes'], \JSON_THROW_ON_ERROR)] = $point['asInt'];
        }
        $this->assertSame('3', $values[$attributes(1)]);
        $this->assertSame('1', $values[$attributes($limit - 1)]);
        $this->assertArrayNotHasKey($attributes($limit), $values);
        // 5 + 3 × 2 + 5: every measurement once.
        $this->assertSame('16', $values['[{"key":"otel.metric.overflow","value":{"boolValue":true}}]']);
        $this->assertCount(10, $this->points($request->body, 'd'));
    }

    #[Test]
    public function theLimitHoldsPerBoundaries(): void
    {
        $limit = MetricAggregator::CARDINALITY_LIMIT;
        $histogram = static fn (array $indexes, string $bounds, string $buckets): string => '{"resourceMetrics":[{"resource":{},"scopeMetrics":[{"scope":{},"metrics":[{"name":"h","histogram":{"aggregationTemporality":1,"dataPoints":['
            . \implode(',', \array_map(static fn (int $index): string => '{"timeUnixNano":"1","count":"1","bucketCounts":' . $buckets . ',"explicitBounds":' . $bounds . ',"attributes":[{"key":"k","value":{"intValue":"' . $index . '"}}]}', $indexes))
            . ']}}]}]}]}';

        $request = $this->merge([
            $histogram(\range(1, $limit - 1), '[1]', '["1","0"]'),
            $histogram([$limit], '[2]', '["1","0"]'),
            $histogram([$limit + 1], '[1]', '["0","1"]'),
        ]);

        $this->assertInstanceOf(ExportRequest::class, $request);
        $points = $this->points($request->body, 'h');
        $this->assertCount($limit + 1, $points);
        $overflow = \array_values(\array_filter($points, static fn (array $point): bool => $point['attributes'] === [['key' => 'otel.metric.overflow', 'value' => ['boolValue' => true]]]));
        $this->assertCount(1, $overflow);
        $this->assertSame(['0', '1'], $overflow[0]['bucketCounts']);
        $this->assertSame([1], $overflow[0]['explicitBounds']);
        $this->assertSame([2], \end($points)['explicitBounds']);
    }

    /** @return iterable<string, array{string, int}> a metric the merge does not add up, and its points */
    public static function passedThrough(): iterable
    {
        $point = '{"timeUnixNano":"7","asDouble":1.5,"attributes":[]}';
        yield 'a gauge' => ['{"name":"g","gauge":{"dataPoints":[' . $point . ',' . $point . ']}}', 2];
        yield 'a cumulative sum' => ['{"name":"g","sum":{"aggregationTemporality":2,"isMonotonic":true,"dataPoints":[' . $point . ']}}', 1];
        yield 'a sum without temporality' => ['{"name":"g","sum":{"isMonotonic":true,"dataPoints":[' . $point . ']}}', 1];
        yield 'a temporality by its name' => ['{"name":"g","sum":{"aggregationTemporality":"AGGREGATION_TEMPORALITY_DELTA","dataPoints":[' . $point . ']}}', 1];
        yield 'a cumulative histogram' => ['{"name":"g","histogram":{"aggregationTemporality":2,"dataPoints":[{"count":"1","bucketCounts":["1"],"explicitBounds":[]}]}}', 1];
        yield 'an exponential histogram' => ['{"name":"g","exponentialHistogram":{"aggregationTemporality":1,"dataPoints":[{"count":"1","scale":0}]}}', 1];
        yield 'a summary' => ['{"name":"g","summary":{"dataPoints":[{"count":"1","sum":2,"quantileValues":[]}]}}', 1];
        yield 'no data' => ['{"name":"g","unit":"s"}', 0];
        yield 'a gauge without points' => ['{"name":"g","gauge":{}}', 0];
    }

    #[Test]
    #[DataProvider('passedThrough')]
    public function aMetricTheMergeDoesNotAddUpIsSentAsItWasWritten(string $metric, int $count): void
    {
        $entry = '{"resourceMetrics":[{"resource":{},"scopeMetrics":[{"scope":{},"metrics":[' . $metric . ',{"name":"c","sum":{"aggregationTemporality":1,"isMonotonic":true,"dataPoints":[{"asInt":"1"}]}},' . $metric . ']}]}]}';

        $request = $this->merge([$entry, $entry]);

        $this->assertInstanceOf(ExportRequest::class, $request);
        $this->assertSame(
            '{"resourceMetrics":[{"resource":{},"scopeMetrics":[{"scope":{},"metrics":[' . $metric . ',{"name":"c","sum":{"aggregationTemporality":1,"isMonotonic":true,"dataPoints":[{"startTimeUnixNano":"' . self::START . '","timeUnixNano":"' . self::END . '","asInt":"2"}]}},' . $metric . ',' . $metric . ',' . $metric . ']}]}]}',
            $request->body,
        );
        $this->assertSame(4 * $count + 1, $request->itemCount);
    }

    #[Test]
    public function oneRequestMergedAloneIsItselfButForItsTimes(): void
    {
        $fixture = \file_get_contents(__DIR__ . '/../../../fixtures/otlp/metrics.json');
        $this->assertIsString($fixture);
        $entry = \json_encode(\json_decode($fixture, false, 512, \JSON_THROW_ON_ERROR), \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);

        $body = $this->body([$entry]);

        $this->assertEquals($this->metrics($entry), $this->metrics($body));
        $this->assertEquals(\array_keys($this->decode($entry)), \array_keys($this->decode($body)));
    }

    #[Test]
    public function theMergedBodyIsTheGoldenFileAndTheProtobufClassesReadIt(): void
    {
        $context = static fn (string $context): Attributes => Attributes::create(['wp.context' => $context]);
        $entries = [
            self::request(static function (Meter $meter) use ($context): void {
                $meter->createHistogram('http.server.request.duration', self::BOUNDS, 's', 'Duration of HTTP server requests.')->record(0.183, $context('front'));
                $meter->createCounter('wp.db.queries', '{query}')->add(12, $context('front'));
            }),
            self::request(static function (Meter $meter) use ($context): void {
                $meter->createHistogram('http.server.request.duration', self::BOUNDS, 's', 'Duration of HTTP server requests.')->record(0.75, $context('front'));
                $meter->createCounter('wp.db.queries', '{query}')->add(3, $context('admin'));
                $meter->createCounter('shop.order.amount')->add(12.5);
            }),
            self::request(static function (Meter $meter) use ($context): void {
                $meter->createCounter('wp.db.queries', '{query}')->add(30, $context('front'));
                $meter->createCounter('shop.order.amount')->add(7);
            }),
        ];

        $body = $this->body($entries);

        $this->assertJsonStringEqualsJsonFile(__DIR__ . '/../../../fixtures/otlp/metrics-merged.json', $body);
        $request = new ExportMetricsServiceRequest();
        $request->mergeFromJsonString($body);
        $metrics = $request->getResourceMetrics()[0]->getScopeMetrics()[0]->getMetrics();
        $this->assertCount(3, $metrics);
        $histogram = $metrics[0]->getHistogram();
        $this->assertInstanceOf(Histogram::class, $histogram);
        $point = $histogram->getDataPoints()[0];
        $this->assertInstanceOf(HistogramDataPoint::class, $point);
        $this->assertSame(2, (int) $point->getCount());
        $this->assertSame(self::START, (int) $point->getStartTimeUnixNano());
        $this->assertSame(self::END, (int) $point->getTimeUnixNano());
        $this->assertEqualsWithDelta(0.933, $point->getSum(), 1e-12);
        $this->assertEqualsWithDelta(0.183, $point->getMin(), \PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(0.75, $point->getMax(), \PHP_FLOAT_EPSILON);
        $this->assertSame([0, 0, 0, 0, 0, 0, 1, 0, 1, 0, 0, 0, 0, 0, 0], \array_map(static fn (mixed $count): int => (int) $count, \iterator_to_array($point->getBucketCounts())));
        $sum = $metrics[1]->getSum();
        $this->assertInstanceOf(Sum::class, $sum);
        $this->assertTrue($sum->getIsMonotonic());
        $values = [];
        foreach ($sum->getDataPoints() as $number) {
            $this->assertInstanceOf(NumberDataPoint::class, $number);
            $values[] = (int) $number->getAsInt();
        }
        $this->assertSame([42, 3], $values);
        $amount = $metrics[2]->getSum();
        $this->assertInstanceOf(Sum::class, $amount);
        $amountPoint = $amount->getDataPoints()[0];
        $this->assertInstanceOf(NumberDataPoint::class, $amountPoint);
        $this->assertEqualsWithDelta(19.5, $amountPoint->getAsDouble(), \PHP_FLOAT_EPSILON);
    }

    #[Test]
    public function theProtobufClassesReadEveryShapeTheMergeWrites(): void
    {
        $body = $this->body([
            self::sum('"asInt":"99999999999999999999"', '[]', 'big'),
            self::sum('"asDouble":"NaN"', '[]', 'nan'),
            self::histogram('"count":"1","bucketCounts":["1","0"],"explicitBounds":[1]'),
            self::histogram('"count":"9223372036854775807","sum":"Infinity","min":"-Infinity","max":"Infinity","bucketCounts":["9223372036854775807","0"],"explicitBounds":[1]', '[{"key":"x","value":{"stringValue":"y"}}]'),
            self::histogram('"count":"1","sum":1,"min":1,"max":1,"bucketCounts":["1","0"],"explicitBounds":[1]', '[{"key":"x","value":{"stringValue":"y"}}]'),
        ]);

        $request = new ExportMetricsServiceRequest();
        $request->mergeFromJsonString($body);

        $this->assertCount(3, $request->getResourceMetrics()[0]->getScopeMetrics()[0]->getMetrics());
    }

    /** @return iterable<string, array{string}> */
    public static function unreadable(): iterable
    {
        $whole = self::sum('"asInt":"1"');
        yield 'cut by a killed writer' => [\substr($whole, 0, -9)];
        yield 'empty' => [''];
        yield 'not an object' => ['[1]'];
        yield 'no list' => ['{"resource_metrics":[]}'];
        yield 'a resource without scopes' => ['{"resourceMetrics":[{"resource":{}}]}'];
        yield 'a scope without metrics' => ['{"resourceMetrics":[{"scopeMetrics":[{"scope":{}}]}]}'];
        yield 'a metric that is no object' => ['{"resourceMetrics":[{"scopeMetrics":[{"metrics":["c"]}]}]}'];
        yield 'two kinds' => ['{"resourceMetrics":[{"scopeMetrics":[{"metrics":[{"name":"c","sum":{"aggregationTemporality":1,"dataPoints":[]},"gauge":{"dataPoints":[]}}]}]}]}'];
        yield 'a name that is no string' => ['{"resourceMetrics":[{"scopeMetrics":[{"metrics":[{"name":1,"gauge":{"dataPoints":[]}}]}]}]}'];
        yield 'a unit that is no string' => ['{"resourceMetrics":[{"scopeMetrics":[{"metrics":[{"name":"c","unit":1,"gauge":{"dataPoints":[]}}]}]}]}'];
        yield 'a description that is no string' => ['{"resourceMetrics":[{"scopeMetrics":[{"metrics":[{"name":"c","description":[],"gauge":{"dataPoints":[]}}]}]}]}'];
        yield 'data that is no object' => ['{"resourceMetrics":[{"scopeMetrics":[{"metrics":[{"name":"c","gauge":[]}]}]}]}'];
        yield 'a monotonic flag that is no boolean' => ['{"resourceMetrics":[{"scopeMetrics":[{"metrics":[{"name":"c","sum":{"aggregationTemporality":1,"isMonotonic":1,"dataPoints":[]}}]}]}]}'];
        yield 'no points' => ['{"resourceMetrics":[{"scopeMetrics":[{"metrics":[{"name":"c","sum":{"aggregationTemporality":1}}]}]}]}'];
        yield 'a point that is no object' => ['{"resourceMetrics":[{"scopeMetrics":[{"metrics":[{"name":"c","sum":{"aggregationTemporality":1,"dataPoints":[1]}}]}]}]}'];
        yield 'a point without a value' => [self::sum('"flags":1')];
        yield 'a point with two values' => [self::sum('"asInt":"1","asDouble":1')];
        yield 'an integer as a float' => [self::sum('"asInt":1.5')];
        yield 'an integer as words' => [self::sum('"asInt":"one"')];
        yield 'an integer with a sign only' => [self::sum('"asInt":"-"')];
        yield 'an integer with a trailing line break' => [self::sum('"asInt":"1\n"')];
        yield 'an integer as a boolean' => [self::sum('"asInt":true')];
        yield 'a double as words' => [self::sum('"asDouble":"nan"')];
        yield 'a double as null' => [self::sum('"asDouble":null')];
        yield 'a number past a double' => [self::sum('"asDouble":1e400')];
        yield 'a number past a double elsewhere' => [self::sum('"asInt":"1"', '[]', 'c', ',"future":-1e999')];
        yield 'attributes that are no list' => [self::sum('"asInt":"1"', '{}')];
        yield 'an attribute that is no object' => [self::sum('"asInt":"1"', '["k"]')];
        yield 'an attribute without a key' => [self::sum('"asInt":"1"', '[{"value":{"stringValue":"v"}}]')];
        yield 'an attribute key that is no string' => [self::sum('"asInt":"1"', '[{"key":1,"value":{"stringValue":"v"}}]')];
        yield 'a histogram without a count' => [self::histogram('"bucketCounts":["1"],"explicitBounds":[]')];
        yield 'a negative count' => [self::histogram('"count":"-1","bucketCounts":["1"],"explicitBounds":[]')];
        yield 'a count as a float' => [self::histogram('"count":1.0,"bucketCounts":["1"],"explicitBounds":[]')];
        yield 'no bucket counts' => [self::histogram('"count":"1","explicitBounds":[]')];
        yield 'no boundaries' => [self::histogram('"count":"1","bucketCounts":["1"]')];
        yield 'a bucket count too few' => [self::histogram('"count":"1","bucketCounts":["1"],"explicitBounds":[1]')];
        yield 'a bucket count too many' => [self::histogram('"count":"1","bucketCounts":["1","0","0"],"explicitBounds":[1]')];
        yield 'a negative bucket count' => [self::histogram('"count":"1","bucketCounts":["-1","2"],"explicitBounds":[1]')];
        yield 'a boundary as words' => [self::histogram('"count":"1","bucketCounts":["1","0"],"explicitBounds":["one"]')];
        yield 'a bucket list that is an object' => [self::histogram('"count":"1","bucketCounts":{"a":"1"},"explicitBounds":[]')];
        yield 'a sum as words' => [self::histogram('"count":"1","sum":"x","bucketCounts":["1"],"explicitBounds":[]')];
        yield 'a minimum as null' => [self::histogram('"count":"1","min":null,"bucketCounts":["1"],"explicitBounds":[]')];
        yield 'a maximum as a list' => [self::histogram('"count":"1","max":[],"bucketCounts":["1"],"explicitBounds":[]')];
        yield 'a good metric, then a bad one' => ['{"resourceMetrics":[{"resource":{"attributes":[]},"scopeMetrics":[{"scope":{"name":"s"},"metrics":[{"name":"c","sum":{"aggregationTemporality":1,"isMonotonic":true,"dataPoints":[{"asInt":"50","attributes":[{"key":"wp.context","value":{"stringValue":"front"}}]}]}},{"name":"g","gauge":{"dataPoints":[]}},{"name":"x","sum":{"aggregationTemporality":1,"dataPoints":[{}]}}]}]}]}'];
        yield 'a good point, then a bad one' => [self::sum('"asInt":"50"', '[{"key":"wp.context","value":{"stringValue":"front"}}]', 'c', '},{"asInt":"x"')];
    }

    #[Test]
    #[DataProvider('unreadable')]
    public function anUnreadableEntryIsDroppedWhole(string $entry): void
    {
        $first = self::sum('"asInt":"1"');
        $second = self::sum('"asInt":"2"');

        $request = $this->merge([$first, $entry, $second]);

        $this->assertInstanceOf(ExportRequest::class, $request);
        $this->assertSame([0, 2], $request->offsets);
        $this->assertSame(3, $request->nextOffset);
        $this->assertSame(1, $request->unreadableCount);
        $this->assertSame(1, $request->itemCount);
        $this->assertSame($this->body([$first, $second]), $request->body);
    }

    #[Test]
    public function aWindowWithoutAPointSendsNothing(): void
    {
        $merge = (new RequestMerger())->mergeMetrics(['x', '{"resourceMetrics":[]}', '{"resourceMetrics":[{"resource":{},"scopeMetrics":[{"scope":{},"metrics":[{"name":"g","gauge":{"dataPoints":[]}}]}]}]}', 'y'], self::START, self::END);

        $this->assertSame([], \iterator_to_array($merge, false));
        $this->assertSame(2, $merge->getReturn());

        $merge = (new RequestMerger())->mergeMetrics([self::sum('"asInt":"0"'), 'x'], self::START, self::END);
        $this->assertCount(1, \iterator_to_array($merge, false));
        $this->assertSame(0, $merge->getReturn());
    }

    #[Test]
    public function aWindowEndsAfterItStarts(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A window must end after it starts, 5 to 5 given.');

        (new RequestMerger())->mergeMetrics([], 5, 5)->current();
    }

    #[Test]
    public function aWindowOfOneNanosecondIsAccepted(): void
    {
        $merge = (new RequestMerger())->mergeMetrics([self::sum('"asInt":"1"')], 5, 6);

        $this->assertCount(1, \iterator_to_array($merge, false));
    }
}
