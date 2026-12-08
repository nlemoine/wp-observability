<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use Mantle\Testing\Concerns\Reset_Server;
use Mantle\Testing\Test_Response;
use Mantle\Testkit\TestCase;
use n5s\WpObservability\Clock\SystemClock;
use n5s\WpObservability\Collector\CoreCollector;
use n5s\WpObservability\Collector\OverviewCollector;
use n5s\WpObservability\Collector\RestCollector;
use n5s\WpObservability\Collector\TemplateRequestCollector;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Metrics\Data\Histogram as HistogramData;
use n5s\WpObservability\Metrics\Data\HistogramDataPoint;
use n5s\WpObservability\Metrics\Data\Metric;
use n5s\WpObservability\Metrics\Data\Sum;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\Metrics\SpanMetricsProcessor;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingHookRegistry;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Tests\Support\TestBoundary;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\Test;

/**
 * The processor on a per-test tracer with the collectors that name and count a real request, as Bootstrap wires them:
 * the root the tracer ends and the point the meter collects, side by side.
 */
final class SpanMetricsProcessorTest extends TestCase
{
    // A Mantle request leaves its REQUEST_URI in $_SERVER: a later boot would read the last request.
    use Reset_Server;

    private Tracer $tracer;

    private RecordingProcessor $processor;

    private Meter $meter;

    private TemplateRequestCollector $template;

    private RestCollector $rest;

    /** Fires shutdown for OverviewCollector alone: the real action would flush PHPUnit's output buffers. */
    private RecordingHooks $shutdown;

    /** What the phase collector reads as REST_REQUEST, which rest_api_loaded() defines and Mantle never does. */
    private bool $restRequest = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->set_permalink_structure('/%postname%/');
        // A fresh server per test fires rest_api_init again, whatever the test order.
        unset($GLOBALS['wp_rest_server']);

        $clock = new SystemClock();
        $marks = new Marks();
        $this->processor = new RecordingProcessor();
        $this->meter = new Meter($clock);
        $this->tracer = new Tracer($clock, TraceId::generate(), false);
        $root = $this->tracer->startSpan('GET', SpanKind::Server, null, Attributes::create([
            'url.path' => '/',
            'url.scheme' => 'http',
            RequestContext::ATTRIBUTE => RequestContext::Front->value,
            'http.request.method' => 'GET',
            'server.address' => 'example.org',
        ]));
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->addSpanProcessor(new SpanMetricsProcessor($this->meter, $root->getSpanId()));
        $hooks = new WpHookKitHooks(new Rescue(rethrow: true));
        $core = new CoreCollector($marks, $hooks, $clock, new RecordingHookRegistry());
        $this->template = new TemplateRequestCollector($hooks);
        $this->rest = new RestCollector($marks, $hooks);
        TestBoundary::collector(
            [...$core->boundaries(), ...$this->template->boundaries(), ...$this->rest->boundaries()],
            $marks,
            $clock,
            $hooks,
            fn (string $name): bool => $name === 'REST_REQUEST' ? $this->restRequest : \defined($name),
        )->register($this->tracer);
        $this->rest->register($this->tracer);
        $this->template->register($this->tracer);
        $core->register($this->tracer);
        $this->shutdown = new RecordingHooks();
        // The real getrusage(), read here as Bootstrap reads it at the boot.
        (new OverviewCollector($this->shutdown, new SpansLimit(), \getrusage(...), \getrusage()))->register($this->tracer);
        \do_action(TestBoundary::HOOK); // the end of wp_loaded: the neutral stretch opens
    }

    /**
     * What the final step does before the processors see the root: the status PHP will send, the namers, the end. The
     * ended root comes back as its processors received it.
     */
    private function finish(Test_Response $response): SpanData
    {
        $this->tracer->getRootSpan()->setAttribute('http.response.status_code', $response->get_status_code());
        $this->template->nameTransaction();
        $this->rest->nameTransaction();
        $this->tracer->end();
        $root = null;
        foreach ($this->processor->spans as $span) {
            if ($span->spanId->equals($this->tracer->getRootSpan()->getSpanId())) {
                $root = $span;
            }
        }
        $this->assertInstanceOf(SpanData::class, $root);

        return $root;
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

    private function assertPointMirrorsTheRoot(SpanData $root, HistogramDataPoint $point): void
    {
        $attributes = $root->attributes;
        $expected = [];
        foreach (['http.request.method', 'url.scheme', 'http.response.status_code', 'http.route'] as $key) {
            if ($attributes->has($key)) {
                $expected[$key] = $attributes->get($key);
            }
        }
        $expected[RequestContext::ATTRIBUTE] = $attributes->get(RequestContext::ATTRIBUTE);
        $expected['wp.transaction.name'] = $root->name;

        $this->assertSame($expected, $point->attributes->toArray());
        $this->assertSame(1, $point->count);
        $this->assertSame([($root->endEpochNanos - $root->startEpochNanos) / 1e9], [$point->sum]);
    }

    private function durationPoint(): HistogramDataPoint
    {
        $data = $this->collect()['http.server.request.duration']->data;
        $this->assertInstanceOf(HistogramData::class, $data);
        $this->assertCount(1, $data->dataPoints);

        return $data->dataPoints[0];
    }

    #[Test]
    public function aFrontRequestsPointMirrorsItsRoot(): void
    {
        self::factory()->post->create_and_get(['post_name' => 'hello-world']);

        $root = $this->finish($this->get('/hello-world/')->assertOk());

        $this->assertSame('GET single.post', $root->name);
        $this->assertSame('/{name}', $root->attributes->get('http.route'));
        $this->assertPointMirrorsTheRoot($root, $point = $this->durationPoint());
        $this->assertSame('front', $point->attributes->get(RequestContext::ATTRIBUTE));
        $this->assertNull($point->attributes->get('url.path'));
        $this->assertNull($point->attributes->get('server.address'));
    }

    #[Test]
    public function aRestRequestsPointMirrorsItsRoot(): void
    {
        $post = self::factory()->post->create();
        $this->restRequest = true;

        $root = $this->finish($this->get('/wp-json/wp/v2/posts/' . $post)->assertOk());

        $this->assertSame('GET /wp/v2/posts/{id}', $root->name);
        $this->assertSame('rest', $root->attributes->get(RequestContext::ATTRIBUTE));
        $this->assertPointMirrorsTheRoot($root, $point = $this->durationPoint());
        $this->assertSame('/wp/v2/posts/{id}', $point->attributes->get('http.route'));
    }

    #[Test]
    public function aNotFoundRequestsPointMirrorsItsRoot(): void
    {
        $root = $this->finish($this->get('/no-such-page/')->assertNotFound());

        $this->assertSame(404, $root->attributes->get('http.response.status_code'));
        $this->assertPointMirrorsTheRoot($root, $point = $this->durationPoint());
        $this->assertNull($point->attributes->get('error.type'), 'a 404 is no error');
    }

    #[Test]
    public function theCountersAreTheRootsAfterARequestThatRanQueriesAndFiredShutdown(): void
    {
        self::factory()->post->create_and_get(['post_name' => 'hello-world']);
        $response = $this->get('/hello-world/')->assertOk();
        \wp_cache_get('wp_observability_missing', 'wp_observability');
        \wp_cache_set('wp_observability_key', 'value', 'wp_observability');
        \wp_cache_get('wp_observability_key', 'wp_observability');
        $this->shutdown->fire('shutdown');

        $root = $this->finish($response);

        $counts = [];
        foreach ($this->collect() as $name => $metric) {
            if ($metric->data instanceof Sum) {
                $this->assertCount(1, $metric->data->dataPoints);
                $this->assertSame(['wp.context' => 'front', 'wp.transaction.name' => $root->name], $metric->data->dataPoints[0]->attributes->toArray());
                $counts[$name] = $metric->data->dataPoints[0]->value;
            }
        }
        $this->assertSame([
            'wp.object_cache.hits' => $root->attributes->get('wp.object_cache.hits'),
            'wp.object_cache.misses' => $root->attributes->get('wp.object_cache.misses'),
            'wp.db.queries' => $root->attributes->get('wp.db.num_queries'),
        ], $counts);
        $this->assertGreaterThan(0, $counts['wp.db.queries']);
    }

    #[Test]
    public function thePeakMemoryIsTheRootsAfterARequestThatFiredShutdown(): void
    {
        self::factory()->post->create_and_get(['post_name' => 'hello-world']);
        $response = $this->get('/hello-world/')->assertOk();
        $this->shutdown->fire('shutdown');

        $root = $this->finish($response);

        $bytes = $root->attributes->get('php.memory.peak_bytes');
        $this->assertIsInt($bytes);
        $this->assertGreaterThan(0, $bytes);
        $data = $this->collect()['php.memory.peak']->data;
        $this->assertInstanceOf(HistogramData::class, $data);
        $this->assertCount(1, $data->dataPoints);
        $point = $data->dataPoints[0];
        $this->assertSame([1, $bytes, $bytes, $bytes], [$point->count, $point->sum, $point->min, $point->max]);
        $this->assertSame(['wp.context' => 'front', 'wp.transaction.name' => 'GET single.post'], $point->attributes->toArray());
    }

    #[Test]
    public function theCpuTimeIsTheRootsAfterARequestThatFiredShutdown(): void
    {
        self::factory()->post->create_and_get(['post_name' => 'hello-world']);
        $response = $this->get('/hello-world/')->assertOk();
        $this->shutdown->fire('shutdown');

        $root = $this->finish($response);

        $milliseconds = $root->attributes->get('php.cpu.time_ms');
        $this->assertIsFloat($milliseconds);
        // A page rendered by WordPress takes more than the microsecond getrusage() counts in.
        $this->assertGreaterThan(0.0, $milliseconds);
        $data = $this->collect()['php.cpu.time']->data;
        $this->assertInstanceOf(HistogramData::class, $data);
        $this->assertCount(1, $data->dataPoints);
        $point = $data->dataPoints[0];
        $seconds = $milliseconds / 1e3;
        $this->assertSame([1, $seconds, $seconds, $seconds], [$point->count, $point->sum, $point->min, $point->max]);
        $this->assertSame(['wp.context' => 'front', 'wp.transaction.name' => 'GET single.post'], $point->attributes->toArray());
    }

    #[Test]
    public function noCounterNoPeakMemoryAndNoCpuTimeWhenShutdownNeverFired(): void
    {
        self::factory()->post->create_and_get(['post_name' => 'hello-world']);

        $root = $this->finish($this->get('/hello-world/')->assertOk());

        $this->assertFalse($root->attributes->has('wp.db.num_queries'));
        $this->assertFalse($root->attributes->has('php.memory.peak_bytes'));
        $this->assertFalse($root->attributes->has('php.cpu.time_ms'));
        $this->assertSame(['http.server.request.duration'], \array_keys($this->collect()));
    }
}
