<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Http;

use n5s\WpObservability\Tests\Support\Receiver;
use n5s\WpObservability\Trace\SpanContext;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\TraceId;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The OpenTelemetry Collector as docs/collector.md configures it, run by the suite's collector service (the contrib
 * distribution, its queue on disk; tests/fixtures/http/collector.yaml lists the four differences): the Collector accepts
 * the page's blocks, absorbs a backend outage, keeps its queue through a restart, accepts a compressed export, and adds
 * the requests' delta points up into cumulative series, exactly with the default identity, one per PHP process, and the
 * outgoing calls' points and the SQL queries' too. The
 * package exports to it at once and logs nothing; the fake receiver stands for the backend, and what the Collector
 * forwards is stored with the source "collector". The Collector delivers at least once: around a restart, a forward
 * may come twice.
 *
 * @phpstan-import-type StoredRequest from Receiver
 */
final class CollectorTest extends WebTestCase
{
    /** Where compose.yaml mounts tests/fixtures/docs/collector.yaml, the copy of the page's block. */
    private const string PAGE_CONFIGURATION = '/etc/otelcol/docs.yaml';

    /** Where compose.yaml mounts tests/fixtures/docs/collector-restamp.yaml, the copy of the page's re-stamp block. */
    private const string PAGE_RESTAMP = '/etc/otelcol/docs-restamp.yaml';

    /** Through the Collector, an export waits for its forwarding too, retries included. */
    private const float COLLECTOR_TIMEOUT_SECONDS = 15.0;

    /** The requests of the burst, all sent at once: more than PHP-FPM's eight workers, so some wait for one. */
    private const int BURST_SIZE = 40;

    #[Test]
    public function thePinnedCollectorAcceptsThePagesConfiguration(): void
    {
        [$exitCode, $output, $errors] = self::getCompose()->exec('collector', ['/otelcol-contrib', 'validate', '--config=' . self::PAGE_CONFIGURATION]);

        $this->assertSame(0, $exitCode, \trim($output . "\n" . $errors));
    }

    /**
     * The page's re-stamp block added to its configuration, as the page asks: the Collector merges the second file into
     * the first, its pipeline's list of processors replacing the first one's.
     */
    #[Test]
    public function thePinnedCollectorAcceptsThePagesConfigurationWithTheRestamp(): void
    {
        [$exitCode, $output, $errors] = self::getCompose()->exec('collector', ['/otelcol-contrib', 'validate', '--config=' . self::PAGE_CONFIGURATION, '--config=' . self::PAGE_RESTAMP]);

        $this->assertSame(0, $exitCode, \trim($output . "\n" . $errors));
    }

    /** The backend refuses twice: the Collector retries, the third forward is accepted, and the request never knew. */
    #[Test]
    public function aBackendOutageIsAbsorbed(): void
    {
        $parent = self::createSpanContext();
        $traceId = $parent->traceId->toString();
        $this->receiver->addResponse($traceId, 'traces', new Response(503));
        $this->receiver->addResponse($traceId, 'traces', new Response(503));

        $response = $this->request('nginx', 'GET', '/', ['collector'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $requests = $this->waitFor($parent, static fn (array $requests): bool => self::isForwarded($requests), self::COLLECTOR_TIMEOUT_SECONDS);
        $forwarded = self::filter($requests, 'traces', 'collector');
        $this->assertSame([503, 503, 200], \array_column($forwarded, 'status'), 'two refusals, then the forward');
        $this->assertSame([], self::filter($requests), 'the package exported to the Collector only');
        $this->assertSame('GET frontpage', self::root(self::spans([$forwarded[2]], 'collector'), $parent)['name'] ?? null);
    }

    /**
     * The backend refuses the trace until the Collector has been restarted: what the Collector held in its queue on disk
     * is forwarded by the new process.
     */
    #[Test]
    public function theQueueSurvivesARestart(): void
    {
        $parent = self::createSpanContext();
        $traceId = $parent->traceId->toString();
        $this->receiver->setDefaultResponse($traceId, 'traces', new Response(503));

        $response = $this->request('nginx', 'GET', '/', ['collector'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $this->waitFor($parent, static fn (array $requests): bool => \in_array(503, \array_column(self::filter($requests, 'traces', 'collector'), 'status'), true), self::COLLECTOR_TIMEOUT_SECONDS);

        self::restart('collector');
        $this->receiver->reset($traceId);

        $requests = $this->waitFor($parent, static fn (array $requests): bool => self::isForwarded($requests), self::COLLECTOR_TIMEOUT_SECONDS);
        $forwarded = self::filter($requests, 'traces', 'collector');
        $this->assertSame(200, $forwarded[\count($forwarded) - 1]['status']);
        $this->assertSame([], self::filter($requests), 'the package exported to the Collector only');
        $this->assertSame('GET frontpage', self::root(self::spans([$forwarded[\count($forwarded) - 1]], 'collector'), $parent)['name'] ?? null, 'the trace, after the restart');
    }

    /** OTEL_EXPORTER_OTLP_COMPRESSION=gzip towards the Collector: it decodes both signals and forwards them. */
    #[Test]
    public function aCompressedExportIsAccepted(): void
    {
        $parent = self::createSpanContext();

        $response = $this->request('nginx', 'GET', '/', ['collector', 'gzip', 'warning'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $requests = $this->waitFor($parent, static fn (array $requests): bool => self::isAnswered($requests, 'collector'), self::COLLECTOR_TIMEOUT_SECONDS);
        $this->assertSame([], self::filter($requests), 'the package exported to the Collector only');
        $this->assertSame('GET frontpage', self::root(self::spans($requests, 'collector'), $parent)['name'] ?? null);
        $records = self::records($requests, 'collector');
        $this->assertCount(1, $records);
        $this->assertSame(['stringValue' => 'Warning: wpobs-flags warning'], $records[0]['body'] ?? null);
    }

    /**
     * Three requests of one series sent one after the other, each once the previous one's forward is stored: the
     * Collector adds their delta points into one cumulative histogram of count 3, without a start, as no point had one.
     * The identity off, so that the three are one series whichever process serves each; one writer at a time.
     */
    #[Test]
    #[DataProvider('servers')]
    public function threeRequestsInTurnEndAsOneCumulativeHistogram(string $server): void
    {
        $traceId = self::createSpanContext()->traceId;
        $parent = new SpanContext($traceId, SpanId::generate(), false);

        foreach ([1, 2, 3] as $count) {
            $request = new SpanContext($traceId, SpanId::generate(), false);
            $this->assertSame(200, $this->request($server, 'GET', '/', ['collector', 'metrics', 'no-instance'], $request)->getStatusCode());
            $requests = $this->waitFor($parent, static fn (array $requests): bool => (self::getCounts($requests, $traceId)[''] ?? 0) === $count, self::COLLECTOR_TIMEOUT_SECONDS);
        }

        $this->assertSame([], self::filter($requests), 'the package exported to the Collector only');
        $largest = null;
        foreach (self::metrics($requests, 'collector') as $metric) {
            if ($metric['name'] === 'http.server.request.duration') {
                $this->assertSame(2, $metric['histogram']['aggregationTemporality'] ?? null, 'cumulative');
                foreach ((array) ($metric['histogram']['dataPoints'] ?? []) as $point) {
                    $this->assertIsArray($point);
                    $this->assertArrayNotHasKey('startTimeUnixNano', $point);
                    $largest = (int) ($point['count'] ?? 0) > (int) ($largest['count'] ?? 0) ? $point : $largest;
                }
            }
        }
        $this->assertSame('3', $largest['count'] ?? null);
    }

    /**
     * A burst of parallel requests of one series, the identity on by default with metrics: one cumulative series per PHP
     * process that served it, as many as the processes the responses name, whose counts add up to exactly the number
     * sent. Without the identity no total holds under concurrency, so none is asserted.
     */
    #[Test]
    #[DataProvider('servers')]
    public function aBurstWithTheIdentityAddsUpExactlyPerProcess(string $server): void
    {
        $traceId = self::createSpanContext()->traceId;
        $parent = new SpanContext($traceId, SpanId::generate(), false);

        $promises = [];
        for ($sent = 0; $sent < self::BURST_SIZE; ++$sent) {
            $promises[] = $this->requestAsync($server, 'GET', '/', ['collector', 'metrics'], new SpanContext($traceId, SpanId::generate(), false));
        }
        $processes = [];
        foreach ($promises as $promise) {
            $response = $promise->wait();
            $this->assertSame(200, $response->getStatusCode());
            $processes[$response->getHeaderLine('X-Wpobs-Pid')] = true;
        }

        $requests = $this->waitFor($parent, static fn (array $requests): bool => \array_sum(self::getCounts($requests, $traceId)) === self::BURST_SIZE, self::COLLECTOR_TIMEOUT_SECONDS);
        $counts = self::getCounts($requests, $traceId);
        $this->assertGreaterThan(1, \count($processes), 'several processes served the burst');
        $this->assertCount(\count($processes), $counts, 'one series per process: ' . \json_encode($counts));
        $this->assertArrayNotHasKey('', $counts, 'every series has its identity');
        $this->assertSame(self::BURST_SIZE, \array_sum($counts));
    }

    /**
     * Three requests of one series, each making the http flag's call, sent one after the other as above: the Collector
     * adds the calls' delta points into one cumulative http.client.request.duration of count 3, without a start.
     */
    #[Test]
    #[DataProvider('servers')]
    public function threeCallsInTurnEndAsOneCumulativeClientHistogram(string $server): void
    {
        $traceId = self::createSpanContext()->traceId;
        $parent = new SpanContext($traceId, SpanId::generate(), false);

        foreach ([1, 2, 3] as $count) {
            $request = new SpanContext($traceId, SpanId::generate(), false);
            $this->assertSame(200, $this->request($server, 'GET', '/', ['collector', 'metrics', 'no-instance', 'http'], $request)->getStatusCode());
            $requests = $this->waitFor($parent, static fn (array $requests): bool => (self::getCounts($requests, $traceId, 'http.client.request.duration')[''] ?? 0) === $count, self::COLLECTOR_TIMEOUT_SECONDS);
        }

        $this->assertSame([], self::filter($requests), 'the package exported to the Collector only');
        // Only the resources of the test's trace id, as getCounts() reads them.
        $metrics = [];
        foreach (self::filter($requests, 'metrics', 'collector') as $forward) {
            foreach (self::getResources($forward, $traceId) as [, $resource]) {
                $metrics = [...$metrics, ...self::metrics([['body' => ['resourceMetrics' => [$resource]]] + $forward], 'collector')];
            }
        }
        $largest = null;
        foreach ($metrics as $metric) {
            if ($metric['name'] === 'http.client.request.duration') {
                $this->assertSame([2, 's'], [$metric['histogram']['aggregationTemporality'] ?? null, $metric['unit'] ?? null], 'cumulative, in seconds');
                foreach ((array) ($metric['histogram']['dataPoints'] ?? []) as $point) {
                    $this->assertIsArray($point);
                    $this->assertArrayNotHasKey('startTimeUnixNano', $point);
                    $largest = (int) ($point['count'] ?? 0) > (int) ($largest['count'] ?? 0) ? $point : $largest;
                }
            }
        }
        $this->assertSame('3', $largest['count'] ?? null);
        $this->assertSame(['http.request.method' => 'GET', 'server.address' => 'receiver', 'server.port' => 4318, 'http.response.status_code' => 200], self::attributes((array) $largest), 'one series: the three calls alike');
    }

    /**
     * Three requests of one series with the SQL metric, sent one after the other as above: the Collector adds each
     * statement shape's delta points into a cumulative series, and the largest counts of the SQL series, added up,
     * equal the largest cumulative wp.db.queries of each of its series, added up (one series a request name). Two
     * converted metrics against each other: the case does not need the three pages to run the same queries.
     */
    #[Test]
    #[DataProvider('servers')]
    public function threeRequestsInTurnEndAsSqlSeriesThatAddUpToTheQueries(string $server): void
    {
        $traceId = self::createSpanContext()->traceId;
        $parent = new SpanContext($traceId, SpanId::generate(), false);

        foreach ([1, 2, 3] as $count) {
            $request = new SpanContext($traceId, SpanId::generate(), false);
            $this->assertSame(200, $this->request($server, 'GET', '/', ['collector', 'metrics', 'no-instance', 'sql-metrics'], $request)->getStatusCode());
            $requests = $this->waitFor($parent, static fn (array $requests): bool => (self::getCounts($requests, $traceId)[''] ?? 0) === $count, self::COLLECTOR_TIMEOUT_SECONDS);
        }

        $this->assertSame([], self::filter($requests), 'the package exported to the Collector only');
        // Only the resources of the test's trace id, as getCounts() reads them.
        $metrics = [];
        foreach (self::filter($requests, 'metrics', 'collector') as $forward) {
            foreach (self::getResources($forward, $traceId) as [, $resource]) {
                $metrics = [...$metrics, ...self::metrics([['body' => ['resourceMetrics' => [$resource]]] + $forward], 'collector')];
            }
        }
        $largest = [];
        $queries = [];
        foreach ($metrics as $metric) {
            if ($metric['name'] === 'db.client.operation.duration') {
                $this->assertSame([2, 's'], [$metric['histogram']['aggregationTemporality'] ?? null, $metric['unit'] ?? null], 'cumulative, in seconds');
                foreach ((array) ($metric['histogram']['dataPoints'] ?? []) as $point) {
                    $this->assertIsArray($point);
                    $series = (string) \json_encode(self::attributes($point));
                    $largest[$series] = \max($largest[$series] ?? 0, (int) ($point['count'] ?? 0));
                }
            }
            if ($metric['name'] === 'wp.db.queries') {
                $this->assertSame(2, $metric['sum']['aggregationTemporality'] ?? null, 'cumulative');
                foreach ((array) ($metric['sum']['dataPoints'] ?? []) as $point) {
                    $this->assertIsArray($point);
                    $series = (string) \json_encode(self::attributes($point));
                    $queries[$series] = \max($queries[$series] ?? 0, (int) ($point['asInt'] ?? 0));
                }
            }
        }
        $this->assertGreaterThan(0, \array_sum($queries), 'the three pages ran queries');
        $this->assertSame(\array_sum($queries), \array_sum($largest), 'every query of the three requests, in its series: ' . \json_encode($largest));
    }

    /**
     * The largest count of each forwarded cumulative series of the histogram $name, by service.instance.id ('' for
     * none): the Collector forwards a running total several times and not always in order. Only the resources of the
     * test's trace id: a forward may carry the series of another test answered by the same PHP process.
     *
     * @param list<StoredRequest> $requests
     * @return array<string, int>
     */
    private static function getCounts(array $requests, TraceId $traceId, string $name = 'http.server.request.duration'): array
    {
        $counts = [];
        foreach (self::filter($requests, 'metrics', 'collector') as $request) {
            foreach (self::getResources($request, $traceId) as [$identity, $resource]) {
                foreach (self::metrics([['body' => ['resourceMetrics' => [$resource]]] + $request], 'collector') as $metric) {
                    if ($metric['name'] !== $name) {
                        continue;
                    }
                    foreach ((array) ($metric['histogram']['dataPoints'] ?? []) as $point) {
                        self::assertIsArray($point);
                        $counts[$identity] = \max($counts[$identity] ?? 0, (int) ($point['count'] ?? 0));
                    }
                }
            }
        }

        return $counts;
    }

    /**
     * The resources of one forwarded request that carry the trace id, each with its service.instance.id ('' for none).
     *
     * @param StoredRequest $request
     * @return list<array{string, array<mixed>}>
     */
    private static function getResources(array $request, TraceId $traceId): array
    {
        self::assertIsArray($request['body']);
        $resources = [];
        foreach ((array) ($request['body']['resourceMetrics'] ?? []) as $resource) {
            self::assertIsArray($resource);
            $attributes = self::attributes((array) ($resource['resource'] ?? []));
            if (($attributes['wpobs.trace_id'] ?? null) === $traceId->toString()) {
                $resources[] = [(string) ($attributes['service.instance.id'] ?? ''), $resource];
            }
        }

        return $resources;
    }

    /**
     * Whether the Collector forwarded the trace and the receiver accepted it.
     *
     * @param list<StoredRequest> $requests
     */
    private static function isForwarded(array $requests): bool
    {
        return \in_array(200, \array_column(self::filter($requests, 'traces', 'collector'), 'status'), true);
    }
}
