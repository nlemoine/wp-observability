<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Http;

use n5s\WpObservability\Collector\HttpCollector;
use n5s\WpObservability\Metrics\SpanMetricsProcessor;
use n5s\WpObservability\Tests\Support\Promise;
use n5s\WpObservability\Tests\Support\Receiver;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The metrics a request sends, as docs/metrics.md states them, behind both servers: with OTEL_METRICS_EXPORTER=otlp (the
 * metrics flag) every web request sends one more OTLP request after its log records and its spans, sampled or not:
 * http.server.request.duration, php.memory.peak, php.cpu.time and three counters read from the ended root, then http.client.request.duration, one
 * point per outgoing call's method, server and outcome (the http and http-unreachable flags), and with
 * withSqlQueriesMetrics() (the sql-metrics flag) db.client.operation.duration, every query of the request on MySQL, one
 * point per statement shape and error, last; delta points without a start time. The SQL metric defines SAVEQUERIES
 * (the response says what it is in X-Wpobs-Savequeries), and one line says when it cannot work; a
 * failing metrics endpoint is told like the two other signals'; with metrics on, each PHP process has its own
 * service.instance.id by default, which withServiceInstance(false) (the no-instance flag) turns off. The site writes the
 * request's trace id on the resource (wpobs.trace_id), under which the receiver files the metrics request, and the
 * process id in X-Wpobs-Pid.
 *
 * @phpstan-import-type StoredRequest from Receiver
 */
final class MetricsTest extends WebTestCase
{
    private const string METRICS_ENDPOINT = 'http://receiver:4318/v1/metrics';

    private const string TRACES_ENDPOINT = 'http://receiver:4318/v1/traces';

    private const string DURATION = 'http.server.request.duration';

    private const string CLIENT_DURATION = 'http.client.request.duration';

    private const string MEMORY = 'php.memory.peak';

    private const string CPU_TIME = 'php.cpu.time';

    /** The attributes of the http flag's call on its point: a GET to the receiver, answered 200. */
    private const array CALL = [
        'http.request.method' => 'GET',
        'server.address' => 'receiver',
        'server.port' => 4318,
        'http.response.status_code' => 200,
    ];

    /** The attributes of the http-unreachable flag's call on its point: a GET to a port where nothing listens. */
    private const array UNREACHABLE_CALL = [
        'http.request.method' => 'GET',
        'server.address' => 'receiver',
        'server.port' => 4319,
        'error.type' => 'http_request_failed',
    ];

    private const string SQL_DURATION = 'db.client.operation.duration';

    /** The attributes a SQL point may carry, in the order it carries them. */
    private const array SQL_KEYS = ['db.system.name', 'db.namespace', 'db.query.summary', 'db.operation.name', 'db.collection.name', 'db.response.status_code', 'error.type'];

    /** The boundaries of db.client.operation.duration, written out. */
    private const array SQL_BOUNDARIES = [0.001, 0.0025, 0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1, 2.5, 5, 10];

    /** The point of the sql-error flag's query: a table that does not exist, MySQL's error 1146. */
    private const array FAILED_QUERY = [
        'db.system.name' => 'mysql',
        'db.namespace' => 'wordpress',
        'db.query.summary' => 'SELECT wpobs_missing',
        'db.operation.name' => 'SELECT',
        'db.collection.name' => 'wpobs_missing',
        'db.response.status_code' => '1146',
        'error.type' => '1146',
    ];

    /** service.instance.id as withServiceInstance() writes it: a UUID of version 5, lowercase. */
    private const string UUID_V5 = '/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    /** The site-metrics flag's instruments, in the order the must-use plugin creates them. */
    private const array SITE_METRICS = ['wpobs.orders', 'wpobs.mails', 'wpobs.import.duration'];

    /** Each metric counter and the root attribute it is read from (OverviewCollector's). */
    private const array COUNTERS = [
        'wp.object_cache.hits' => ['wp.object_cache.hits', '{hit}'],
        'wp.object_cache.misses' => ['wp.object_cache.misses', '{miss}'],
        'wp.db.queries' => ['wp.db.num_queries', '{query}'],
    ];

    /**
     * Requests whose PHP process is another one than a held one's, at most: PHP-FPM's static pool of 8 (www.conf) and
     * Apache's MaxRequestWorkers of 150 (the image's mpm_prefork.conf), each plus one.
     */
    private const array PROCESS_BOUNDS = ['nginx' => 9, 'apache' => 151];

    /**
     * The servers where the end of the response is the end of PHP, the visitor waiting for the export: Apache with mod_php,
     * and nginx with PHP-FPM told not to finish the request first.
     *
     * @return iterable<string, array{string, list<string>}>
     */
    public static function serversWithoutFinish(): iterable
    {
        yield 'apache' => ['apache', []];
        yield 'nginx no-finish' => ['nginx', ['no-finish']];
    }

    /** The traces request held: the metrics request does not exist until its answer; released, it leaves. */
    #[Test]
    #[DataProvider('servers')]
    public function theMetricsRequestWaitsForTheTracesAnswer(string $server): void
    {
        $parent = self::createSpanContext();
        $this->receiver->hold($parent->traceId->toString());

        $promise = $this->requestAsync($server, 'GET', '/', ['metrics'], $parent);

        $requests = $this->waitFor($parent, static fn (array $requests): bool => self::filter($requests, 'traces') !== []);
        $this->assertSame([['traces', null]], \array_map(static fn (array $request): array => [$request['signal'], $request['answered_at']], $requests), 'the traces request held, no metrics request');
        $this->receiver->release($parent->traceId->toString());
        $requests = $this->waitFor($parent, $this->hasMetrics(...));
        $this->assertSame(200, $promise->wait()->getStatusCode());
        $this->assertSame(['traces', 'metrics'], \array_column($requests, 'signal'));
        $this->assertGreaterThan($requests[0]['answered_at'], $requests[1]['received_at'], 'the metrics request after the traces answer');
    }

    /** Log records, then spans, then metrics, each request after the previous one's answer (the receiver's one clock). */
    #[Test]
    #[DataProvider('servers')]
    public function theMetricsLeaveLastAfterTheRecordsAndTheSpans(string $server): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', ['metrics', 'warning'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $requests = $this->waitFor($parent, $this->hasMetrics(...));
        $this->assertSame(['logs', 'traces', 'metrics'], \array_column($requests, 'signal'));
        $this->assertGreaterThan($requests[0]['answered_at'], $requests[1]['received_at'], 'the spans after the records');
        $this->assertGreaterThan($requests[1]['answered_at'], $requests[2]['received_at'], 'the metrics after the spans');
    }

    /** Unsampled: nothing of the trace leaves, the metrics do. Where the response's end is PHP's, so the absence is final. */
    #[Test]
    #[DataProvider('serversWithoutFinish')]
    public function anUnsampledRequestSendsItsMetricsAlone(string $server, array $flags): void
    {
        $parent = self::createSpanContext(sampled: false);
        $empty = \count($this->getRequestsWithoutTraceId());

        $response = $this->request($server, 'GET', '/', ['metrics', ...$flags], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $requests = $this->receiver->getRequests($parent->traceId->toString());
        $this->assertSame([['metrics', 200]], \array_map(static fn (array $request): array => [$request['signal'], $request['status']], $requests), 'one metrics request, nothing else');
        $this->assertCount($empty, $this->getRequestsWithoutTraceId(), 'no request without a trace id either');
        $this->assertCount(1, $this->getDataPoints($requests, self::DURATION));
    }

    /**
     * One case per kind of request and server: the method, the URI, the headers and the body, then the status.
     *
     * @return iterable<string, array{string, string, string, array<string, string>, ?string, int}>
     */
    public static function requests(): iterable
    {
        $form = ['Content-Type' => 'application/x-www-form-urlencoded'];
        $requests = [
            'a single post' => ['GET', '/hello-world/', [], null, 200],
            'a REST route' => ['GET', '/wp-json/wp/v2/posts', [], null, 200],
            'a URL that matches nothing' => ['GET', '/wpobs-nothing-here/', [], null, 404],
            'an ajax action' => ['POST', '/wp-admin/admin-ajax.php', $form, 'action=heartbeat', 200],
            'wp-cron.php' => ['GET', '/wp-cron.php', [], null, 200],
        ];
        foreach (self::servers() as $label => [$server]) {
            foreach ($requests as $request => $case) {
                yield $label . ', ' . $request => [$server, ...$case];
            }
        }
    }

    /**
     * The histogram's point mirrors the root of the trace the same request sent: its duration in seconds as the package
     * computes it, in the bucket of that value, with the root's bounded attributes and its name, stamped after the root's
     * end and without a start. The peak memory's point is the root's php.memory.peak_bytes and the CPU time's its
     * php.cpu.time_ms in seconds, every kind of request reaching the end of the shutdown action.
     *
     * @param array<string, string> $headers
     */
    #[Test]
    #[DataProvider('requests')]
    public function theHistogramOnTheWireMirrorsTheRoot(string $server, string $method, string $uri, array $headers, ?string $body, int $status): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, $method, $uri, ['metrics'], $parent, $headers, $body);

        $this->assertSame($status, $response->getStatusCode());
        $requests = $this->waitFor($parent, $this->hasMetrics(...));
        $root = self::root(self::spans($requests), $parent);
        $metric = $this->getMetric($requests, self::DURATION);
        $this->assertSame('s', $metric['unit'] ?? null);
        $this->assertIsArray($metric['histogram'] ?? null);
        $this->assertSame(1, $metric['histogram']['aggregationTemporality'] ?? null, 'delta');
        $points = (array) ($metric['histogram']['dataPoints'] ?? []);
        $this->assertCount(1, $points);
        $point = $points[0];
        $this->assertIsArray($point);
        $this->assertArrayNotHasKey('startTimeUnixNano', $point, 'no start time');
        $this->assertGreaterThan((int) $root['endTimeUnixNano'], (int) ($point['timeUnixNano'] ?? 0), "stamped after the root's end");
        $this->assertSame(SpanMetricsProcessor::EXPLICIT_BUCKET_BOUNDARIES, $point['explicitBounds'] ?? null);
        $duration = ((int) $root['endTimeUnixNano'] - (int) $root['startTimeUnixNano']) / 1e9;
        $this->assertSame('1', $point['count'] ?? null);
        $this->assertSame($duration, $point['sum'] ?? null, "the root's end minus its start");
        $this->assertSame([$duration, $duration], [$point['min'] ?? null, $point['max'] ?? null]);
        $buckets = \array_fill(0, \count(SpanMetricsProcessor::EXPLICIT_BUCKET_BOUNDARIES) + 1, '0');
        $index = \array_key_first(\array_filter(SpanMetricsProcessor::EXPLICIT_BUCKET_BOUNDARIES, static fn (int|float $bound): bool => $duration <= $bound)) ?? \count(SpanMetricsProcessor::EXPLICIT_BUCKET_BOUNDARIES);
        $buckets[$index] = '1';
        $this->assertSame($buckets, $point['bucketCounts'] ?? null, 'one count, in the bucket of the sum');
        $rootAttributes = self::attributes($root);
        $expected = \array_intersect_key($rootAttributes, \array_flip(['http.request.method', 'url.scheme', 'http.response.status_code', 'http.route', 'wp.context']));
        $expected['wp.transaction.name'] = $root['name'];
        $actual = self::attributes($point);
        \ksort($expected);
        \ksort($actual);
        $this->assertSame($expected, $actual, "the root's bounded attributes and its name");
        $this->assertSame($status, $expected['http.response.status_code'] ?? null);
        $this->assertMemoryMirrorsTheRoot($requests, $root);
        $this->assertCpuTimeMirrorsTheRoot($requests, $root);
    }

    /** A fatal error: error.type and the status code on the point, those of the root. */
    #[Test]
    #[DataProvider('servers')]
    public function aFatalErrorCarriesTheRootsErrorTypeAndStatus(string $server): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', ['metrics', 'fatal'], $parent);

        $this->assertSame(500, $response->getStatusCode());
        $requests = $this->waitFor($parent, $this->hasMetrics(...));
        $rootAttributes = self::attributes(self::root(self::spans($requests), $parent));
        $point = self::attributes($this->getDataPoints($requests, self::DURATION)[0]);
        $this->assertSame(500, $point['http.response.status_code'] ?? null);
        $this->assertSame($rootAttributes['http.response.status_code'] ?? null, $point['http.response.status_code'] ?? null);
        // The uncaught Error's class, which the point takes over the status code its fallback would write.
        $this->assertSame('Error', $rootAttributes['error.type'] ?? null);
        $this->assertSame($rootAttributes['error.type'], $point['error.type'] ?? null);
        // The shutdown action still runs after the fatal error: the peak memory and the CPU time are measured, without
        // the error.
        $this->assertMemoryMirrorsTheRoot($requests, self::root(self::spans($requests), $parent));
        $this->assertCpuTimeMirrorsTheRoot($requests, self::root(self::spans($requests), $parent));
    }

    /**
     * An out-of-memory error under the memory flag's 64 MB limit: the shutdown action runs before the package raises the
     * limit, so the peak is at most the limit, and lands in the bucket the 64 MiB boundary closes.
     */
    #[Test]
    #[DataProvider('servers')]
    public function anOutOfMemoryRequestLandsInTheBucketItsLimitCloses(string $server): void
    {
        $parent = self::createSpanContext();

        $this->assertSame(500, $this->request($server, 'GET', '/', ['metrics', 'memory'], $parent)->getStatusCode());

        $requests = $this->waitFor($parent, $this->hasMetrics(...));
        $point = $this->assertMemoryMirrorsTheRoot($requests, self::root(self::spans($requests), $parent));
        $buckets = \array_fill(0, \count(SpanMetricsProcessor::MEMORY_EXPLICIT_BUCKET_BOUNDARIES) + 1, '0');
        $buckets[\array_search(67_108_864, SpanMetricsProcessor::MEMORY_EXPLICIT_BUCKET_BOUNDARIES, true)] = '1';
        $this->assertSame($buckets, $point['bucketCounts'] ?? null, 'the bucket the limit closes');
    }

    /** After a page that ran queries, each counter is the root's own count, as a delta monotonic sum with wp.context and the root's name. */
    #[Test]
    #[DataProvider('servers')]
    public function theCountersAreTheRootsCounts(string $server): void
    {
        $parent = self::createSpanContext();

        $this->assertSame(200, $this->request($server, 'GET', '/', ['metrics'], $parent)->getStatusCode());

        $requests = $this->waitFor($parent, $this->hasMetrics(...));
        $root = self::root(self::spans($requests), $parent);
        $rootAttributes = self::attributes($root);
        $this->assertGreaterThan(0, $rootAttributes['wp.db.num_queries'] ?? 0, 'the page ran queries');
        foreach (self::COUNTERS as $name => [$attribute, $unit]) {
            $count = $rootAttributes[$attribute] ?? 0;
            if ($count === 0) {
                $this->assertSame([], \array_filter(self::metrics($requests), static fn (array $metric): bool => $metric['name'] === $name), $name . ': none for a zero');
                continue;
            }
            $metric = $this->getMetric($requests, $name);
            $this->assertSame($unit, $metric['unit'] ?? null, $name);
            $this->assertSame([1, true], [$metric['sum']['aggregationTemporality'] ?? null, $metric['sum']['isMonotonic'] ?? null], $name . ': delta, monotonic');
            $points = (array) ($metric['sum']['dataPoints'] ?? []);
            $this->assertCount(1, $points, $name);
            $this->assertIsArray($points[0]);
            $this->assertSame((string) $count, $points[0]['asInt'] ?? null, $name . ": the root's " . $attribute);
            $this->assertSame(['wp.context' => 'front', 'wp.transaction.name' => $root['name']], self::attributes($points[0]), $name);
            $this->assertArrayNotHasKey('startTimeUnixNano', $points[0], $name);
        }
    }

    /**
     * Metrics of the site's own code (the site-metrics flag: a counter through Observability::getMeter(), a counter
     * through the counter action, a histogram through the histogram action) arrive in the request's metrics request,
     * after the package's own, with the unit, description and attributes the site gave, and nothing of the request.
     */
    #[Test]
    #[DataProvider('servers')]
    public function theSitesMetricsArriveAfterTheRequestsOwn(string $server): void
    {
        $parent = self::createSpanContext();

        $this->assertSame(200, $this->request($server, 'GET', '/', ['metrics', 'site-metrics'], $parent)->getStatusCode());

        $requests = $this->waitFor($parent, $this->hasMetrics(...));
        $this->assertSame(['traces', 'metrics'], \array_column($requests, 'signal'));
        $names = \array_column(self::metrics($requests), 'name');
        $this->assertSame(self::DURATION, $names[0] ?? null, "the request's own metrics first");
        $this->assertSame(self::SITE_METRICS, \array_slice($names, -3), "the site's last, in the order of their creation");
        $this->assertSiteMetrics($requests);
    }

    /** Unsampled, the site's metrics leave all the same, in the one metrics request. Where the response's end is PHP's. */
    #[Test]
    #[DataProvider('serversWithoutFinish')]
    public function anUnsampledRequestSendsTheSitesMetrics(string $server, array $flags): void
    {
        $parent = self::createSpanContext(sampled: false);

        $this->assertSame(200, $this->request($server, 'GET', '/', ['metrics', 'site-metrics', ...$flags], $parent)->getStatusCode());

        $requests = $this->receiver->getRequests($parent->traceId->toString());
        $this->assertSame(['metrics'], \array_column($requests, 'signal'));
        $this->assertSiteMetrics($requests);
    }

    /**
     * Without the metrics flag the site's meter does nothing and the two actions have no listener: no metrics request, and
     * nothing logged (the end-of-class check). Where the response's end is PHP's, so the absence is final.
     */
    #[Test]
    #[DataProvider('serversWithoutFinish')]
    public function withoutTheMetricsFlagTheSitesMetricsSendNothing(string $server, array $flags): void
    {
        $parent = self::createSpanContext();

        $this->assertSame(200, $this->request($server, 'GET', '/', ['site-metrics', ...$flags], $parent)->getStatusCode());

        $this->assertSame(['traces'], \array_column($this->receiver->getRequests($parent->traceId->toString()), 'signal'));
    }

    /**
     * A page-cache hit ends before WordPress counts anything: its duration alone, under the method. The drop-in exits
     * before core registers the shutdown action, so the root carries no peak memory and no CPU time, and no point of
     * either leaves.
     */
    #[Test]
    #[DataProvider('servers')]
    public function aPageCacheHitSendsItsHistogramUnderItsMethodAlone(string $server): void
    {
        $uri = '/?wpobs-metrics-cache=' . \bin2hex(\random_bytes(8));
        $parent = self::createSpanContext();

        $miss = $this->request($server, 'GET', $uri, ['cache', 'metrics']);
        $hit = $this->request($server, 'GET', $uri, ['cache', 'metrics'], $parent);

        $this->assertSame(['miss'], $miss->getHeader('X-Wpobs-Cache'));
        $this->assertSame(['hit'], $hit->getHeader('X-Wpobs-Cache'));
        $requests = $this->waitFor($parent, $this->hasMetrics(...));
        $this->assertSame([self::DURATION], \array_column(self::metrics($requests), 'name'), 'no counter, no peak memory, no CPU time');
        $this->assertArrayNotHasKey('php.memory.peak_bytes', self::attributes(self::root(self::spans($requests), $parent)));
        $this->assertArrayNotHasKey('php.cpu.time_ms', self::attributes(self::root(self::spans($requests), $parent)));
        $this->assertSame('GET', self::attributes($this->getDataPoints($requests, self::DURATION)[0])['wp.transaction.name'] ?? null);
    }

    /**
     * Unsampled, the http flag's call is measured all the same: the metrics request alone leaves, the client histogram
     * after the request's own metrics, a delta histogram in seconds with the request histogram's boundaries and no
     * start, one point carrying the method, the server and the status, nothing else. Where the response's end is PHP's,
     * so that the missing traces request is final.
     *
     * @param list<string> $flags
     */
    #[Test]
    #[DataProvider('serversWithoutFinish')]
    public function anUnsampledRequestMeasuresItsOutgoingCall(string $server, array $flags): void
    {
        $parent = self::createSpanContext(sampled: false);
        $empty = \count($this->getRequestsWithoutTraceId());

        $response = $this->request($server, 'GET', '/', ['metrics', 'http', ...$flags], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $requests = $this->receiver->getRequests($parent->traceId->toString());
        $this->assertSame([['metrics', 200]], \array_map(static fn (array $request): array => [$request['signal'], $request['status']], $requests), 'one metrics request, nothing else');
        $this->assertCount($empty, $this->getRequestsWithoutTraceId(), 'no request without a trace id either');
        $names = \array_column(self::metrics($requests), 'name');
        $this->assertSame(self::DURATION, $names[0] ?? null, "the request's own metrics first");
        $this->assertSame(self::CLIENT_DURATION, $names[\count($names) - 1], 'the client histogram last');
        $metric = $this->getMetric($requests, self::CLIENT_DURATION);
        $this->assertSame('s', $metric['unit'] ?? null);
        $this->assertSame(1, $metric['histogram']['aggregationTemporality'] ?? null, 'delta');
        $points = $this->getDataPoints($requests, self::CLIENT_DURATION);
        $this->assertCount(1, $points);
        $this->assertArrayNotHasKey('startTimeUnixNano', $points[0], 'no start time');
        $this->assertSame(HttpCollector::EXPLICIT_BUCKET_BOUNDARIES, $points[0]['explicitBounds'] ?? null);
        $this->assertSame('1', $points[0]['count'] ?? null);
        // One bucket more than the boundaries, adding up to the count; which bucket holds the call is a duration.
        $buckets = $points[0]['bucketCounts'] ?? null;
        $this->assertIsArray($buckets);
        $this->assertCount(\count(HttpCollector::EXPLICIT_BUCKET_BOUNDARIES) + 1, $buckets);
        $this->assertSame(1, \array_sum(\array_map(\intval(...), $buckets)), 'the buckets add up to the count');
        $this->assertSame(self::CALL, self::attributes($points[0]), 'exactly these attributes, in this order');
    }

    /**
     * Sampled, the point and the HTTP span come from one measurement: the point's sum is the span's end minus its start
     * in seconds, as the package computes it, and its attributes are the span's of the same names.
     */
    #[Test]
    #[DataProvider('servers')]
    public function theClientPointMirrorsTheHttpSpan(string $server): void
    {
        $parent = self::createSpanContext();

        $this->assertSame(200, $this->request($server, 'GET', '/', ['metrics', 'http'], $parent)->getStatusCode());

        $requests = $this->waitFor($parent, $this->hasMetrics(...));
        $calls = \array_values(\array_filter(self::spans($requests), static fn (array $span): bool => \array_key_exists('url.full', self::attributes($span))));
        $this->assertCount(1, $calls, 'one span for the one call');
        $points = $this->getDataPoints($requests, self::CLIENT_DURATION);
        $this->assertCount(1, $points);
        $duration = \max(0, (int) $calls[0]['endTimeUnixNano'] - (int) $calls[0]['startTimeUnixNano']) / 1e9;
        $this->assertSame('1', $points[0]['count'] ?? null);
        $this->assertSame([$duration, $duration, $duration], [$points[0]['sum'] ?? null, $points[0]['min'] ?? null, $points[0]['max'] ?? null], "the span's end minus its start");
        $expected = \array_intersect_key(self::attributes($calls[0]), \array_flip(['http.request.method', 'server.address', 'server.port', 'http.response.status_code', 'error.type']));
        $this->assertSame(self::CALL, $expected);
        $this->assertSame($expected, self::attributes($points[0]), "the span's attributes of the same names");
    }

    /** A request that makes no call sends no client histogram. */
    #[Test]
    #[DataProvider('servers')]
    public function aRequestWithoutACallSendsNoClientHistogram(string $server): void
    {
        $parent = self::createSpanContext();

        $this->assertSame(200, $this->request($server, 'GET', '/', ['metrics'], $parent)->getStatusCode());

        $names = \array_column(self::metrics($this->waitFor($parent, $this->hasMetrics(...))), 'name');
        $this->assertContains(self::DURATION, $names);
        $this->assertNotContains(self::CLIENT_DURATION, $names);
    }

    /**
     * A call to a port where nothing listens: its point carries error.type http_request_failed and no status code, the
     * error the HTTP span carries.
     */
    #[Test]
    #[DataProvider('servers')]
    public function anUnreachableCallCarriesItsErrorTypeAndNoStatus(string $server): void
    {
        $parent = self::createSpanContext();

        $this->assertSame(200, $this->request($server, 'GET', '/', ['metrics', 'http-unreachable'], $parent)->getStatusCode());

        $requests = $this->waitFor($parent, $this->hasMetrics(...));
        $points = $this->getDataPoints($requests, self::CLIENT_DURATION);
        $this->assertCount(1, $points);
        $this->assertSame(self::UNREACHABLE_CALL, self::attributes($points[0]));
        $calls = \array_values(\array_filter(self::spans($requests), static fn (array $span): bool => \array_key_exists('url.full', self::attributes($span))));
        $this->assertCount(1, $calls);
        $span = self::attributes($calls[0]);
        $this->assertSame('http_request_failed', $span['error.type'] ?? null, 'the span carries the same error');
        $this->assertArrayNotHasKey('http.response.status_code', $span);
    }

    /** The http flag's call and the unreachable one: two points, told apart by their port, in the order of the calls. */
    #[Test]
    #[DataProvider('servers')]
    public function twoCallsToTwoPortsAreTwoPoints(string $server): void
    {
        $parent = self::createSpanContext(sampled: false);

        $this->assertSame(200, $this->request($server, 'GET', '/', ['metrics', 'http', 'http-unreachable'], $parent)->getStatusCode());

        $points = $this->getDataPoints($this->waitFor($parent, $this->hasMetrics(...)), self::CLIENT_DURATION);
        $this->assertSame([self::CALL, self::UNREACHABLE_CALL], \array_map(self::attributes(...), $points));
        $this->assertSame(['1', '1'], \array_column($points, 'count'));
    }

    /**
     * Through the page cache: the miss runs WordPress and its call is measured; the hit ends before any plugin, so its
     * metrics request holds the request histogram alone.
     */
    #[Test]
    #[DataProvider('servers')]
    public function aPageCacheMissMeasuresItsCallAndTheHitNone(string $server): void
    {
        $uri = '/?wpobs-metrics-cache=' . \bin2hex(\random_bytes(8));
        $missParent = self::createSpanContext();
        $hitParent = self::createSpanContext();

        $miss = $this->request($server, 'GET', $uri, ['cache', 'metrics', 'http'], $missParent);
        $hit = $this->request($server, 'GET', $uri, ['cache', 'metrics', 'http'], $hitParent);

        $this->assertSame(['miss'], $miss->getHeader('X-Wpobs-Cache'));
        $this->assertSame(['hit'], $hit->getHeader('X-Wpobs-Cache'));
        $points = $this->getDataPoints($this->waitFor($missParent, $this->hasMetrics(...)), self::CLIENT_DURATION);
        $this->assertSame([self::CALL], \array_map(self::attributes(...), $points), 'the miss');
        $this->assertSame([self::DURATION], \array_column(self::metrics($this->waitFor($hitParent, $this->hasMetrics(...))), 'name'), 'the hit');
    }

    /** Without the flag nothing is built: no metrics request, sampled or not, where the response's end is PHP's. */
    #[Test]
    #[DataProvider('serversWithoutFinish')]
    public function withoutTheFlagNoMetricsRequestLeaves(string $server, array $flags): void
    {
        $sampled = self::createSpanContext();
        $unsampled = self::createSpanContext(sampled: false);
        $empty = \count($this->getRequestsWithoutTraceId());

        $this->assertSame(200, $this->request($server, 'GET', '/', $flags, $sampled)->getStatusCode());
        $this->assertSame(200, $this->request($server, 'GET', '/', $flags, $unsampled)->getStatusCode());

        $this->assertSame(['traces'], \array_column($this->receiver->getRequests($sampled->traceId->toString()), 'signal'));
        $this->assertSame([], $this->receiver->getRequests($unsampled->traceId->toString()));
        $this->assertCount($empty, $this->getRequestsWithoutTraceId(), 'no metrics request without the attribute either');
    }

    /**
     * Unsampled, with the SQL metric: every query of the request is measured. The metrics request alone leaves, the SQL
     * histogram last, a delta histogram in seconds with its thirteen boundaries and no start; the counts of its points
     * add up to wp.db.queries of the same body; each point carries the MySQL connection's system and database, no
     * attribute but those a point may carry and in their order, and no literal. The package defined SAVEQUERIES. Where
     * the response's end is PHP's, so that the missing traces request is final.
     *
     * @param list<string> $flags
     */
    #[Test]
    #[DataProvider('serversWithoutFinish')]
    public function anUnsampledRequestMeasuresEveryQuery(string $server, array $flags): void
    {
        $parent = self::createSpanContext(sampled: false);
        $empty = \count($this->getRequestsWithoutTraceId());

        $response = $this->request($server, 'GET', '/', ['metrics', 'sql-metrics', ...$flags], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['true'], $response->getHeader('X-Wpobs-Savequeries'), 'SAVEQUERIES defined by the package');
        $requests = $this->receiver->getRequests($parent->traceId->toString());
        $this->assertSame([['metrics', 200]], \array_map(static fn (array $request): array => [$request['signal'], $request['status']], $requests), 'one metrics request, nothing else');
        $this->assertCount($empty, $this->getRequestsWithoutTraceId(), 'no request without a trace id either');
        $names = \array_column(self::metrics($requests), 'name');
        $this->assertSame(self::SQL_DURATION, $names[\count($names) - 1], 'the SQL histogram last');
        $metric = $this->getMetric($requests, self::SQL_DURATION);
        $this->assertSame('s', $metric['unit'] ?? null);
        $this->assertSame(1, $metric['histogram']['aggregationTemporality'] ?? null, 'delta');
        $points = $this->getDataPoints($requests, self::SQL_DURATION);
        $this->assertNotSame([], $points);
        foreach ($points as $point) {
            $attributes = self::attributes($point);
            $label = (string) \json_encode($attributes);
            $this->assertArrayNotHasKey('startTimeUnixNano', $point, $label);
            $this->assertSame(self::SQL_BOUNDARIES, $point['explicitBounds'] ?? null, $label);
            // One bucket more than the boundaries, adding up to the count; which bucket holds a query is a duration.
            $buckets = $point['bucketCounts'] ?? null;
            $this->assertIsArray($buckets);
            $this->assertCount(\count(self::SQL_BOUNDARIES) + 1, $buckets, $label);
            $this->assertSame((int) ($point['count'] ?? 0), \array_sum(\array_map(\intval(...), $buckets)), 'the buckets add up to the count: ' . $label);
            $this->assertSame(['db.system.name' => 'mysql', 'db.namespace' => 'wordpress'], \array_slice($attributes, 0, 2), $label);
            $this->assertSame(\array_values(\array_intersect(self::SQL_KEYS, \array_keys($attributes))), \array_keys($attributes), 'no other attribute, in this order: ' . $label);
            // A string literal leaves a quote, a numeric one a number standing alone (wp_2_posts is one word). An error
            // number is a number: none on this page, and not a literal of the statement.
            foreach (\array_diff_key($attributes, \array_flip(['db.response.status_code', 'error.type'])) as $value) {
                $this->assertIsString($value, $label);
                $this->assertDoesNotMatchRegularExpression('/[\'"]|\b\d+\b/', $value, $label);
            }
        }
        $this->assertSame((int) ($this->getDataPoints($requests, 'wp.db.queries')[0]['asInt'] ?? 0), \array_sum(\array_column($points, 'count')), 'every query the request counted, once');
    }

    /**
     * Sampled and drawn for the SQL detail, one reading per query for both: each point counts the SQL spans that carry
     * its attributes, its minimum and maximum are their shortest and longest durations, and its sum is their durations
     * added in the order of their ends, the order the histogram took them in, so that the comparison is exact.
     */
    #[Test]
    #[DataProvider('servers')]
    public function eachSqlPointMirrorsTheSpansOfItsQueries(string $server): void
    {
        $parent = self::createSpanContext();

        $this->assertSame(200, $this->request($server, 'GET', '/', ['metrics', 'sql-metrics', 'sql'], $parent)->getStatusCode());

        $requests = $this->waitFor($parent, $this->hasMetrics(...));
        $queries = \array_values(\array_filter(self::spans($requests), static fn (array $span): bool => \array_key_exists('db.system.name', self::attributes($span))));
        $this->assertNotSame([], $queries, 'the request ran queries');
        \usort($queries, static fn (array $first, array $second): int => (int) $first['endTimeUnixNano'] <=> (int) $second['endTimeUnixNano']);
        $durations = [];
        foreach ($queries as $query) {
            $attributes = self::attributes($query);
            // The attributes of the span a point may carry, in the point's order.
            $series = \array_intersect_key(\array_replace(\array_fill_keys(self::SQL_KEYS, null), $attributes), \array_flip(self::SQL_KEYS), $attributes);
            $durations[(string) \json_encode($series)][] = ((int) $query['endTimeUnixNano'] - (int) $query['startTimeUnixNano']) / 1e9;
        }
        $points = $this->getDataPoints($requests, self::SQL_DURATION);
        $this->assertCount(\count($durations), $points, 'one point per series of spans');
        foreach ($points as $point) {
            $series = (string) \json_encode(self::attributes($point));
            $spans = $durations[$series] ?? [];
            $this->assertCount((int) ($point['count'] ?? 0), $spans, 'as many spans as the count: ' . $series);
            $sum = 0;
            foreach ($spans as $duration) {
                $sum += $duration;
            }
            $this->assertSame([$sum, \min($spans), \max($spans)], [$point['sum'] ?? null, $point['min'] ?? null, $point['max'] ?? null], $series);
        }
        $this->assertCount((int) (self::attributes(self::root(self::spans($requests), $parent))['wp.db.num_queries'] ?? 0), $queries, 'every query a span');
    }

    /**
     * Sampled without the SQL draw: no SQL span, and every query measured all the same, the counts adding up to
     * wp.db.queries. The traces request is answered before the metrics request leaves, so both are read whole.
     */
    #[Test]
    #[DataProvider('servers')]
    public function aTraceTheSqlDrawLeftOutHasNoSqlSpanAndEveryQueryMeasured(string $server): void
    {
        $parent = self::createSpanContext();

        $this->assertSame(200, $this->request($server, 'GET', '/', ['metrics', 'sql-metrics'], $parent)->getStatusCode());

        $requests = $this->waitFor($parent, $this->hasMetrics(...));
        $this->assertSame(['traces', 'metrics'], \array_column($requests, 'signal'));
        $this->assertSame([], \array_values(\array_filter(self::spans($requests), static fn (array $span): bool => \array_key_exists('db.system.name', self::attributes($span)))), 'no SQL span');
        $this->assertSame(0, self::attributes(self::root(self::spans($requests), $parent))['wp.db.dropped_spans_count'] ?? 0, 'none refused either');
        $points = $this->getDataPoints($requests, self::SQL_DURATION);
        $this->assertNotSame([], $points);
        $this->assertSame((int) ($this->getDataPoints($requests, 'wp.db.queries')[0]['asInt'] ?? 0), \array_sum(\array_column($points, 'count')));
    }

    /** The SQL spans without the switch: no SQL histogram leaves beside them. */
    #[Test]
    #[DataProvider('servers')]
    public function theSqlSpansWithoutTheSwitchSendNoSqlHistogram(string $server): void
    {
        $parent = self::createSpanContext();

        $this->assertSame(200, $this->request($server, 'GET', '/', ['metrics', 'sql'], $parent)->getStatusCode());

        $requests = $this->waitFor($parent, $this->hasMetrics(...));
        $this->assertNotSame([], \array_filter(self::spans($requests), static fn (array $span): bool => \array_key_exists('db.system.name', self::attributes($span))), 'the SQL spans');
        $names = \array_column(self::metrics($requests), 'name');
        $this->assertContains('wp.db.queries', $names);
        $this->assertNotContains(self::SQL_DURATION, $names);
    }

    /** Metrics alone: no SQL histogram, and SAVEQUERIES left as the site left it, undefined. */
    #[Test]
    #[DataProvider('servers')]
    public function metricsAloneMeasureNoQueryAndLeaveSavequeriesUndefined(string $server): void
    {
        $parent = self::createSpanContext(sampled: false);

        $response = $this->request($server, 'GET', '/', ['metrics'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['undefined'], $response->getHeader('X-Wpobs-Savequeries'));
        $names = \array_column(self::metrics($this->waitFor($parent, $this->hasMetrics(...))), 'name');
        $this->assertContains('wp.db.queries', $names);
        $this->assertNotContains(self::SQL_DURATION, $names);
    }

    /**
     * A query on a table that does not exist: one point of count 1 carrying MySQL's error number under both of its names,
     * as strings, after the statement's attributes; its SQL span carries the same two.
     */
    #[Test]
    #[DataProvider('servers')]
    public function aFailedQueryCarriesItsErrorNumberOnItsPointAndItsSpan(string $server): void
    {
        $parent = self::createSpanContext();

        $this->assertSame(200, $this->request($server, 'GET', '/', ['metrics', 'sql-metrics', 'sql-error', 'sql'], $parent)->getStatusCode());

        $requests = $this->waitFor($parent, $this->hasMetrics(...));
        $failed = \array_values(\array_filter($this->getDataPoints($requests, self::SQL_DURATION), static fn (array $point): bool => \array_key_exists('error.type', self::attributes($point))));
        $this->assertCount(1, $failed, 'one failed series');
        $this->assertSame(self::FAILED_QUERY, self::attributes($failed[0]));
        $this->assertSame('1', $failed[0]['count'] ?? null);
        $spans = \array_values(\array_filter(self::spans($requests), static fn (array $span): bool => \array_key_exists('db.system.name', self::attributes($span)) && \array_key_exists('error.type', self::attributes($span))));
        $this->assertCount(1, $spans, 'one failed SQL span');
        $span = self::attributes($spans[0]);
        $this->assertSame(['1146', '1146'], [$span['db.response.status_code'] ?? null, $span['error.type'] ?? null]);
    }

    /**
     * SAVEQUERIES defined as false above the boot call, as a site's define() before it: WordPress logs no query, so no
     * SQL histogram leaves, the request's own metrics do, and the package says so once, at the boot.
     */
    #[Test]
    #[DataProvider('servers')]
    public function aSavequeriesDefinedFalseBeforeTheBootStopsTheSqlMetricWithOneLine(string $server): void
    {
        $parent = self::createSpanContext(sampled: false);
        $uri = $this->createUri();

        $response = $this->request($server, 'GET', $uri, ['metrics', 'sql-metrics', 'no-savequeries'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['false'], $response->getHeader('X-Wpobs-Savequeries'));
        $names = \array_column(self::metrics($this->waitFor($parent, $this->hasMetrics(...))), 'name');
        $this->assertContains(self::DURATION, $names, "the request's own metrics");
        $this->assertNotContains(self::SQL_DURATION, $names);
        $this->assertLoggerLines($server, $uri, [
            ['warning', 'Bootstrap::withSqlQueriesMetrics() is ignored: SAVEQUERIES is defined as false, so WordPress logs no query and db.client.operation.duration is not sent.'],
        ]);
    }

    /**
     * The switch without metrics asked for: nothing is built, SAVEQUERIES stays undefined, no metrics request leaves,
     * and nothing is logged (the check after the class reads the logger files). Where the response's end is PHP's, so
     * that the missing request is final.
     *
     * @param list<string> $flags
     */
    #[Test]
    #[DataProvider('serversWithoutFinish')]
    public function theSwitchWithoutMetricsDoesNothingAndSaysNothing(string $server, array $flags): void
    {
        $parent = self::createSpanContext(sampled: false);
        $empty = \count($this->getRequestsWithoutTraceId());
        $uri = $this->createUri();

        $response = $this->request($server, 'GET', $uri, ['sql-metrics', ...$flags], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['undefined'], $response->getHeader('X-Wpobs-Savequeries'));
        $this->assertSame([], $this->receiver->getRequests($parent->traceId->toString()));
        // Without the metrics flag a metrics request would carry no trace id at all.
        $this->assertCount($empty, $this->getRequestsWithoutTraceId(), 'no metrics request');
    }

    /**
     * Every kind of request measures its queries: exactly wp.db.queries of the same body. wp-cron.php alone is read as
     * "at least": wp.db.queries counts the queries run until the end of the shutdown action, the histogram also takes
     * those run after it, and on a stack older than an hour that request runs core's update checks.
     *
     * @param array<string, string> $headers
     */
    #[Test]
    #[DataProvider('requests')]
    public function everyKindOfRequestMeasuresTheQueriesItCounts(string $server, string $method, string $uri, array $headers, ?string $body, int $status): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, $method, $uri, ['metrics', 'sql-metrics'], $parent, $headers, $body);

        $this->assertSame($status, $response->getStatusCode());
        $requests = $this->waitFor($parent, $this->hasMetrics(...));
        $queries = (int) ($this->getDataPoints($requests, 'wp.db.queries')[0]['asInt'] ?? 0);
        $this->assertGreaterThan(0, $queries, 'the request ran queries');
        $count = (int) \array_sum(\array_column($this->getDataPoints($requests, self::SQL_DURATION), 'count'));
        if (\str_contains($uri, 'wp-cron.php')) {
            $this->assertGreaterThanOrEqual($queries, $count);

            return;
        }
        $this->assertSame($queries, $count, 'a query measured twice would show here');
    }

    /** 503 on every attempt where no visitor waits (PHP-FPM finishes the request first): four attempts, one line. */
    #[Test]
    public function aFailingMetricsEndpointIsRetriedWhereNoVisitorWaits(): void
    {
        $parent = self::createSpanContext();
        $this->receiver->setDefaultResponse($parent->traceId->toString(), 'metrics', new Response(503));
        $uri = $this->createUri();

        $response = $this->request('nginx', 'GET', $uri, ['metrics'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringEndsWith("</html>\n", (string) $response->getBody(), 'the whole page');
        $this->assertLoggerLines('nginx', $uri, [
            ['error', '%d data point(s) lost: OTLP export to ' . self::METRICS_ENDPOINT . ' returned HTTP 503. 4 attempts in %d ms, no retry left.'],
        ]);
        $requests = $this->receiver->getRequests($parent->traceId->toString());
        $this->assertSame([['traces', 200], ['metrics', 503], ['metrics', 503], ['metrics', 503], ['metrics', 503]], \array_map(static fn (array $request): array => [$request['signal'], $request['status']], $requests));
    }

    /**
     * The same endpoint where the visitor waits for the export: one attempt and one line, the page whole, the traces sent.
     *
     * @param list<string> $flags
     */
    #[Test]
    #[DataProvider('serversWithoutFinish')]
    public function aFailingMetricsEndpointCostsOneAttemptWhereTheVisitorWaits(string $server, array $flags): void
    {
        $parent = self::createSpanContext();
        $this->receiver->setDefaultResponse($parent->traceId->toString(), 'metrics', new Response(503));
        $uri = $this->createUri();

        $response = $this->request($server, 'GET', $uri, ['metrics', ...$flags], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringEndsWith("</html>\n", (string) $response->getBody(), 'the whole page');
        $requests = $this->receiver->getRequests($parent->traceId->toString());
        $this->assertSame([['traces', 200], ['metrics', 503]], \array_map(static fn (array $request): array => [$request['signal'], $request['status']], $requests));
        $this->assertLoggerLines($server, $uri, [
            ['error', '%d data point(s) lost: OTLP export to ' . self::METRICS_ENDPOINT . ' returned HTTP 503. 1 attempt in %d ms, no retry left.'],
        ]);
    }

    /** A 2xx that rejects part of the points: nothing is sent again, one line with the count and the message. */
    #[Test]
    #[DataProvider('servers')]
    public function aPartialSuccessIsReportedOnce(string $server): void
    {
        $parent = self::createSpanContext();
        $this->receiver->addResponse($parent->traceId->toString(), 'metrics', new Response(200, ['Content-Type' => 'application/json'], '{"partialSuccess":{"rejectedDataPoints":"1","errorMessage":"point too old"}}'));
        $uri = $this->createUri();

        $this->assertSame(200, $this->request($server, 'GET', $uri, ['metrics'], $parent)->getStatusCode());

        $this->assertLoggerLines($server, $uri, [
            ['error', '1 of %d data point(s) rejected by the receiver: "point too old"'],
        ]);
        $this->assertSame([200], \array_column(self::filter($this->receiver->getRequests($parent->traceId->toString()), 'metrics'), 'status'), 'one attempt');
    }

    /** gzip reaches the metrics request: it says so, decodes to the same metrics, and fewer bytes travel than its twin's. */
    #[Test]
    #[DataProvider('servers')]
    public function aCompressedMetricsRequestIsSmallerAndDecodesToTheSameMetrics(string $server): void
    {
        $parent = self::createSpanContext(sampled: false);
        $twinParent = self::createSpanContext(sampled: false);

        $this->assertSame(200, $this->request($server, 'GET', '/', ['metrics', 'gzip'], $parent)->getStatusCode());
        $this->assertSame(200, $this->request($server, 'GET', '/', ['metrics'], $twinParent)->getStatusCode());

        $compressed = self::filter($this->waitFor($parent, $this->hasMetrics(...)), 'metrics');
        $plain = self::filter($this->waitFor($twinParent, $this->hasMetrics(...)), 'metrics');
        $this->assertCount(1, $compressed);
        $this->assertCount(1, $plain);
        $this->assertSame('gzip', $compressed[0]['headers']['content-encoding'] ?? null);
        $this->assertArrayNotHasKey('content-encoding', $plain[0]['headers']);
        $this->assertSame(\array_column(self::metrics($plain), 'name'), \array_column(self::metrics($compressed), 'name'), 'decoded to the same metrics');
        $this->assertLessThan($plain[0]['size'], $compressed[0]['size'], 'fewer bytes than its twin');
    }

    /**
     * A timeout of 1 ms spent by the logs request, held past it: neither the spans nor the metrics are attempted, one
     * line each. Where the response's end is PHP's, so that the missing requests are final once the response is complete.
     *
     * @param list<string> $flags
     */
    #[Test]
    #[DataProvider('serversWithoutFinish')]
    public function theBudgetSpentBeforeTheMetricsTurnCostsThemNoAttempt(string $server, array $flags): void
    {
        $parent = self::createSpanContext();
        $traceId = $parent->traceId->toString();
        $empty = \count($this->getRequestsWithoutTraceId());
        $this->receiver->hold($traceId);
        $uri = $this->createUri();

        $promise = $this->requestAsync($server, 'GET', $uri, ['metrics', 'timeout', 'warning', ...$flags], $parent);

        $this->waitFor($parent, static fn (array $requests): bool => self::filter($requests, 'logs') !== []);
        $this->assertSame(Promise::PENDING, $promise->getState(), 'the response waits for the export');
        $this->receiver->release($traceId);

        $this->assertSame(200, $promise->wait()->getStatusCode());
        $this->assertSame([['logs', 200]], \array_map(static fn (array $request): array => [$request['signal'], $request['status']], $this->receiver->getRequests($traceId)), 'the logs request alone');
        $this->assertCount($empty, $this->getRequestsWithoutTraceId());
        $this->assertLoggerLines($server, $uri, [
            ['error', '%d span(s) lost: OTLP export to ' . self::TRACES_ENDPOINT . ' failed: the export timeout was spent. 0 attempts in %d ms.'],
            ['error', '%d data point(s) lost: OTLP export to ' . self::METRICS_ENDPOINT . ' failed: the export timeout was spent. 0 attempts in %d ms.'],
        ]);
    }

    /**
     * By default the three requests of one request carry one service.instance.id, a UUID of version 5; turned off,
     * none.
     */
    #[Test]
    #[DataProvider('servers')]
    public function theIdentityIsOnTheThreeRequestsOfARequest(string $server): void
    {
        $parent = self::createSpanContext();
        $without = self::createSpanContext();

        $this->assertSame(200, $this->request($server, 'GET', '/', ['metrics', 'warning'], $parent)->getStatusCode());
        $this->assertSame(200, $this->request($server, 'GET', '/', ['metrics', 'no-instance', 'warning'], $without)->getStatusCode());

        $requests = $this->waitFor($parent, $this->hasMetrics(...));
        $identities = [];
        foreach (['logs', 'traces', 'metrics'] as $signal) {
            $resources = self::resources($requests, $signal);
            $this->assertCount(1, $resources, $signal);
            $identities[] = $resources[0]['service.instance.id'] ?? null;
        }
        $this->assertCount(1, \array_unique($identities), 'one identity: ' . \json_encode($identities));
        $this->assertMatchesRegularExpression(self::UUID_V5, (string) $identities[0]);
        foreach (self::resources($this->waitFor($without, $this->hasMetrics(...)), 'metrics') as $resource) {
            $this->assertArrayNotHasKey('service.instance.id', $resource, 'withServiceInstance(false)');
        }
    }

    /**
     * Two processes by cause: a first request whose export is held keeps its process, so a second one sent meanwhile is
     * served by another, with another identity.
     */
    #[Test]
    #[DataProvider('servers')]
    public function twoProcessesHaveTwoIdentities(string $server): void
    {
        $held = self::createSpanContext(sampled: false);
        $other = self::createSpanContext(sampled: false);
        $this->receiver->hold($held->traceId->toString());

        $promise = $this->requestAsync($server, 'GET', '/', ['metrics'], $held);
        $this->waitFor($held, static fn (array $requests): bool => self::filter($requests, 'metrics') !== []);
        $response = $this->request($server, 'GET', '/', ['metrics'], $other);
        $this->receiver->release($held->traceId->toString());
        $heldResponse = $promise->wait();

        $this->assertNotSame($heldResponse->getHeaderLine('X-Wpobs-Pid'), $response->getHeaderLine('X-Wpobs-Pid'), 'another process');
        $heldIdentity = $this->getIdentity($this->waitFor($held, $this->hasMetrics(...)));
        $identity = $this->getIdentity($this->waitFor($other, $this->hasMetrics(...)));
        $this->assertNotSame($heldIdentity, $identity);
    }

    /**
     * The same process twice: requests one after the other until a process id comes back, which the pool's size bounds.
     * Both of its requests carry the same identity.
     */
    #[Test]
    #[DataProvider('servers')]
    public function oneProcessKeepsItsIdentity(string $server): void
    {
        $byProcess = [];
        for ($sent = 0; $sent < self::PROCESS_BOUNDS[$server]; ++$sent) {
            $parent = self::createSpanContext(sampled: false);
            $process = $this->request($server, 'GET', '/', ['metrics'], $parent)->getHeaderLine('X-Wpobs-Pid');
            $this->assertNotSame('', $process);
            $byProcess[$process][] = $parent;
            if (\count($byProcess[$process]) === 2) {
                break;
            }
        }
        $twice = \array_values(\array_filter($byProcess, static fn (array $parents): bool => \count($parents) === 2));
        $this->assertCount(1, $twice, 'a process served two requests within the bound');
        [$first, $second] = $twice[0];
        $this->assertSame($this->getIdentity($this->waitFor($first, $this->hasMetrics(...))), $this->getIdentity($this->waitFor($second, $this->hasMetrics(...))));
    }

    /**
     * Whether the package's metrics request is stored and answered.
     *
     * @param list<StoredRequest> $requests
     */
    private function hasMetrics(array $requests): bool
    {
        return \array_filter(self::filter($requests, 'metrics'), static fn (array $request): bool => $request['answered_at'] !== null) !== [];
    }

    /**
     * The data points of the package's metric named $name.
     *
     * @param list<StoredRequest> $requests
     * @return list<array<string, mixed>>
     */
    private function getDataPoints(array $requests, string $name): array
    {
        $points = [];
        foreach (self::metrics($requests) as $metric) {
            if ($metric['name'] !== $name) {
                continue;
            }
            $data = $metric['histogram'] ?? $metric['sum'] ?? [];
            foreach ((array) ($data['dataPoints'] ?? []) as $point) {
                $this->assertIsArray($point);
                $points[] = $point;
            }
        }

        return $points;
    }

    /**
     * The peak memory's one point: the root's php.memory.peak_bytes as an integer, count 1, in the bucket of that value,
     * with the root's wp.context and its name alone, as a delta histogram in bytes without a start. Returns the point.
     *
     * @param list<StoredRequest> $requests
     * @param array<string, mixed> $root
     * @return array<string, mixed>
     */
    private function assertMemoryMirrorsTheRoot(array $requests, array $root): array
    {
        $bytes = self::attributes($root)['php.memory.peak_bytes'] ?? null;
        $this->assertIsInt($bytes, 'the root carries its peak memory');
        $metric = $this->getMetric($requests, self::MEMORY);
        $this->assertSame('By', $metric['unit'] ?? null);
        $this->assertSame(1, $metric['histogram']['aggregationTemporality'] ?? null, 'delta');
        $points = $this->getDataPoints($requests, self::MEMORY);
        $this->assertCount(1, $points);
        $point = $points[0];
        $this->assertArrayNotHasKey('startTimeUnixNano', $point, 'no start time');
        $this->assertSame(SpanMetricsProcessor::MEMORY_EXPLICIT_BUCKET_BOUNDARIES, $point['explicitBounds'] ?? null);
        $this->assertSame(['1', $bytes, $bytes, $bytes], [$point['count'] ?? null, $point['sum'] ?? null, $point['min'] ?? null, $point['max'] ?? null], "the root's php.memory.peak_bytes");
        $buckets = \array_fill(0, \count(SpanMetricsProcessor::MEMORY_EXPLICIT_BUCKET_BOUNDARIES) + 1, '0');
        $index = \array_key_first(\array_filter(SpanMetricsProcessor::MEMORY_EXPLICIT_BUCKET_BOUNDARIES, static fn (int $bound): bool => $bytes <= $bound)) ?? \count(SpanMetricsProcessor::MEMORY_EXPLICIT_BUCKET_BOUNDARIES);
        $buckets[$index] = '1';
        $this->assertSame($buckets, $point['bucketCounts'] ?? null, 'one count, in the bucket of the value');
        $expected = ['wp.context' => self::attributes($root)['wp.context'] ?? null, 'wp.transaction.name' => $root['name']];
        $actual = self::attributes($point);
        \ksort($actual);
        $this->assertSame($expected, $actual, "the root's context and its name alone");

        return $point;
    }

    /**
     * The CPU time's point: the root's php.cpu.time_ms, a double on the wire, in seconds, count 1, in the bucket of that
     * value among the duration's boundaries, with the root's wp.context and its name alone, as a delta histogram in
     * seconds without a start. Nothing about how large it is; a root that used no CPU time at all would send no point.
     *
     * @param list<StoredRequest> $requests
     * @param array<string, mixed> $root
     */
    private function assertCpuTimeMirrorsTheRoot(array $requests, array $root): void
    {
        $raw = self::getRawAttributes($root)['php.cpu.time_ms'] ?? null;
        $this->assertIsArray($raw, 'the root carries its CPU time');
        $this->assertSame(['doubleValue'], \array_keys($raw), 'a double');
        // A whole number of milliseconds leaves as a JSON integer.
        $this->assertTrue(\is_float($raw['doubleValue']) || \is_int($raw['doubleValue']));
        $seconds = (float) $raw['doubleValue'] / 1e3;
        if ($seconds === 0.0) {
            $this->assertSame([], \array_filter(self::metrics($requests), static fn (array $metric): bool => $metric['name'] === self::CPU_TIME), 'no point for a zero');

            return;
        }
        $metric = $this->getMetric($requests, self::CPU_TIME);
        $this->assertSame('s', $metric['unit'] ?? null);
        $this->assertSame(1, $metric['histogram']['aggregationTemporality'] ?? null, 'delta');
        $points = $this->getDataPoints($requests, self::CPU_TIME);
        $this->assertCount(1, $points);
        $point = $points[0];
        $this->assertArrayNotHasKey('startTimeUnixNano', $point, 'no start time');
        $this->assertSame(SpanMetricsProcessor::EXPLICIT_BUCKET_BOUNDARIES, $point['explicitBounds'] ?? null);
        $this->assertSame('1', $point['count'] ?? null);
        $values = [$point['sum'] ?? null, $point['min'] ?? null, $point['max'] ?? null];
        $this->assertSame([$seconds, $seconds, $seconds], \array_map(static fn (mixed $value): mixed => \is_int($value) ? (float) $value : $value, $values), "the root's php.cpu.time_ms in seconds");
        $buckets = \array_fill(0, \count(SpanMetricsProcessor::EXPLICIT_BUCKET_BOUNDARIES) + 1, '0');
        $index = \array_key_first(\array_filter(SpanMetricsProcessor::EXPLICIT_BUCKET_BOUNDARIES, static fn (int|float $bound): bool => $seconds <= $bound)) ?? \count(SpanMetricsProcessor::EXPLICIT_BUCKET_BOUNDARIES);
        $buckets[$index] = '1';
        $this->assertSame($buckets, $point['bucketCounts'] ?? null, 'one count, in the bucket of the value');
        $expected = ['wp.context' => self::attributes($root)['wp.context'] ?? null, 'wp.transaction.name' => $root['name']];
        $actual = self::attributes($point);
        \ksort($actual);
        $this->assertSame($expected, $actual, "the root's context and its name alone");
    }

    /**
     * The package's one metric named $name.
     *
     * @param list<StoredRequest> $requests
     * @return array<string, mixed>
     */
    private function getMetric(array $requests, string $name): array
    {
        $named = \array_values(\array_filter(self::metrics($requests), static fn (array $metric): bool => $metric['name'] === $name));
        $this->assertCount(1, $named, 'one metric named ' . $name);

        return $named[0];
    }

    /**
     * The site-metrics flag's three metrics: a delta monotonic sum of 2 with its unit, description and attribute, a sum
     * of 1 through the counter action, a histogram of one value through the histogram action, each one point.
     *
     * @param list<StoredRequest> $requests
     */
    private function assertSiteMetrics(array $requests): void
    {
        $orders = $this->getMetric($requests, 'wpobs.orders');
        $this->assertSame(['{order}', 'Orders placed.'], [$orders['unit'] ?? null, $orders['description'] ?? null]);
        $this->assertSame([1, true], [$orders['sum']['aggregationTemporality'] ?? null, $orders['sum']['isMonotonic'] ?? null], 'delta, monotonic');
        $points = $this->getDataPoints($requests, 'wpobs.orders');
        $this->assertCount(1, $points);
        $this->assertSame(['2', ['payment.method' => 'card']], [$points[0]['asInt'] ?? null, self::attributes($points[0])]);
        $this->assertArrayNotHasKey('startTimeUnixNano', $points[0]);
        $this->assertArrayNotHasKey('unit', $this->getMetric($requests, 'wpobs.mails'), 'no unit given');
        $points = $this->getDataPoints($requests, 'wpobs.mails');
        $this->assertCount(1, $points);
        $this->assertSame(['1', ['list' => 'weekly']], [$points[0]['asInt'] ?? null, self::attributes($points[0])]);
        $this->assertSame('s', $this->getMetric($requests, 'wpobs.import.duration')['unit'] ?? null);
        $points = $this->getDataPoints($requests, 'wpobs.import.duration');
        $this->assertCount(1, $points);
        $this->assertSame(['1', 4.5, ['0', '1', '0'], []], [$points[0]['count'] ?? null, $points[0]['sum'] ?? null, $points[0]['bucketCounts'] ?? null, self::attributes($points[0])]);
        $this->assertEquals([1, 10], $points[0]['explicitBounds'] ?? null);
    }

    /**
     * The service.instance.id of the package's metrics request.
     *
     * @param list<StoredRequest> $requests
     */
    private function getIdentity(array $requests): string
    {
        $resources = self::resources($requests, 'metrics');
        $this->assertCount(1, $resources);
        $identity = $resources[0]['service.instance.id'] ?? null;
        $this->assertIsString($identity);
        $this->assertMatchesRegularExpression(self::UUID_V5, $identity);

        return $identity;
    }

    private function createUri(): string
    {
        return '/?wpobs-metrics=' . \bin2hex(\random_bytes(8));
    }

    /**
     * Waits for the lines the request to $uri made the package log and takes them as read: in this order, each at its
     * level and matching its format (assertStringMatchesFormat(): %d a number, %s any text) after the package's prefix.
     * Every line taken is that request's.
     *
     * @param 'nginx'|'apache'           $server
     * @param list<array{string, string}> $expected level, then the message's format without "[wp-observability] "
     */
    private function assertLoggerLines(string $server, string $uri, array $expected): void
    {
        $lines = $this->waitForLoggerLines($server, static fn (array $lines): bool => \count(\array_filter($lines, static fn (array $line): bool => $line['uri'] === $uri)) >= \count($expected));
        $this->assertSame(\array_fill(0, \count($lines), $uri), \array_column($lines, 'uri'), 'only the lines of this request: ' . \json_encode($lines));
        $this->assertCount(\count($expected), $lines, \json_encode($lines) ?: '');
        foreach ($expected as $index => [$level, $format]) {
            $this->assertSame($level, $lines[$index]['level'], $lines[$index]['message']);
            $this->assertStringMatchesFormat('[wp-observability] ' . $format, $lines[$index]['message']);
        }
    }
}
