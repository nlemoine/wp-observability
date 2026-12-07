<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use ColinODell\PsrTestLogger\TestLogger;
use Mantle\Testkit\TestCase;
use n5s\WpObservability\Clock\SystemClock;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\HttpCollector;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Logs\ChannelLogger;
use n5s\WpObservability\Logs\Logger;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Metrics\Data\Histogram;
use n5s\WpObservability\Metrics\Data\HistogramDataPoint;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\Propagation\TraceContextPropagator;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingLogRecordProcessor;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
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

/**
 * WP_Http for real, with the real hook arguments: no network, through paths that still fire http_api_debug (an
 * invalid URL, a stream WordPress cannot write), or that a plugin intercepts.
 */
final class HttpCollectorTest extends TestCase
{
    /** What a site sends with a call: values the http channel never reads. */
    private const array PLANTED_ARGS = [
        'headers' => ['Authorization' => 'Bearer planted-header'],
        'cookies' => ['session' => 'planted-cookie'],
        'body' => ['password' => 'planted-body'],
        'timeout' => 2,
    ];

    /** @var resource|null the status server, see getStatusServer() */
    private static mixed $statusServer = null;

    private static int $statusPort = 0;

    private RecordingLogRecordProcessor $records;

    private RecordingProcessor $processor;

    private Tracer $tracer;

    private Meter $meter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->processor = new RecordingProcessor();
        $this->meter = new Meter(new SystemClock());
    }

    /**
     * The collector with the spans on an exported trace, beside the metric when $hasMeter, or the metric alone on an
     * unsampled one.
     */
    private function register(bool $isSampled = true, bool $hasMeter = true): void
    {
        $clock = new SystemClock();
        $this->tracer = new Tracer($clock, TraceId::generate(), $isSampled);
        $this->tracer->addSpanProcessor($this->processor);
        // Not "GET": the client spans are named after their method.
        $this->tracer->startSpan('GET single.post', SpanKind::Server);
        (new HttpCollector(new WpHookKitHooks(new Rescue(rethrow: true)), $clock, $isSampled ? new SpansLimit() : null, new BacktraceFactory(), $hasMeter ? $this->meter : null))->register($this->tracer);
    }

    /** @return list<HistogramDataPoint> the points of http.client.request.duration, collected now */
    private function points(): array
    {
        foreach ($this->meter->collect() as $metric) {
            if ($metric->name === 'http.client.request.duration') {
                $this->assertInstanceOf(Histogram::class, $metric->data);

                return $metric->data->dataPoints;
            }
        }

        return [];
    }

    /** @return list<array<string, mixed>> the attributes of each point, collected now */
    private function pointAttributes(): array
    {
        return \array_map(static fn (HistogramDataPoint $point): array => $point->attributes->toArray(), $this->points());
    }

    /**
     * Mantle intercepts at PHP_INT_MAX to report stray requests; these never leave the host anyway. Not remove_filter()
     * with [$this, 'pre_http_request']: Rector turns the array callable into a new closure, which matches nothing. The
     * collector's own callback is only added when the filter starts, so it stays.
     */
    private function removeMantleInterceptor(): void
    {
        \remove_all_filters('pre_http_request', \PHP_INT_MAX);
    }

    /** @return list<SpanData> the client spans of $method, whatever the host in their name, after the tracer ended */
    private function clients(string $method): array
    {
        $this->tracer->end();

        return \array_values(\array_filter(
            $this->processor->spans,
            static fn (SpanData $span): bool => $span->kind === SpanKind::Client
                && ($span->name === $method || \str_starts_with($span->name, $method . ' ')),
        ));
    }

    /** The one client span of $method. */
    private function exported(string $method): SpanData
    {
        $spans = $this->clients($method);
        $this->assertCount(1, $spans);

        return $spans[0];
    }

    /** @return iterable<string, array{bool}> whether the boot's meter is given: the spans alone are what a boot without metrics builds */
    public static function meters(): iterable
    {
        yield 'with the meter' => [true];
        yield 'without the meter' => [false];
    }

    #[Test]
    #[DataProvider('meters')]
    public function anInvalidUrlGoesThroughWpHttpAndEndsInError(bool $hasMeter): void
    {
        $this->register(hasMeter: $hasMeter);
        $this->removeMantleInterceptor();

        // A URL that is also a letter of WordPress's message, which copies no URL here.
        $response = \wp_remote_get('a');

        $this->assertInstanceOf(\WP_Error::class, $response);
        $span = $this->exported('GET');
        $this->assertSame(SpanKind::Client, $span->kind);
        $this->assertSame(StatusCode::Error, $span->status->code);
        $this->assertSame($response->get_error_message(), $span->status->description);
        $this->assertSame('http_request_failed', $span->attributes->get('error.type'));
        $this->assertSame('REDACTED', $span->attributes->get('url.full'));
        $this->assertFalse($span->attributes->has('server.address'));
        $this->assertSame([], $this->points(), 'no host, no point');
    }

    #[Test]
    #[DataProvider('meters')]
    public function aValidUrlIsPairedWithTheEndWordPressFiresForIt(bool $hasMeter): void
    {
        $this->register(hasMeter: $hasMeter);
        $this->removeMantleInterceptor();

        // WordPress refuses to stream into a directory it cannot write, before any transport runs; .invalid never
        // resolves (RFC 2606), should that ever change.
        $response = \wp_remote_post('https://API.example.invalid/v1/items?key=secret', ['stream' => true, 'filename' => '/wpobs-missing-directory/items.json']);

        $this->assertInstanceOf(\WP_Error::class, $response);
        $span = $this->exported('POST');
        $this->assertSame('POST api.example.invalid', $span->name);
        $this->assertSame(StatusCode::Error, $span->status->code);
        $this->assertSame($response->get_error_message(), $span->status->description);
        $this->assertSame('http_request_failed', $span->attributes->get('error.type'));
        $this->assertSame('https://API.example.invalid/v1/items?key=REDACTED', $span->attributes->get('url.full'));
        $this->assertSame('api.example.invalid', $span->attributes->get('server.address'));
        $this->assertSame(443, $span->attributes->get('server.port'));
        $points = $this->points();
        if (!$hasMeter) {
            $this->assertSame([], $points);

            return;
        }
        $this->assertCount(1, $points);
        $this->assertSame(['http.request.method' => 'POST', 'server.address' => 'api.example.invalid', 'server.port' => 443, 'error.type' => 'http_request_failed'], $points[0]->attributes->toArray());
        $this->assertSame([1, ($span->endEpochNanos - $span->startEpochNanos) / 1e9], [$points[0]->count, $points[0]->sum], 'the span\'s duration');
    }

    #[Test]
    #[DataProvider('meters')]
    public function aRequestInterceptedAfterTheStartIsDroppedAndTheOuterOneClosedByItsUrl(bool $hasMeter): void
    {
        $this->register(hasMeter: $hasMeter);
        $this->removeMantleInterceptor();
        // Arms the collector's start: a callback added at PHP_INT_MAX from now on runs after it.
        \wp_remote_get('not a url');
        $intercepted = 'https://intercepted.example.invalid/';
        $launched = false;
        // Query Monitor's documented case: a later callback intercepts a request the collector already started. This
        // one is launched while the outer request runs, so its entry sits above the outer one, never closed.
        \add_filter('pre_http_request', static function (mixed $preempt, array $args, string $url) use ($intercepted, &$launched): mixed {
            if ($url === $intercepted) {
                return ['headers' => [], 'body' => '', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
            }
            if (!$launched) {
                $launched = true;
                \wp_remote_get($intercepted);
            }

            return $preempt;
        }, \PHP_INT_MAX, 3);

        \wp_remote_post('https://outer.example.invalid/?key=1', ['stream' => true, 'filename' => '/wpobs-missing-directory/outer.json']);

        $this->assertTrue($launched);
        $this->assertSame('https://outer.example.invalid/?key=REDACTED', $this->exported('POST')->attributes->get('url.full'));
        $this->assertSame(['GET'], \array_map(static fn (SpanData $span): string => $span->name, $this->clients('GET')), 'the arming request only, which has no host: the intercepted one makes no span');
        $points = $hasMeter ? [['http.request.method' => 'POST', 'server.address' => 'outer.example.invalid', 'server.port' => 443, 'error.type' => 'http_request_failed']] : [];
        $this->assertSame($points, $this->pointAttributes(), 'the outer one alone: the arming request has no host, the intercepted one makes no call');
    }

    #[Test]
    #[DataProvider('meters')]
    public function aCoreCallIsAttributedToTheFunctionThatMadeItNotToWpHttp(bool $hasMeter): void
    {
        $this->register(hasMeter: $hasMeter);
        $this->removeMantleInterceptor();

        // wp_safe_remote_head() rejects the URL: WP_Http::head(), WP_Http::request() and the wrapper are skipped.
        $this->assertFalse(\wp_get_http_headers('not a url'));

        $attributes = $this->exported('HEAD')->attributes;
        $this->assertSame('core', $attributes->get('wp.component.type'));
        $this->assertSame('wp_get_http_headers', $attributes->get('code.function.name'));
        $this->assertSame('wp-includes/functions.php', $attributes->get('code.file.path'));
        $this->assertIsInt($attributes->get('code.line.number'));
    }

    #[Test]
    #[DataProvider('meters')]
    public function aFakedRequestIsInterceptedUntouchedAndMakesNoSpan(bool $hasMeter): void
    {
        $this->register(hasMeter: $hasMeter);
        $this->fake_request('https://example.org/*')->with_response_code(418);

        $response = \wp_remote_get('https://example.org/feed');

        $this->assertSame(418, \wp_remote_retrieve_response_code($response), 'the filtered value passes through');
        $this->assertSame([], $this->clients('GET'));
        $this->assertSame([], $this->points(), 'no call, no point');
    }

    /** wp_safe_remote_*() refuse a loopback address before the network: http_api_debug gets false for the URL. */
    #[Test]
    public function aCallTheSafeApiRefusesIsMeasuredWithTheHostTheCallerGave(): void
    {
        $this->register();
        $this->removeMantleInterceptor();

        $response = \wp_safe_remote_get('http://127.0.0.1/wp-admin/?key=secret');

        $this->assertInstanceOf(\WP_Error::class, $response);
        $this->assertSame('http_request_failed', $response->get_error_code());
        $span = $this->exported('GET');
        $this->assertSame('127.0.0.1', $span->attributes->get('server.address'));
        $this->assertSame([['http.request.method' => 'GET', 'server.address' => '127.0.0.1', 'server.port' => 80, 'error.type' => 'http_request_failed']], $this->pointAttributes());
    }

    /** The metric alone, on an unsampled trace: the same points as beside the spans, and no span. */
    #[Test]
    public function anUnsampledTraceMeasuresTheSameCallsWithoutASpan(): void
    {
        $this->register(false);
        $this->removeMantleInterceptor();

        \wp_remote_get('a');
        \wp_remote_post('https://API.example.invalid/v1/items?key=secret', ['stream' => true, 'filename' => '/wpobs-missing-directory/items.json']);
        \wp_safe_remote_get('http://127.0.0.1/wp-admin/?key=secret');

        $this->assertSame([
            ['http.request.method' => 'POST', 'server.address' => 'api.example.invalid', 'server.port' => 443, 'error.type' => 'http_request_failed'],
            ['http.request.method' => 'GET', 'server.address' => '127.0.0.1', 'server.port' => 80, 'error.type' => 'http_request_failed'],
        ], $this->pointAttributes());
        $this->tracer->end();
        $this->assertSame([], \array_values(\array_filter($this->processor->spans, static fn (SpanData $span): bool => $span->kind === SpanKind::Client)));
    }

    /**
     * The collector writing the trace context, on an exported trace with a state, through the seam and the Rescue given.
     *
     * @param ?list<string> $targets
     */
    private function registerPropagating(?array $targets = null, ?Rescue $rescue = null): void
    {
        $clock = new SystemClock();
        $this->tracer = new Tracer($clock, TraceId::generate(), true, null, TraceState::fromString('vendor=value'));
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET single.post', SpanKind::Server);
        // The process boot of tests/bootstrap.php writes its own header there, on every call of the suite.
        \remove_all_filters('http_request_args', \PHP_INT_MAX);
        (new HttpCollector(new WpHookKitHooks($rescue ?? new Rescue(rethrow: true)), $clock, new SpansLimit(), new BacktraceFactory(), null, new TraceContextPropagator(), $targets))->register($this->tracer);
    }

    /**
     * The arguments every pre_http_request callback sees, kept by one at the default priority.
     *
     * @return \ArrayObject<int, mixed>
     */
    private function captureArguments(): \ArrayObject
    {
        /** @var \ArrayObject<int, mixed> $captured */
        $captured = new \ArrayObject();
        \add_filter('pre_http_request', static function (mixed $preempt, mixed $args) use ($captured): mixed {
            $captured->append($args);

            return $preempt;
        }, 10, 2);

        return $captured;
    }

    private function traceparentPattern(): string
    {
        return '/^00-' . $this->tracer->getTraceId()->toString() . '-([0-9a-f]{16})-01\z/';
    }

    /** What a pre_http_request callback (Query Monitor, a mock) sees: the arguments with the header in them. */
    #[Test]
    public function thePreHttpRequestCallbacksSeeTheHeader(): void
    {
        $this->registerPropagating();
        $captured = $this->captureArguments();
        $this->fake_request('https://example.org/*')->with_response_code(200);

        \wp_remote_get('https://example.org/feed', ['headers' => ['Accept' => 'application/json']]);

        $this->assertCount(1, $captured);
        $args = $captured[0];
        $this->assertIsArray($args);
        $this->assertIsArray($args['headers']);
        $this->assertSame(['Accept', 'traceparent', 'tracestate'], \array_keys($args['headers']));
        $this->assertMatchesRegularExpression($this->traceparentPattern(), $args['headers']['traceparent']);
        $this->assertSame('vendor=value', $args['headers']['tracestate']);
        $this->assertSame([], $this->clients('GET'), 'answered in place of the network: no span');
    }

    /**
     * A real send through Requests, to a closed port of the loopback: the headers Requests sends carry the header, and
     * the client span takes the id it names.
     */
    #[Test]
    public function aRealSendCarriesTheHeaderAndItsSpanTakesTheId(): void
    {
        $this->registerPropagating();
        $this->removeMantleInterceptor();
        $sent = [];
        // Requests' own hook, re-fired by WordPress with its parameters by reference: what leaves for each hop.
        \add_action('requests-requests.before_request', static function (mixed $url, mixed $headers) use (&$sent): void {
            $sent[] = $headers;
        }, 10, 2);

        $response = \wp_remote_get('http://127.0.0.1:9/wpobs', ['timeout' => 2]);

        $this->assertInstanceOf(\WP_Error::class, $response);
        $this->assertCount(1, $sent);
        $this->assertIsArray($sent[0]);
        $this->assertIsString($sent[0]['traceparent'] ?? null);
        $this->assertMatchesRegularExpression($this->traceparentPattern(), $sent[0]['traceparent']);
        $this->assertSame('vendor=value', $sent[0]['tracestate'] ?? null);
        $span = $this->exported('GET');
        $this->assertSame(\substr($sent[0]['traceparent'], 36, 16), $span->spanId->toString());
        $this->assertSame('127.0.0.1', $span->attributes->get('server.address'));
    }

    /** spawn_cron()'s non-blocking POST to wp-cron.php: the header goes like on any other call. */
    #[Test]
    public function theCronSpawnCarriesTheHeader(): void
    {
        $this->registerPropagating();
        \delete_transient('doing_cron');
        \wp_schedule_single_event(\time() - 60, 'wpobs_test_' . \bin2hex(\random_bytes(4)));
        $captured = [];
        \add_filter('pre_http_request', static function (mixed $preempt, mixed $args, mixed $url) use (&$captured): mixed {
            $captured[] = [$args, $url];

            return ['headers' => [], 'body' => '', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
        }, 10, 3);

        $this->assertTrue(\spawn_cron());

        $this->assertCount(1, $captured);
        [$args, $url] = $captured[0];
        $this->assertIsString($url);
        $this->assertStringContainsString('wp-cron.php?doing_wp_cron=', $url);
        $this->assertIsArray($args);
        $this->assertFalse($args['blocking']);
        $this->assertIsArray($args['headers']);
        $this->assertMatchesRegularExpression($this->traceparentPattern(), $args['headers']['traceparent'] ?? null);
        $this->tracer->end();
    }

    /** Headers given as a string reach core untouched, which parses them a few lines later: no header added. */
    #[Test]
    public function stringHeadersPassToCoreUntouched(): void
    {
        $this->registerPropagating();
        $captured = [];
        // Not Mantle's fake, which cannot read string headers.
        \add_filter('pre_http_request', static function (mixed $preempt, mixed $args) use (&$captured): mixed {
            $captured[] = $args;

            return ['headers' => [], 'body' => '', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
        }, 10, 2);

        \wp_remote_get('https://example.org/feed', ['headers' => "Accept: text/html\r\nTraceparent: theirs"]);

        $this->assertCount(1, $captured);
        $this->assertIsArray($captured[0]);
        $this->assertSame("Accept: text/html\r\nTraceparent: theirs", $captured[0]['headers']);
        $this->tracer->end();
    }

    /** A call outside the targets keeps its headers; one to a target gets them, the host compared in lowercase. */
    #[Test]
    public function onlyTheTargetsGetTheHeader(): void
    {
        $this->registerPropagating(['Example.org']);
        $captured = $this->captureArguments();
        $this->fake_request('https://*')->with_response_code(200);

        \wp_remote_get('https://other.example/');
        \wp_remote_get('https://EXAMPLE.org:8443/');

        $this->assertCount(2, $captured);
        $this->assertIsArray($captured[0]);
        $this->assertSame([], $captured[0]['headers']);
        $this->assertIsArray($captured[1]);
        $this->assertIsArray($captured[1]['headers']);
        $this->assertArrayHasKey('traceparent', $captured[1]['headers']);
        $this->tracer->end();
    }

    /**
     * The seam's filter on the real WP_Hook: a failure inside the callback is logged and the arguments pass as they were
     * given, to the next callback and to WP_Http.
     */
    #[Test]
    public function aFailureInsideLeavesTheArgumentsAsGiven(): void
    {
        $logger = new TestLogger();
        $this->registerPropagating(['example.org'], new Rescue($logger));
        $url = new class implements \Stringable {
            public function __toString(): string
            {
                throw new \RuntimeException('The URL failed.');
            }
        };
        $next = null;
        \add_filter('http_request_args', static function (mixed $args) use (&$next): mixed {
            $next = $args;

            return $args;
        }, \PHP_INT_MAX, 1);
        $args = ['method' => 'GET', 'headers' => ['Accept' => 'text/html']];

        $this->assertSame($args, \apply_filters('http_request_args', $args, $url));

        $this->assertSame($args, $next);
        $this->assertTrue($logger->hasErrorThatContains('The URL failed.'));
        $this->tracer->end();
    }

    public static function tearDownAfterClass(): void
    {
        if (\is_resource(self::$statusServer)) {
            \proc_terminate(self::$statusServer);
            \proc_close(self::$statusServer);
        }
        self::$statusServer = null;
        parent::tearDownAfterClass();
    }

    /**
     * The address of PHP's built-in server answering the status a path names (tests/fixtures/status/router.php),
     * started on a free port of the loopback by the first case that asks, stopped after the class.
     */
    private function getStatusServer(): string
    {
        if (\is_resource(self::$statusServer)) {
            return 'http://127.0.0.1:' . self::$statusPort;
        }
        // phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions, WordPress.PHP.DevelopmentFunctions -- a test-only local server, started without a shell.
        $socket = \stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($socket);
        $name = (string) \stream_socket_get_name($socket, false);
        \fclose($socket);
        self::$statusPort = (int) \substr($name, (int) \strrpos($name, ':') + 1);
        $pipes = [];
        $process = \proc_open([\PHP_BINARY, '-S', '127.0.0.1:' . self::$statusPort, __DIR__ . '/../fixtures/status/router.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $this->assertIsResource($process);
        self::$statusServer = $process;
        $deadline = \hrtime(true) + 5_000_000_000;
        // A refused connection while the server starts is a warning PHPUnit reports, silenced or not.
        \set_error_handler(static fn (): bool => true);
        try {
            do {
                $connection = \stream_socket_client('tcp://127.0.0.1:' . self::$statusPort, $errno, $error, 0.1);
                if (\is_resource($connection)) {
                    \fclose($connection);

                    return 'http://127.0.0.1:' . self::$statusPort;
                }
                \usleep(10_000);
            } while (\hrtime(true) < $deadline);
        } finally {
            \restore_error_handler();
        }
        // phpcs:enable

        $this->fail('The status server did not start within 5 s.');
    }

    /**
     * The collector with the http channel's recorder, the spans on an exported trace; the recorder returned, its records
     * in $this->records once it ended.
     */
    private function registerChannel(bool $isSampled = false): ChannelLogger
    {
        $clock = new SystemClock();
        $this->tracer = new Tracer($clock, TraceId::generate(), $isSampled);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET single.post', SpanKind::Server);
        $logger = new Logger();
        $this->records = new RecordingLogRecordProcessor();
        $logger->addLogRecordProcessor($this->records);
        $channels = new ChannelLogger(new Rescue(rethrow: true), $clock, $logger, $this->tracer);
        (new HttpCollector(new WpHookKitHooks(new Rescue(rethrow: true)), $clock, $isSampled ? new SpansLimit() : null, new BacktraceFactory(), logger: $channels))->register($this->tracer);

        return $channels;
    }

    /**
     * Nothing planted in the records nor in the spans the processor received: on an exported trace the call's client
     * span reads the same response.
     *
     * @param list<LogRecord> $records
     */
    private function assertNothingPlanted(array $records): void
    {
        $this->assertStringNotContainsString('planted', \json_encode(\array_map(static fn (LogRecord $record): array => [$record->body, $record->attributes->toArray()], $records), \JSON_THROW_ON_ERROR));
        $spans = \array_map(static fn (SpanData $span): array => [$span->name, $span->status->description, $span->attributes->toArray()], $this->processor->spans);
        $this->assertStringNotContainsString('planted-', \json_encode($spans, \JSON_THROW_ON_ERROR));
    }

    /**
     * The attributes given, in any order: a span lists the URL before the server, a record built without one after it.
     *
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $actual
     */
    private function assertSameAttributes(array $expected, array $actual, string $message = ''): void
    {
        \ksort($expected);
        \ksort($actual);
        $this->assertSame($expected, $actual, $message);
    }

    /** @return iterable<string, array{bool}> */
    public static function sampling(): iterable
    {
        yield 'unsampled' => [false];
        yield 'sampled, with the client span' => [true];
    }

    /** A real lookup of a host that cannot exist (.invalid, RFC 6761): the cURL error, with and without a client span. */
    #[Test]
    #[DataProvider('sampling')]
    public function aHostThatCannotResolveIsAnErrorRecordOfTheChannel(bool $isSampled): void
    {
        $channels = $this->registerChannel($isSampled);
        $this->removeMantleInterceptor();

        $response = \wp_remote_post('https://planted-user:planted-pass@wpobs.example.invalid/items?token=planted-query', self::PLANTED_ARGS);
        $channels->end();

        $this->assertInstanceOf(\WP_Error::class, $response);
        $this->assertCount(1, $this->records->records);
        $record = $this->records->records[0];
        $this->assertSame(Severity::Error, $record->severity);
        $this->assertSame('http', $record->scopeName);
        $this->assertSame('cURL error 6: Could not resolve host: wpobs.example.invalid: POST wpobs.example.invalid', $record->body);
        $this->assertSameAttributes([
            'http.request.method' => 'POST',
            'server.address' => 'wpobs.example.invalid',
            'server.port' => 443,
            'url.full' => 'https://REDACTED:REDACTED@wpobs.example.invalid/items?token=REDACTED',
            'error.type' => 'http_request_failed',
        ], \array_diff_key($record->attributes->toArray(), ['code.function.name' => true, 'code.file.path' => true, 'code.line.number' => true]), 'the test file belongs to no component; a span read from the test names its caller');
        $this->assertSame($isSampled, $record->sampled);
        $this->tracer->end();
        $spanId = $isSampled ? $this->exported('POST')->spanId : $this->tracer->getRootSpan()->getSpanId();
        $this->assertTrue($spanId->equals($record->spanId ?? SpanId::generate()), 'the client span when the call made one, else the root');
        $this->assertNothingPlanted($this->records->records);
    }

    /** On an exported trace the record names the client span, which keeps its status and its description. */
    #[Test]
    public function aSampledFailureNamesItsClientSpan(): void
    {
        $channels = $this->registerChannel(true);
        $this->removeMantleInterceptor();

        \wp_remote_get('https://wpobs.example.invalid/');
        $channels->end();

        $span = $this->exported('GET');
        $this->assertSame(StatusCode::Error, $span->status->code);
        $this->assertCount(1, $this->records->records);
        $this->assertTrue($span->spanId->equals($this->records->records[0]->spanId ?? SpanId::generate()));
    }

    /** A core function's call, refused by the safe API: attributed to it, the host the caller gave. */
    #[Test]
    public function aCoreCallIsAttributedToItsFunction(): void
    {
        $channels = $this->registerChannel();
        $this->removeMantleInterceptor();

        $this->assertFalse(\wp_get_http_headers('https://wpobs.example.invalid/feed'));
        $channels->end();

        $attributes = $this->records->records[0]->attributes;
        $this->assertSame('A valid URL was not provided.: HEAD wpobs.example.invalid', $this->records->records[0]->body);
        $this->assertSame('core', $attributes->get('wp.component.type'));
        $this->assertSame('wp_get_http_headers', $attributes->get('code.function.name'));
        $this->tracer->end();
    }

    /**
     * Real answers from a local server: a 503 at Error, a 404 at Warn, a 200 nothing; no header, cookie or body read,
     * neither by the record nor by the client span.
     */
    #[Test]
    #[DataProvider('sampling')]
    public function aServerErrorAndAClientErrorAreRecordsAndASuccessIsNot(bool $isSampled): void
    {
        $server = $this->getStatusServer();
        $channels = $this->registerChannel($isSampled);
        $this->removeMantleInterceptor();

        $unavailable = \wp_remote_get($server . '/503?token=planted-query', self::PLANTED_ARGS);
        \wp_remote_get($server . '/503?token=planted-again', self::PLANTED_ARGS);
        \wp_remote_get($server . '/404', self::PLANTED_ARGS);
        \wp_remote_get($server . '/200', self::PLANTED_ARGS);
        $channels->end();

        $this->assertSame(503, \wp_remote_retrieve_response_code($unavailable));
        $records = $this->records->records;
        $this->assertSame(['503 Service Unavailable: GET 127.0.0.1', '404 Not Found: GET 127.0.0.1'], \array_map(static fn (LogRecord $record): string => $record->body, $records));
        $this->assertSame([Severity::Error, Severity::Warn], \array_map(static fn (LogRecord $record): Severity => $record->severity, $records));
        $this->assertSameAttributes([
            'http.request.method' => 'GET',
            'server.address' => '127.0.0.1',
            'server.port' => self::$statusPort,
            'url.full' => $server . '/503?token=REDACTED',
            'http.response.status_code' => 503,
            'error.type' => '503',
            'log_count' => 2,
        ], \array_diff_key($records[0]->attributes->toArray(), ['code.function.name' => true, 'code.file.path' => true, 'code.line.number' => true]));
        $this->tracer->end();
        $this->assertCount($isSampled ? 4 : 0, \array_filter($this->processor->spans, static fn (SpanData $span): bool => $span->kind === SpanKind::Client), 'one client span per call');
        $this->assertNothingPlanted($records);
    }
}
