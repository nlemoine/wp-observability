<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Http;

use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Tests\Support\Promise;
use n5s\WpObservability\Tests\Support\Receiver;
use n5s\WpObservability\Trace\SpanContext;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

/**
 * The export end to end: the PSR-18 client wp-config.php builds sends the request's trace to the endpoint of the
 * environment, with its headers, and the response's Server-Timing field names the root the receiver stored. Through a
 * real OpenTelemetry Collector, the same holds of what the Collector decoded and forwarded: its otlp receiver accepts
 * the package's OTLP/JSON and loses nothing a twin request exported directly shares with it.
 *
 * Then the delivery as docs/end-of-request.md states it, each case by cause, the receiver answering what the test
 * queued: what is retried and with what, what is given up at once, the one export timeout of both signals, a partial
 * success, batches, compression and an endpoint nothing listens on. A case that makes the package log takes its lines
 * by the URI of its request; whether it logged anything else is the end-of-class check's to say.
 *
 * @phpstan-import-type StoredRequest from Receiver
 */
final class ExportTest extends WebTestCase
{
    /** The W3C sampled flag in a record's flags. */
    private const int FLAG_SAMPLED = 1;

    /** Through the Collector, an export waits for its forwarding too. */
    private const float COLLECTOR_TIMEOUT_SECONDS = 15.0;

    /** OTEL_EXPORTER_OTLP_ENDPOINT in compose.yaml, with each signal's path. */
    private const string LOGS_ENDPOINT = 'http://receiver:4318/v1/logs';

    private const string TRACES_ENDPOINT = 'http://receiver:4318/v1/traces';

    /** Both batch sizes under the batches flag (wp-config.php). */
    private const int BATCH_SIZE = 5;

    #[Test]
    #[DataProvider('servers')]
    public function aRequestIsExportedThroughThePsr18Client(string $server): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', parent: $parent);

        $this->assertSame(200, $response->getStatusCode());
        $requests = $this->waitFor($parent);
        $traces = self::filter($requests, 'traces');
        $this->assertCount(1, $traces, 'one traces request');
        $this->assertSame([], self::filter($requests, 'traces', 'collector'), "the package's");
        $this->assertSame('application/json', $traces[0]['headers']['content-type'] ?? null);
        // OTEL_EXPORTER_OTLP_HEADERS in compose.yaml, percent-decoded.
        $this->assertSame('Bearer wpobs-http', $traces[0]['headers']['authorization'] ?? null);
        $this->assertIsArray($traces[0]['body']);
        $resourceSpans = $traces[0]['body']['resourceSpans'] ?? null;
        $this->assertIsArray($resourceSpans);
        $this->assertCount(1, $resourceSpans);
        $this->assertIsArray($resourceSpans[0]);
        $this->assertIsArray($resourceSpans[0]['resource'] ?? null);
        $this->assertSame('wpobs-http', self::attributes($resourceSpans[0]['resource'])['service.name'] ?? null);

        $root = $this->assertExport($requests, 'package', $parent, $response);
        $this->assertSame('GET frontpage', $root['name'] ?? null);
        $port = (int) \parse_url('http://' . self::getAddress($server), \PHP_URL_PORT);
        $expected = [
            'http.request.method' => 'GET',
            'url.scheme' => 'http',
            'url.path' => '/',
            'server.address' => '127.0.0.1',
            'server.port' => $port,
            'wp.context' => 'front',
            'http.route' => '/',
            'http.response.status_code' => 200,
        ];
        $attributes = self::attributes($root);
        $this->assertSame($expected, \array_map(static fn (string $key): mixed => $attributes[$key] ?? null, \array_combine(\array_keys($expected), \array_keys($expected))));
    }

    #[Test]
    public function aRequestForwardedByTheCollectorKeepsWhatItsTwinCarries(): void
    {
        $parent = self::createSpanContext();

        $response = $this->request('nginx', 'GET', '/', ['collector', 'warning', 'sql'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $requests = $this->waitFor($parent, static fn (array $requests): bool => self::isAnswered($requests, 'collector'), self::COLLECTOR_TIMEOUT_SECONDS);
        // The forwarded traces left the Collector after the package's last export reached it: nothing went elsewhere.
        $this->assertSame([], self::filter($requests), 'the package exported to the Collector only');
        foreach ($requests as $request) {
            $this->assertStringStartsWith('OpenTelemetry Collector Contrib/', $request['headers']['user-agent'] ?? '');
        }
        $forwarded = $this->assertExport($requests, 'collector', $parent, $response);
        // A wrong decoding of these would turn them into another type or value.
        $this->assertSame(['intValue' => '200'], self::getRawAttributes($forwarded)['http.response.status_code'] ?? null, 'an integer attribute is still an integer');
        $records = self::records($requests, 'collector');
        $this->assertCount(1, $records, "the warning's record");
        $this->assertSame(Severity::Warn->value, $records[0]['severityNumber'] ?? null);
        $this->assertSame(['stringValue' => 'Warning: wpobs-flags warning'], $records[0]['body'] ?? null);
        $this->assertSame('exception', $records[0]['eventName'] ?? null);
        $this->assertSame(self::FLAG_SAMPLED, $records[0]['flags'] ?? null);

        $twinParent = self::createSpanContext();

        $twinResponse = $this->request('nginx', 'GET', '/', ['warning', 'sql'], $twinParent);

        $this->assertSame(200, $twinResponse->getStatusCode());
        $twinRequests = $this->waitFor($twinParent, static fn (array $requests): bool => self::isAnswered($requests, 'package'));
        $direct = $this->assertExport($twinRequests, 'package', $twinParent, $twinResponse);
        // Only what two requests share: never span counts, ids or times.
        foreach (['traces', 'logs'] as $signal) {
            $this->assertSame($this->getResource($twinRequests, 'package', $signal), $this->getResource($requests, 'collector', $signal), 'the ' . $signal . ' resource');
            $this->assertEquals($this->getScopes($twinRequests, 'package', $signal), $this->getScopes($requests, 'collector', $signal), 'the ' . $signal . ' scope');
        }
        $this->assertSame($direct['name'] ?? null, $forwarded['name'] ?? null, "the root's name");
        $this->assertSame($direct['kind'] ?? null, $forwarded['kind'] ?? null, "the root's kind");
        $this->assertSame($this->getValueTypes($direct), $this->getValueTypes($forwarded), "the root's attribute keys and the type of each value");
        $this->assertSame(self::names(self::children(self::spans($twinRequests), $direct)), self::names(self::children(self::spans($requests, 'collector'), $forwarded)), 'the phase chain');
        $twinRecords = self::records($twinRequests);
        $this->assertCount(1, $twinRecords);
        foreach (['severityNumber', 'severityText', 'eventName', 'body'] as $field) {
            $this->assertSame($twinRecords[0][$field] ?? null, $records[0][$field] ?? null, "the record's " . $field);
        }
    }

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

    /**
     * Two 503s, then the usual answer: the logs request is sent again as it was, and the spans follow; nothing is logged.
     * Under PHP-FPM, which hands the response over first: no visitor waits for the retries.
     */
    #[Test]
    public function aRetryableAnswerIsRetriedWithTheSameBody(): void
    {
        $parent = self::createSpanContext();
        $this->receiver->addResponse($parent->traceId->toString(), 'logs', new Response(503));
        $this->receiver->addResponse($parent->traceId->toString(), 'logs', new Response(503));

        $response = $this->request('nginx', 'GET', '/', ['warning'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $requests = $this->waitFor($parent);
        $logs = self::filter($requests, 'logs');
        $this->assertSame([503, 503, 200], \array_column($logs, 'status'), 'three attempts, the last one accepted');
        foreach ([1, 2] as $attempt) {
            $this->assertSame($logs[0]['body'], $logs[$attempt]['body'], 'the same records');
            $this->assertSame($logs[0]['size'], $logs[$attempt]['size'], 'the same bytes');
            $this->assertGreaterThan($logs[$attempt - 1]['answered_at'], $logs[$attempt]['received_at'], 'sent again after the answer');
        }
        $traces = self::filter($requests, 'traces');
        $this->assertCount(1, $traces);
        $this->assertGreaterThan($logs[2]['answered_at'], $traces[0]['received_at'], 'the spans after the records were accepted');
        $this->assertCount(1, self::records([$logs[2]]), "the warning's record");
    }

    /**
     * The same two 503s where the visitor waits for the export: one attempt and no retry, one line, and the spans still
     * go. A failing endpoint costs the visitor no wait.
     *
     * @param list<string> $flags
     */
    #[Test]
    #[DataProvider('serversWithoutFinish')]
    public function aRetryableAnswerIsNotRetriedWhereTheVisitorWaits(string $server, array $flags): void
    {
        $parent = self::createSpanContext();
        $this->receiver->addResponse($parent->traceId->toString(), 'logs', new Response(503));
        $this->receiver->addResponse($parent->traceId->toString(), 'logs', new Response(503));
        $uri = $this->createUri();

        $response = $this->request($server, 'GET', $uri, ['warning', ...$flags], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $requests = $this->waitFor($parent);
        $this->assertSame([503], \array_column(self::filter($requests, 'logs'), 'status'), 'one attempt');
        $this->assertCount(1, self::filter($requests, 'traces'), 'the spans still leave');
        $this->assertLoggerLines($server, $uri, [
            ['error', '1 log record(s) lost: OTLP export to ' . self::LOGS_ENDPOINT . ' returned HTTP 503. 1 attempt in %d ms, no retry left.'],
        ]);
    }

    /** A 400 is the receiver's last word: one attempt, one line with the status and its message, and the spans still go. */
    #[Test]
    #[DataProvider('servers')]
    public function aStatusThatIsNotRetriedCostsOneAttemptAndOneLine(string $server): void
    {
        $parent = self::createSpanContext();
        $this->receiver->addResponse($parent->traceId->toString(), 'logs', new Response(400, ['Content-Type' => 'application/json'], '{"code":3,"message":"invalid record"}'));
        $uri = $this->createUri();

        $response = $this->request($server, 'GET', $uri, ['warning'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $requests = $this->waitFor($parent);
        $this->assertSame([400], \array_column(self::filter($requests, 'logs'), 'status'), 'one attempt');
        $this->assertCount(1, self::filter($requests, 'traces'), 'the spans still leave');
        $this->assertLoggerLines($server, $uri, [
            ['error', '1 log record(s) lost: OTLP export to ' . self::LOGS_ENDPOINT . ' returned HTTP 400: "invalid record". 1 attempt in %d ms.'],
        ]);
    }

    /**
     * A Retry-After that passes the export timeout is not waited for: the batch is given up at once, and the spans go.
     * Under PHP-FPM, where the export retries.
     */
    #[Test]
    public function aWaitPastTheExportTimeoutGivesTheBatchUp(): void
    {
        $parent = self::createSpanContext();
        $this->receiver->addResponse($parent->traceId->toString(), 'logs', new Response(429, ['Retry-After' => '3600']));
        $uri = $this->createUri();

        $response = $this->request('nginx', 'GET', $uri, ['warning'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $requests = $this->waitFor($parent);
        $this->assertSame([429], \array_column(self::filter($requests, 'logs'), 'status'), 'one attempt, no wait');
        $this->assertCount(1, self::filter($requests, 'traces'), 'the spans still leave');
        $this->assertLoggerLines('nginx', $uri, [
            ['error', '1 log record(s) lost: OTLP export to ' . self::LOGS_ENDPOINT . ' returned HTTP 429. 1 attempt in %d ms, the next wait would pass the export timeout.'],
        ]);
    }

    /**
     * The places where the end of the response is the end of PHP, each with the two answers the held logs request can
     * get once released: 200 and 503.
     *
     * @return iterable<string, array{string, list<string>, ?int}>
     */
    public static function budgetCases(): iterable
    {
        foreach (self::serversWithoutFinish() as $label => [$server, $flags]) {
            yield $label . ', answered 200' => [$server, $flags, null];
            yield $label . ', answered 503' => [$server, $flags, 503];
        }
    }

    /**
     * A timeout of 1 ms, and the logs request held past it. An attempt in flight is not interrupted: answered 200, the
     * records are delivered and only the spans are lost, never attempted; answered 503, the records are given up too,
     * with no retry where the visitor waits, one line per signal. Where the end of the response is PHP's, so that the
     * missing traces request is final once the response is complete.
     *
     * @param list<string> $flags
     */
    #[Test]
    #[DataProvider('budgetCases')]
    public function theExportTimeoutIsOneBudgetForBothSignals(string $server, array $flags, ?int $status): void
    {
        $parent = self::createSpanContext();
        $traceId = $parent->traceId->toString();
        $empty = \count($this->getRequestsWithoutTraceId());
        $this->receiver->hold($traceId);
        if ($status !== null) {
            $this->receiver->addResponse($traceId, 'logs', new Response($status));
        }
        $uri = $this->createUri();

        $promise = $this->requestAsync($server, 'GET', $uri, ['timeout', 'warning', ...$flags], $parent);

        // The first attempt was sent within the timeout; it is held past it.
        $requests = $this->waitFor($parent, static fn (array $requests): bool => self::filter($requests, 'logs') !== []);
        $this->assertNull(self::filter($requests, 'logs')[0]['answered_at']);
        $this->assertSame(Promise::PENDING, $promise->getState(), 'the response waits for the export');

        $this->receiver->release($traceId);

        $this->assertSame(200, $promise->wait()->getStatusCode());
        $requests = $this->receiver->getRequests($traceId);
        $this->assertSame([['logs', $status ?? 200]], \array_map(static fn (array $request): array => [$request['signal'], $request['status']], $requests), 'one logs request, no retry, no traces request');
        $this->assertCount($empty, $this->getRequestsWithoutTraceId(), 'no traces request without a span either');
        $spansLost = ['error', '%d span(s) lost: OTLP export to ' . self::TRACES_ENDPOINT . ' failed: the export timeout was spent. 0 attempts in %d ms.'];
        $this->assertLoggerLines($server, $uri, $status === null ? [$spansLost] : [
            ['error', '1 log record(s) lost: OTLP export to ' . self::LOGS_ENDPOINT . ' returned HTTP 503. 1 attempt in %d ms, no retry left.'],
            $spansLost,
        ]);
    }

    /** A 2xx that rejects part of the batch: the receiver kept the rest, so nothing is sent again; one line says it. */
    #[Test]
    #[DataProvider('servers')]
    public function aPartialSuccessIsReportedOnce(string $server): void
    {
        $parent = self::createSpanContext();
        $this->receiver->addResponse($parent->traceId->toString(), 'logs', new Response(200, ['Content-Type' => 'application/json'], '{"partialSuccess":{"rejectedLogRecords":"1","errorMessage":"record too old"}}'));
        $uri = $this->createUri();

        $response = $this->request($server, 'GET', $uri, ['warning'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $requests = $this->waitFor($parent);
        $this->assertSame([200], \array_column(self::filter($requests, 'logs'), 'status'), 'one attempt');
        $this->assertCount(1, self::filter($requests, 'traces'), 'the spans still leave');
        $this->assertLoggerLines($server, $uri, [
            ['error', '1 of 1 log record(s) rejected by the receiver: "record too old"'],
        ]);
    }

    /**
     * Both batch sizes at 5: the trace leaves in requests of at most five spans, one after the other, each a complete
     * body with the resource, the root in the last; together they are the trace a single request carries. The record
     * leaves first.
     */
    #[Test]
    #[DataProvider('servers')]
    public function aTraceLeavesInBatchesOneAfterTheOther(string $server): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', ['batches', 'warning'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        // The root ends last, so its batch is the last.
        $requests = $this->waitFor($parent, static fn (array $requests): bool => \array_filter(
            self::filter($requests, 'traces'),
            static fn (array $request): bool => $request['answered_at'] !== null && \in_array($parent->spanId->toString(), \array_column(self::spans([$request]), 'parentSpanId'), true),
        ) !== []);
        $logs = self::filter($requests, 'logs');
        $traces = self::filter($requests, 'traces');
        $this->assertCount(1, $logs);
        $this->assertGreaterThan(2, \count($traces), 'several traces requests');
        $previous = $logs[0];
        foreach ($traces as $index => $request) {
            $this->assertGreaterThan($previous['answered_at'], $request['received_at'], 'request ' . $index . ' after the previous answer');
            $spans = self::spans([$request]);
            $this->assertNotSame([], $spans);
            $this->assertLessThanOrEqual(self::BATCH_SIZE, \count($spans), 'request ' . $index);
            if ($index < \count($traces) - 1) {
                $this->assertCount(self::BATCH_SIZE, $spans, 'every batch but the last is full');
            }
            $this->assertIsArray($request['body']);
            $resourceSpans = (array) ($request['body']['resourceSpans'] ?? []);
            $this->assertCount(1, $resourceSpans);
            $this->assertIsArray($resourceSpans[0]);
            $this->assertIsArray($resourceSpans[0]['resource'] ?? null);
            $this->assertSame('wpobs-http', self::attributes($resourceSpans[0]['resource'])['service.name'] ?? null, 'request ' . $index . ' carries the resource');
            $previous = $request;
        }
        $root = $this->assertExport($requests, 'package', $parent, $response);
        $this->assertContains($root, self::spans([$traces[\count($traces) - 1]]), 'the root in the last batch');
    }

    /** gzip for both signals: each request says so, the receiver decodes it to the export, and fewer bytes travel. */
    #[Test]
    #[DataProvider('servers')]
    public function aCompressedExportIsSmallerAndDecodesToTheSameExport(string $server): void
    {
        $parent = self::createSpanContext();
        $twinParent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', ['gzip', 'warning'], $parent);
        $twinResponse = $this->request($server, 'GET', '/', ['warning'], $twinParent);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(200, $twinResponse->getStatusCode());
        $requests = $this->waitFor($parent);
        $twinRequests = $this->waitFor($twinParent);
        foreach (['logs', 'traces'] as $signal) {
            $compressed = self::filter($requests, $signal);
            $plain = self::filter($twinRequests, $signal);
            $this->assertCount(1, $compressed);
            $this->assertCount(1, $plain);
            $this->assertSame('gzip', $compressed[0]['headers']['content-encoding'] ?? null, $signal);
            $this->assertArrayNotHasKey('content-encoding', $plain[0]['headers'], $signal . ' without the flag');
            $this->assertSame([$parent->traceId->toString()], $compressed[0]['trace_ids'], $signal . ': decoded to a body carrying the trace');
            $this->assertLessThan($plain[0]['size'], $compressed[0]['size'], $signal . ': fewer bytes than its twin');
        }
        $this->assertExport($requests, 'package', $parent, $response);
        $this->assertCount(1, self::records($requests));
    }

    /**
     * A refused connection is a client failure, retried like a 503: four attempts per signal, then one line each. The
     * visitor does not wait for them under PHP-FPM, which hands the response over first. Nothing reaches the receiver:
     * once both lines are written, both exports are over.
     */
    #[Test]
    public function anEndpointNothingListensOnCostsFourAttemptsPerSignal(): void
    {
        $parent = self::createSpanContext();
        $uri = $this->createUri();

        $response = $this->request('nginx', 'GET', $uri, ['unreachable', 'warning'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringEndsWith("</html>\n", (string) $response->getBody(), 'the whole page');
        $this->assertLoggerLines('nginx', $uri, [
            ['error', '1 log record(s) lost: OTLP export to http://receiver:4319/v1/logs failed: %s. 4 attempts in %d ms, no retry left.'],
            ['error', '%d span(s) lost: OTLP export to http://receiver:4319/v1/traces failed: %s. 4 attempts in %d ms, no retry left.'],
        ]);
        $this->assertSame([], $this->receiver->getRequests($parent->traceId->toString()), 'nothing went elsewhere');
    }

    /**
     * The same endpoint where the visitor waits for the export: one attempt per signal, no retry and no wait, one line
     * each, and the whole page.
     *
     * @param list<string> $flags
     */
    #[Test]
    #[DataProvider('serversWithoutFinish')]
    public function anEndpointNothingListensOnCostsOneAttemptPerSignalWhereTheVisitorWaits(string $server, array $flags): void
    {
        $parent = self::createSpanContext();
        $uri = $this->createUri();

        $response = $this->request($server, 'GET', $uri, ['unreachable', 'warning', ...$flags], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringEndsWith("</html>\n", (string) $response->getBody(), 'the whole page');
        $this->assertLoggerLines($server, $uri, [
            ['error', '1 log record(s) lost: OTLP export to http://receiver:4319/v1/logs failed: %s. 1 attempt in %d ms, no retry left.'],
            ['error', '%d span(s) lost: OTLP export to http://receiver:4319/v1/traces failed: %s. 1 attempt in %d ms, no retry left.'],
        ]);
        $this->assertSame([], $this->receiver->getRequests($parent->traceId->toString()), 'nothing went elsewhere');
    }

    /**
     * What the test knows of a request it sent, in what one source stored, and the forms a decoding could break. Every
     * span and record carries the sent trace id; the root has the span id of the response's Server-Timing field and
     * the sent span as its parent; every other parent, and each record's span, is a span of the batch; the root's
     * children are contiguous. Ids are 32 and 16 hexadecimal characters, times decimal strings with a start not after
     * the end, kinds, severity numbers and flags JSON integers, a span's integer attributes JSON strings of decimal
     * digits.
     *
     * @param list<StoredRequest>   $requests
     * @param 'package'|'collector' $source
     * @return array<string, mixed> the root
     */
    private function assertExport(array $requests, string $source, SpanContext $parent, ResponseInterface $response): array
    {
        $traceId = $parent->traceId->toString();
        $spans = self::spans($requests, $source);
        $root = self::root($spans, $parent);
        $traceparent = self::getTraceparent($response);
        $this->assertNotNull($traceparent, 'the response carries the root context');
        $context = SpanContext::fromTraceparent($traceparent);
        $this->assertInstanceOf(SpanContext::class, $context);
        $this->assertSame($traceId, $context->traceId->toString());
        $this->assertSame($root['spanId'] ?? null, $context->spanId->toString(), 'the header names the stored root');
        $this->assertTrue($context->sampled);

        $ids = \array_column($spans, 'spanId');
        $this->assertCount(\count($ids), \array_unique($ids), 'span ids are unique');
        foreach ($spans as $span) {
            $name = \is_string($span['name'] ?? null) ? $span['name'] : '';
            $this->assertSame($traceId, $span['traceId'] ?? null, $name . ' carries the sent trace id');
            $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', (string) ($span['spanId'] ?? ''), $name);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', (string) ($span['parentSpanId'] ?? ''), $name);
            if ($span !== $root) {
                $this->assertContains($span['parentSpanId'], $ids, $name . "'s parent is a span of the batch");
            }
            $this->assertIsInt($span['kind'] ?? null, $name);
            $this->assertIsString($span['startTimeUnixNano'] ?? null, $name);
            $this->assertIsString($span['endTimeUnixNano'] ?? null, $name);
            $this->assertMatchesRegularExpression('/^\d+$/', $span['startTimeUnixNano'], $name);
            $this->assertMatchesRegularExpression('/^\d+$/', $span['endTimeUnixNano'], $name);
            $this->assertLessThanOrEqual((int) $span['endTimeUnixNano'], (int) $span['startTimeUnixNano'], $name . ' starts before it ends');
            foreach (self::getRawAttributes($span) as $key => $value) {
                if (\array_key_exists('intValue', $value)) {
                    $this->assertIsString($value['intValue'], $name . ' ' . $key . ': an int64 is a JSON string');
                    $this->assertMatchesRegularExpression('/^-?\d+$/', $value['intValue'], $name . ' ' . $key);
                }
            }
        }
        foreach (self::records($requests, $source) as $record) {
            $this->assertSame($traceId, $record['traceId'] ?? null, 'the record carries the sent trace id');
            $this->assertContains($record['spanId'] ?? null, $ids, "the record's span is a span of the batch");
            $this->assertIsInt($record['severityNumber'] ?? null);
            $this->assertIsInt($record['flags'] ?? null);
            $this->assertMatchesRegularExpression('/^\d+$/', (string) ($record['timeUnixNano'] ?? ''));
        }
        $this->assertContiguousChildren($spans, $root);

        return $root;
    }

    /**
     * The front page under a URI of the test's own, which the fixture's logger writes beside each line: the lines of one
     * request are told from those of any other.
     */
    private function createUri(): string
    {
        return '/?wpobs-export=' . \bin2hex(\random_bytes(8));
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

    /**
     * The root's children cover the root from its start to its end without a gap or an overlap: each starts where the
     * previous one ended.
     *
     * @param list<array<string, mixed>> $spans
     * @param array<string, mixed>       $root
     */
    private function assertContiguousChildren(array $spans, array $root): void
    {
        $children = self::children($spans, $root);
        $this->assertSame([...self::TRUNK, 'wp.main', 'wp.template', 'wp.shutdown'], self::names($children));
        $end = $root['startTimeUnixNano'];
        foreach ($children as $child) {
            $this->assertSame($end, $child['startTimeUnixNano'], $child['name'] . ' starts where the previous span ended');
            $end = $child['endTimeUnixNano'];
        }
        $this->assertSame($root['endTimeUnixNano'], $end, 'wp.shutdown ends with the root');
    }

    /**
     * Each attribute key with the type of its value (stringValue, intValue, …), by key: the Collector may reorder them.
     *
     * @param array<string, mixed> $item
     * @return array<string, int|string|null>
     */
    private function getValueTypes(array $item): array
    {
        $types = \array_map(\array_key_first(...), self::getRawAttributes($item));
        \ksort($types);

        return $types;
    }

    /**
     * The resource attributes of one signal's requests from one source, decoded, by key.
     *
     * @param list<StoredRequest> $requests
     * @return array<string, mixed>
     */
    private function getResource(array $requests, string $source, string $signal): array
    {
        $bodies = \array_column(self::filter($requests, $signal, $source), 'body');
        $this->assertCount(1, $bodies, 'one ' . $signal . ' request from ' . $source);
        $resources = (array) ($bodies[0][$signal === 'traces' ? 'resourceSpans' : 'resourceLogs'] ?? []);
        $this->assertCount(1, $resources, 'one resource');
        $this->assertIsArray($resources[0]);
        $this->assertIsArray($resources[0]['resource'] ?? null);
        $attributes = self::attributes($resources[0]['resource']);
        \ksort($attributes);

        return $attributes;
    }

    /**
     * The scopes of one signal's requests from one source.
     *
     * @param list<StoredRequest> $requests
     * @return list<mixed>
     */
    private function getScopes(array $requests, string $source, string $signal): array
    {
        $scopes = [];
        foreach (\array_column(self::filter($requests, $signal, $source), 'body') as $body) {
            foreach ((array) ($body[$signal === 'traces' ? 'resourceSpans' : 'resourceLogs'] ?? []) as $resource) {
                foreach ((array) ($resource[$signal === 'traces' ? 'scopeSpans' : 'scopeLogs'] ?? []) as $scope) {
                    $scopes[] = $scope['scope'] ?? null;
                }
            }
        }

        return $scopes;
    }
}
