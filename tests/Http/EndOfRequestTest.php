<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Http;

use n5s\WpObservability\Tests\Support\Promise;
use n5s\WpObservability\Trace\StatusCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The end of the request as docs/end-of-request.md states it, on both servers: the package finishes the request after
 * the shutdown callbacks and the shutdown functions plugins registered; under PHP-FPM the response leaves before the
 * exports; without a finish function (mod_php, or PHP-FPM with withFastcgiFinishRequest(false)) it ends only once the
 * export has returned, and a session stays locked meanwhile; the records leave before the spans; an exit in a later
 * shutdown function loses both; a fatal error is exported while core prints its error page. Order is proven by cause:
 * the receiver holds the trace's first export while the test looks at the response. An absence is asserted only where
 * the end of the response is the end of PHP.
 */
final class EndOfRequestTest extends WebTestCase
{
    /** PHP's default session.name: the fixture's session flag calls session_start() without changing it. */
    private const string SESSION_COOKIE = 'PHPSESSID';

    #[Test]
    #[DataProvider('servers')]
    public function theRequestEndsAfterTheShutdownCallbacksAndFunctions(string $server): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', ['shutdown'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringEndsWith("</html>\n" . self::SHUTDOWN_MARKERS, (string) $response->getBody(), "the shutdown action's last callback, then the shutdown function a plugin registered");
        $spans = self::spans($this->waitFor($parent));
        $root = self::root($spans, $parent);
        $this->assertSame(200, self::attributes($root)['http.response.status_code'] ?? null);
        $this->assertContains('wp.shutdown', self::names(self::children($spans, $root)));

        $withoutPackage = $this->request($server, 'GET', '/', ['shutdown', 'no-package']);

        $this->assertSame(200, $withoutPackage->getStatusCode());
        $this->assertSame([], $withoutPackage->getHeader('Server-Timing'), 'the package did not boot');
        $this->assertStringEndsWith("</html>\n" . self::SHUTDOWN_MARKERS, (string) $withoutPackage->getBody(), 'the same tail without the package');
    }

    #[Test]
    public function theResponseLeavesBeforeTheExportsUnderPhpFpm(): void
    {
        $parent = self::createSpanContext();
        $this->receiver->hold($parent->traceId->toString());

        $response = $this->request('nginx', 'GET', '/', ['warning'], $parent);

        // The whole response is here, and the receiver holds the first export.
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringEndsWith("</html>\n", (string) $response->getBody());
        $requests = $this->waitFor($parent, static fn (array $requests): bool => self::filter($requests, 'logs') !== []);
        $logs = self::filter($requests, 'logs');
        $this->assertCount(1, $logs);
        $this->assertNull($logs[0]['answered_at'], 'the logs request waits for its answer');
        $this->assertSame([], self::filter($requests, 'traces'), 'the traces request leaves after the logs answer');

        $this->receiver->release($parent->traceId->toString());

        $requests = $this->waitFor($parent);
        $logs = self::filter($requests, 'logs');
        $traces = self::filter($requests, 'traces');
        $this->assertCount(1, $logs);
        $this->assertCount(1, $traces);
        $this->assertGreaterThan($logs[0]['answered_at'], $traces[0]['received_at'], 'the traces request arrived after the logs answer');
    }

    /** @param list<string> $flags */
    #[Test]
    #[TestWith(['apache', []], 'apache')]
    #[TestWith(['nginx', ['no-finish']], 'nginx no-finish')]
    public function withoutAFinishFunctionTheResponseEndsAfterTheExport(string $server, array $flags): void
    {
        $parent = self::createSpanContext();
        $this->receiver->hold($parent->traceId->toString());

        $promise = $this->requestAsync($server, 'GET', '/', ['warning', ...$flags], $parent);

        // Most of the page has left; the end waits for the export.
        $requests = $this->waitFor($parent, static fn (array $requests): bool => self::filter($requests, 'logs') !== [] && $promise->getInfo('size_download') > 0);
        $this->assertNull(self::filter($requests, 'logs')[0]['answered_at']);
        $this->assertSame(Promise::PENDING, $promise->getState(), 'the response waits for the export');

        $this->receiver->release($parent->traceId->toString());

        $response = $promise->wait();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringEndsWith("</html>\n", (string) $response->getBody());
        $this->assertCount(1, self::filter($this->waitFor($parent), 'traces'));
    }

    /**
     * A response smaller than the server's buffers, core's error page here, has nothing to send before the end: while
     * the logs request is held, not a byte of it has arrived, not even its status.
     *
     * @param list<string> $flags
     */
    #[Test]
    #[TestWith(['apache', []], 'apache')]
    #[TestWith(['nginx', ['no-finish']], 'nginx no-finish')]
    public function withoutAFinishFunctionASmallResponseArrivesAfterTheExport(string $server, array $flags): void
    {
        $parent = self::createSpanContext();
        $this->receiver->hold($parent->traceId->toString());

        $promise = $this->requestAsync($server, 'GET', '/', ['fatal', ...$flags], $parent);

        $requests = $this->waitFor($parent, static fn (array $requests): bool => self::filter($requests, 'logs') !== []);
        $this->assertNull(self::filter($requests, 'logs')[0]['answered_at']);
        $this->assertSame(Promise::PENDING, $promise->getState(), 'the response waits for the export');
        $this->assertSame(0, $promise->getInfo('http_code'), 'no status yet');
        $this->assertEqualsWithDelta(0.0, $promise->getInfo('size_download'), \PHP_FLOAT_EPSILON, 'no byte yet');

        $this->receiver->release($parent->traceId->toString());

        $response = $promise->wait();
        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringContainsString('<title>WordPress &rsaquo; Error</title>', (string) $response->getBody(), "core's error page");
        $this->assertCount(1, self::filter($this->waitFor($parent), 'traces'));
    }

    #[Test]
    #[DataProvider('servers')]
    public function aRequestThatLogsSendsItsRecordsThenItsSpans(string $server): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', ['warning'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $requests = $this->waitFor($parent);
        $this->assertSame(['logs', 'traces'], \array_column($requests, 'signal'), 'one logs request, then one traces request');
        $this->assertGreaterThan($requests[0]['answered_at'], $requests[1]['received_at'], 'the traces request arrived after the logs answer');
        $records = self::records($requests);
        $this->assertCount(1, $records);
        $this->assertSame($parent->traceId->toString(), $records[0]['traceId'] ?? null, 'the record carries the trace id');
    }

    /**
     * Where the end of the response is the end of PHP, so that a request the package did not send is a request it will
     * never send.
     *
     * @param list<string> $flags
     */
    #[Test]
    #[TestWith(['apache', []], 'apache')]
    #[TestWith(['nginx', ['no-finish']], 'nginx no-finish')]
    public function aRequestWithoutARecordSendsItsSpansOnly(string $server, array $flags): void
    {
        $parent = self::createSpanContext();
        $empty = \count($this->getRequestsWithoutTraceId());

        $response = $this->request($server, 'GET', '/', $flags, $parent);

        $this->assertSame(200, $response->getStatusCode());
        $requests = $this->receiver->getRequests($parent->traceId->toString());
        $this->assertSame(['traces'], \array_column($requests, 'signal'), 'no logs request');
        $this->assertNotNull($requests[0]['answered_at']);
        $this->assertCount($empty, $this->getRequestsWithoutTraceId(), 'no logs request without a record either');
    }

    /**
     * The same places: a trace the sampling dropped sends no traces request, and its record still leaves.
     *
     * @param list<string> $flags
     */
    #[Test]
    #[TestWith(['apache', []], 'apache')]
    #[TestWith(['nginx', ['no-finish']], 'nginx no-finish')]
    public function anUnsampledRequestSendsItsRecordsOnly(string $server, array $flags): void
    {
        $parent = self::createSpanContext(sampled: false);
        $empty = \count($this->getRequestsWithoutTraceId());

        $response = $this->request($server, 'GET', '/', ['warning', ...$flags], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $requests = $this->receiver->getRequests($parent->traceId->toString());
        $this->assertSame(['logs'], \array_column($requests, 'signal'), 'no traces request');
        $this->assertCount($empty, $this->getRequestsWithoutTraceId(), 'no traces request without a span either');
        $this->assertNotNull($requests[0]['answered_at']);
        $records = self::records($requests);
        $this->assertCount(1, $records);
        $this->assertSame($parent->traceId->toString(), $records[0]['traceId'] ?? null, 'the record carries the trace id');
    }

    /**
     * A holds its session during its export; B, with A's session, waits for it, and C, without one, does not. The
     * session id is the test's own: PHP accepts one a client sends (session.use_strict_mode is off in the images).
     */
    #[Test]
    #[DataProvider('servers')]
    public function aSessionStaysLockedDuringTheExport(string $server): void
    {
        $session = ['Cookie' => self::SESSION_COOKIE . '=' . \bin2hex(\random_bytes(16))];
        $parent = self::createSpanContext();
        $this->receiver->hold($parent->traceId->toString());

        $first = $this->requestAsync($server, 'GET', '/', ['session', 'warning'], $parent, $session);
        // A is in its export, past session_start().
        $this->waitFor($parent, static fn (array $requests): bool => self::filter($requests, 'logs') !== []);

        $secondParent = self::createSpanContext();
        $second = $this->requestAsync($server, 'GET', '/', ['session'], $secondParent, $session);
        $third = $this->request($server, 'GET', '/');

        $this->assertSame(200, $third->getStatusCode(), 'a request without the session is served meanwhile');
        $this->assertSame(Promise::PENDING, $second->getState(), 'a request with the session waits for its lock');
        $this->assertEqualsWithDelta(0.0, $second->getInfo('size_download'), \PHP_FLOAT_EPSILON, 'and has received no byte');

        $this->receiver->release($parent->traceId->toString());

        $this->assertSame(200, $first->wait()->getStatusCode());
        $this->assertSame(200, $second->wait()->getStatusCode());
        $firstTraces = self::filter($this->waitFor($parent), 'traces');
        $secondTraces = self::filter($this->waitFor($secondParent), 'traces');
        $this->assertCount(1, $firstTraces);
        $this->assertCount(1, $secondTraces);
        $this->assertGreaterThan($firstTraces[0]['answered_at'], $secondTraces[0]['received_at'], "B went on once A's export had returned");
    }

    /**
     * The exit stops the shutdown functions after it, the package's last one included: the response ends with PHP, so
     * the receiver's state is final once it is read. On nginx the package must not call the finish function: had the
     * exit not stopped it, it would end the response first and export after, and an empty receiver would prove nothing.
     *
     * @param list<string> $flags
     */
    #[Test]
    #[TestWith(['nginx', ['no-finish']], 'nginx no-finish')]
    #[TestWith(['nginx', ['no-finish', 'warning']], 'nginx no-finish warning')]
    #[TestWith(['apache', []], 'apache')]
    #[TestWith(['apache', ['warning']], 'apache warning')]
    public function anExitInALaterShutdownFunctionLosesTheExports(string $server, array $flags): void
    {
        $parent = self::createSpanContext();
        $empty = \count($this->getRequestsWithoutTraceId());

        $response = $this->request($server, 'GET', '/', ['exit', ...$flags], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringEndsWith("</html>\n", (string) $response->getBody());
        $this->assertSame([], $this->receiver->getRequests($parent->traceId->toString()), 'nothing exported');
        $this->assertCount($empty, $this->getRequestsWithoutTraceId(), 'not even an empty export');
    }

    /**
     * An undefined function, and an out-of-memory error under the flag's 64 MB limit (67108864 bytes), both raised on
     * wp_loaded; the record's message says which.
     */
    #[Test]
    #[TestWith(['nginx', 'fatal', 'Call to undefined function wpobs_undefined_function()'], 'nginx fatal')]
    #[TestWith(['nginx', 'memory', 'Allowed memory size of 67108864 bytes exhausted'], 'nginx memory')]
    #[TestWith(['apache', 'fatal', 'Call to undefined function wpobs_undefined_function()'], 'apache fatal')]
    #[TestWith(['apache', 'memory', 'Allowed memory size of 67108864 bytes exhausted'], 'apache memory')]
    public function aFatalErrorIsExportedBehindCoresErrorPage(string $server, string $flag, string $message): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', [$flag], $parent);
        $withoutPackage = $this->request($server, 'GET', '/', [$flag, 'no-package']);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame(500, $withoutPackage->getStatusCode());
        $this->assertStringContainsString('<title>WordPress &rsaquo; Error</title>', (string) $withoutPackage->getBody(), "core's error page");
        $this->assertSame((string) $withoutPackage->getBody(), (string) $response->getBody(), 'the same page as without the package');

        $requests = $this->waitFor($parent);
        $this->assertSame(['logs', 'traces'], \array_column($requests, 'signal'), 'one logs request, then one traces request');
        $this->assertGreaterThan($requests[0]['answered_at'], $requests[1]['received_at'], 'the traces request arrived after the logs answer');
        $records = self::records($requests);
        $this->assertCount(1, $records);
        $this->assertSame('Fatal error', $records[0]['severityText'] ?? null);
        $this->assertStringStartsWith($message, (string) (self::attributes($records[0])['exception.message'] ?? ''));
        $this->assertSame($parent->traceId->toString(), $records[0]['traceId'] ?? null);
        $root = self::root(self::spans($requests), $parent);
        $this->assertSame(500, self::attributes($root)['http.response.status_code'] ?? null);
        $this->assertIsArray($root['status'] ?? null);
        $this->assertSame(StatusCode::Error->value, $root['status']['code'] ?? null);
    }
}
