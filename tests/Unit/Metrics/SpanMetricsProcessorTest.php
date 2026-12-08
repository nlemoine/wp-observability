<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Metrics;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Metrics\Data\Histogram;
use n5s\WpObservability\Metrics\Data\HistogramDataPoint;
use n5s\WpObservability\Metrics\Data\Metric;
use n5s\WpObservability\Metrics\Data\NumberDataPoint;
use n5s\WpObservability\Metrics\Data\Sum;
use n5s\WpObservability\Metrics\Data\Temporality;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\Metrics\SpanMetricsProcessor;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\StatusData;
use n5s\WpObservability\Trace\TraceId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SpanMetricsProcessorTest extends TestCase
{
    private const int START = 1_795_000_000_000_000_000;

    private const int END = self::START + 183_000_000;

    private Meter $meter;

    private SpanId $root;

    private SpanMetricsProcessor $processor;

    protected function setUp(): void
    {
        $this->meter = new Meter(new TestClock(self::END + 1_000_000));
        $this->root = SpanId::fromString('00f067aa0ba902b7');
        $this->processor = new SpanMetricsProcessor($this->meter, $this->root);
    }

    /** @param array<string, mixed> $attributes */
    private function span(string $name, array $attributes, ?SpanId $spanId = null, int $start = self::START, int $end = self::END, ?SpanId $parent = null, SpanKind $kind = SpanKind::Server): SpanData
    {
        return SpanData::fromTimestamps(
            TraceId::fromString('4bf92f3577b34da6a3ce929d0e0e4736'),
            $spanId ?? $this->root,
            $parent,
            $name,
            $kind,
            $start,
            $end,
            Attributes::create($attributes),
            StatusData::unset(),
        );
    }

    /** @return array<string, Metric> by name */
    private function collect(): array
    {
        $metrics = [];
        foreach ($this->meter->collect() as $metric) {
            $metrics[$metric->name] = $metric;
        }

        return $metrics;
    }

    private function durationPoint(): HistogramDataPoint
    {
        $metrics = $this->collect();
        $this->assertArrayHasKey('http.server.request.duration', $metrics);
        $data = $metrics['http.server.request.duration']->data;
        $this->assertInstanceOf(Histogram::class, $data);
        $this->assertCount(1, $data->dataPoints);

        return $data->dataPoints[0];
    }

    #[Test]
    public function itCreatesItsSixInstrumentsOnTheMeter(): void
    {
        $this->processor->onEnd($this->span('GET single.post', [
            'http.request.method' => 'GET',
            'wp.context' => 'front',
            'php.memory.peak_bytes' => 4_194_304,
            'php.cpu.time_ms' => 12.5,
            'wp.object_cache.hits' => 1,
            'wp.object_cache.misses' => 1,
            'wp.db.num_queries' => 1,
        ]));

        $metrics = $this->meter->collect();

        $this->assertSame(
            [
                ['http.server.request.duration', 's', 'Duration of HTTP server requests.'],
                ['php.memory.peak', 'By', 'Peak memory PHP allocated for the request.'],
                ['php.cpu.time', 's', 'CPU time PHP used for the request, user and system.'],
                ['wp.object_cache.hits', '{hit}', 'Object cache lookups that found their value, as WordPress counts them.'],
                ['wp.object_cache.misses', '{miss}', 'Object cache lookups that did not find their value, as WordPress counts them.'],
                ['wp.db.queries', '{query}', 'Database queries run through wpdb.'],
            ],
            \array_map(static fn (Metric $metric): array => [$metric->name, $metric->unit, $metric->description], $metrics),
        );
    }

    #[Test]
    public function noPointCarriesWhoAsked(): void
    {
        $this->processor->onEnd($this->span('POST single.post', [
            'http.request.method' => 'POST',
            'url.scheme' => 'https',
            'http.response.status_code' => 200,
            'http.route' => '/{slug}/',
            'wp.context' => 'front',
            'client.address' => '203.0.113.7',
            'user_agent.original' => 'Mozilla/5.0 Firefox/133.0',
            'http.request.header.x-forwarded-for' => ['198.51.100.1'],
            'http.request.header.referer' => ['https://shop.test/'],
            'php.memory.peak_bytes' => 4_194_304,
            'php.cpu.time_ms' => 12.5,
            'wp.object_cache.hits' => 1,
            'wp.object_cache.misses' => 1,
            'wp.db.num_queries' => 1,
        ]));

        $metrics = $this->meter->collect();

        $this->assertCount(6, $metrics);
        foreach ($metrics as $metric) {
            foreach ($metric->data->dataPoints as $point) {
                $keys = \array_keys($point->attributes->toArray());
                $this->assertNotContains('client.address', $keys, $metric->name);
                $this->assertNotContains('user_agent.original', $keys, $metric->name);
                $this->assertSame([], \array_filter($keys, static fn (string $key): bool => \str_starts_with($key, 'http.request.header.')), $metric->name);
            }
        }
    }

    #[Test]
    public function theDurationIsTheConventionsHistogram(): void
    {
        $this->processor->onEnd($this->span('GET single.post', ['http.request.method' => 'GET']));

        $metrics = $this->collect();
        $data = $metrics['http.server.request.duration']->data;

        $this->assertInstanceOf(Histogram::class, $data);
        $this->assertSame(Temporality::Delta, $data->temporality);
        $point = $data->dataPoints[0];
        $this->assertSame([0.005, 0.01, 0.025, 0.05, 0.075, 0.1, 0.25, 0.5, 0.75, 1, 2.5, 5, 7.5, 10], $point->explicitBounds);
        $this->assertSame([0, 0, 0, 0, 0, 0, 1, 0, 0, 0, 0, 0, 0, 0, 0], $point->bucketCounts);
        $this->assertSame([1, 0.183, 0.183, 0.183], [$point->count, $point->sum, $point->min, $point->max]);
        $this->assertNull($point->startEpochNanos, 'a first collection');
    }

    /** @return iterable<string, array{string, array<string, mixed>, array<string, mixed>}> */
    public static function roots(): iterable
    {
        yield 'a front request' => ['GET single.post', [
            'http.request.method' => 'GET', 'url.scheme' => 'https', 'http.response.status_code' => 200, 'http.route' => '/{name}', 'wp.context' => 'front',
        ], [
            'http.request.method' => 'GET', 'url.scheme' => 'https', 'http.response.status_code' => 200, 'http.route' => '/{name}', 'wp.context' => 'front', 'wp.transaction.name' => 'GET single.post',
        ],];
        yield 'a REST request' => ['GET /wp/v2/posts/{id}', [
            'http.request.method' => 'GET', 'url.scheme' => 'http', 'http.response.status_code' => 200, 'http.route' => '/wp/v2/posts/{id}', 'wp.context' => 'rest',
        ], [
            'http.request.method' => 'GET', 'url.scheme' => 'http', 'http.response.status_code' => 200, 'http.route' => '/wp/v2/posts/{id}', 'wp.context' => 'rest', 'wp.transaction.name' => 'GET /wp/v2/posts/{id}',
        ],];
        foreach (['admin' => 'GET admin.dashboard', 'ajax' => 'POST ajax.heartbeat', 'cron' => 'POST cron', 'login' => 'GET login.login', 'xmlrpc' => 'POST xmlrpc.pingback.ping'] as $context => $name) {
            $method = \strtok($name, ' ');
            yield 'an ' . $context . ' request' => [$name, [
                'http.request.method' => $method, 'url.scheme' => 'https', 'http.response.status_code' => 200, 'wp.context' => $context,
            ], [
                'http.request.method' => $method, 'url.scheme' => 'https', 'http.response.status_code' => 200, 'wp.context' => $context, 'wp.transaction.name' => $name,
            ],];
        }
        yield 'a 404' => ['GET 404', [
            'http.request.method' => 'GET', 'http.response.status_code' => 404, 'wp.context' => 'front',
        ], [
            'http.request.method' => 'GET', 'http.response.status_code' => 404, 'wp.context' => 'front', 'wp.transaction.name' => 'GET 404',
        ],];
        yield 'a 500 without a captured error' => ['GET single.post', [
            'http.request.method' => 'GET', 'http.response.status_code' => 500,
        ], [
            'http.request.method' => 'GET', 'http.response.status_code' => 500, 'error.type' => '500', 'wp.transaction.name' => 'GET single.post',
        ],];
        yield 'a 503' => ['GET single.post', [
            'http.request.method' => 'GET', 'http.response.status_code' => 503,
        ], [
            'http.request.method' => 'GET', 'http.response.status_code' => 503, 'error.type' => '503', 'wp.transaction.name' => 'GET single.post',
        ],];
        yield 'a 599' => ['GET single.post', [
            'http.request.method' => 'GET', 'http.response.status_code' => 599,
        ], [
            'http.request.method' => 'GET', 'http.response.status_code' => 599, 'error.type' => '599', 'wp.transaction.name' => 'GET single.post',
        ],];
        yield 'a 499' => ['GET single.post', [
            'http.request.method' => 'GET', 'http.response.status_code' => 499,
        ], [
            'http.request.method' => 'GET', 'http.response.status_code' => 499, 'wp.transaction.name' => 'GET single.post',
        ],];
        yield 'a 500 with a captured error' => ['GET single.post', [
            'http.request.method' => 'GET', 'http.response.status_code' => 500, 'error.type' => 'E_ERROR',
        ], [
            'http.request.method' => 'GET', 'http.response.status_code' => 500, 'error.type' => 'E_ERROR', 'wp.transaction.name' => 'GET single.post',
        ],];
        yield 'a 200 with a captured error' => ['GET single.post', [
            'http.request.method' => 'GET', 'http.response.status_code' => 200, 'error.type' => 'RuntimeException',
        ], [
            'http.request.method' => 'GET', 'http.response.status_code' => 200, 'error.type' => 'RuntimeException', 'wp.transaction.name' => 'GET single.post',
        ],];
        // Only the types the package writes: a value of another type, which site code may set on the root, is left out.
        yield 'a status code that is not an integer' => ['GET single.post', [
            'http.request.method' => 'GET', 'http.response.status_code' => '500',
        ], [
            'http.request.method' => 'GET', 'wp.transaction.name' => 'GET single.post',
        ],];
        yield 'a status code that is a float' => ['GET single.post', [
            'http.request.method' => 'GET', 'http.response.status_code' => 503.0,
        ], [
            'http.request.method' => 'GET', 'wp.transaction.name' => 'GET single.post',
        ],];
        yield 'a scheme that is not a string' => ['GET single.post', [
            'http.request.method' => 'GET', 'url.scheme' => 1,
        ], [
            'http.request.method' => 'GET', 'wp.transaction.name' => 'GET single.post',
        ],];
        yield 'a route that is a list' => ['GET single.post', [
            'http.request.method' => 'GET', 'http.route' => ['/a', '/b'],
        ], [
            'http.request.method' => 'GET', 'wp.transaction.name' => 'GET single.post',
        ],];
        yield 'an error type that is a list' => ['GET single.post', [
            'http.request.method' => 'GET', 'http.response.status_code' => 200, 'error.type' => ['E_ERROR'],
        ], [
            'http.request.method' => 'GET', 'http.response.status_code' => 200, 'wp.transaction.name' => 'GET single.post',
        ],];
        yield 'an error type that is not a string, on a 503' => ['GET single.post', [
            'http.request.method' => 'GET', 'http.response.status_code' => 503, 'error.type' => 1,
        ], [
            'http.request.method' => 'GET', 'http.response.status_code' => 503, 'error.type' => '503', 'wp.transaction.name' => 'GET single.post',
        ],];
        yield 'a context that is a list' => ['GET single.post', [
            'http.request.method' => 'GET', 'wp.context' => ['front', 'rest'],
        ], [
            'http.request.method' => 'GET', 'wp.transaction.name' => 'GET single.post',
        ],];
        yield 'a method the root wrote as _OTHER' => ['HTTP', [
            'http.request.method' => '_OTHER', 'http.request.method_original' => 'PURGE', 'wp.context' => 'front',
        ], [
            'http.request.method' => '_OTHER', 'wp.context' => 'front', 'wp.transaction.name' => 'HTTP',
        ],];
        yield 'no status code' => ['GET single.post', [
            'http.request.method' => 'GET', 'url.scheme' => 'https',
        ], [
            'http.request.method' => 'GET', 'url.scheme' => 'https', 'wp.transaction.name' => 'GET single.post',
        ],];
        yield 'a route and a name that differ' => ['GET page.about', [
            'http.request.method' => 'GET', 'http.route' => '/{pagename}',
        ], [
            'http.request.method' => 'GET', 'http.route' => '/{pagename}', 'wp.transaction.name' => 'GET page.about',
        ],];
        yield 'a page-cache hit named by its method' => ['GET', [
            'http.request.method' => 'GET', 'url.scheme' => 'https', 'http.response.status_code' => 200, 'wp.context' => 'front',
        ], [
            'http.request.method' => 'GET', 'url.scheme' => 'https', 'http.response.status_code' => 200, 'wp.context' => 'front', 'wp.transaction.name' => 'GET',
        ],];
        yield 'a name the site gave' => ['checkout', [
            'http.request.method' => 'POST', 'http.route' => '/checkout',
        ], [
            'http.request.method' => 'POST', 'http.route' => '/checkout', 'wp.transaction.name' => 'checkout',
        ],];
        yield 'every other root attribute is left out' => ['GET single.post', [
            'http.request.method' => 'GET',
            'url.path' => '/hello-world/',
            'url.query' => 'a=1',
            'server.address' => 'example.com',
            'server.port' => 443,
            'http.request.method_original' => 'get',
            'wp.template.type' => 'single',
            'wp.post_type' => 'post',
            'php.memory.peak_bytes' => 4_194_304,
            'php.error.count' => 2,
            'wp.object_cache.hits' => 3,
            'wp.transaction.name' => 'spoofed',
            'network.protocol.version' => '1.1',
        ], [
            'http.request.method' => 'GET', 'wp.transaction.name' => 'GET single.post',
        ],];
    }

    /**
     * @param array<string, mixed> $root
     * @param array<string, mixed> $expected
     */
    #[Test]
    #[DataProvider('roots')]
    public function theHistogramCarriesTheRootsBoundedAttributes(string $name, array $root, array $expected): void
    {
        $this->processor->onEnd($this->span($name, $root));

        $this->assertSame($expected, $this->durationPoint()->attributes->toArray());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function rootsWithoutAMethod(): iterable
    {
        $counters = ['wp.object_cache.hits' => 4, 'wp.object_cache.misses' => 2, 'wp.db.num_queries' => 9, 'php.memory.peak_bytes' => 4_194_304, 'php.cpu.time_ms' => 12.5];

        yield 'a WP-CLI root' => [['wp.cli.command' => 'option get', 'process.pid' => 42, ...$counters]];
        yield 'a command-line script that is not WP-CLI' => [['url.path' => '/', 'url.scheme' => 'http', 'wp.context' => 'cron', ...$counters]];
        yield 'a method that is not a string' => [['http.request.method' => 1, 'wp.context' => 'front', ...$counters]];
    }

    /** @param array<string, mixed> $attributes */
    #[Test]
    #[DataProvider('rootsWithoutAMethod')]
    public function aRootWithoutAMethodRecordsNothingNotEvenTheCountersOrTheMemory(array $attributes): void
    {
        $this->processor->onEnd($this->span('wp option get', $attributes, kind: SpanKind::Internal));

        $this->assertSame([], $this->meter->collect());
    }

    #[Test]
    public function aSpanThatIsNotTheRootRecordsNothing(): void
    {
        $attributes = [
            'http.request.method' => 'GET',
            'url.scheme' => 'https',
            'http.response.status_code' => 200,
            'wp.context' => 'front',
            'wp.object_cache.hits' => 4,
            'wp.object_cache.misses' => 2,
            'wp.db.num_queries' => 9,
        ];

        $this->processor->onEnd($this->span('wp.main', $attributes, SpanId::fromString('00f067aa0ba902b8'), parent: $this->root, kind: SpanKind::Internal));
        $this->processor->onEnd($this->span('GET', $attributes, SpanId::fromString('00f067aa0ba902b9'), parent: $this->root));
        $this->processor->onEnd($this->span('GET', $attributes, SpanId::fromString('00f067aa0ba902ba')));

        $this->assertSame([], $this->meter->collect());
    }

    #[Test]
    public function aRootWithAnIncomingParentIsRecorded(): void
    {
        $this->processor->onEnd($this->span('GET single.post', ['http.request.method' => 'GET'], parent: SpanId::fromString('b7ad6b7169203331')));

        $this->assertSame(1, $this->durationPoint()->count);
    }

    #[Test]
    public function theRootIsRecognisedByItsIdNotByTheObject(): void
    {
        $processor = new SpanMetricsProcessor($this->meter, SpanId::fromString('00F067AA0BA902B7'));

        $processor->onEnd($this->span('GET', ['http.request.method' => 'GET']));

        $this->assertSame(1, $this->durationPoint()->count);
    }

    /** @return iterable<string, array{int, int, float, int}> */
    public static function durations(): iterable
    {
        yield 'zero' => [self::START, self::START, 0.0, 0];
        yield 'a nanosecond' => [self::START, self::START + 1, 1e-9, 0];
        yield 'on a boundary' => [self::START, self::START + 250_000_000, 0.25, 6];
        yield 'a second and a half' => [self::START, self::START + 1_500_000_000, 1.5, 10];
        yield 'above the last boundary' => [self::START, self::START + 12_000_000_000, 12.0, 14];
        yield 'a start at the epoch' => [0, 2_000_000_000, 2.0, 10];
        yield 'from PHP_INT_MIN to PHP_INT_MAX' => [\PHP_INT_MIN, \PHP_INT_MAX, ((float) \PHP_INT_MAX - (float) \PHP_INT_MIN) / 1e9, 14];
    }

    #[Test]
    #[DataProvider('durations')]
    public function theValueIsTheEndMinusTheStartInSeconds(int $start, int $end, float $seconds, int $bucket): void
    {
        $this->processor->onEnd($this->span('GET', ['http.request.method' => 'GET'], start: $start, end: $end));

        $point = $this->durationPoint();

        $this->assertSame([$seconds], [$point->sum], 'a float, whatever the duration');
        $this->assertSame(1, $point->bucketCounts[$bucket]);
    }

    #[Test]
    public function theValueIsTheRootsOwnDuration(): void
    {
        $span = $this->span('GET', ['http.request.method' => 'GET'], start: 1_795_000_000_123_456_789, end: 1_795_000_000_306_456_790);

        $this->processor->onEnd($span);

        $this->assertSame([($span->endEpochNanos - $span->startEpochNanos) / 1e9], [$this->durationPoint()->sum]);
    }

    /** @return iterable<string, array{string, string}> the root attribute, the metric */
    public static function counters(): iterable
    {
        yield 'hits' => ['wp.object_cache.hits', 'wp.object_cache.hits'];
        yield 'misses' => ['wp.object_cache.misses', 'wp.object_cache.misses'];
        yield 'queries' => ['wp.db.num_queries', 'wp.db.queries'];
    }

    #[Test]
    #[DataProvider('counters')]
    public function aCounterAddsTheRootsCountWithItsContextAndItsName(string $attribute, string $metric): void
    {
        $this->processor->onEnd($this->span('GET single.post', [
            'http.request.method' => 'GET',
            'url.scheme' => 'https',
            'http.response.status_code' => 200,
            'http.route' => '/{name}',
            'wp.context' => 'front',
            $attribute => 7,
        ]));

        $metrics = $this->collect();

        $this->assertSame(['http.server.request.duration', $metric], \array_keys($metrics), 'the other counters are absent');
        $data = $metrics[$metric]->data;
        $this->assertInstanceOf(Sum::class, $data);
        $this->assertTrue($data->monotonic);
        $this->assertSame(Temporality::Delta, $data->temporality);
        $this->assertSame([[7, ['wp.context' => 'front', 'wp.transaction.name' => 'GET single.post']]], \array_map(
            static fn (NumberDataPoint $point): array => [$point->value, $point->attributes->toArray()],
            $data->dataPoints,
        ));
    }

    #[Test]
    public function theThreeCountersTogether(): void
    {
        $this->processor->onEnd($this->span('GET', [
            'http.request.method' => 'GET',
            'wp.context' => 'admin',
            'wp.object_cache.hits' => 120,
            'wp.object_cache.misses' => 15,
            'wp.db.num_queries' => 33,
        ]));

        $values = [];
        foreach ($this->collect() as $name => $metric) {
            if ($metric->data instanceof Sum) {
                $values[$name] = [$metric->data->dataPoints[0]->value, $metric->data->dataPoints[0]->attributes->toArray()];
            }
        }

        $this->assertSame([
            'wp.object_cache.hits' => [120, ['wp.context' => 'admin', 'wp.transaction.name' => 'GET']],
            'wp.object_cache.misses' => [15, ['wp.context' => 'admin', 'wp.transaction.name' => 'GET']],
            'wp.db.queries' => [33, ['wp.context' => 'admin', 'wp.transaction.name' => 'GET']],
        ], $values);
    }

    #[Test]
    public function aCounterOfARootWithoutAContextCarriesTheNameAlone(): void
    {
        $this->processor->onEnd($this->span('GET', ['http.request.method' => 'GET', 'wp.db.num_queries' => 2]));

        $data = $this->collect()['wp.db.queries']->data;

        $this->assertInstanceOf(Sum::class, $data);
        $this->assertSame(['wp.transaction.name' => 'GET'], $data->dataPoints[0]->attributes->toArray());
    }

    #[Test]
    public function aCounterHasOneSeriesPerContextAndName(): void
    {
        $this->processor->onEnd($this->span('GET single.post', ['http.request.method' => 'GET', 'wp.context' => 'front', 'wp.db.num_queries' => 12]));
        $this->processor->onEnd($this->span('GET feed', ['http.request.method' => 'GET', 'wp.context' => 'front', 'wp.db.num_queries' => 3]));
        $this->processor->onEnd($this->span('GET single.post', ['http.request.method' => 'GET', 'wp.context' => 'front', 'wp.db.num_queries' => 9]));
        $this->processor->onEnd($this->span('GET single.post', ['http.request.method' => 'GET', 'wp.context' => 'rest', 'wp.db.num_queries' => 5]));

        $data = $this->collect()['wp.db.queries']->data;

        $this->assertInstanceOf(Sum::class, $data);
        $this->assertSame([
            [21, ['wp.context' => 'front', 'wp.transaction.name' => 'GET single.post']],
            [3, ['wp.context' => 'front', 'wp.transaction.name' => 'GET feed']],
            [5, ['wp.context' => 'rest', 'wp.transaction.name' => 'GET single.post']],
        ], \array_map(
            static fn (NumberDataPoint $point): array => [$point->value, $point->attributes->toArray()],
            $data->dataPoints,
        ));
    }

    #[Test]
    public function aCounterOfARootWhoseContextIsNoStringCarriesTheNameAlone(): void
    {
        $this->processor->onEnd($this->span('GET', ['http.request.method' => 'GET', 'wp.context' => ['front'], 'wp.db.num_queries' => 2]));

        $data = $this->collect()['wp.db.queries']->data;

        $this->assertInstanceOf(Sum::class, $data);
        $this->assertSame(['wp.transaction.name' => 'GET'], $data->dataPoints[0]->attributes->toArray());
    }

    /** @return iterable<string, array{mixed}> */
    public static function countsThatAddNothing(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-3];
        yield 'a float' => [3.0];
        yield 'a numeric string' => ['3'];
        yield 'true' => [true];
        yield 'a list' => [[3]];
    }

    #[Test]
    #[DataProvider('countsThatAddNothing')]
    public function onlyAnIntegerAboveZeroAdds(mixed $count): void
    {
        $this->processor->onEnd($this->span('GET', [
            'http.request.method' => 'GET',
            'wp.object_cache.hits' => $count,
            'wp.object_cache.misses' => $count,
            'wp.db.num_queries' => $count,
        ]));

        $this->assertSame(['http.server.request.duration'], \array_keys($this->collect()));
    }

    #[Test]
    public function aCountOfOneAdds(): void
    {
        $this->processor->onEnd($this->span('GET', ['http.request.method' => 'GET', 'wp.db.num_queries' => 1]));

        $this->assertArrayHasKey('wp.db.queries', $this->collect());
    }

    private function memoryPoint(): HistogramDataPoint
    {
        $metrics = $this->collect();
        $this->assertArrayHasKey('php.memory.peak', $metrics);
        $data = $metrics['php.memory.peak']->data;
        $this->assertInstanceOf(Histogram::class, $data);
        $this->assertSame(Temporality::Delta, $data->temporality);
        $this->assertCount(1, $data->dataPoints);

        return $data->dataPoints[0];
    }

    #[Test]
    public function thePeakMemoryIsAHistogramInBytesWithTheContextAndTheName(): void
    {
        $this->processor->onEnd($this->span('GET single.post', [
            'http.request.method' => 'GET',
            'url.scheme' => 'https',
            'http.response.status_code' => 500,
            'http.route' => '/{name}',
            'error.type' => 'E_ERROR',
            'wp.context' => 'front',
            'wp.transaction.name' => 'spoofed',
            'php.memory.peak_bytes' => 12_582_912,
        ]));

        $point = $this->memoryPoint();

        $this->assertSame([4_194_304, 8_388_608, 16_777_216, 33_554_432, 67_108_864, 134_217_728, 268_435_456, 536_870_912, 1_073_741_824], $point->explicitBounds);
        $this->assertSame([0, 0, 1, 0, 0, 0, 0, 0, 0, 0], $point->bucketCounts);
        $this->assertSame([1, 12_582_912, 12_582_912, 12_582_912], [$point->count, $point->sum, $point->min, $point->max], 'an integer, as written');
        $this->assertSame(['wp.context' => 'front', 'wp.transaction.name' => 'GET single.post'], $point->attributes->toArray(), 'nothing else of the root, the name the span\'s');
    }

    #[Test]
    public function thePeakMemoryOfARootWithoutAStringContextCarriesTheNameAlone(): void
    {
        $this->processor->onEnd($this->span('GET', ['http.request.method' => 'GET', 'wp.context' => ['front'], 'php.memory.peak_bytes' => 1]));

        $this->assertSame(['wp.transaction.name' => 'GET'], $this->memoryPoint()->attributes->toArray());
    }

    /** @return iterable<string, array{int, int}> the value, the bucket it lands in */
    public static function memoryValues(): iterable
    {
        yield 'a byte' => [1, 0];
        yield 'on the first boundary' => [4_194_304, 0];
        yield 'a byte above the first boundary' => [4_194_305, 1];
        yield 'on 128 MiB' => [134_217_728, 5];
        yield 'a byte above 128 MiB' => [134_217_729, 6];
        yield 'on the last boundary' => [1_073_741_824, 8];
        yield 'a byte above the last boundary' => [1_073_741_825, 9];
        yield 'PHP_INT_MAX' => [\PHP_INT_MAX, 9];
    }

    #[Test]
    #[DataProvider('memoryValues')]
    public function thePeakMemoryLandsInTheBucketItsBoundaryCloses(int $bytes, int $bucket): void
    {
        $this->processor->onEnd($this->span('GET', ['http.request.method' => 'GET', 'php.memory.peak_bytes' => $bytes]));

        $point = $this->memoryPoint();

        $expected = \array_fill(0, 10, 0);
        $expected[$bucket] = 1;
        $this->assertSame($expected, $point->bucketCounts);
        $this->assertSame($bytes, $point->sum);
    }

    /** @return iterable<string, array{mixed}> */
    public static function memoryValuesThatRecordNothing(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'a float' => [4_194_304.0];
        yield 'a numeric string' => ['4194304'];
        yield 'true' => [true];
        yield 'a list' => [[4_194_304]];
    }

    #[Test]
    #[DataProvider('memoryValuesThatRecordNothing')]
    public function onlyAnIntegerAboveZeroRecordsThePeakMemory(mixed $bytes): void
    {
        $this->processor->onEnd($this->span('GET', ['http.request.method' => 'GET', 'php.memory.peak_bytes' => $bytes]));

        $this->assertSame(['http.server.request.duration'], \array_keys($this->collect()));
    }

    #[Test]
    public function aRootWithoutThePeakMemoryRecordsNoneOfIt(): void
    {
        // A request that never reached the end of shutdown, a page-cache hit served by advanced-cache.php for one.
        $this->processor->onEnd($this->span('GET', ['http.request.method' => 'GET', 'wp.context' => 'front']));

        $this->assertSame(['http.server.request.duration'], \array_keys($this->collect()));
    }

    #[Test]
    public function peakMemoriesOfOneSeriesAddUp(): void
    {
        $this->processor->onEnd($this->span('GET single.post', ['http.request.method' => 'GET', 'wp.context' => 'front', 'php.memory.peak_bytes' => 4_194_304]));
        $this->processor->onEnd($this->span('GET single.post', ['http.request.method' => 'GET', 'http.response.status_code' => 404, 'wp.context' => 'front', 'php.memory.peak_bytes' => 8_388_608]));
        $this->processor->onEnd($this->span('GET single.post', ['http.request.method' => 'GET', 'wp.context' => 'admin', 'php.memory.peak_bytes' => 2]));

        $data = $this->collect()['php.memory.peak']->data;

        $this->assertInstanceOf(Histogram::class, $data);
        $this->assertSame(
            [[2, 12_582_912, ['wp.context' => 'front', 'wp.transaction.name' => 'GET single.post']], [1, 2, ['wp.context' => 'admin', 'wp.transaction.name' => 'GET single.post']]],
            \array_map(static fn (HistogramDataPoint $point): array => [$point->count, $point->sum, $point->attributes->toArray()], $data->dataPoints),
            'the status is not an attribute of the memory',
        );
    }

    private function cpuTimePoint(): HistogramDataPoint
    {
        $metrics = $this->collect();
        $this->assertArrayHasKey('php.cpu.time', $metrics);
        $data = $metrics['php.cpu.time']->data;
        $this->assertInstanceOf(Histogram::class, $data);
        $this->assertSame(Temporality::Delta, $data->temporality);
        $this->assertCount(1, $data->dataPoints);

        return $data->dataPoints[0];
    }

    #[Test]
    public function theCpuTimeIsAHistogramInSecondsWithTheContextAndTheName(): void
    {
        $this->processor->onEnd($this->span('GET single.post', [
            'http.request.method' => 'GET',
            'url.scheme' => 'https',
            'http.response.status_code' => 500,
            'http.route' => '/{name}',
            'error.type' => 'E_ERROR',
            'wp.context' => 'front',
            'wp.transaction.name' => 'spoofed',
            'php.cpu.time_ms' => 62.5,
        ]));

        $point = $this->cpuTimePoint();

        $this->assertSame(SpanMetricsProcessor::EXPLICIT_BUCKET_BOUNDARIES, $point->explicitBounds, "the duration's boundaries");
        $this->assertSame([0, 0, 0, 0, 1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0], $point->bucketCounts);
        $this->assertSame([1, 0.0625, 0.0625, 0.0625], [$point->count, $point->sum, $point->min, $point->max], 'the milliseconds in seconds');
        $this->assertSame(['wp.context' => 'front', 'wp.transaction.name' => 'GET single.post'], $point->attributes->toArray(), 'nothing else of the root, the name the span\'s');
    }

    #[Test]
    public function theCpuTimeOfARootWithoutAStringContextCarriesTheNameAlone(): void
    {
        $this->processor->onEnd($this->span('GET', ['http.request.method' => 'GET', 'wp.context' => 1, 'php.cpu.time_ms' => 1.0]));

        $this->assertSame(['wp.transaction.name' => 'GET'], $this->cpuTimePoint()->attributes->toArray());
    }

    /** @return iterable<string, array{float, int}> the milliseconds, the bucket the seconds land in */
    public static function cpuTimeValues(): iterable
    {
        yield 'a microsecond' => [0.001, 0];
        yield 'on the first boundary' => [5.0, 0];
        yield 'above the first boundary' => [5.001, 1];
        yield 'on a second' => [1_000.0, 9];
        yield 'on the last boundary' => [10_000.0, 13];
        yield 'above the last boundary' => [10_000.001, 14];
        yield 'the largest float' => [\PHP_FLOAT_MAX, 14];
    }

    #[Test]
    #[DataProvider('cpuTimeValues')]
    public function theCpuTimeLandsInTheBucketItsBoundaryCloses(float $milliseconds, int $bucket): void
    {
        $this->processor->onEnd($this->span('GET', ['http.request.method' => 'GET', 'php.cpu.time_ms' => $milliseconds]));

        $point = $this->cpuTimePoint();

        $expected = \array_fill(0, 15, 0);
        $expected[$bucket] = 1;
        $this->assertSame($expected, $point->bucketCounts);
        $this->assertSame($milliseconds / 1e3, $point->sum);
    }

    /** @return iterable<string, array{mixed}> */
    public static function cpuTimesThatRecordNothing(): iterable
    {
        yield 'zero' => [0.0];
        yield 'negative zero' => [-0.0];
        yield 'negative' => [-1.0];
        yield 'an integer' => [5];
        yield 'a numeric string' => ['5.0'];
        yield 'true' => [true];
        yield 'a list' => [[5.0]];
        yield 'infinite' => [\INF];
        yield 'not a number' => [\NAN];
    }

    #[Test]
    #[DataProvider('cpuTimesThatRecordNothing')]
    public function onlyAFiniteFloatAboveZeroRecordsTheCpuTime(mixed $milliseconds): void
    {
        $this->processor->onEnd($this->span('GET', ['http.request.method' => 'GET', 'php.cpu.time_ms' => $milliseconds]));

        $this->assertSame(['http.server.request.duration'], \array_keys($this->collect()));
    }

    #[Test]
    public function cpuTimesOfOneSeriesAddUp(): void
    {
        $this->processor->onEnd($this->span('GET single.post', ['http.request.method' => 'GET', 'wp.context' => 'front', 'php.cpu.time_ms' => 250.0]));
        $this->processor->onEnd($this->span('GET single.post', ['http.request.method' => 'GET', 'http.response.status_code' => 404, 'wp.context' => 'front', 'php.cpu.time_ms' => 500.0]));
        $this->processor->onEnd($this->span('GET single.post', ['http.request.method' => 'GET', 'wp.context' => 'admin', 'php.cpu.time_ms' => 2.0]));

        $data = $this->collect()['php.cpu.time']->data;

        $this->assertInstanceOf(Histogram::class, $data);
        $this->assertSame(
            [[2, 0.75, ['wp.context' => 'front', 'wp.transaction.name' => 'GET single.post']], [1, 0.002, ['wp.context' => 'admin', 'wp.transaction.name' => 'GET single.post']]],
            \array_map(static fn (HistogramDataPoint $point): array => [$point->count, $point->sum, $point->attributes->toArray()], $data->dataPoints),
            'the status is not an attribute of the CPU time',
        );
    }

    #[Test]
    public function theRootDeliveredTwiceRecordsTwice(): void
    {
        // The tracer never delivers a span twice: pinned so that nothing guards it silently.
        $span = $this->span('GET', ['http.request.method' => 'GET', 'wp.db.num_queries' => 2]);

        $this->processor->onEnd($span);
        $this->processor->onEnd($span);

        $metrics = $this->collect();
        $histogram = $metrics['http.server.request.duration']->data;
        $queries = $metrics['wp.db.queries']->data;
        $this->assertInstanceOf(Histogram::class, $histogram);
        $this->assertInstanceOf(Sum::class, $queries);
        $this->assertSame(2, $histogram->dataPoints[0]->count);
        $this->assertSame(4, $queries->dataPoints[0]->value);
    }

    #[Test]
    public function rootsOfOneSeriesAddUp(): void
    {
        $processor = $this->processor;
        $processor->onEnd($this->span('GET single.post', ['http.request.method' => 'GET', 'wp.context' => 'front'], end: self::START + 100_000_000));
        $processor->onEnd($this->span('GET single.post', ['wp.context' => 'front', 'http.request.method' => 'GET'], end: self::START + 300_000_000));
        $processor->onEnd($this->span('GET page.about', ['http.request.method' => 'GET', 'wp.context' => 'front'], end: self::START + 300_000_000));

        $data = $this->collect()['http.server.request.duration']->data;

        $this->assertInstanceOf(Histogram::class, $data);
        $this->assertSame([[2, 0.4], [1, 0.3]], \array_map(static fn (HistogramDataPoint $point): array => [$point->count, $point->sum], $data->dataPoints));
    }

    #[Test]
    public function onEndThrowsForNoneOfTheRows(): void
    {
        $rows = [...self::roots(), ...self::rootsWithoutAMethod()];
        foreach ($rows as $row) {
            $attributes = \count($row) === 3 ? $row[1] : $row[0];
            $this->processor->onEnd($this->span('x', [...$attributes, 'wp.db.num_queries' => -1, 'wp.object_cache.hits' => \PHP_INT_MAX, 'php.memory.peak_bytes' => \PHP_INT_MAX, 'php.cpu.time_ms' => \INF]));
        }
        $this->processor->onEnd($this->span('x', ['http.request.method' => 'GET'], start: \PHP_INT_MIN, end: \PHP_INT_MAX));

        $this->assertNotSame([], $this->meter->collect());
    }

    #[Test]
    public function forceFlushDoesNothing(): void
    {
        $this->processor->onEnd($this->span('GET', ['http.request.method' => 'GET']));

        $this->processor->forceFlush();

        $this->assertSame(1, $this->durationPoint()->count, 'the measurement is still there for the collection');
    }

    #[Test]
    public function withoutARootDeliveredCollectReturnsAnEmptyList(): void
    {
        $this->processor->forceFlush();

        $this->assertSame([], $this->meter->collect());
    }

    #[Test]
    public function twoProcessorsOnOneMeterShareItsInstruments(): void
    {
        // The meter returns the instruments a second processor asks for: no LogicException, one series.
        $other = new SpanMetricsProcessor($this->meter, SpanId::fromString('00f067aa0ba902bb'));
        $this->processor->onEnd($this->span('GET', ['http.request.method' => 'GET']));
        $other->onEnd($this->span('GET', ['http.request.method' => 'GET'], SpanId::fromString('00f067aa0ba902bb')));

        $this->assertSame(2, $this->durationPoint()->count);
    }
}
