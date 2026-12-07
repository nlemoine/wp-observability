<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use ColinODell\PsrTestLogger\TestLogger;
use Mantle\Testing\Concerns\Reset_Server;
use Mantle\Testkit\TestCase;
use n5s\WpObservability\Clock\SystemClock;
use n5s\WpObservability\Collector\RestCollector;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Logs\ChannelLogger;
use n5s\WpObservability\Logs\Logger;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingLogRecordProcessor;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\StatusCode;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * A REST route whose callback returns a WP_Error without a status, which WordPress answers with a 500: served through
 * Mantle's in-process request, and dispatched internally through rest_do_request(). The status comes from core's own
 * rest_convert_error_to_response(), the collector's default.
 */
final class RestCollectorTest extends TestCase
{
    // A Mantle request leaves its REQUEST_URI in $_SERVER: reset before each test and after the class.
    use Reset_Server;

    private Tracer $tracer;

    private RecordingProcessor $processor;

    private RecordingLogRecordProcessor $records;

    private ChannelLogger $channels;

    private TestLogger $logged;

    protected function setUp(): void
    {
        parent::setUp();
        // A fresh server per test: rest_api_init, where the routes register, fires when it is built.
        unset($GLOBALS['wp_rest_server']);
        \add_action('rest_api_init', static function (): void {
            \register_rest_route('acme/v1', '/import/(?P<id>\d+)', [
                'methods' => 'POST',
                'callback' => static fn (): \WP_Error => new \WP_Error('acme_import_failed', 'The import failed.', ['submitted' => 'planted-value']),
                'permission_callback' => '__return_true',
            ]);
            \register_rest_route('acme/v1', '/invalid', [
                'methods' => 'GET',
                'callback' => static fn (): \WP_Error => new \WP_Error('acme_invalid', 'Invalid.', ['status' => 422]),
                'permission_callback' => '__return_true',
            ]);
        });
        $clock = new SystemClock();
        $this->processor = new RecordingProcessor();
        $this->tracer = new Tracer($clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('POST', SpanKind::Server, null, Attributes::create([
            'http.request.method' => 'POST',
            RequestContext::ATTRIBUTE => RequestContext::Front->value,
        ]));
        $logger = new Logger();
        $this->records = new RecordingLogRecordProcessor();
        $logger->addLogRecordProcessor($this->records);
        $this->logged = new TestLogger();
        $rescue = new Rescue($this->logged, rethrow: true);
        $this->channels = new ChannelLogger($rescue, $clock, $logger, $this->tracer);
        (new RestCollector(new Marks(), new WpHookKitHooks($rescue), $this->channels))->register($this->tracer);
    }

    /** @return list<SpanData> */
    private function dispatches(): array
    {
        return \array_values(\array_filter($this->processor->spans, static fn (SpanData $span): bool => $span->name === 'wp.rest.dispatch'));
    }

    /** @return list<LogRecord> */
    private function logRecords(): array
    {
        $this->channels->end();

        return $this->records->records;
    }

    private function assertFailedDispatch(): void
    {
        $dispatches = $this->dispatches();
        $this->assertCount(1, $dispatches);
        $span = $dispatches[0];
        $this->assertSame(StatusCode::Error, $span->status->code);
        $this->assertSame('The import failed.', $span->status->description);
        $this->assertSame('acme_import_failed', $span->attributes->get('error.type'));
        $this->assertSame(500, $span->attributes->get('http.response.status_code'));

        $records = $this->logRecords();
        $this->assertCount(1, $records);
        $this->assertSame('rest', $records[0]->scopeName);
        $this->assertSame('error', $records[0]->severityText);
        $this->assertSame('acme_import_failed: The import failed.', $records[0]->body);
        $this->assertSame([
            'http.request.method' => 'POST',
            'http.route' => '/acme/v1/import/{id}',
            'error.type' => 'acme_import_failed',
            'http.response.status_code' => 500,
        ], $records[0]->attributes->toArray());
        $this->assertTrue($span->spanId->equals($records[0]->spanId ?? $this->tracer->getRootSpan()->getSpanId()), 'under the dispatch span');
        $this->assertStringNotContainsString('planted', \serialize([$records, $this->processor->spans]));
        $this->assertSame([], $this->logged->records);
    }

    #[Test]
    public function aServedRouteReturningAnErrorWithoutStatusFailsWith500(): void
    {
        $this->post('/wp-json/acme/v1/import/7?token=planted-token', ['field' => 'planted-field'])->assertStatus(500);

        $this->assertFailedDispatch();
    }

    #[Test]
    public function anInternalDispatchReturningAnErrorWithoutStatusFailsToo(): void
    {
        $request = new \WP_REST_Request('POST', '/acme/v1/import/7');
        $request->set_param('field', 'planted-field');

        $response = \rest_do_request($request);

        $this->assertSame(500, $response->get_status());
        $this->assertFailedDispatch();
    }

    #[Test]
    public function anErrorWithAStatusBelow500IsNoFailure(): void
    {
        \rest_do_request(new \WP_REST_Request('GET', '/acme/v1/invalid'));

        $this->assertSame(StatusCode::Unset, $this->dispatches()[0]->status->code);
        $this->assertFalse($this->dispatches()[0]->attributes->has('http.response.status_code'));
        $this->assertSame([], $this->logRecords());
    }

    /**
     * The answers of the unit suite's stand-in, given to core's own rest_convert_error_to_response(): the status, the span's
     * description and error.type, and the record's body each answer gives.
     *
     * @return iterable<string, array{\Closure(): mixed, int, string, string, string}>
     */
    public static function answers(): iterable
    {
        yield 'a status that is a string' => [static fn (): \WP_Error => new \WP_Error('acme_failed', 'Try later.', ['status' => '503']), 503, 'Try later.', 'acme_failed', 'acme_failed: Try later.'];
        yield 'a plain WP_HTTP_Response' => [static fn (): \WP_HTTP_Response => new \WP_HTTP_Response(['planted' => 'planted-data'], 502), 502, '', '502', '502'];
        yield 'an error without a message' => [static fn (): \WP_Error => new \WP_Error('acme_failed'), 500, '', 'acme_failed', 'acme_failed'];
        yield 'an empty error' => [static fn (): \WP_Error => new \WP_Error(), 500, '', '_OTHER', '_OTHER'];
        yield 'a message that is an array' => [static fn (): \WP_Error => new \WP_Error('acme_failed', ['planted', 'planted'], ['status' => 500]), 500, '', 'acme_failed', 'acme_failed'];
        yield 'a message that is an int' => [static fn (): \WP_Error => new \WP_Error('acme_failed', 42, ['status' => 500]), 500, '', 'acme_failed', 'acme_failed'];
        yield 'a code that is a sentence' => [static fn (): \WP_Error => new \WP_Error('Sync failed for planted@example.com: https://user:planted@crm.example.com/?token=planted'), 500, '', '_OTHER', '_OTHER'];
    }

    /** @param \Closure(): mixed $answer */
    #[Test]
    #[DataProvider('answers')]
    public function coresConversionGivesTheStatusOfEachAnswer(\Closure $answer, int $status, string $description, string $type, string $body): void
    {
        \add_action('rest_api_init', static function () use ($answer): void {
            \register_rest_route('acme/v1', '/answer', ['methods' => 'GET', 'callback' => $answer, 'permission_callback' => '__return_true']);
        });
        // core raises "Undefined array key 0" for an empty WP_Error (rest-api.php): its warning, not the package's.
        \set_error_handler(static fn (): bool => true, \E_WARNING); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- silences core's own warning for this one call, restored below.
        try {
            $response = \rest_do_request(new \WP_REST_Request('GET', '/acme/v1/answer'));
        } finally {
            \restore_error_handler();
        }

        $this->assertSame($status, $response->get_status(), 'what WordPress answers');
        $span = $this->dispatches()[0];
        $this->assertSame(StatusCode::Error, $span->status->code);
        $this->assertSame($description, $span->status->description);
        $this->assertSame([$type, $status], [$span->attributes->get('error.type'), $span->attributes->get('http.response.status_code')]);
        $records = $this->logRecords();
        $this->assertCount(1, $records);
        $this->assertSame($body, $records[0]->body);
        $this->assertStringNotContainsString('planted', \serialize([$records, $this->processor->spans]));
        $this->assertSame([], $this->logged->records);
    }

    #[Test]
    public function aRouteThatSucceedsIsNoFailure(): void
    {
        $post = self::factory()->post->create();

        \rest_do_request(new \WP_REST_Request('GET', '/wp/v2/posts/' . $post));

        $this->assertSame(StatusCode::Unset, $this->dispatches()[0]->status->code);
        $this->assertSame([], $this->logRecords());
    }
}
