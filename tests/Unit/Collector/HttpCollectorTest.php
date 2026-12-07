<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\HttpCollector;
use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Logs\ChannelLogger;
use n5s\WpObservability\Logs\Logger;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Metrics\Data\Histogram as HistogramData;
use n5s\WpObservability\Metrics\Data\HistogramDataPoint;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\Metrics\MetricAggregator;
use n5s\WpObservability\Metrics\SpanMetricsProcessor;
use n5s\WpObservability\Propagation\TraceContextPropagator;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Tests\Support\RecordingLogRecordProcessor;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\StatusCode;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use n5s\WpObservability\Trace\TraceState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class HttpCollectorTest extends TestCase
{
    /** HttpCollector's bound on open entries. */
    private const int MAX_DEPTH = 32;

    private RecordingHooks $hooks;

    private TestClock $clock;

    private RecordingProcessor $processor;

    private Tracer $tracer;

    private bool $clockFails = false;

    private Meter $meter;

    /** The http channel's recorder, when channel() built the collector. */
    private ?ChannelLogger $channels = null;

    private ?RecordingLogRecordProcessor $channelProcessor = null;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../Support/stubs/wordpress.php';
    }

    protected function setUp(): void
    {
        $this->hooks = new RecordingHooks();
        $this->clock = new TestClock(10_000_000_000);
        $this->processor = new RecordingProcessor();
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->processor);
        // Not "GET": the client spans are named after their method.
        $this->tracer->startSpan('GET single.post', SpanKind::Server, 9_000_000_000);
        $this->meter = new Meter($this->clock);
    }

    private function collector(?SpansLimit $limit = null, ?ClockInterface $clock = null): void
    {
        (new HttpCollector($this->hooks, $clock ?? $this->clock, $limit ?? new SpansLimit(), new BacktraceFactory()))->register($this->tracer);
    }

    /** @param array<string, mixed> $args pre_http_request's arguments: the preemptive value, the request arguments, the URL */
    private function request(mixed $url, array $args = ['method' => 'GET'], mixed $preempt = false): void
    {
        $this->hooks->fire('pre_http_request', null, $preempt, $args, $url);
    }

    /** http_api_debug's arguments: the response, the context, the transport class, the request arguments, the URL. */
    private function response(mixed $url, mixed $response, string $context = 'response'): void
    {
        $this->hooks->fire('http_api_debug', null, $response, $context, 'WpOrg\Requests\Requests', ['method' => 'GET'], $url);
    }

    /** @return array{response: array{code: int|false, message: string|false}} not named status(): PHPUnit 12's TestCase::status() is final */
    private function httpStatus(int|false $code): array
    {
        return ['response' => ['code' => $code, 'message' => $code === false ? false : 'Message']];
    }

    /** @return list<SpanData> the client spans of $method, whatever the host in their name, after the tracer ended */
    private function exported(string $method = 'GET'): array
    {
        $this->tracer->end();

        return \array_values(\array_filter(
            $this->processor->spans,
            static fn (SpanData $span): bool => $span->kind === SpanKind::Client
                && ($span->name === $method || \str_starts_with($span->name, $method . ' ')),
        ));
    }

    /** @return list<string> the names of the exported spans, after the tracer ended */
    private function names(): array
    {
        $this->tracer->end();

        return \array_map(static fn (SpanData $span): string => $span->name, $this->processor->spans);
    }

    /** @return list<array{int, int}> the start and end of each exported client span of $method, sorted */
    private function windows(string $method = 'GET'): array
    {
        $windows = \array_map(static fn (SpanData $span): array => [$span->startEpochNanos, $span->endEpochNanos], $this->exported($method));
        \sort($windows);

        return $windows;
    }

    /** The test clock, throwing while $clockFails is set: a start that fails, as Rescue contains it in production. */
    private function failingClock(): ClockInterface
    {
        return new readonly class ($this->clock, fn (): bool => $this->clockFails) implements ClockInterface {
            /** @param \Closure(): bool $fails */
            public function __construct(
                private TestClock $clock,
                private \Closure $fails,
            ) {
            }

            public function now(): int
            {
                if (($this->fails)()) {
                    throw new \RuntimeException('The clock failed.');
                }

                return $this->clock->now();
            }
        };
    }

    /**
     * The test clock, calling $onRead before each read.
     *
     * @param \Closure(): void $onRead
     */
    private function countingClock(\Closure $onRead): ClockInterface
    {
        return new readonly class ($this->clock, $onRead) implements ClockInterface {
            /** @param \Closure(): void $onRead */
            public function __construct(
                private TestClock $clock,
                private \Closure $onRead,
            ) {
            }

            public function now(): int
            {
                ($this->onRead)();

                return $this->clock->now();
            }
        };
    }

    /** A request whose start fails: the recording hooks let the failure through. */
    private function failedRequest(string $url): void
    {
        $this->clockFails = true;
        try {
            $this->request($url);
            $this->fail('the start failed');
        } catch (\RuntimeException $exception) {
            $this->assertSame('The clock failed.', $exception->getMessage());
        } finally {
            $this->clockFails = false;
        }
    }

    #[Test]
    public function itStartsLastAndEndsFirst(): void
    {
        $this->collector();

        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('pre_http_request'), 'armed, not added yet');
        $this->request('https://example.org/');
        $this->assertSame([\PHP_INT_MAX], $this->hooks->priorities('pre_http_request'), 'added, and the arming gone');
        $this->assertSame([3], $this->hooks->acceptedArgs('pre_http_request'));
        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('http_api_debug'));
        $this->assertSame([5], $this->hooks->acceptedArgs('http_api_debug'));
    }

    #[Test]
    public function aRequestBecomesAClientSpanWithARedactedUrl(): void
    {
        $this->collector();

        $this->request('https://api.example.com/v1/items?key=secret');
        $this->clock->advance(5_000_000);
        $this->response('https://api.example.com/v1/items?key=secret', $this->httpStatus(200));

        $this->assertSame([], $this->processor->spans, 'it waits for a phase to adopt it');
        [$span] = $this->exported();
        $this->assertSame(SpanKind::Client, $span->kind);
        $this->assertSame(10_000_000_000, $span->startEpochNanos);
        $this->assertSame(10_005_000_000, $span->endEpochNanos);
        $this->assertSame(StatusCode::Unset, $span->status->code);
        $this->assertTrue($span->parentSpanId?->equals($this->tracer->getRootSpan()->getSpanId()) ?? false);
        $this->assertSame([
            'http.request.method' => 'GET',
            'url.full' => 'https://api.example.com/v1/items?key=REDACTED',
            'server.address' => 'api.example.com',
            'server.port' => 443,
            'http.response.status_code' => 200,
        ], $span->attributes->toArray(), 'no component: the caller is this test');
    }

    #[Test]
    public function anInterceptedRequestMakesNoSpanAndLeavesThePairingAlone(): void
    {
        $limit = new SpansLimit(1);
        $this->collector($limit);

        $this->request('https://mocked.test/', preempt: $this->httpStatus(200));
        $this->request('https://real.test/');
        $this->response('https://real.test/', $this->httpStatus(204));

        $spans = $this->exported();
        $this->assertCount(1, $spans);
        $this->assertSame('https://real.test/', $spans[0]->attributes->get('url.full'));
        $this->assertSame([], $limit->getDroppedCounts(), 'the intercepted request consumed nothing');
    }

    #[Test]
    public function aFastRequestIsKeptWhateverTheMinimumDurations(): void
    {
        // Its place is taken when it starts: its id may leave in an outgoing traceparent, so it is never filtered later.
        $limit = new SpansLimit(1, ['http' => \PHP_INT_MAX, 'db' => \PHP_INT_MAX]);
        $this->collector($limit);

        $this->request('https://api.example.com/');
        $this->response('https://api.example.com/', $this->httpStatus(200));

        $this->assertSame([[10_000_000_000, 10_000_000_000]], $this->windows());
        $this->assertSame([], $limit->getDroppedCounts());
    }

    /** @return iterable<string, array{mixed}> filtered values a plugin may return to intercept the request */
    public static function preemptiveValues(): iterable
    {
        // Not a WP_Error: providers run before setUpBeforeClass() requires the stub.
        yield 'an object' => [new \stdClass()];
        yield 'an empty array' => [[]];
        yield 'null' => [null];
        yield 'true' => [true];
    }

    #[Test]
    #[DataProvider('preemptiveValues')]
    public function anyValueButFalseInterceptsTheRequest(mixed $preempt): void
    {
        $this->collector();

        $this->request('https://mocked.test/', preempt: $preempt);
        $this->response('https://mocked.test/', $this->httpStatus(200));

        $this->assertSame(['GET single.post'], $this->names(), 'nothing but the root');
    }

    #[Test]
    public function aRequestLaunchedWhileAnotherRunsPairsWithItsOwnEnd(): void
    {
        $this->collector();

        $this->request('https://outer.test/');
        $this->clock->advance(1_000_000);
        $this->request('https://inner.test/');
        $this->clock->advance(2_000_000);
        $this->response('https://inner.test/', $this->httpStatus(200));
        $this->clock->advance(3_000_000);
        $this->response('https://outer.test/', $this->httpStatus(200));

        $durations = [];
        foreach ($this->exported() as $span) {
            $durations[(string) $span->attributes->get('url.full')] = $span->endEpochNanos - $span->startEpochNanos;
        }
        $this->assertSame(['https://inner.test/' => 2_000_000, 'https://outer.test/' => 6_000_000], $durations);
    }

    #[Test]
    public function aRequestLaunchedFromPreHttpRequestEndsBeforeTheOuterOneStarts(): void
    {
        $this->collector();
        // At the default priority, before the collector's start for the outer request: a plugin that calls the HTTP
        // API from the filter (WordPress Beta Tester, FAIR).
        $this->hooks->addFilterSideEffect('pre_http_request', function (mixed $preempt, mixed $args, mixed $url): void {
            if ($url !== 'https://outer.test/') {
                return;
            }
            $this->clock->advance(1_000_000);
            $this->request('https://inner.test/');
            $this->clock->advance(2_000_000);
            $this->response('https://inner.test/', $this->httpStatus(200));
            $this->clock->advance(3_000_000);
        }, 10, 3);

        $this->request('https://outer.test/');
        $this->clock->advance(4_000_000);
        $this->response('https://outer.test/', $this->httpStatus(204));

        $spans = [];
        foreach ($this->exported() as $span) {
            $spans[(string) $span->attributes->get('url.full')] = [$span->startEpochNanos, $span->endEpochNanos, $span->attributes->get('http.response.status_code')];
        }
        $this->assertSame([
            'https://inner.test/' => [10_001_000_000, 10_003_000_000, 200],
            'https://outer.test/' => [10_006_000_000, 10_010_000_000, 204],
        ], $spans);
    }

    #[Test]
    public function theSameUrlNestedPairsInnermostFirst(): void
    {
        $this->collector();

        $this->request('https://same.test/');
        $this->clock->advance(1_000_000);
        $this->request('https://same.test/');
        $this->clock->advance(2_000_000);
        $this->response('https://same.test/', $this->httpStatus(200));
        $this->clock->advance(3_000_000);
        $this->response('https://same.test/', $this->httpStatus(200));

        $this->assertSame([[10_000_000_000, 10_006_000_000], [10_001_000_000, 10_003_000_000]], $this->windows());
    }

    /** @return iterable<string, array{string}> a URL as the caller gives it, that WordPress validates into https://x.test/ */
    public static function unvalidatedUrls(): iterable
    {
        yield 'an uppercase scheme' => ['HTTPS://x.test/'];
        yield 'padding' => ["\t https://x.test/ \n"];
    }

    #[Test]
    #[DataProvider('unvalidatedUrls')]
    public function aUrlIsMatchedAsWordPressValidatesIt(string $url): void
    {
        $this->collector();

        $this->request('https://x.test/');
        $this->clock->advance(1_000_000);
        $this->request($url);
        $this->clock->advance(2_000_000);
        // wp_kses_bad_protocol() trims the URL and lowercases its scheme before http_api_debug.
        $this->response('https://x.test/', $this->httpStatus(500));
        $this->clock->advance(3_000_000);
        $this->response('https://x.test/', $this->httpStatus(200));

        $this->assertSame([[10_000_000_000, 10_006_000_000], [10_001_000_000, 10_003_000_000]], $this->windows());
    }

    #[Test]
    public function theUrlOfAnEndIsNormalizedToo(): void
    {
        $this->collector();

        $this->request('https://x.test/');
        // Intercepted after the start, by a callback added after the arming: it never ends.
        $this->request('https://never-closed.test/');
        $this->response(' HTTPS://x.test/', $this->httpStatus(200));

        $urls = \array_map(static fn (SpanData $span): mixed => $span->attributes->get('url.full'), $this->exported());
        $this->assertSame(['https://x.test/'], $urls);
    }

    /** @return iterable<string, array{int, bool}> never-closed requests above an outer one, and whether the outer one still pairs */
    public static function neverClosedDepths(): iterable
    {
        yield 'one under the bound' => [self::MAX_DEPTH - 1, true];
        yield 'the bound' => [self::MAX_DEPTH, false];
        yield 'far over the bound' => [self::MAX_DEPTH * 10, false];
    }

    #[Test]
    #[DataProvider('neverClosedDepths')]
    public function theStackDropsItsOldestEntryPastItsBound(int $depth, bool $pairs): void
    {
        $this->collector();

        $this->request('https://outer.test/');
        for ($index = 0; $index < $depth; ++$index) {
            // Intercepted after the start, or left by a throwable WP_Http does not catch: never closed.
            $this->request('https://never-closed.test/' . $index);
        }
        $this->response('https://outer.test/', $this->httpStatus(200));

        $urls = \array_map(static fn (SpanData $span): mixed => $span->attributes->get('url.full'), $this->exported());
        // Dropped, the outer entry matches nothing: the top entry is closed instead.
        $this->assertSame([$pairs ? 'https://outer.test/' : 'https://never-closed.test/' . ($depth - 1)], $urls);
    }

    #[Test]
    public function anEntryNeverClosedAboveTheMatchingOneIsDropped(): void
    {
        $this->collector();

        $this->request('https://a.test/');
        $this->request('https://b.test/');
        $this->response('https://a.test/', $this->httpStatus(200));
        $this->response('https://b.test/', $this->httpStatus(200));

        $spans = $this->exported();
        $this->assertCount(1, $spans);
        $this->assertSame('https://a.test/', $spans[0]->attributes->get('url.full'));
    }

    #[Test]
    public function anInvalidUrlClosesTheTopEntryInError(): void
    {
        $this->collector();

        $this->request('https://outer.test/');
        $this->clock->advance(1_000_000);
        $this->request('not a url');
        // wp_safe_remote_*() pass false for a URL they could not validate.
        $this->response(false, new \WP_Error('http_request_failed', 'A valid URL was not provided.'));
        $this->clock->advance(1_000_000);
        $this->response('https://outer.test/', $this->httpStatus(200));

        $spans = [];
        foreach ($this->exported() as $span) {
            $spans[(string) $span->attributes->get('url.full')] = $span;
        }
        $this->assertSame(['REDACTED', 'https://outer.test/'], \array_keys($spans));
        $outer = $spans['https://outer.test/'];
        $this->assertSame([10_000_000_000, 10_002_000_000], [$outer->startEpochNanos, $outer->endEpochNanos], 'still open, closed by its own end');
        $this->assertSame(StatusCode::Unset, $outer->status->code);
        $span = $spans['REDACTED'];
        $this->assertSame(StatusCode::Error, $span->status->code);
        $this->assertSame('A valid URL was not provided.', $span->status->description);
        $this->assertSame('http_request_failed', $span->attributes->get('error.type'));
        $this->assertSame('REDACTED', $span->attributes->get('url.full'), 'a value parse_url() finds no host in');
        $this->assertFalse($span->attributes->has('server.address'));
        $this->assertFalse($span->attributes->has('server.port'));
    }

    /** @return iterable<string, array{string}> URLs without a scheme, which a WordPress message never copies */
    public static function schemeLessUrls(): iterable
    {
        yield 'a letter' => ['a'];
        yield 'a word of the message' => ['URL'];
        yield 'a space' => [' '];
        yield 'words' => ['not a url'];
    }

    #[Test]
    #[DataProvider('schemeLessUrls')]
    public function aSchemeLessUrlIsClosedByItselfAndLeavesTheMessageIntact(string $url): void
    {
        $this->collector();

        $this->request($url);
        // wp_remote_*() pass the URL itself when it has no scheme.
        $this->response($url, new \WP_Error('http_request_failed', 'A valid URL was not provided.'));

        [$span] = $this->exported();
        $this->assertSame('A valid URL was not provided.', $span->status->description);
        $this->assertSame('REDACTED', $span->attributes->get('url.full'));
    }

    #[Test]
    public function aResponseWithoutARequestIsIgnored(): void
    {
        $this->collector();

        $this->response('https://example.org/', $this->httpStatus(200));
        $this->response(false, new \WP_Error('http_request_failed', 'A valid URL was not provided.'));

        $this->assertSame(['GET single.post'], $this->names());
    }

    #[Test]
    public function aRequestNeverEndedMakesNoSpan(): void
    {
        $this->collector();

        $this->request('https://example.org/');

        $this->assertSame(['GET single.post'], $this->names());
    }

    #[Test]
    public function aRefusedRequestKeepsThePairingAligned(): void
    {
        $limit = new SpansLimit(1);
        $this->collector($limit);

        $this->request('https://outer.test/');
        $this->clock->advance(1_000_000);
        $this->request('https://inner.test/');
        $this->response('https://inner.test/', $this->httpStatus(200));
        $this->clock->advance(1_000_000);
        $this->response('https://outer.test/', $this->httpStatus(200));

        $spans = $this->exported();
        $this->assertCount(1, $spans);
        $this->assertSame('https://outer.test/', $spans[0]->attributes->get('url.full'));
        $this->assertSame(2_000_000, $spans[0]->endEpochNanos - $spans[0]->startEpochNanos, 'closed by its own end');
        $this->assertSame(['http' => 1], $limit->getDroppedCounts());
    }

    /** @return iterable<string, array{int, bool}> the spans limit, and whether the start takes a backtrace */
    public static function backtraceLimits(): iterable
    {
        yield 'a refused start' => [0, false];
        // The probe itself: an accepted start does take one.
        yield 'an accepted start' => [1, true];
    }

    #[Test]
    #[DataProvider('backtraceLimits')]
    public function theLimitIsConsultedBeforeTheBacktrace(int $limit, bool $takesBacktrace): void
    {
        $this->collector(new SpansLimit($limit));
        $hadThemeRoots = \array_key_exists('wp_theme_directories', $GLOBALS);
        $themeRoots = $GLOBALS['wp_theme_directories'] ?? null;
        // A backtrace resolves the theme roots, and realpath() rejects a NUL byte: a backtrace taken shows as that error.
        $GLOBALS['wp_theme_directories'] = ["\0"];
        try {
            $this->request('https://example.org/');
            $this->assertFalse($takesBacktrace, 'the start takes a backtrace');
        } catch (\ValueError $error) {
            $this->assertTrue($takesBacktrace, 'a refused start takes no backtrace: ' . $error->getMessage());
        } finally {
            unset($GLOBALS['wp_theme_directories']);
            if ($hadThemeRoots) {
                $GLOBALS['wp_theme_directories'] = $themeRoots;
            }
        }
    }

    #[Test]
    public function aUrlThatIsNoStringMakesNoSpanAndKeepsThePairingAligned(): void
    {
        $limit = new SpansLimit(1);
        $this->collector($limit);

        $this->request('https://outer.test/');
        $this->clock->advance(1_000_000);
        // WordPress's own functions are not typed: an integer reaches the filter as it is, and comes back as a string.
        $this->request(123);
        $this->response('123', new \WP_Error('http_request_failed', 'A valid URL was not provided.'));
        $this->clock->advance(1_000_000);
        $this->response('https://outer.test/', $this->httpStatus(200));

        $spans = $this->exported();
        $this->assertCount(1, $spans);
        $this->assertSame('https://outer.test/', $spans[0]->attributes->get('url.full'));
        $this->assertSame(2_000_000, $spans[0]->endEpochNanos - $spans[0]->startEpochNanos);
        $this->assertSame([], $limit->getDroppedCounts(), 'nothing consumed');
    }

    #[Test]
    public function aFailingStartKeepsThePairingAligned(): void
    {
        $this->collector(clock: $this->failingClock());

        $this->request('https://outer.test/');
        $this->failedRequest('https://inner.test/');
        $this->clock->advance(1_000_000);
        $this->response(false, new \WP_Error('http_request_failed', 'A valid URL was not provided.'));
        $this->response('https://outer.test/', $this->httpStatus(200));

        $spans = $this->exported();
        $this->assertCount(1, $spans);
        $this->assertSame('https://outer.test/', $spans[0]->attributes->get('url.full'));
        $this->assertSame(StatusCode::Unset, $spans[0]->status->code);
    }

    #[Test]
    public function anEntryWithoutSpanIsStillClosedByItsUrl(): void
    {
        $this->collector(clock: $this->failingClock());

        $this->failedRequest('https://failed.test/');
        // Intercepted after the start, by a callback added after the arming: it never ends.
        $this->request('https://intercepted.test/');
        $this->response('https://failed.test/', new \WP_Error('http_request_failed', 'Failed.'));

        $this->assertSame(['GET single.post'], $this->names(), 'the entry above it is dropped, no span');
    }

    #[Test]
    public function aStringableUrlIsAUrl(): void
    {
        $this->collector();

        $this->request('https://x.test/');
        $this->clock->advance(1_000_000);
        // WordPress casts it on its first string function.
        $this->request(new class () implements \Stringable {
            public function __toString(): string
            {
                return 'https://x.test/';
            }
        });
        $this->clock->advance(2_000_000);
        $this->response('https://x.test/', $this->httpStatus(500));
        $this->clock->advance(3_000_000);
        $this->response('https://x.test/', $this->httpStatus(200));

        $this->assertSame([[10_000_000_000, 10_006_000_000], [10_001_000_000, 10_003_000_000]], $this->windows());
    }

    #[Test]
    public function aStringableUrlThatFailsKeepsThePairingAligned(): void
    {
        $this->collector();

        $this->request('https://outer.test/');
        try {
            // Rescue contains it in production; the recording hooks let it through.
            $this->request(new class () implements \Stringable {
                public function __toString(): string
                {
                    throw new \RuntimeException('No URL.');
                }
            });
            $this->fail('the cast failed');
        } catch (\RuntimeException $exception) {
            $this->assertSame('No URL.', $exception->getMessage());
        }
        $this->clock->advance(1_000_000);
        // Whatever end comes next closes the entry pushed for it, not the outer one.
        $this->response(false, new \WP_Error('http_request_failed', 'A valid URL was not provided.'));
        $this->clock->advance(1_000_000);
        $this->response('https://outer.test/', $this->httpStatus(200));

        $spans = $this->exported();
        $this->assertCount(1, $spans);
        $this->assertSame(2_000_000, $spans[0]->endEpochNanos - $spans[0]->startEpochNanos);
        $this->assertSame(StatusCode::Unset, $spans[0]->status->code);
    }

    #[Test]
    public function aNonBlockingRequestHasNoStatusCode(): void
    {
        $this->collector();

        $this->request('https://example.org/wp-cron.php');
        $this->response('https://example.org/wp-cron.php', $this->httpStatus(false));

        [$span] = $this->exported();
        $this->assertFalse($span->attributes->has('http.response.status_code'));
        $this->assertSame(StatusCode::Unset, $span->status->code);
    }

    /** @return iterable<string, array{mixed}> what WP_Http never passes, but a call of the action by hand may */
    public static function responsesWithoutStatusCode(): iterable
    {
        yield 'no response entry' => [['body' => '']];
        yield 'a response entry that is no array' => [['response' => 'OK']];
        yield 'a code that is no integer' => [['response' => ['code' => '200']]];
        yield 'null' => [null];
        yield 'an object, even with array access' => [new \ArrayObject(['response' => ['code' => 200]])];
    }

    #[Test]
    #[DataProvider('responsesWithoutStatusCode')]
    public function aResponseWithoutAnIntegerStatusCodeHasNone(mixed $response): void
    {
        $this->collector();

        $this->request('https://example.org/');
        $this->response('https://example.org/', $response);

        [$span] = $this->exported();
        $this->assertFalse($span->attributes->has('http.response.status_code'));
        $this->assertSame(StatusCode::Unset, $span->status->code);
    }

    /** @return iterable<string, array{int, ?string}> a status code, and the error type it gives */
    public static function statusCodes(): iterable
    {
        yield 'a success' => [200, null];
        yield 'a redirect' => [302, null];
        yield 'the last code below the client errors' => [399, null];
        yield 'the first client error' => [400, '400'];
        yield 'not found' => [404, '404'];
        yield 'a server error' => [503, '503'];
    }

    #[Test]
    #[DataProvider('statusCodes')]
    public function aClientOrServerErrorIsAnError(int $code, ?string $type): void
    {
        $this->collector();

        $this->request('https://example.org/missing');
        $this->response('https://example.org/missing', $this->httpStatus($code));

        [$span] = $this->exported();
        $this->assertSame($code, $span->attributes->get('http.response.status_code'));
        $this->assertSame($type, $span->attributes->get('error.type'));
        $this->assertSame($type === null ? StatusCode::Unset : StatusCode::Error, $span->status->code);
        $this->assertSame('', $span->status->description, 'the code says it all');
    }

    #[Test]
    public function aWpErrorMessageHasItsUrlsRedacted(): void
    {
        $this->collector();

        $this->request('https://x.test/a?key=1');
        $this->response('https://x.test/a?key=1', new \WP_Error('http_request_not_executed', 'User has blocked requests through HTTP to the URL: https://x.test/a?key=1.'));

        [$span] = $this->exported();
        $this->assertSame(StatusCode::Error, $span->status->code);
        $this->assertSame('http_request_not_executed', $span->attributes->get('error.type'));
        $this->assertSame('User has blocked requests through HTTP to the URL: https://x.test/a', $span->status->description);
    }

    #[Test]
    public function anUnencodedUrlInAWpErrorMessageLeaksNothing(): void
    {
        $this->collector();
        $url = 'https://user:p ss@x.test/a?q=hello world&key=SECRET';

        $this->request($url);
        // class-wp-http.php copies the URL as it is: the space would end a URL match on the message alone.
        $this->response($url, new \WP_Error('http_request_not_executed', \sprintf('User has blocked requests through HTTP to the URL: %s.', $url)));

        [$span] = $this->exported();
        $this->assertSame('User has blocked requests through HTTP to the URL: https://x.test/a', $span->status->description);
        $this->assertSame('https://REDACTED:REDACTED@x.test/a?q=REDACTED&key=REDACTED', $span->attributes->get('url.full'));
    }

    /** A space in the user name ends a URL in a free text, before its password: only the exact replacement hides it. */
    #[Test]
    public function aSpaceInTheUserNameOfAWpErrorMessageLeaksNoPassword(): void
    {
        $this->collector();
        $url = 'https://us er:secret@x.test/a';

        $this->request($url);
        $this->response($url, new \WP_Error('http_request_not_executed', \sprintf('User has blocked requests through HTTP to the URL: %s.', $url)));

        [$span] = $this->exported();
        $this->assertSame('User has blocked requests through HTTP to the URL: https://x.test/a.', $span->status->description);
        $this->assertStringNotContainsString('secret', $span->status->description);
    }

    #[Test]
    public function anotherUrlInAWpErrorMessageIsRedactedToo(): void
    {
        $this->collector();

        $this->request('https://x.test/');
        $this->response('https://x.test/', new \WP_Error('http_request_failed', 'Redirected to https://y.test/next?token=abc, which failed.'));

        [$span] = $this->exported();
        // A free text does not say where a URL ends: what follows its query goes with it.
        $this->assertSame('Redirected to https://y.test/next', $span->status->description);
    }

    /** @return iterable<string, array{int|string, string}> a WP_Error code, and the error type it gives */
    public static function errorCodes(): iterable
    {
        yield 'a string' => ['http_request_failed', 'http_request_failed'];
        yield 'an integer' => [28, '28'];
        // The conventions' fallback when the error has no identifier.
        yield 'none' => ['', '_OTHER'];
    }

    #[Test]
    #[DataProvider('errorCodes')]
    public function aWpErrorIsAnErrorOfItsCode(int|string $code, string $type): void
    {
        $this->collector();

        $this->request('https://example.org/');
        $this->response('https://example.org/', new \WP_Error($code));

        [$span] = $this->exported();
        $this->assertSame(StatusCode::Error, $span->status->code);
        $this->assertSame($type, $span->attributes->get('error.type'));
        $this->assertSame('', $span->status->description, 'no message');
    }

    #[Test]
    public function methodsAreBoundedAsForTheRoot(): void
    {
        $this->collector();

        $this->request('https://dav.test/', ['method' => 'PROPFIND']);
        $this->response('https://dav.test/', $this->httpStatus(207));
        $this->request('https://api.test/', ['method' => 'post']);
        $this->response('https://api.test/', $this->httpStatus(201));
        $this->request('https://head.test/', ['method' => 'HEAD']);
        $this->response('https://head.test/', $this->httpStatus(200));

        $this->tracer->end();
        $other = $this->processor->get('HTTP dav.test');
        $post = $this->processor->get('POST api.test');
        $head = $this->processor->get('HEAD head.test');
        $this->assertSame(['_OTHER', 'PROPFIND'], [$other?->attributes->get('http.request.method'), $other?->attributes->get('http.request.method_original')]);
        $this->assertSame(['POST', 'post'], [$post?->attributes->get('http.request.method'), $post?->attributes->get('http.request.method_original')]);
        $this->assertSame(['HEAD', false], [$head?->attributes->get('http.request.method'), $head?->attributes->has('http.request.method_original')]);
    }

    /** @return iterable<string, array{string, string}> the URL of a call, then the name of its span */
    public static function spanNames(): iterable
    {
        $label = \str_repeat('a', 63);
        // 253 characters: three labels of 63, one of 61, and three dots.
        $longest = \implode('.', [$label, $label, $label, \str_repeat('b', 61)]);
        yield 'the host' => ['https://api.example.com/v1/items?key=secret', 'GET api.example.com'];
        yield 'lowercased, as server.address' => ['HTTPS://API.Example.com/v1', 'GET api.example.com'];
        yield 'never the port' => ['http://localhost:8080/x', 'GET localhost'];
        yield 'never the credentials' => ['https://user:secret@api.test/', 'GET api.test'];
        yield 'an IPv6 address in its brackets' => ['https://[2001:db8::1]/', 'GET [2001:db8::1]'];
        yield 'no host, the method alone' => ['/relative/path?key=secret', 'GET'];
        yield 'a URL parse_url() refuses, the method alone' => ['http:///x', 'GET'];
        yield 'the longest DNS name' => ['https://' . $longest . '/', 'GET ' . $longest];
        yield 'one character more, the method alone' => ['https://' . $longest . 'b/', 'GET'];
    }

    #[Test]
    #[DataProvider('spanNames')]
    public function theSpanIsNamedAfterItsMethodAndItsHost(string $url, string $name): void
    {
        $this->collector();

        $this->request($url);
        $this->response($url, $this->httpStatus(200));

        $this->tracer->end();
        $clients = \array_values(\array_filter($this->processor->spans, static fn (SpanData $span): bool => $span->kind === SpanKind::Client));
        $this->assertSame([$name], \array_map(static fn (SpanData $span): string => $span->name, $clients));
    }

    #[Test]
    public function withoutAMethodTheRequestIsAGetAsInWordPress(): void
    {
        $this->collector();

        $this->request('https://example.org/', []);
        $this->response('https://example.org/', $this->httpStatus(200));

        [$span] = $this->exported();
        $this->assertSame('GET', $span->attributes->get('http.request.method'));
    }

    /** @return iterable<string, array{string, string, ?string, ?int}> a URL, then url.full, server.address and server.port */
    public static function urls(): iterable
    {
        yield 'a port' => ['http://localhost:8080/x', 'http://localhost:8080/x', 'localhost', 8080];
        yield 'the lowest port' => ['http://localhost:1/x', 'http://localhost:1/x', 'localhost', 1];
        // The URL names a port, which is no TCP port: no scheme default either.
        yield 'port 0' => ['https://api.test:0/', 'https://api.test:0/', 'api.test', null];
        yield 'http' => ['http://example.org/', 'http://example.org/', 'example.org', 80];
        yield 'https, host lowercased' => ['HTTPS://API.Example.com/v1', 'HTTPS://API.Example.com/v1', 'api.example.com', 443];
        yield 'another scheme' => ['ftp://files.test/a', 'ftp://files.test/a', 'files.test', null];
        yield 'IPv6 and a port' => ['http://[::1]:8080/x', 'http://[::1]:8080/x', '[::1]', 8080];
        yield 'IPv6' => ['https://[2001:db8::1]/', 'https://[2001:db8::1]/', '[2001:db8::1]', 443];
        yield 'credentials' => ['https://user:secret@api.test/', 'https://REDACTED:REDACTED@api.test/', 'api.test', 443];
        // parse_url() finds a user the redaction cannot replace: the whole URL goes, the host after "@" stays.
        yield 'a token without scheme' => ['token@api.test:443/path', 'REDACTED', 'api.test', 443];
        yield 'no host' => ['not a url', 'REDACTED', null, null];
        yield 'a port parse_url() rejects' => ['https://api.test:99999/?key=1', 'REDACTED', null, null];
        yield 'empty' => ['', 'REDACTED', null, null];
        // WordPress trims the URL before it sends the request (wp_kses_bad_protocol()).
        yield 'padding' => [" \thttps://api.example.com/x\n", 'https://api.example.com/x', 'api.example.com', 443];
        yield 'padding before credentials' => [' https://user:secret@api.test/', 'https://REDACTED:REDACTED@api.test/', 'api.test', 443];
    }

    #[Test]
    #[DataProvider('urls')]
    public function theUrlIsRedactedAndTheServerComesFromIt(string $url, string $full, ?string $address, ?int $port): void
    {
        $this->collector();

        $this->request($url);
        $this->response($url, $this->httpStatus(200));

        [$span] = $this->exported();
        $this->assertSame($full, $span->attributes->get('url.full'));
        $this->assertSame($address, $span->attributes->get('server.address'));
        $this->assertSame($port, $span->attributes->get('server.port'));
    }

    #[Test]
    public function anotherDebugContextIsIgnored(): void
    {
        $this->collector();

        $this->request('https://example.org/');
        $this->clock->advance(1_000_000);
        $this->response('https://example.org/', ['curl'], 'transports_list');
        $this->clock->advance(1_000_000);
        $this->response('https://example.org/', $this->httpStatus(200));

        [$span] = $this->exported();
        $this->assertSame(200, $span->attributes->get('http.response.status_code'));
        $this->assertSame(2_000_000, $span->endEpochNanos - $span->startEpochNanos);
    }

    #[Test]
    public function anEndedTracerRecordsNothing(): void
    {
        $limit = new SpansLimit(1);
        $this->collector($limit);
        $this->request('https://before.test/');
        $this->tracer->end();
        $spans = $this->processor->spans;

        // Recording after the end would throw.
        $this->response('https://before.test/', $this->httpStatus(200));
        $this->request('https://after.test/');
        $this->response('https://after.test/', $this->httpStatus(200));

        $this->assertSame($spans, $this->processor->spans);
        $this->assertSame([], $limit->getDroppedCounts(), 'the request made after the end consumed nothing');
    }

    /** The point's attributes the conventions give http.client.request.duration, in their order. */
    private const array POINT_KEYS = ['http.request.method', 'server.address', 'server.port', 'http.response.status_code', 'error.type'];

    /**
     * The collector with the boot's meter: beside a spans limit (an exported trace), or alone when $limit is null (an
     * unsampled trace), as HttpCollector reads its own argument.
     */
    private function measured(?SpansLimit $limit = new SpansLimit(), ?ClockInterface $clock = null): void
    {
        (new HttpCollector($this->hooks, $clock ?? $this->clock, $limit, new BacktraceFactory(), $this->meter))->register($this->tracer);
    }

    /** The metric-only shape: an unsampled tracer, no spans limit. */
    private function unsampled(?ClockInterface $clock = null): void
    {
        $this->tracer = new Tracer($this->clock, TraceId::generate(), false);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET single.post', SpanKind::Server, 9_000_000_000);
        $this->measured(null, $clock);
    }

    /** @return list<HistogramDataPoint> the points of http.client.request.duration, collected now */
    private function points(): array
    {
        foreach ($this->meter->collect() as $metric) {
            if ($metric->name === 'http.client.request.duration') {
                $this->assertInstanceOf(HistogramData::class, $metric->data);

                return $metric->data->dataPoints;
            }
        }

        return [];
    }

    /** @return array<string, float> each point's sum by its server.address, collected now */
    private function sums(): array
    {
        $sums = [];
        foreach ($this->points() as $point) {
            $sums[(string) $point->attributes->get('server.address')] = (float) $point->sum;
        }
        \ksort($sums);

        return $sums;
    }

    /** @return list<SpanData> the client spans, after the tracer ended */
    private function clientSpans(): array
    {
        $this->tracer->end();

        return \array_values(\array_filter($this->processor->spans, static fn (SpanData $span): bool => $span->kind === SpanKind::Client));
    }

    /**
     * @return iterable<string, array{string, array<string, string>, int|false|array{string, string}, int, array<string, int|string>}>
     *         a URL, the request arguments, the response (a status code, false for none, or a WP_Error's code and
     *         message, built in the test: providers run before the stub is required), the call's duration in
     *         nanoseconds, the point's attributes
     */
    public static function calls(): iterable
    {
        yield 'a success' => ['https://api.example.com/v1/items?key=secret', ['method' => 'GET'], 200, 1_234_567, ['http.request.method' => 'GET', 'server.address' => 'api.example.com', 'server.port' => 443, 'http.response.status_code' => 200]];
        yield 'a method in lower case' => ['http://API.test:8080/x', ['method' => 'post'], 201, 7, ['http.request.method' => 'POST', 'server.address' => 'api.test', 'server.port' => 8080, 'http.response.status_code' => 201]];
        yield 'an unknown method' => ['https://dav.test/', ['method' => 'PROPFIND'], 207, 1, ['http.request.method' => '_OTHER', 'server.address' => 'dav.test', 'server.port' => 443, 'http.response.status_code' => 207]];
        yield 'no method' => ['http://example.org/', [], 200, 999_999_999, ['http.request.method' => 'GET', 'server.address' => 'example.org', 'server.port' => 80, 'http.response.status_code' => 200]];
        yield 'a client error' => ['https://api.test/missing', ['method' => 'DELETE'], 404, 3_000_001, ['http.request.method' => 'DELETE', 'server.address' => 'api.test', 'server.port' => 443, 'http.response.status_code' => 404, 'error.type' => '404']];
        yield 'a server error' => ['https://api.test/', ['method' => 'PUT'], 503, 12_345_678_901, ['http.request.method' => 'PUT', 'server.address' => 'api.test', 'server.port' => 443, 'http.response.status_code' => 503, 'error.type' => '503']];
        yield 'a non-blocking call' => ['https://example.org/wp-cron.php', ['method' => 'POST'], false, 0, ['http.request.method' => 'POST', 'server.address' => 'example.org', 'server.port' => 443]];
        yield 'a failed call' => ['https://down.test/', ['method' => 'GET'], ['http_request_failed', 'cURL error 7: Failed to connect.'], 2_000_000, ['http.request.method' => 'GET', 'server.address' => 'down.test', 'server.port' => 443, 'error.type' => 'http_request_failed']];
        yield 'a blocked host' => ['https://blocked.test/a?key=1', ['method' => 'GET'], ['http_request_not_executed', 'User has blocked requests through HTTP to the URL: https://blocked.test/a?key=1.'], 5, ['http.request.method' => 'GET', 'server.address' => 'blocked.test', 'server.port' => 443, 'error.type' => 'http_request_not_executed']];
        // A host and no TCP port: the point without server.port.
        yield 'port 0' => ['https://api.test:0/', ['method' => 'GET'], ['http_request_failed', 'Failed.'], 9, ['http.request.method' => 'GET', 'server.address' => 'api.test', 'error.type' => 'http_request_failed']];
        yield 'another scheme' => ['ssl://files.test/a', ['method' => 'GET'], ['http_request_failed', 'Failed.'], 9, ['http.request.method' => 'GET', 'server.address' => 'files.test', 'error.type' => 'http_request_failed']];
        yield 'credentials' => ['https://user:secret@api.test/?token=abc', ['method' => 'GET'], 200, 1_000, ['http.request.method' => 'GET', 'server.address' => 'api.test', 'server.port' => 443, 'http.response.status_code' => 200]];
    }

    /** @param int|false|array{string, string} $response see calls() */
    private function answer(int|false|array $response): mixed
    {
        return \is_array($response) ? new \WP_Error($response[0], $response[1]) : $this->httpStatus($response);
    }

    /**
     * One measurement, two consumers: the point's sum is the span's end minus its start in seconds, to the nanosecond,
     * and its attributes are the span's own five, in the conventions' order, typed as on the span.
     *
     * @param array<string, string> $args
     * @param int|false|array{string, string} $response
     * @param array<string, int|string> $expected
     */
    #[Test]
    #[DataProvider('calls')]
    public function aPointIsItsSpansDurationWithItsSpansAttributes(string $url, array $args, int|false|array $response, int $nanoseconds, array $expected): void
    {
        $this->measured();

        $this->request($url, $args);
        $this->clock->advance($nanoseconds);
        $this->response($url, $this->answer($response));

        $points = $this->points();
        $spans = $this->clientSpans();
        $this->assertCount(1, $points);
        $this->assertCount(1, $spans);
        [$point] = $points;
        [$span] = $spans;
        $this->assertSame(1, $point->count);
        $this->assertSame($nanoseconds, $span->endEpochNanos - $span->startEpochNanos);
        $this->assertSame(($span->endEpochNanos - $span->startEpochNanos) / 1e9, $point->sum);
        $this->assertSame($expected, $point->attributes->toArray());
        $this->assertSame(\array_intersect_key($span->attributes->toArray(), \array_flip(self::POINT_KEYS)), $point->attributes->toArray());
    }

    /**
     * @param array<string, string> $args
     * @param int|false|array{string, string} $response
     * @param array<string, int|string> $expected
     */
    #[Test]
    #[DataProvider('calls')]
    public function anUnsampledTraceMeasuresTheSameCallWithoutASpan(string $url, array $args, int|false|array $response, int $nanoseconds, array $expected): void
    {
        $this->unsampled();

        $this->request($url, $args);
        $this->clock->advance($nanoseconds);
        $this->response($url, $this->answer($response));

        $points = $this->points();
        $this->assertCount(1, $points);
        $this->assertSame([1, $nanoseconds / 1e9, $expected], [$points[0]->count, $points[0]->sum, $points[0]->attributes->toArray()]);
        $this->assertSame([], $this->clientSpans());
    }

    #[Test]
    public function aSpanRefusedByTheLimitIsStillMeasured(): void
    {
        $limit = new SpansLimit(0);
        $this->measured($limit);

        $this->request('https://api.example.com/');
        $this->clock->advance(4_000_000);
        $this->response('https://api.example.com/', $this->httpStatus(200));

        $points = $this->points();
        $this->assertCount(1, $points);
        $this->assertSame([1, 0.004], [$points[0]->count, $points[0]->sum]);
        $this->assertSame([], $this->clientSpans());
        $this->assertSame(['http' => 1], $limit->getDroppedCounts(), 'the dropped count is still written');
    }

    /** @return iterable<string, array{?SpansLimit, bool}> the span consumer, and whether the start does the span work */
    public static function spanWork(): iterable
    {
        yield 'no span consumer' => [null, false];
        yield 'a span refused by the limit' => [new SpansLimit(0), false];
        // The probe itself: a span does take a backtrace and redact its URL.
        yield 'a span' => [new SpansLimit(1), true];
    }

    /**
     * A measured call that makes no span takes no backtrace and never reaches the redaction: a backtrace resolves the
     * theme roots, which a NUL byte makes throw, and the redaction runs preg_replace(), which clears the last PCRE error.
     */
    #[Test]
    #[DataProvider('spanWork')]
    public function aMeasuredCallWithoutASpanTakesNoBacktraceAndRedactsNothing(?SpansLimit $limit, bool $isSpanWork): void
    {
        $this->measured($limit);
        $hadThemeRoots = \array_key_exists('wp_theme_directories', $GLOBALS);
        $themeRoots = $GLOBALS['wp_theme_directories'] ?? null;
        $GLOBALS['wp_theme_directories'] = ["\0"];
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- sets PREG_BAD_UTF8_ERROR on purpose.
        @\preg_match('/./u', "\xff");
        $this->assertSame(\PREG_BAD_UTF8_ERROR, \preg_last_error());
        try {
            $this->request('https://example.org/?key=1');
            $this->assertFalse($isSpanWork, 'the start takes a backtrace');
        } catch (\ValueError $error) {
            $this->assertTrue($isSpanWork, 'a call without a span takes no backtrace: ' . $error->getMessage());
        } finally {
            unset($GLOBALS['wp_theme_directories']);
            if ($hadThemeRoots) {
                $GLOBALS['wp_theme_directories'] = $themeRoots;
            }
        }
        $this->assertSame($isSpanWork ? \PREG_NO_ERROR : \PREG_BAD_UTF8_ERROR, \preg_last_error(), 'the redaction ran');
    }

    #[Test]
    #[DataProvider('urls')]
    public function aPointHasTheServerOfItsSpanAndNothingElseOfTheUrl(string $url, string $full, ?string $address, ?int $port): void
    {
        $this->measured();

        $this->request($url);
        $this->response($url, $this->httpStatus(200));

        $points = $this->points();
        [$span] = $this->clientSpans();
        $this->assertSame([$address, $port], [$span->attributes->get('server.address'), $span->attributes->get('server.port')]);
        if ($address === null) {
            $this->assertSame([], $points, 'server.address is required: no host, no point');

            return;
        }
        $this->assertCount(1, $points);
        $this->assertSame([$address, $port], [$points[0]->attributes->get('server.address'), $points[0]->attributes->get('server.port')]);
        $this->assertSame([], \array_diff(\array_keys($points[0]->attributes->toArray()), self::POINT_KEYS));
        $encoded = \json_encode($points[0]->attributes->toArray(), \JSON_THROW_ON_ERROR);
        foreach (['user', 'secret', 'token', 'REDACTED', '/x', 'path'] as $part) {
            $this->assertStringNotContainsString($part, $encoded);
        }
    }

    #[Test]
    public function aUrlTheSafeApiRefusedIsMeasuredWithTheHostTheCallerGave(): void
    {
        $this->measured();

        $this->request('http://127.0.0.1/x?key=1');
        $this->clock->advance(1_000);
        // wp_safe_remote_*() pass false for a URL they could not validate.
        $this->response(false, new \WP_Error('http_request_failed', 'A valid URL was not provided.'));

        $points = $this->points();
        $this->assertCount(1, $points);
        $this->assertSame(['http.request.method' => 'GET', 'server.address' => '127.0.0.1', 'server.port' => 80, 'error.type' => 'http_request_failed'], $points[0]->attributes->toArray());
        $this->assertSame([1, 0.000001], [$points[0]->count, $points[0]->sum]);
    }

    #[Test]
    #[DataProvider('statusCodes')]
    public function aPointCarriesTheStatusCodeAndTheErrorTypeFromFourHundredUp(int $code, ?string $type): void
    {
        $this->unsampled();

        $this->request('https://example.org/missing');
        $this->response('https://example.org/missing', $this->httpStatus($code));

        $points = $this->points();
        $this->assertCount(1, $points);
        $attributes = $points[0]->attributes;
        $this->assertSame($code, $attributes->get('http.response.status_code'));
        $this->assertSame($type, $attributes->get('error.type'));
        $this->assertSame($type !== null, $attributes->has('error.type'));
    }

    #[Test]
    #[DataProvider('responsesWithoutStatusCode')]
    public function aResponseWithoutAnIntegerStatusCodeGivesAPointWithoutStatusOrError(mixed $response): void
    {
        $this->unsampled();

        $this->request('https://example.org/');
        $this->response('https://example.org/', $response);

        $points = $this->points();
        $this->assertCount(1, $points);
        $this->assertSame(['http.request.method' => 'GET', 'server.address' => 'example.org', 'server.port' => 443], $points[0]->attributes->toArray());
    }

    #[Test]
    #[DataProvider('errorCodes')]
    public function aWpErrorGivesThePointTheErrorTypeOfItsCode(int|string $code, string $type): void
    {
        $this->unsampled();

        $this->request('https://example.org/');
        $this->response('https://example.org/', new \WP_Error($code, 'Message.'));

        $points = $this->points();
        $this->assertCount(1, $points);
        $this->assertSame(['http.request.method' => 'GET', 'server.address' => 'example.org', 'server.port' => 443, 'error.type' => $type], $points[0]->attributes->toArray());
    }

    #[Test]
    public function aStartRefusedWithoutAMeterReadsNoClock(): void
    {
        $reads = 0;
        $this->collector(new SpansLimit(0), $this->countingClock(static function () use (&$reads): void {
            ++$reads;
        }));

        $this->request('https://example.org/');

        $this->assertSame(0, $reads);
    }

    /** @return iterable<string, array{?SpansLimit, bool}> the spans limit, and whether the boot's meter is given */
    public static function consumers(): iterable
    {
        yield 'the span alone' => [new SpansLimit(1), false];
        yield 'the metric alone' => [null, true];
        yield 'the span and the metric' => [new SpansLimit(1), true];
        yield 'the metric and a span refused by the limit' => [new SpansLimit(0), true];
    }

    /**
     * A call a consumer takes reads the clock once at its start, after the limit decided, and once at its end: one
     * read serves both consumers.
     */
    #[Test]
    #[DataProvider('consumers')]
    public function aCallAConsumerTakesReadsTheClockOncePerSide(?SpansLimit $limit, bool $hasMeter): void
    {
        $reads = [];
        $clock = $this->countingClock(static function () use (&$reads, $limit): void {
            $reads[] = $limit?->getDroppedCounts();
        });
        (new HttpCollector($this->hooks, $clock, $limit, new BacktraceFactory(), $hasMeter ? $this->meter : null))->register($this->tracer);

        $this->request('https://example.org/');
        $this->assertSame([$limit?->getDroppedCounts()], $reads, 'one read at the start, after the limit');
        $this->clock->advance(1_000_000);
        $this->response('https://example.org/', $this->httpStatus(200));

        $this->assertCount(2, $reads);
    }

    #[Test]
    public function callsWithTheSameAttributesAreOnePoint(): void
    {
        $this->unsampled();
        $call = function (string $url, mixed $response, int $nanoseconds): void {
            $this->request($url);
            $this->clock->advance($nanoseconds);
            $this->response($url, $response);
        };

        $call('https://a.test/one', $this->httpStatus(200), 1_000_000);
        $call('https://a.test/two?page=2', $this->httpStatus(200), 3_000_000);
        $call('https://b.test/', $this->httpStatus(200), 5_000_000);
        $call('https://a.test/three', $this->httpStatus(404), 7_000_000);

        $points = $this->points();
        $this->assertSame(
            [['a.test', 200, 2, 0.004, 0.001, 0.003], ['b.test', 200, 1, 0.005, 0.005, 0.005], ['a.test', 404, 1, 0.007, 0.007, 0.007]],
            \array_map(static fn (HistogramDataPoint $point): array => [$point->attributes->get('server.address'), $point->attributes->get('http.response.status_code'), $point->count, $point->sum, $point->min, $point->max], $points),
        );
    }

    #[Test]
    public function aCallLaunchedWhileAnotherRunsIsMeasuredWithinIt(): void
    {
        $this->unsampled();

        $this->request('https://outer.test/');
        $this->clock->advance(1_000_000);
        $this->request('https://inner.test/');
        $this->clock->advance(2_000_000);
        $this->response('https://inner.test/', $this->httpStatus(200));
        $this->clock->advance(3_000_000);
        $this->response('https://outer.test/', $this->httpStatus(200));

        $this->assertSame(['inner.test' => 0.002, 'outer.test' => 0.006], $this->sums());
    }

    #[Test]
    public function aCallLaunchedFromPreHttpRequestIsMeasuredBeforeTheOuterOneStarts(): void
    {
        $this->unsampled();
        $this->hooks->addFilterSideEffect('pre_http_request', function (mixed $preempt, mixed $args, mixed $url): void {
            if ($url !== 'https://outer.test/') {
                return;
            }
            $this->clock->advance(1_000_000);
            $this->request('https://inner.test/');
            $this->clock->advance(2_000_000);
            $this->response('https://inner.test/', $this->httpStatus(200));
            $this->clock->advance(3_000_000);
        }, 10, 3);

        $this->request('https://outer.test/');
        $this->clock->advance(4_000_000);
        $this->response('https://outer.test/', $this->httpStatus(204));

        $this->assertSame(['inner.test' => 0.002, 'outer.test' => 0.004], $this->sums());
    }

    #[Test]
    public function theSameUrlNestedIsMeasuredInnermostFirst(): void
    {
        $this->unsampled();

        $this->request('https://same.test/');
        $this->clock->advance(1_000_000);
        $this->request('https://same.test/');
        $this->clock->advance(2_000_000);
        $this->response('https://same.test/', $this->httpStatus(200));
        $this->clock->advance(3_000_000);
        $this->response('https://same.test/', $this->httpStatus(200));

        $points = $this->points();
        $this->assertCount(1, $points);
        $this->assertSame([2, 0.008, 0.002, 0.006], [$points[0]->count, $points[0]->sum, $points[0]->min, $points[0]->max]);
    }

    #[Test]
    public function anEntryNeverClosedAboveTheMatchingOneIsNotMeasured(): void
    {
        $this->unsampled();

        $this->request('https://a.test/');
        $this->request('https://b.test/');
        $this->clock->advance(1_000_000);
        $this->response('https://a.test/', $this->httpStatus(200));
        $this->response('https://b.test/', $this->httpStatus(200));

        $this->assertSame(['a.test' => 0.001], $this->sums());
    }

    #[Test]
    #[DataProvider('neverClosedDepths')]
    public function theStackPastItsBoundMeasuresTheEntryItCloses(int $depth, bool $pairs): void
    {
        $this->unsampled();

        $this->request('https://outer.test/');
        for ($index = 0; $index < $depth; ++$index) {
            $this->request('https://never-closed-' . $index . '.test/');
        }
        $this->response('https://outer.test/', $this->httpStatus(200));

        $this->assertSame([$pairs ? 'outer.test' : 'never-closed-' . ($depth - 1) . '.test'], \array_keys($this->sums()));
    }

    #[Test]
    public function anInvalidUrlClosesTheTopEntryWithoutAPointAndTheOuterOneIsMeasured(): void
    {
        $this->unsampled();

        $this->request('https://outer.test/');
        $this->clock->advance(1_000_000);
        $this->request('not a url');
        $this->response(false, new \WP_Error('http_request_failed', 'A valid URL was not provided.'));
        $this->clock->advance(1_000_000);
        $this->response('https://outer.test/', $this->httpStatus(200));

        $this->assertSame(['outer.test' => 0.002], $this->sums());
    }

    #[Test]
    public function aResponseWithoutARequestOrARequestNeverEndedIsNotMeasured(): void
    {
        $this->unsampled();

        $this->response('https://example.org/', $this->httpStatus(200));
        $this->response(false, new \WP_Error('http_request_failed', 'A valid URL was not provided.'));
        $this->request('https://never-ended.test/');

        $this->assertSame([], $this->points());
    }

    #[Test]
    public function aFailingStartIsNotMeasuredAndKeepsThePairingAligned(): void
    {
        $this->unsampled($this->failingClock());

        $this->request('https://outer.test/');
        $this->failedRequest('https://inner.test/');
        $this->clock->advance(1_000_000);
        $this->response(false, new \WP_Error('http_request_failed', 'A valid URL was not provided.'));
        $this->response('https://outer.test/', $this->httpStatus(200));

        $this->assertSame(['outer.test' => 0.001], $this->sums());
    }

    #[Test]
    public function aStringableUrlIsMeasuredAndOneThatFailsKeepsThePairingAligned(): void
    {
        $this->unsampled();

        $this->request('https://x.test/');
        $this->clock->advance(1_000_000);
        $this->request(new class () implements \Stringable {
            public function __toString(): string
            {
                return 'https://x.test/';
            }
        });
        $this->clock->advance(2_000_000);
        $this->response('https://x.test/', $this->httpStatus(500));
        try {
            $this->request(new class () implements \Stringable {
                public function __toString(): string
                {
                    throw new \RuntimeException('No URL.');
                }
            });
            $this->fail('the cast failed');
        } catch (\RuntimeException $exception) {
            $this->assertSame('No URL.', $exception->getMessage());
        }
        $this->response(false, new \WP_Error('http_request_failed', 'A valid URL was not provided.'));
        $this->clock->advance(3_000_000);
        $this->response('https://x.test/', $this->httpStatus(200));

        $this->assertSame(
            [[500, 0.002], [200, 0.006]],
            \array_map(static fn (HistogramDataPoint $point): array => [$point->attributes->get('http.response.status_code'), $point->sum], $this->points()),
        );
    }

    #[Test]
    public function anotherDebugContextIsNotAnEndOfTheMeasurement(): void
    {
        $this->unsampled();

        $this->request('https://example.org/');
        $this->clock->advance(1_000_000);
        $this->response('https://example.org/', ['curl'], 'transports_list');
        $this->clock->advance(1_000_000);
        $this->response('https://example.org/', $this->httpStatus(200));

        $this->assertSame(['example.org' => 0.002], $this->sums());
    }

    #[Test]
    #[DataProvider('preemptiveValues')]
    public function anInterceptedCallIsNotMeasured(mixed $preempt): void
    {
        $this->measured();

        $this->request('https://mocked.test/', preempt: $preempt);
        $this->response('https://mocked.test/', $this->httpStatus(200));

        $this->assertSame([], $this->points());
    }

    #[Test]
    public function anEndedTracerMeasuresNothing(): void
    {
        $this->unsampled();
        $this->request('https://before.test/');
        $this->tracer->end();

        $this->response('https://before.test/', $this->httpStatus(200));
        $this->request('https://after.test/');
        $this->response('https://after.test/', $this->httpStatus(200));

        $this->assertSame([], $this->points());
    }

    #[Test]
    public function aClockThatStepsBackRecordsZero(): void
    {
        $this->unsampled();

        $this->request('https://example.org/');
        $this->clock->advance(-5_000_000);
        $this->response('https://example.org/', $this->httpStatus(200));

        $points = $this->points();
        $this->assertCount(1, $points);
        $this->assertSame([1, 0.0, 0.0, 0.0], [$points[0]->count, $points[0]->sum, $points[0]->min, $points[0]->max]);
    }

    #[Test]
    public function callsToMoreHostsThanTheLimitOverflowWithoutTouchingTheSpans(): void
    {
        $this->measured(new SpansLimit(3000));
        $calls = MetricAggregator::CARDINALITY_LIMIT;

        for ($index = 0; $index < $calls; ++$index) {
            $this->request('https://h' . $index . '.test/');
            $this->response('https://h' . $index . '.test/', $this->httpStatus(200));
        }

        $points = $this->points();
        $this->assertCount(MetricAggregator::CARDINALITY_LIMIT, $points);
        $this->assertSame('h' . ($calls - 2) . '.test', $points[$calls - 2]->attributes->get('server.address'));
        $this->assertSame(['otel.metric.overflow' => true], $points[$calls - 1]->attributes->toArray());
        $this->assertSame($calls, \array_sum(\array_map(static fn (HistogramDataPoint $point): int => $point->count, $points)));
        $spans = $this->clientSpans();
        $this->assertCount($calls, $spans);
        $this->assertCount($calls, \array_unique(\array_map(static fn (SpanData $span): mixed => $span->attributes->get('server.address'), $spans)));
    }

    #[Test]
    public function withoutAConsumerNoHookIsAdded(): void
    {
        (new HttpCollector($this->hooks, $this->clock, null, new BacktraceFactory()))->register($this->tracer);

        $this->assertSame([], $this->hooks->priorities('pre_http_request'));
        $this->assertSame([], $this->hooks->priorities('http_api_debug'));
    }

    #[Test]
    public function theHistogramIsCreatedWithTheCollectorAndSharedByASecondOne(): void
    {
        $this->assertSame(SpanMetricsProcessor::EXPLICIT_BUCKET_BOUNDARIES, HttpCollector::EXPLICIT_BUCKET_BOUNDARIES);
        $this->assertCount(14, HttpCollector::EXPLICIT_BUCKET_BOUNDARIES);
        new HttpCollector($this->hooks, $this->clock, null, new BacktraceFactory(), $this->meter);

        $instrument = $this->meter->createHistogram('http.client.request.duration', HttpCollector::EXPLICIT_BUCKET_BOUNDARIES, 's')->instrument;
        $this->assertSame(['http.client.request.duration', 's', 'Duration of HTTP client requests.', SpanMetricsProcessor::EXPLICIT_BUCKET_BOUNDARIES], [$instrument->name, $instrument->unit, $instrument->description, $instrument->explicitBucketBoundaries]);
        try {
            $this->meter->createHistogram('http.client.request.duration', HttpCollector::EXPLICIT_BUCKET_BOUNDARIES, 'ms');
            $this->fail('the instrument was created again');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('"http.client.request.duration" already exists', $exception->getMessage());
        }

        // Two collectors on one meter and one hook seam: one instrument, both measurements in one series.
        $this->measured(null);
        $this->measured(null);
        $this->request('https://example.org/');
        $this->response('https://example.org/', $this->httpStatus(200));

        $points = $this->points();
        $this->assertCount(1, $points);
        $this->assertSame(2, $points[0]->count);
    }

    /**
     * A collector writing the trace context, the spans limit given unless $limit is null.
     *
     * @param ?list<string> $targets
     */
    private function propagating(?SpansLimit $limit = new SpansLimit(), ?array $targets = null, ?Meter $meter = null): HttpCollector
    {
        $collector = new HttpCollector($this->hooks, $this->clock, $limit, new BacktraceFactory(), $meter, new TraceContextPropagator(), $targets);
        $collector->register($this->tracer);

        return $collector;
    }

    /**
     * A call as WP_Http::request() fires its hooks: http_request_args, then pre_http_request with the arguments it
     * returned.
     *
     * @param array<string, mixed> $args
     * @return mixed the arguments http_request_args returned
     */
    private function call(mixed $url, mixed $args = ['method' => 'GET', 'headers' => []]): mixed
    {
        $filtered = $this->hooks->fire('http_request_args', null, $args, $url);
        $this->hooks->fire('pre_http_request', null, false, $filtered, $url);

        return $filtered;
    }

    /** @return string the span id of the traceparent the arguments carry, after checking the trace id and the flags */
    private function headerSpanId(mixed $args, string $flags = '01'): string
    {
        $this->assertIsArray($args);
        $this->assertIsArray($args['headers']);
        $traceparent = $args['headers']['traceparent'] ?? null;
        $this->assertIsString($traceparent);
        $this->assertMatchesRegularExpression('/^00-' . $this->tracer->getTraceId()->toString() . '-[0-9a-f]{16}-' . $flags . '\z/', $traceparent);

        return \substr($traceparent, 36, 16);
    }

    #[Test]
    public function theHeaderIsWrittenLastIntoTheArguments(): void
    {
        $this->propagating();

        $this->assertSame([\PHP_INT_MAX], $this->hooks->priorities('http_request_args'));
        $this->assertSame([2], $this->hooks->acceptedArgs('http_request_args'));
        $args = $this->call('https://api.example.com/v1', ['method' => 'POST', 'headers' => ['Accept' => 'application/json'], 'body' => 'x']);

        $this->assertIsArray($args);
        $this->assertSame('POST', $args['method']);
        $this->assertSame('x', $args['body']);
        $this->assertIsArray($args['headers']);
        $this->assertSame(['Accept', 'traceparent'], \array_keys($args['headers']), 'no tracestate for a trace without one');
        $this->assertSame('application/json', $args['headers']['Accept']);
        $this->headerSpanId($args);
    }

    /** @return iterable<string, array{mixed}> */
    public static function headersMadeAnArray(): iterable
    {
        yield 'null' => [null];
        yield 'an empty string' => [''];
        yield 'an empty array' => [[]];
    }

    /** What core makes an array a few lines later, and a missing key, which wp_parse_args() never leaves. */
    #[Test]
    #[DataProvider('headersMadeAnArray')]
    public function headersThatCoreMakesAnArrayGetTheHeader(mixed $headers): void
    {
        $this->propagating();

        $args = $this->call('https://example.org/', ['method' => 'GET', 'headers' => $headers]);

        $this->assertIsArray($args);
        $this->assertIsArray($args['headers']);
        $this->assertSame(['traceparent'], \array_keys($args['headers']));
        $this->headerSpanId($args);
        $this->assertIsArray($missing = $this->call('https://example.org/', ['method' => 'GET']));
        $this->headerSpanId($missing);
    }

    /** @return iterable<string, array{mixed}> */
    public static function argumentsLeftAlone(): iterable
    {
        yield 'string headers' => [['method' => 'GET', 'headers' => "Accept: text/html\r\ntraceparent: 00-x"]];
        yield 'object headers' => [['method' => 'GET', 'headers' => new \ArrayObject(['Accept' => 'text/html'])]];
        yield 'integer headers' => [['method' => 'GET', 'headers' => 0]];
        yield 'false headers' => [['method' => 'GET', 'headers' => false]];
        yield 'arguments that are a string' => ['method=GET'];
        yield 'arguments that are null' => [null];
    }

    #[Test]
    #[DataProvider('argumentsLeftAlone')]
    public function argumentsItCannotWriteAreReturnedAsTheyAre(mixed $args): void
    {
        $this->propagating();

        $this->assertSame($args, $this->hooks->fire('http_request_args', null, $args, 'https://example.org/'));
    }

    /** OTel's Guzzle and PSR-18 instrumentations remove every field first; W3C: the parent is the caller's operation. */
    #[Test]
    public function fieldsAlreadyThereAreReplacedWhateverTheirCase(): void
    {
        $this->propagating();
        $foreign = '00-' . $this->tracer->getTraceId()->toString() . '-1111111111111111-01';

        $args = $this->call('https://example.org/', ['headers' => ['Traceparent' => $foreign, 'TRACESTATE' => 'a=b', 'tracestate' => 'c=d', 'X-Other' => 'kept', 0 => 'Legacy: kept', 'x-traceparent' => 'kept']]);

        $this->assertIsArray($args);
        $this->assertIsArray($args['headers']);
        $this->assertSame(['X-Other', 0, 'x-traceparent', 'traceparent'], \array_keys($args['headers']));
        $this->assertNotSame('1111111111111111', $this->headerSpanId($args));
    }

    #[Test]
    public function aTraceWithStateSendsItBesideTheTraceparent(): void
    {
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true, null, TraceState::fromString('vendor=opaque,other=2'));
        $this->tracer->startSpan('GET single.post', SpanKind::Server, 9_000_000_000);
        $this->propagating();

        $args = $this->call('https://example.org/', ['headers' => ['TraceState' => 'stale=1']]);

        $this->assertIsArray($args);
        $this->assertIsArray($args['headers']);
        $this->assertSame(['traceparent', 'tracestate'], \array_keys($args['headers']));
        $this->assertSame('vendor=opaque,other=2', $args['headers']['tracestate']);
    }

    /** The OTel SDK's rule: a new span id for every call, whether or not it makes a span. */
    #[Test]
    public function eachCallGetsANewSpanId(): void
    {
        $this->propagating();

        $first = $this->headerSpanId($this->call('https://example.org/'));
        $second = $this->headerSpanId($this->call('https://example.org/'));

        $this->assertNotSame($first, $second);
    }

    /** The standard link: the callee's root is the child of the caller's client span. */
    #[Test]
    public function theSpanTakesTheIdItsHeaderCarries(): void
    {
        $this->propagating();

        $args = $this->call('https://example.org/a');
        $this->response('https://example.org/a', $this->httpStatus(200));
        $other = $this->call('https://example.org/b');
        $this->response('https://example.org/b', $this->httpStatus(200));

        $spans = $this->exported();
        $this->assertCount(2, $spans);
        $this->assertSame([$this->headerSpanId($args), $this->headerSpanId($other)], [$spans[0]->spanId->toString(), $spans[1]->spanId->toString()]);
    }

    /** No span on either side when the callee is parent-based; the header goes all the same. */
    #[Test]
    public function anUnsampledTraceSendsFlags00(): void
    {
        $this->tracer = new Tracer($this->clock, TraceId::generate(), false);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET single.post', SpanKind::Server, 9_000_000_000);
        $this->propagating(null);

        $args = $this->call('https://example.org/');
        $this->response('https://example.org/', $this->httpStatus(200));

        $this->headerSpanId($args, '00');
        $this->assertSame([], $this->hooks->priorities('pre_http_request'), 'the header is all it does');
        $this->assertSame(['GET single.post'], $this->names());
    }

    /** The header names a span that is never exported; the root's dropped count says why. */
    #[Test]
    public function aSpanTheLimitRefusesStillSendsTheHeader(): void
    {
        $this->propagating(new SpansLimit(0));

        $args = $this->call('https://example.org/');
        $this->response('https://example.org/', $this->httpStatus(200));

        $this->headerSpanId($args);
        $this->assertSame([], $this->exported());
    }

    /**
     * Answered in place of the network: the header is in the arguments the callbacks see, no span, and the id is
     * dropped, so the same arguments sent again later do not name a span with it.
     */
    #[Test]
    public function aPreemptedCallDropsItsId(): void
    {
        $this->propagating();

        $args = $this->hooks->fire('http_request_args', null, ['headers' => []], 'https://example.org/');
        $this->hooks->fire('pre_http_request', null, ['response' => ['code' => 200]], $args, 'https://example.org/');
        $this->hooks->fire('pre_http_request', null, false, $args, 'https://example.org/');
        $this->response('https://example.org/', $this->httpStatus(200));

        $spans = $this->exported();
        $this->assertCount(1, $spans, 'only the call sent again');
        $this->assertNotSame($this->headerSpanId($args), $spans[0]->spanId->toString());
    }

    /** One launched from another's pre_http_request callback: each has its own arguments, so its own id. */
    #[Test]
    public function aNestedCallKeepsItsOwnId(): void
    {
        $this->propagating();

        $outer = $this->hooks->fire('http_request_args', null, ['headers' => []], 'https://outer.example/');
        $inner = $this->call('https://inner.example/');
        $this->response('https://inner.example/', $this->httpStatus(200));
        $this->hooks->fire('pre_http_request', null, false, $outer, 'https://outer.example/');
        $this->clock->advance(1_000_000);
        $this->response('https://outer.example/', $this->httpStatus(200));

        $ids = [];
        foreach ($this->exported() as $span) {
            $ids[$span->attributes->get('server.address')] = $span->spanId->toString();
        }
        $this->assertSame(['inner.example' => $this->headerSpanId($inner), 'outer.example' => $this->headerSpanId($outer)], $ids);
    }

    /** A later callback that writes its own traceparent: the span no longer matches what leaves, it takes another id. */
    #[Test]
    public function aHeaderRewrittenLaterLeavesTheSpanAnotherId(): void
    {
        $this->propagating();
        $args = $this->hooks->fire('http_request_args', null, ['headers' => []], 'https://example.org/');
        $issued = $this->headerSpanId($args);
        $this->assertIsArray($args);
        $this->assertIsArray($args['headers']);
        $rewritten = '00-' . $this->tracer->getTraceId()->toString() . '-2222222222222222-01';
        $args['headers']['traceparent'] = $rewritten;

        $this->hooks->fire('pre_http_request', null, false, $args, 'https://example.org/');
        $this->response('https://example.org/', $this->httpStatus(200));

        [$span] = $this->exported();
        $this->assertNotContains($span->spanId->toString(), [$issued, '2222222222222222']);
    }

    /** A later callback that only re-keys the headers leaves the value the collector issued: the span keeps its id. */
    #[Test]
    public function aHeaderOnlyReKeyedKeepsItsId(): void
    {
        $this->propagating();
        $args = $this->hooks->fire('http_request_args', null, ['headers' => ['Accept' => 'text/html']], 'https://example.org/');
        $issued = $this->headerSpanId($args);
        $this->assertIsArray($args);
        $this->assertIsArray($args['headers']);
        $headers = [];
        foreach ($args['headers'] as $name => $value) {
            $headers[\ucfirst((string) $name)] = $value;
        }
        $args['headers'] = $headers;
        $this->assertArrayHasKey('Traceparent', $args['headers']);

        $this->hooks->fire('pre_http_request', null, false, $args, 'https://example.org/');
        $this->response('https://example.org/', $this->httpStatus(200));

        [$span] = $this->exported();
        $this->assertSame($issued, $span->spanId->toString());
    }

    /** The issued value under another header's name is no traceparent: the span takes another id. */
    #[Test]
    public function theIssuedValueUnderAnotherNameNamesNoSpan(): void
    {
        $this->propagating();
        $args = $this->hooks->fire('http_request_args', null, ['headers' => []], 'https://example.org/');
        $issued = $this->headerSpanId($args);
        $this->assertIsArray($args);
        $this->assertIsArray($args['headers']);
        $args['headers'] = ['x-traceparent-copy' => $args['headers']['traceparent']];

        $this->hooks->fire('pre_http_request', null, false, $args, 'https://example.org/');
        $this->response('https://example.org/', $this->httpStatus(200));

        [$span] = $this->exported();
        $this->assertNotSame($issued, $span->spanId->toString());
    }

    /** A traceparent written by anyone else, even with the trace's id, never names the span. */
    #[Test]
    public function aForeignTraceparentNeverNamesTheSpan(): void
    {
        $this->collector();
        $foreign = '00-' . $this->tracer->getTraceId()->toString() . '-3333333333333333-01';

        $this->request('https://example.org/', ['headers' => ['traceparent' => $foreign]]);
        $this->response('https://example.org/', $this->httpStatus(200));

        [$span] = $this->exported();
        $this->assertNotSame('3333333333333333', $span->spanId->toString());
        $this->assertFalse($this->hooks->has('http_request_args'), 'no propagator, no filter');
    }

    /** Only arguments that are an array are read back: an object holding the issued header names no span. */
    #[Test]
    public function argumentsThatAreNoArrayNameNoSpan(): void
    {
        $this->propagating();
        $args = $this->hooks->fire('http_request_args', null, ['headers' => []], 'https://example.org/');
        $this->assertIsArray($args);

        $this->hooks->fire('pre_http_request', null, false, new \ArrayObject($args), 'https://example.org/');
        $this->response('https://example.org/', $this->httpStatus(200));

        [$span] = $this->exported();
        $this->assertNotSame($this->headerSpanId($args), $span->spanId->toString());
    }

    /** The issued ids are bounded as the open entries are: past the bound the oldest goes. */
    #[Test]
    public function idsNeverTakenAreBounded(): void
    {
        $this->propagating();
        $issued = [];
        for ($index = 0; $index <= self::MAX_DEPTH; ++$index) {
            $issued[] = $this->hooks->fire('http_request_args', null, ['headers' => []], 'https://h' . $index . '.test/');
        }

        foreach ([0, 1, self::MAX_DEPTH] as $index) {
            $this->hooks->fire('pre_http_request', null, false, $issued[$index], 'https://h' . $index . '.test/');
            $this->response('https://h' . $index . '.test/', $this->httpStatus(200));
        }

        $ids = [];
        foreach ($this->exported() as $span) {
            $ids[$span->attributes->get('server.address')] = $span->spanId->toString();
        }
        $this->assertNotSame($this->headerSpanId($issued[0]), $ids['h0.test'], 'the oldest went');
        $this->assertSame($this->headerSpanId($issued[1]), $ids['h1.test']);
        $this->assertSame($this->headerSpanId($issued[self::MAX_DEPTH]), $ids['h' . self::MAX_DEPTH . '.test']);
    }

    #[Test]
    public function anIdNamesOneSpanAtMost(): void
    {
        $this->propagating();
        $args = $this->hooks->fire('http_request_args', null, ['headers' => []], 'https://example.org/');

        for ($index = 0; $index < 2; ++$index) {
            $this->hooks->fire('pre_http_request', null, false, $args, 'https://example.org/');
            $this->response('https://example.org/', $this->httpStatus(200));
        }

        $spans = $this->exported();
        $this->assertCount(2, $spans);
        $this->assertCount(1, \array_filter($spans, fn (SpanData $span): bool => $span->spanId->toString() === $this->headerSpanId($args)));
    }

    /** Nothing once the tracer has ended: the package's own exports through the HTTP API carry no header. */
    #[Test]
    public function nothingIsWrittenOnceTheTracerHasEnded(): void
    {
        $this->propagating();
        $this->tracer->end();

        $this->assertSame(['headers' => []], $this->hooks->fire('http_request_args', null, ['headers' => []], 'https://example.org/'));
    }

    #[Test]
    public function withoutAPropagatorNoFilterIsAdded(): void
    {
        $this->collector();

        $this->assertFalse($this->hooks->has('http_request_args'));
    }

    /** The header alone: no span, no measurement, and no other hook. */
    #[Test]
    public function theHeaderAloneAddsTheFilterAlone(): void
    {
        $this->propagating(null);

        $this->assertTrue($this->hooks->has('http_request_args'));
        $this->assertFalse($this->hooks->has('pre_http_request'));
        $this->assertFalse($this->hooks->has('http_api_debug'));
    }

    #[Test]
    public function anEmptyListOfTargetsAddsNoFilter(): void
    {
        $this->propagating(targets: []);

        $this->assertFalse($this->hooks->has('http_request_args'));
        $this->assertTrue($this->hooks->has('pre_http_request'), 'the spans stay');
    }

    /** A URL object, which WordPress casts in its first string function. */
    private static function stringable(string $url): \Stringable
    {
        return new readonly class ($url) implements \Stringable {
            public function __construct(private string $url)
            {
            }

            public function __toString(): string
            {
                return $this->url;
            }
        };
    }

    /** @return iterable<string, array{list<string>, mixed, bool}> */
    public static function targets(): iterable
    {
        yield 'the host listed' => [['api.example.com'], 'https://api.example.com/v1?x=1', true];
        yield 'another host' => [['api.example.com'], 'https://example.com/', false];
        yield 'a subdomain of a target' => [['example.com'], 'https://api.example.com/', false];
        yield 'a parent of a target' => [['api.example.com'], 'https://example.com/', false];
        yield 'a host that ends like a target' => [['example.com'], 'https://badexample.com/', false];
        yield 'the port left out' => [['localhost'], 'http://localhost:8080/wp-cron.php', true];
        yield 'the scheme left out' => [['example.org'], 'ftp://example.org/', true];
        yield 'a capital in the URL' => [['api.example.com'], 'https://API.Example.COM/', true];
        yield 'a capital in the target' => [['API.Example.com'], 'https://api.example.com/', true];
        yield 'credentials in the URL' => [['example.org'], 'https://user:pass@example.org/', true];
        yield 'a target among others' => [['a.test', 'example.org', 'b.test'], 'https://example.org/', true];
        yield 'an IPv6 literal' => [['[::1]'], 'http://[::1]:8080/', true];
        yield 'spaces around the URL' => [['example.org'], " https://example.org/\n", true];
        yield 'a Stringable URL' => [['example.org'], self::stringable('https://example.org/'), true];
        yield 'a URL without a host' => [['example.org'], '/wp-cron.php', false];
        yield 'an empty URL' => [['example.org'], '', false];
        yield 'a URL that is no string' => [['example.org'], 42, false];
        yield 'an unparsable URL' => [['example.org'], 'http:///example.org', false];
    }

    /** Sentry PHP's test: the host of the URL the call was given, equal to a target; in lowercase here. */
    #[Test]
    #[DataProvider('targets')]
    public function onlyACallToATargetGetsTheHeader(array $targets, mixed $url, bool $isSent): void
    {
        $this->propagating(targets: $targets);

        $args = $this->hooks->fire('http_request_args', null, ['headers' => ['Traceparent' => 'kept']], $url);

        $this->assertIsArray($args);
        $this->assertIsArray($args['headers']);
        $this->assertSame($isSent ? ['traceparent'] : ['Traceparent'], \array_keys($args['headers']), 'a call outside the targets keeps what it had');
    }

    /** Without a list every call gets it, a URL WordPress will refuse included. */
    #[Test]
    public function withoutTargetsAUrlWithoutAHostGetsTheHeader(): void
    {
        $this->propagating();

        $this->headerSpanId($this->hooks->fire('http_request_args', null, ['headers' => []], '/wp-cron.php'));
        $this->headerSpanId($this->hooks->fire('http_request_args', null, ['headers' => []], null));
    }

    /** The URL WordPress hands the filter is the caller's: http_request_args receives two arguments, the second optional. */
    #[Test]
    public function aFilterCalledWithTheArgumentsAloneStillWrites(): void
    {
        $this->propagating();

        $this->headerSpanId($this->hooks->fire('http_request_args', \PHP_INT_MAX, ['headers' => []]));
    }

    /** The metric alone: the header is written, and no id is kept for a span that will never be made. */
    #[Test]
    public function aMeasuredCallWithoutSpanGetsTheHeader(): void
    {
        $collector = $this->propagating(null, null, $this->meter);

        $this->headerSpanId($this->hooks->fire('http_request_args', null, ['headers' => []], 'https://example.org/'));
        $read = \Closure::bind(static fn (HttpCollector $collector): array => $collector->spanIds, null, HttpCollector::class);
        $this->assertSame([], $read($collector), 'no id kept between the header and the call');
        $args = $this->call('https://example.org/');
        $this->response('https://example.org/', $this->httpStatus(200));

        $this->headerSpanId($args);
        $this->assertSame(['GET single.post'], $this->names());
    }

    /**
     * A collector with the http channel's recorder, and the consumers given; the recorder's records are read by
     * channelRecords().
     */
    private function channel(?SpansLimit $limit = null, ?Meter $meter = null, bool $messages = true): HttpCollector
    {
        $logger = new Logger();
        $this->channelProcessor = new RecordingLogRecordProcessor();
        $logger->addLogRecordProcessor($this->channelProcessor);
        $this->channels = new ChannelLogger(new Rescue(), $this->clock, $logger, $this->tracer);
        $collector = new HttpCollector($this->hooks, $this->clock, $limit, new BacktraceFactory(), $meter, logger: $this->channels, sanitizer: new ExceptionMessageSanitizer($messages));
        $collector->register($this->tracer);

        return $collector;
    }

    /** @return list<LogRecord> the records of the http channel, once its recorder ended */
    private function channelRecords(): array
    {
        $this->assertInstanceOf(ChannelLogger::class, $this->channels);
        $this->assertInstanceOf(RecordingLogRecordProcessor::class, $this->channelProcessor);
        $this->channels->end();

        return $this->channelProcessor->records;
    }

    /**
     * http_api_debug as WP_Http::request() fires it, with the request arguments given.
     *
     * @param array<string, mixed> $args
     */
    private function debug(mixed $url, mixed $response, array $args = ['method' => 'GET']): void
    {
        $this->hooks->fire('http_api_debug', null, $response, 'response', 'WpOrg\Requests\Requests', $args, $url);
    }

    #[Test]
    public function theChannelAloneListensToBothEndsOfACall(): void
    {
        $this->channel();

        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('pre_http_request'), 'armed: the start knows the host a refused URL loses');
        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('http_api_debug'));
        $this->assertSame([5], $this->hooks->acceptedArgs('http_api_debug'));
    }

    #[Test]
    public function aUrlTheSafeApiRefusedKeepsTheHostTheCallerGave(): void
    {
        $this->channel();

        $this->request('HTTP://127.0.0.1/wp-admin/?key=planted', ['method' => 'GET']);
        $this->debug(false, new \WP_Error('http_request_failed', 'A valid URL was not provided.'));
        $this->request('https://other.example/', ['method' => 'GET']);
        $this->debug(false, new \WP_Error('http_request_failed', 'A valid URL was not provided.'));
        $records = $this->channelRecords();

        $this->assertSame(['A valid URL was not provided.: GET 127.0.0.1', 'A valid URL was not provided.: GET other.example'], \array_map(static fn (LogRecord $record): string => $record->body, $records), 'two hosts, two failures');
        $this->assertSame(['http.request.method' => 'GET', 'server.address' => '127.0.0.1', 'server.port' => 80, 'url.full' => 'http://127.0.0.1/wp-admin/?key=REDACTED', 'error.type' => 'http_request_failed'], $records[0]->attributes->toArray());
    }

    /** An intercepted call pushes nothing; an end whose start the collector never saw is still read. */
    #[Test]
    public function anEndWithoutItsStartIsStillAFailure(): void
    {
        $this->channel();

        $this->request('https://mocked.example/', ['method' => 'GET'], ['response' => ['code' => 500, 'message' => 'mocked']]);
        $this->debug('https://api.example.com/', new \WP_Error('http_request_failed', 'refused'));
        $records = $this->channelRecords();

        $this->assertCount(1, $records);
        $this->assertSame('refused: GET api.example.com', $records[0]->body);
    }

    #[Test]
    public function withoutTheChannelNorAConsumerNothingListens(): void
    {
        (new HttpCollector($this->hooks, $this->clock, null, new BacktraceFactory()))->register($this->tracer);

        $this->assertSame([], $this->hooks->priorities('pre_http_request'));
        $this->assertSame([], $this->hooks->priorities('http_api_debug'));
    }

    /**
     * @return iterable<string, array{mixed, ?Severity, ?string}> the response (a WP_Error comes as a closure building
     *                                                           it: providers run before the stub is required), the
     *                                                           severity of its record (none for no record), its error.type
     */
    public static function outcomes(): iterable
    {
        yield 'a WP_Error' => [static fn (): \WP_Error => new \WP_Error('http_request_failed', 'cURL error 7: Failed to connect'), Severity::Error, 'http_request_failed'];
        yield 'a WP_Error without a code' => [static fn (): \WP_Error => new \WP_Error(), Severity::Error, '_OTHER'];
        yield 'a 500' => [['response' => ['code' => 500, 'message' => 'Internal Server Error']], Severity::Error, '500'];
        yield 'a 503' => [['response' => ['code' => 503, 'message' => 'Service Unavailable']], Severity::Error, '503'];
        yield 'a 599' => [['response' => ['code' => 599, 'message' => '']], Severity::Error, '599'];
        yield 'a 499' => [['response' => ['code' => 499, 'message' => '']], Severity::Warn, '499'];
        yield 'a 404' => [['response' => ['code' => 404, 'message' => 'Not Found']], Severity::Warn, '404'];
        yield 'a 400' => [['response' => ['code' => 400, 'message' => 'Bad Request']], Severity::Warn, '400'];
        yield 'a 399' => [['response' => ['code' => 399, 'message' => '']], null, null];
        yield 'a 302' => [['response' => ['code' => 302, 'message' => 'Found']], null, null];
        yield 'a 200' => [['response' => ['code' => 200, 'message' => 'OK']], null, null];
        yield 'a call without a status (non-blocking)' => [['response' => ['code' => false, 'message' => false]], null, null];
        yield 'a status that is a string' => [['response' => ['code' => '500', 'message' => 'Internal Server Error']], null, null];
        yield 'a response that is no array' => ['response', null, null];
        yield 'the site\'s own block list' => [static fn (): \WP_Error => new \WP_Error('http_request_not_executed', 'User has blocked requests through HTTP.'), null, null];
        yield 'airplane mode' => [static fn (): \WP_Error => new \WP_Error('airplane_mode_enabled', 'Airplane Mode is enabled'), null, null];
    }

    #[Test]
    #[DataProvider('outcomes')]
    public function eachOutcomeHasItsSeverity(mixed $response, ?Severity $severity, ?string $type): void
    {
        $this->channel();

        $this->debug('https://api.example.com/v1', $response instanceof \Closure ? $response() : $response);
        $records = $this->channelRecords();

        if (!$severity instanceof Severity) {
            $this->assertSame([], $records);

            return;
        }
        $this->assertCount(1, $records);
        $this->assertSame($severity, $records[0]->severity);
        $this->assertSame($severity->toPsr3(), $records[0]->severityText);
        $this->assertSame($type, $records[0]->attributes->get('error.type'));
        $this->assertSame('http', $records[0]->scopeName);
    }

    #[Test]
    public function aWpErrorIsItsMessageMethodAndHost(): void
    {
        $this->channel();
        $root = $this->tracer->getRootSpan();

        $this->debug('https://api.example.com:8443/v1/items', new \WP_Error('http_request_failed', 'cURL error 28: Operation timed out after 5001 milliseconds'), ['method' => 'post']);
        [$record] = $this->channelRecords();

        $this->assertSame('cURL error 28: Operation timed out after 5001 milliseconds: POST api.example.com', $record->body);
        $this->assertSame([
            'http.request.method' => 'POST',
            'server.address' => 'api.example.com',
            'server.port' => 8443,
            'url.full' => 'https://api.example.com:8443/v1/items',
            'error.type' => 'http_request_failed',
        ], $record->attributes->toArray(), 'no status for a call that got no answer');
        $this->assertTrue($root->getSpanId()->equals($record->spanId ?? SpanId::generate()), 'no span: the innermost open span');
        $this->assertSame(10_000_000_000, $record->epochNanos);
    }

    #[Test]
    public function aStatusIsItsCodeAndReasonPhrase(): void
    {
        $this->channel();

        $this->debug('http://api.example.com/v1', ['response' => ['code' => 503, 'message' => 'Service Unavailable']]);
        $this->debug('http://api.example.com:80/v1', ['response' => ['code' => 404, 'message' => '']], ['method' => 'GET']);
        $records = $this->channelRecords();

        $this->assertSame('503 Service Unavailable: GET api.example.com', $records[0]->body);
        $this->assertSame(['http.request.method' => 'GET', 'server.address' => 'api.example.com', 'server.port' => 80, 'url.full' => 'http://api.example.com/v1', 'http.response.status_code' => 503, 'error.type' => '503'], $records[0]->attributes->toArray());
        $this->assertSame('404: GET api.example.com', $records[1]->body, 'no reason phrase');
    }

    #[Test]
    public function anUnknownMethodIsHttpInTheBody(): void
    {
        $this->channel();

        $this->debug('https://cdn.example.com/', new \WP_Error('http_request_failed', 'refused'), ['method' => 'PURGE']);
        $this->debug('https://cdn.example.com/', new \WP_Error('http_request_failed', 'refused'), ['headers' => []]);
        $records = $this->channelRecords();

        $this->assertSame('refused: HTTP cdn.example.com', $records[0]->body);
        $this->assertSame('_OTHER', $records[0]->attributes->get('http.request.method'));
        $this->assertFalse($records[0]->attributes->has('http.request.method_original'), 'the original method stays on the span');
        $this->assertSame('refused: GET cdn.example.com', $records[1]->body, 'GET when the arguments give no method');
    }

    #[Test]
    public function aUrlWordPressRejectedHasNoServer(): void
    {
        $this->channel();

        $this->debug(false, new \WP_Error('http_request_failed', 'A valid URL was not provided.'));
        $this->debug('', new \WP_Error('http_request_failed', 'A valid URL was not provided.'), ['method' => 'POST']);
        $records = $this->channelRecords();

        $this->assertSame('A valid URL was not provided.: GET', $records[0]->body);
        $this->assertSame(['http.request.method' => 'GET', 'error.type' => 'http_request_failed'], $records[0]->attributes->toArray());
        $this->assertSame('A valid URL was not provided.: POST', $records[1]->body, 'another method, another failure');
    }

    #[Test]
    public function aFailureIsItsMethodServerAndType(): void
    {
        $this->channel();

        for ($index = 0; $index < 300; ++$index) {
            $this->debug('https://api.example.com/v1/items/' . $index . '?page=' . $index, new \WP_Error('http_request_failed', 'cURL error 28: timeout ' . $index));
        }
        $this->debug('https://api.example.com:444/v1', new \WP_Error('http_request_failed', 'other port'));
        $this->debug('https://api.example.com/v1', new \WP_Error('http_request_failed', 'other method'), ['method' => 'POST']);
        $this->debug('https://api.example.com/v1', ['response' => ['code' => 503, 'message' => 'Service Unavailable']]);
        $this->debug('https://other.example.com/v1', new \WP_Error('http_request_failed', 'other host'));
        $records = $this->channelRecords();

        $this->assertSame(['cURL error 28: timeout 0: GET api.example.com', 'other port: GET api.example.com', 'other method: POST api.example.com', '503 Service Unavailable: GET api.example.com', 'other host: GET other.example.com'], \array_map(static fn (LogRecord $record): string => $record->body, $records));
        $this->assertSame(300, $records[0]->attributes->get('log_count'));
        $this->assertSame('https://api.example.com/v1/items/0?page=REDACTED', $records[0]->attributes->get('url.full'), 'the first occurrence');
        $this->assertFalse($records[1]->attributes->has('log_count'));
    }

    #[Test]
    public function aCallWithASpanGivesTheRecordItsIdAndItsAttributes(): void
    {
        $this->channel(new SpansLimit());

        $this->request('https://api.example.com/v1?key=secret', ['method' => 'Patch']);
        $this->clock->advance(5_000_000);
        $this->debug('https://api.example.com/v1?key=secret', ['response' => ['code' => 502, 'message' => 'Bad Gateway']], ['method' => 'Patch']);
        [$record] = $this->channelRecords();
        [$span] = $this->exported('PATCH');

        $this->assertTrue($span->spanId->equals($record->spanId ?? SpanId::generate()), 'the client span, recorded while it waits for adoption');
        $this->assertSame(StatusCode::Error, $span->status->code, 'the span is unchanged');
        $expected = $span->attributes->toArray();
        unset($expected['http.request.method_original']);
        $this->assertSame($expected, $record->attributes->toArray(), 'what the span carries, but the original method');
        $this->assertSame('PATCH', $record->attributes->get('http.request.method'));
        $this->assertSame('502 Bad Gateway: PATCH api.example.com', $record->body);
    }

    #[Test]
    public function aCallTheLimitRefusedGivesTheOpenSpansId(): void
    {
        $this->channel(new SpansLimit(0), $this->meter);
        $work = $this->tracer->startSpan('cron.acme');

        $this->request('https://api.example.com/v1');
        $this->debug('https://api.example.com/v1', new \WP_Error('http_request_failed', 'refused'));
        [$record] = $this->channelRecords();
        $work->end();

        $this->assertTrue($work->getSpanId()->equals($record->spanId ?? SpanId::generate()));
        $this->assertSame('https://api.example.com/v1', $record->attributes->get('url.full'), 'described for the record alone');
        $this->assertSame(['cron.acme', 'GET single.post'], $this->names(), 'no client span');
    }

    #[Test]
    public function theMetricIsUnchangedByTheChannel(): void
    {
        $this->channel(null, $this->meter);

        $this->request('https://api.example.com/v1');
        $this->debug('https://api.example.com/v1', ['response' => ['code' => 500, 'message' => 'Internal Server Error']]);
        $metrics = $this->meter->collect();

        $this->assertCount(1, $metrics);
        $data = $metrics[0]->data;
        $this->assertInstanceOf(HistogramData::class, $data);
        $this->assertSame(['http.request.method' => 'GET', 'server.address' => 'api.example.com', 'server.port' => 443, 'http.response.status_code' => 500, 'error.type' => '500'], $data->dataPoints[0]->attributes->toArray());
        $this->assertCount(1, $this->channelRecords());
    }

    #[Test]
    public function nothingOnceTheTracerHasEnded(): void
    {
        $this->channel();
        $this->tracer->end();

        $this->debug('https://api.example.com/v1', new \WP_Error('http_request_failed', 'refused'));

        $this->assertSame([], $this->channelRecords());
    }

    #[Test]
    public function anotherContextIsNoEnd(): void
    {
        $this->channel();

        $this->hooks->fire('http_api_debug', null, new \WP_Error('http_request_failed', 'refused'), 'transports_list', 'WpOrg\Requests\Requests', [], 'https://api.example.com/');

        $this->assertSame([], $this->channelRecords());
    }

    /** The span's error.type and its metric point had the code as it was before the channels: the rule holds for them. */
    #[Test]
    public function aCodeThatIsASentenceIsOtherOnTheSpanThePointAndTheRecord(): void
    {
        $this->channel(new SpansLimit(), $this->meter);
        $code = 'Call for planted@example.com failed: https://user:planted@api.example.com/?token=planted';

        $this->request('https://api.example.com/v1');
        $this->debug('https://api.example.com/v1', new \WP_Error($code, 'refused'));
        [$record] = $this->channelRecords();
        [$span] = $this->exported();
        $data = $this->meter->collect()[0]->data;
        $this->assertInstanceOf(HistogramData::class, $data);

        $this->assertSame('_OTHER', $span->attributes->get('error.type'));
        $this->assertSame('_OTHER', $data->dataPoints[0]->attributes->get('error.type'));
        $this->assertSame('_OTHER', $record->attributes->get('error.type'));
        $this->assertStringNotContainsString('planted', \serialize([$record, $span, $data]));
    }

    /** @return iterable<string, array{mixed}> */
    public static function messagesThatAreNoString(): iterable
    {
        yield 'an array' => [['first', 'second']];
        yield 'an int' => [42];
    }

    #[Test]
    #[DataProvider('messagesThatAreNoString')]
    public function aMessageThatIsNoStringIsNone(mixed $message): void
    {
        $this->channel(new SpansLimit());

        $this->request('https://api.example.com/v1');
        $this->debug('https://api.example.com/v1', new \WP_Error('http_request_failed', $message));
        $records = $this->channelRecords();
        [$span] = $this->exported();

        $this->assertSame(StatusCode::Error, $span->status->code);
        $this->assertSame('', $span->status->description);
        $this->assertCount(1, $records);
        $this->assertSame('http_request_failed: GET api.example.com', $records[0]->body);
    }

    #[Test]
    public function withoutMessagesTheBodyKeepsTheTypeOrTheCode(): void
    {
        $this->channel(messages: false);

        $this->debug('https://api.example.com/v1', new \WP_Error('http_request_failed', 'cURL error 6: Could not resolve host: api.example.com'));
        $this->debug('https://api.example.com/v1', ['response' => ['code' => 503, 'message' => 'Service Unavailable']]);
        $records = $this->channelRecords();

        $this->assertSame('http_request_failed: GET api.example.com', $records[0]->body);
        $this->assertSame('503: GET api.example.com', $records[1]->body, 'the server\'s reason phrase is a message');
    }

    /**
     * What is never read: the request's headers, body and cookies, the response's headers, body and cookies; and what
     * is redacted: a URL's credentials and query values, in url.full and in a message that copies the URL.
     */
    #[Test]
    public function noPlantedValueLeavesTheHost(): void
    {
        $this->channel();
        $args = [
            'method' => 'POST',
            'headers' => ['Authorization' => 'Bearer planted-header', 'Cookie' => 'session=planted-cookie'],
            'body' => ['password' => 'planted-body'],
            'cookies' => ['session' => 'planted-cookie'],
        ];
        $response = [
            'headers' => ['set-cookie' => 'session=planted-response-header'],
            'body' => '{"token":"planted-response-body"}',
            'response' => ['code' => 500, 'message' => 'Internal Server Error'],
            'cookies' => ['planted-response-cookie'],
        ];
        // The fragment is kept, as on the span (UrlRedactor::redact()): it is no credential and no query value.
        $url = 'https://planted-user:planted-pass@api.example.com/v1?token=planted-query#section';

        $this->debug($url, $response, $args);
        $this->debug($url, new \WP_Error('http_request_failed', 'cURL error 22: The requested URL returned error: ' . $url . ' (token=planted-query)'), $args);
        $this->debug('https://api.example.com/a b?token=planted-spaced', new \WP_Error('http_request_failed', 'Could not open https://api.example.com/a b?token=planted-spaced right now'), ['method' => 'PUT']);
        $this->debug('https://api.example.com/x', new \WP_Error('http_request_failed', 'Proxy http://planted-proxy-user:planted-proxy-pass@proxy.example.com/?k=planted-proxy refused'), ['method' => 'DELETE']);
        $records = $this->channelRecords();

        $this->assertCount(4, $records);
        $exported = \json_encode(\array_map(static fn (LogRecord $record): array => [$record->body, $record->attributes->toArray()], $records), \JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('planted', $exported);
        $this->assertSame('https://REDACTED:REDACTED@api.example.com/v1?token=REDACTED#section', $records[0]->attributes->get('url.full'));
        $this->assertSame('cURL error 22: The requested URL returned error: https://api.example.com/v1: POST api.example.com', $records[1]->body, 'the message rule cuts a URL at its query');
    }
}
