<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Spool;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Exception\RuntimeException;
use n5s\WpObservability\Exception\TransportException;
use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Spool\FileSpool;
use n5s\WpObservability\Spool\Segment;
use n5s\WpObservability\Spool\ShipResult;
use n5s\WpObservability\Spool\SpoolInterface;
use n5s\WpObservability\Spool\SpoolShipper;
use n5s\WpObservability\Spool\SpoolTransport;
use n5s\WpObservability\Tests\Support\ArraySpool;
use n5s\WpObservability\Tests\Support\RecordingSpool;
use n5s\WpObservability\Tests\Support\RecordingTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class SpoolShipperTest extends TestCase
{
    private const int NANOSECONDS = 1_000_000_000;

    private const int MINUTE = 60 * self::NANOSECONDS;

    private const string UNAVAILABLE = 'OTLP export to https://collector.test/v1/logs returned HTTP 503. 4 attempts in 412 ms, no retry left.';

    private const string BAD_REQUEST = 'OTLP export to https://collector.test/v1/traces returned HTTP 400.';

    private TestClock $clock;

    private ArraySpool $arraySpool;

    private RecordingSpool $spool;

    private TestLogger $logger;

    private RecordingTransport $traces;

    private RecordingTransport $logs;

    private RecordingTransport $metrics;

    protected function setUp(): void
    {
        $this->clock = new TestClock(1_800_000_000 * self::NANOSECONDS);
        $this->arraySpool = new ArraySpool($this->clock);
        $this->spool = new RecordingSpool($this->arraySpool);
        $this->logger = new TestLogger();
        $this->traces = new RecordingTransport();
        $this->logs = new RecordingTransport();
        $this->metrics = new RecordingTransport();
    }

    /** @param array<string, mixed> $arguments named arguments of the constructor, over the test's */
    private function shipper(array $arguments = []): SpoolShipper
    {
        return new SpoolShipper(...$arguments + [
            'spool' => $this->spool,
            'rescue' => new Rescue($this->logger),
            'clock' => $this->clock,
            'tracesMaxExportBatchSize' => 512,
            'logsMaxExportBatchSize' => 512,
            'tracesTransport' => $this->traces,
            'logsTransport' => $this->logs,
            'metricsTransport' => $this->metrics,
        ]);
    }

    /** A spans request, one span per name. */
    private function traces(string ...$names): string
    {
        return '{"resourceSpans":[{"resource":{},"scopeSpans":[{"scope":{"name":"s"},"spans":[' . \implode(',', \array_map(static fn (string $name): string => '{"name":"' . $name . '"}', $names)) . ']}]}]}';
    }

    /** A log records request, one record per body. */
    private function logs(string ...$bodies): string
    {
        return '{"resourceLogs":[{"resource":{},"scopeLogs":[{"scope":{"name":"s"},"logRecords":[' . \implode(',', \array_map(static fn (string $body): string => '{"body":{"stringValue":"' . $body . '"}}', $bodies)) . ']}]}]}';
    }

    /** A metrics request with one sum point. */
    private function metrics(int $value, string $context = 'front'): string
    {
        return '{"resourceMetrics":[{"resource":{},"scopeMetrics":[{"scope":{"name":"s"},"metrics":[{"name":"c","sum":{"aggregationTemporality":1,"isMonotonic":true,"dataPoints":[{"asInt":"' . $value . '","attributes":[{"key":"wp.context","value":{"stringValue":"' . $context . '"}}]}]}}]}]}]}';
    }

    /** Pushes one entry per request into the current window. */
    private function push(Signal $signal, string ...$entries): void
    {
        foreach ($entries as $entry) {
            $this->spool->push($signal, $entry);
        }
    }

    /** Closes the current window, and the next ones when asked. */
    private function closeWindows(int $count = 1): void
    {
        $this->clock->advance($count * self::MINUTE);
    }

    /**
     * The names of the spans or the bodies of the records each request carried, request by request.
     *
     * @return list<list<string>>
     */
    private function sentItems(RecordingTransport $transport): array
    {
        $requests = [];
        foreach ($transport->sent as [$body, $contentType]) {
            $this->assertSame('application/json', $contentType);
            \preg_match_all('/"(?:name|stringValue)":"([a-z]\d*)"/', $body, $matches);
            $requests[] = \array_values(\array_filter($matches[1], static fn (string $item): bool => $item !== 's'));
        }

        return $requests;
    }

    /**
     * What waits in the spool for a signal, its segments' entries.
     *
     * @return list<list<string>>
     */
    private function waiting(Signal $signal): array
    {
        $waiting = [];
        foreach ($this->arraySpool->getSegments($signal) as $segment) {
            $waiting[] = \array_values(\is_array($segment->entries) ? $segment->entries : \iterator_to_array($segment->entries, false));
        }

        return $waiting;
    }

    /** @return list<array{string, string}> each logged line, level and message */
    private function lines(): array
    {
        return \array_map(static fn (array $record): array => [(string) $record['level'], (string) $record['message']], $this->logger->records);
    }

    #[Test]
    public function signalsAreSentInTheOrderOfTheFinalStepAndSegmentsOldestFirst(): void
    {
        $transport = new RecordingTransport();
        $this->push(Signal::Traces, $this->traces('t1'));
        $this->push(Signal::Metrics, $this->metrics(1));
        $this->push(Signal::Logs, $this->logs('l1'));
        $this->closeWindows();
        $this->push(Signal::Logs, $this->logs('l2'));
        $this->push(Signal::Traces, $this->traces('t2'));
        $this->closeWindows();

        $result = $this->shipper(['tracesTransport' => $transport, 'logsTransport' => $transport, 'metricsTransport' => $transport])->ship(30);

        // The metric's name is c.
        $this->assertSame([['l1'], ['l2'], ['t1'], ['t2'], ['c']], $this->sentItems($transport));
        $this->assertStringContainsString('"resourceMetrics"', $transport->sent[4][0]);
        $this->assertTrue($result->isAcquired);
        $this->assertTrue($result->isSuccessful());
        $this->assertSame([], $this->lines());
        $this->assertSame(
            ['acquire', 'getSegments:logs', 'delete:logs', 'delete:logs', 'getSegments:traces', 'delete:traces', 'delete:traces', 'getSegments:metrics', 'delete:metrics', 'release'],
            \array_values(\array_filter($this->spool->calls, static fn (string $call): bool => !\str_starts_with($call, 'push'))),
        );
        $this->assertSame([], $this->waiting(Signal::Logs));
        $this->assertSame([], $this->waiting(Signal::Traces));
        $this->assertSame([], $this->waiting(Signal::Metrics));
    }

    #[Test]
    public function aWindowStillOpenIsLeftAlone(): void
    {
        $this->push(Signal::Logs, $this->logs('l1'));

        $result = $this->shipper()->ship(30);

        $this->assertSame([], $this->logs->sent);
        $this->assertTrue($result->isSuccessful());
        $this->closeWindows();
        $this->assertSame([[$this->logs('l1')]], $this->waiting(Signal::Logs));
    }

    #[Test]
    public function requestsAreMergedAndCutAtTheBatchSize(): void
    {
        $this->push(Signal::Traces, $this->traces('a', 'b'), $this->traces('c', 'd'), $this->traces('e'));
        $this->push(Signal::Logs, $this->logs('f', 'g'), $this->logs('h'));
        $this->closeWindows();

        $result = $this->shipper(['tracesMaxExportBatchSize' => 3, 'logsMaxExportBatchSize' => 3])->ship(30);

        $this->assertSame([['a', 'b'], ['c', 'd', 'e']], $this->sentItems($this->traces));
        $this->assertSame([['f', 'g', 'h']], $this->sentItems($this->logs));
        $this->assertSame([2, 5, 1, 3], [$result->getRequestCount(Signal::Traces), $result->getItemCount(Signal::Traces), $result->getRequestCount(Signal::Logs), $result->getItemCount(Signal::Logs)]);
    }

    #[Test]
    public function oneMetricsRequestPerSegment(): void
    {
        $this->push(Signal::Metrics, $this->metrics(1), $this->metrics(2), $this->metrics(4, 'admin'));
        $this->closeWindows();
        $this->push(Signal::Metrics, $this->metrics(8));
        $this->closeWindows();

        $result = $this->shipper()->ship(30);

        $this->assertCount(2, $this->metrics->sent);
        $this->assertStringContainsString('"asInt":"3"', $this->metrics->sent[0][0]);
        $this->assertStringContainsString('"asInt":"4"', $this->metrics->sent[0][0]);
        $this->assertStringContainsString('"startTimeUnixNano":"1800000000000000000","timeUnixNano":"1800000060000000000"', $this->metrics->sent[0][0]);
        $this->assertStringContainsString('"asInt":"8"', $this->metrics->sent[1][0]);
        $this->assertStringContainsString('"startTimeUnixNano":"1800000060000000000","timeUnixNano":"1800000120000000000"', $this->metrics->sent[1][0]);
        $this->assertSame(2, $result->getRequestCount(Signal::Metrics));
        $this->assertSame(3, $result->getItemCount(Signal::Metrics));
    }

    #[Test]
    public function aFailureThatMayPassKeepsWhatWasNotDeliveredAndStopsItsSignalOnly(): void
    {
        $this->push(Signal::Logs, $this->logs('a'), $this->logs('b'), $this->logs('c'));
        $this->push(Signal::Traces, $this->traces('t1'));
        $this->push(Signal::Metrics, $this->metrics(1));
        $this->closeWindows();
        $this->push(Signal::Logs, $this->logs('d'));
        $this->closeWindows();
        $this->logs->addResponse(null);
        $this->logs->addResponse(new TransportException(self::UNAVAILABLE, true));

        $result = $this->shipper(['logsMaxExportBatchSize' => 1])->ship(30);

        $this->assertSame([['a'], ['b']], $this->sentItems($this->logs));
        $this->assertSame([[$this->logs('b'), $this->logs('c')], [$this->logs('d')]], $this->waiting(Signal::Logs));
        $this->assertSame([['t1']], $this->sentItems($this->traces));
        $this->assertCount(1, $this->metrics->sent);
        $this->assertSame([['warning', '[wp-observability] Spool: 1 log record(s) kept for a later run: ' . self::UNAVAILABLE]], $this->lines());
        $this->assertSame(['count' => 1], $this->logger->records[0]['context']);
        $this->assertSame([1, 1, 1, 0, 2], [$result->getRequestCount(Signal::Logs), $result->getItemCount(Signal::Logs), $result->getFailedRequestCount(Signal::Logs), $result->getLostCount(Signal::Logs), $result->getRemainingWindowCount(Signal::Logs)]);
        $this->assertSame(0, $result->getRemainingWindowCount(Signal::Traces));
        $this->assertFalse($result->isSuccessful());
    }

    #[Test]
    public function aLaterRunSendsWhatWasKept(): void
    {
        $this->push(Signal::Logs, $this->logs('a'), $this->logs('b'));
        $this->closeWindows();
        $this->logs->addResponse(new TransportException(self::UNAVAILABLE, true));
        $shipper = $this->shipper();
        $shipper->ship(30);

        $result = $shipper->ship(30);

        $this->assertSame([['a', 'b'], ['a', 'b']], $this->sentItems($this->logs));
        $this->assertTrue($result->isSuccessful());
        $this->assertSame(0, $result->getFailedRequestCount(Signal::Logs));
        $this->assertSame([], $this->waiting(Signal::Logs));
        $this->assertCount(1, $this->lines());
    }

    #[Test]
    public function aRefusalForGoodLosesItsItemsAndTheNextRequestsGoOn(): void
    {
        $this->push(Signal::Traces, $this->traces('a'), $this->traces('b'), $this->traces('c'));
        $this->closeWindows();
        $this->push(Signal::Traces, $this->traces('d'));
        $this->closeWindows();
        $this->traces->addResponse(new TransportException(self::BAD_REQUEST));
        $this->traces->addResponse(null);
        $this->traces->addResponse(new TransportException(self::BAD_REQUEST));

        $result = $this->shipper(['tracesMaxExportBatchSize' => 1])->ship(30);

        $this->assertSame([['a'], ['b'], ['c'], ['d']], $this->sentItems($this->traces));
        $this->assertSame([], $this->waiting(Signal::Traces));
        $this->assertSame([
            ['error', '[wp-observability] Spool: 1 span(s) lost: ' . self::BAD_REQUEST],
            ['warning', '[wp-observability] Spool: 2 request(s) failed, 2 item(s) lost, 0 rejected by the receiver, 0 unreadable entry(ies), 0 window(s) left for a later run.'],
        ], $this->lines());
        $this->assertSame(['count' => 1], $this->logger->records[0]['context']);
        $this->assertSame(['count' => 2], $this->logger->records[1]['context']);
        $this->assertSame([2, 2, 2, 2], [$result->getRequestCount(Signal::Traces), $result->getItemCount(Signal::Traces), $result->getFailedRequestCount(Signal::Traces), $result->getLostCount(Signal::Traces)]);
        $this->assertFalse($result->isSuccessful());
    }

    #[Test]
    public function oneRefusalSaysEverythingInItsLine(): void
    {
        $this->push(Signal::Traces, $this->traces('a', 'b'));
        $this->closeWindows();
        $this->traces->addResponse(new TransportException(self::BAD_REQUEST));

        $this->shipper()->ship(30);

        $this->assertSame([['error', '[wp-observability] Spool: 2 span(s) lost: ' . self::BAD_REQUEST]], $this->lines());
    }

    #[Test]
    public function aPartialSuccessIsCountedAndNeverSentAgain(): void
    {
        $this->push(Signal::Metrics, $this->metrics(1), $this->metrics(2, 'admin'));
        $this->closeWindows();
        $this->push(Signal::Metrics, $this->metrics(4));
        $this->closeWindows();
        $this->metrics->addResponse('{"partialSuccess":{"rejectedDataPoints":"1","errorMessage":"out of order"}}');
        $this->metrics->addResponse('{"partialSuccess":{"rejectedDataPoints":"1"}}');

        $result = $this->shipper()->ship(30);

        $this->assertCount(2, $this->metrics->sent);
        $this->assertSame([], $this->waiting(Signal::Metrics));
        $this->assertSame([
            ['error', '[wp-observability] Spool: 1 of 2 data point(s) rejected by the receiver: "out of order"'],
            ['warning', '[wp-observability] Spool: 0 request(s) failed, 0 item(s) lost, 2 rejected by the receiver, 0 unreadable entry(ies), 0 window(s) left for a later run.'],
        ], $this->lines());
        $this->assertSame(['count' => 1], $this->logger->records[0]['context']);
        $this->assertSame([2, 3, 2], [$result->getRequestCount(Signal::Metrics), $result->getItemCount(Signal::Metrics), $result->getRejectedCount(Signal::Metrics)]);
        $this->assertFalse($result->isSuccessful());
    }

    #[Test]
    public function aPartialSuccessWithoutAMessageEndsItsLine(): void
    {
        $this->push(Signal::Logs, $this->logs('a'));
        $this->closeWindows();
        $this->logs->addResponse('{"partialSuccess":{"rejectedLogRecords":1}}');

        $this->shipper()->ship(30);

        $this->assertSame([['error', '[wp-observability] Spool: 1 of 1 log record(s) rejected by the receiver.']], $this->lines());
    }

    #[Test]
    public function aMessageWithoutRejectedItemsIsToldOncePerSignal(): void
    {
        $this->push(Signal::Traces, $this->traces('a'), $this->traces('b'));
        $this->push(Signal::Logs, $this->logs('c'));
        $this->closeWindows();
        $this->traces->addResponse('{"partialSuccess":{"errorMessage":"slow down"}}');
        $this->traces->addResponse('{"partialSuccess":{"errorMessage":"slow down"}}');
        $this->logs->addResponse('{"partialSuccess":{"errorMessage":"deprecated"}}');

        $result = $this->shipper(['tracesMaxExportBatchSize' => 1])->ship(30);

        $this->assertSame([
            ['warning', '[wp-observability] Spool: the receiver accepted 1 log record(s) with a message: "deprecated"'],
            ['warning', '[wp-observability] Spool: the receiver accepted 1 span(s) with a message: "slow down"'],
        ], $this->lines());
        $this->assertSame(['count' => 0], $this->logger->records[0]['context']);
        $this->assertTrue($result->isSuccessful());
    }

    #[Test]
    public function eachFirstLineIsLoggedOncePerSignal(): void
    {
        $this->push(Signal::Traces, $this->traces('a'), $this->traces('b'));
        $this->push(Signal::Logs, $this->logs('c'), $this->logs('d'));
        $this->closeWindows();
        foreach ([$this->traces, $this->logs] as $transport) {
            $transport->addResponse(new TransportException(self::BAD_REQUEST));
            $transport->addResponse(new TransportException(self::BAD_REQUEST));
        }

        $this->shipper(['tracesMaxExportBatchSize' => 1, 'logsMaxExportBatchSize' => 1])->ship(30);

        $this->assertSame([
            ['error', '[wp-observability] Spool: 1 log record(s) lost: ' . self::BAD_REQUEST],
            ['error', '[wp-observability] Spool: 1 span(s) lost: ' . self::BAD_REQUEST],
            ['warning', '[wp-observability] Spool: 4 request(s) failed, 4 item(s) lost, 0 rejected by the receiver, 0 unreadable entry(ies), 0 window(s) left for a later run.'],
        ], $this->lines());
    }

    #[Test]
    public function aRefusalThenAFailureThatMayPassSaySoInTheirLines(): void
    {
        $this->push(Signal::Logs, $this->logs('a'), $this->logs('b'));
        $this->closeWindows();
        $this->logs->addResponse(new TransportException(self::BAD_REQUEST));
        $this->logs->addResponse(new TransportException(self::UNAVAILABLE, true));

        $result = $this->shipper(['logsMaxExportBatchSize' => 1])->ship(30);

        $this->assertSame([
            ['error', '[wp-observability] Spool: 1 log record(s) lost: ' . self::BAD_REQUEST],
            ['warning', '[wp-observability] Spool: 1 log record(s) kept for a later run: ' . self::UNAVAILABLE],
        ], $this->lines());
        $this->assertSame([[$this->logs('b')]], $this->waiting(Signal::Logs));
        $this->assertSame([2, 1, 1], [$result->getFailedRequestCount(Signal::Logs), $result->getLostCount(Signal::Logs), $result->getRemainingWindowCount(Signal::Logs)]);
    }

    #[Test]
    public function unreadableEntriesAreDroppedCountedAndToldInTheSummary(): void
    {
        $this->push(Signal::Traces, $this->traces('a'), '{"resourceSpans":', $this->traces('b'));
        $this->push(Signal::Metrics, 'x', 'y');
        $this->closeWindows();

        $result = $this->shipper()->ship(30);

        $this->assertSame([['a', 'b']], $this->sentItems($this->traces));
        $this->assertSame([], $this->metrics->sent);
        $this->assertSame([], $this->waiting(Signal::Metrics));
        $this->assertSame([1, 2], [$result->getUnreadableCount(Signal::Traces), $result->getUnreadableCount(Signal::Metrics)]);
        $this->assertSame([
            ['warning', '[wp-observability] Spool: 0 request(s) failed, 0 item(s) lost, 0 rejected by the receiver, 3 unreadable entry(ies), 0 window(s) left for a later run.'],
        ], $this->lines());
        $this->assertSame(['count' => 0], $this->logger->records[0]['context']);
        $this->assertFalse($result->isSuccessful());
    }

    #[Test]
    public function whatIsKeptLeavesTheUnreadableEntriesItsRequestPassedOver(): void
    {
        $this->push(Signal::Logs, $this->logs('a'), 'x', $this->logs('b'), 'y', $this->logs('c'));
        $this->closeWindows();
        $this->logs->addResponse(null);
        $this->logs->addResponse(new TransportException(self::UNAVAILABLE, true));

        $result = $this->shipper(['logsMaxExportBatchSize' => 1])->ship(30);

        // The second request carried b and accounted for y; c comes after it.
        $this->assertSame([[$this->logs('b'), $this->logs('c')]], $this->waiting(Signal::Logs));
        $this->assertSame(2, $result->getUnreadableCount(Signal::Logs));
    }

    #[Test]
    public function aSegmentWithoutEntriesIsDeleted(): void
    {
        $spool = new RecordingSpool(new class implements SpoolInterface {
            public function push(Signal $signal, string $payload): void
            {
            }

            public function acquire(): bool
            {
                return true;
            }

            public function release(): void
            {
            }

            public function getSegments(Signal $signal): array
            {
                return [new Segment($signal, 0, 1, [], $signal->value)];
            }

            public function delete(Segment $segment): void
            {
            }

            public function requeue(Segment $segment, iterable $payloads): void
            {
            }
        });

        $result = $this->shipper(['spool' => $spool])->ship(30);

        $this->assertSame(['acquire', 'getSegments:logs', 'delete:logs', 'getSegments:traces', 'delete:traces', 'getSegments:metrics', 'delete:metrics', 'release'], $spool->calls);
        $this->assertSame([[], [], []], [$this->logs->sent, $this->traces->sent, $this->metrics->sent]);
        $this->assertTrue($result->isSuccessful());
    }

    /**
     * A signal this process does not export (its endpoint set for the web server only, say): its windows are not sent,
     * counted as left and said, since no later run with the same configuration sends them; the run is not a success.
     */
    #[Test]
    public function aSignalWithoutATransportIsCountedAsLeftAndSaid(): void
    {
        $this->push(Signal::Traces, $this->traces('a'));
        $this->push(Signal::Logs, $this->logs('b'));
        $this->push(Signal::Metrics, $this->metrics(1));
        $this->closeWindows();
        $this->push(Signal::Metrics, $this->metrics(2));
        $this->closeWindows();

        $result = $this->shipper(['tracesTransport' => null, 'metricsTransport' => null])->ship(30);

        $this->assertSame(['acquire', 'getSegments:logs', 'delete:logs', 'getSegments:traces', 'getSegments:metrics', 'release'], \array_values(\array_filter($this->spool->calls, static fn (string $call): bool => !\str_starts_with($call, 'push'))));
        $this->assertSame([[$this->traces('a')]], $this->waiting(Signal::Traces));
        $this->assertSame([[$this->metrics(1)], [$this->metrics(2)]], $this->waiting(Signal::Metrics));
        $this->assertFalse($result->isSuccessful());
        $this->assertSame([0, 1, 2], [$result->getRemainingWindowCount(Signal::Logs), $result->getRemainingWindowCount(Signal::Traces), $result->getRemainingWindowCount(Signal::Metrics)]);
        $this->assertSame([
            ['warning', '[wp-observability] Spool: 1 window(s) of traces left: this process exports no traces.'],
            ['warning', '[wp-observability] Spool: 2 window(s) of metrics left: this process exports no metrics.'],
        ], $this->lines());
        $this->assertSame(['count' => 0], $this->logger->records[0]['context']);
    }

    #[Test]
    public function aSignalWithoutATransportAndWithoutWindowsSaysNothing(): void
    {
        $this->push(Signal::Logs, $this->logs('b'));
        $this->closeWindows();

        $result = $this->shipper(['tracesTransport' => null, 'metricsTransport' => null])->ship(30);

        $this->assertTrue($result->isSuccessful());
        $this->assertSame([], $this->lines());
    }

    /** Its line said the windows: the summary comes only for what it did not say. */
    #[Test]
    public function aSignalWithoutATransportBesideAFailureIsSummed(): void
    {
        $this->push(Signal::Traces, $this->traces('a'));
        $this->push(Signal::Logs, $this->logs('b'), $this->logs('c'));
        $this->closeWindows();
        $this->logs->addResponse(new TransportException(self::BAD_REQUEST));
        $this->logs->addResponse(new TransportException(self::BAD_REQUEST));

        $this->shipper(['tracesTransport' => null, 'logsMaxExportBatchSize' => 1])->ship(30);

        $this->assertSame([
            ['error', '[wp-observability] Spool: 1 log record(s) lost: ' . self::BAD_REQUEST],
            ['warning', '[wp-observability] Spool: 1 window(s) of traces left: this process exports no traces.'],
            ['warning', '[wp-observability] Spool: 2 request(s) failed, 2 item(s) lost, 0 rejected by the receiver, 0 unreadable entry(ies), 1 window(s) left for a later run.'],
        ], $this->lines());
    }

    #[Test]
    public function aSignalAfterOneWithoutATransportIsSent(): void
    {
        $this->push(Signal::Traces, $this->traces('a'));
        $this->push(Signal::Metrics, $this->metrics(1));
        $this->closeWindows();

        $this->shipper(['logsTransport' => null, 'tracesTransport' => null])->ship(30);

        $this->assertCount(1, $this->metrics->sent);
        $this->assertSame([[$this->traces('a')]], $this->waiting(Signal::Traces));
    }

    #[Test]
    public function segmentsAreReadFromAnyIterable(): void
    {
        $spool = new readonly class ($this->arraySpool) implements SpoolInterface {
            public function __construct(private ArraySpool $spool)
            {
            }

            public function push(Signal $signal, string $payload): void
            {
                $this->spool->push($signal, $payload);
            }

            public function acquire(): bool
            {
                return true;
            }

            public function release(): void
            {
            }

            /** @return \Generator<string, Segment> */
            public function getSegments(Signal $signal): \Generator
            {
                foreach ($this->spool->getSegments($signal) as $segment) {
                    yield 'same key' => $segment;
                }
            }

            public function delete(Segment $segment): void
            {
                $this->spool->delete($segment);
            }

            public function requeue(Segment $segment, iterable $payloads): void
            {
                $this->spool->requeue($segment, $payloads);
            }
        };
        $this->push(Signal::Logs, $this->logs('a'));
        $this->closeWindows();
        $this->push(Signal::Logs, $this->logs('b'));
        $this->closeWindows();
        $this->push(Signal::Logs, $this->logs('c'));
        $this->closeWindows();
        $this->logs->addResponse(null);
        $this->logs->addResponse(new TransportException(self::UNAVAILABLE, true));

        $result = $this->shipper(['spool' => $spool])->ship(30);

        $this->assertSame([['a'], ['b']], $this->sentItems($this->logs));
        $this->assertSame(2, $result->getRemainingWindowCount(Signal::Logs));
    }

    #[Test]
    public function linesOfSeveralSignalsSayEverythingWithoutASummary(): void
    {
        $this->push(Signal::Logs, $this->logs('a'));
        $this->closeWindows();
        $this->push(Signal::Logs, $this->logs('b'));
        $this->push(Signal::Traces, $this->traces('c', 'd'));
        $this->push(Signal::Metrics, $this->metrics(1));
        $this->closeWindows();
        $this->logs->addResponse(new TransportException(self::UNAVAILABLE, true));
        $this->traces->addResponse(new TransportException(self::BAD_REQUEST));
        $this->metrics->addResponse(new TransportException(self::UNAVAILABLE, true));

        $result = $this->shipper()->ship(30);

        $this->assertSame([
            ['warning', '[wp-observability] Spool: 1 log record(s) kept for a later run: ' . self::UNAVAILABLE],
            ['error', '[wp-observability] Spool: 2 span(s) lost: ' . self::BAD_REQUEST],
            ['warning', '[wp-observability] Spool: 1 data point(s) kept for a later run: ' . self::UNAVAILABLE],
        ], $this->lines());
        $this->assertSame([2, 0, 1], [$result->getRemainingWindowCount(Signal::Logs), $result->getRemainingWindowCount(Signal::Traces), $result->getRemainingWindowCount(Signal::Metrics)]);
    }

    #[Test]
    public function lossesOfSeveralSignalsSayEverythingWithoutASummary(): void
    {
        $this->push(Signal::Logs, $this->logs('a'));
        $this->push(Signal::Traces, $this->traces('b', 'c'));
        $this->closeWindows();
        $this->logs->addResponse(new TransportException(self::BAD_REQUEST));
        $this->traces->addResponse(new TransportException(self::BAD_REQUEST));

        $this->shipper()->ship(30);

        $this->assertSame([
            ['error', '[wp-observability] Spool: 1 log record(s) lost: ' . self::BAD_REQUEST],
            ['error', '[wp-observability] Spool: 2 span(s) lost: ' . self::BAD_REQUEST],
        ], $this->lines());
    }

    #[Test]
    public function rejectionsOfSeveralSignalsSayEverythingWithoutASummary(): void
    {
        $this->push(Signal::Logs, $this->logs('a', 'b'));
        $this->push(Signal::Traces, $this->traces('c', 'd', 'e'));
        $this->closeWindows();
        $this->logs->addResponse('{"partialSuccess":{"rejectedLogRecords":"1"}}');
        $this->traces->addResponse('{"partialSuccess":{"rejectedSpans":"2"}}');

        $this->shipper()->ship(30);

        $this->assertSame([
            ['error', '[wp-observability] Spool: 1 of 2 log record(s) rejected by the receiver.'],
            ['error', '[wp-observability] Spool: 2 of 3 span(s) rejected by the receiver.'],
        ], $this->lines());
    }

    #[Test]
    public function aSignalTellsItsLossAndItsRejectionsApart(): void
    {
        $this->push(Signal::Traces, $this->traces('a'), $this->traces('b', 'c'), $this->traces('d'));
        $this->closeWindows();
        $this->traces->addResponse(new TransportException(self::BAD_REQUEST));
        $this->traces->addResponse('{"partialSuccess":{"rejectedSpans":"1","errorMessage":"late"}}');
        $this->traces->addResponse(new TransportException(self::BAD_REQUEST));

        $this->shipper(['tracesMaxExportBatchSize' => 2])->ship(30);

        $this->assertSame([
            ['error', '[wp-observability] Spool: 1 span(s) lost: ' . self::BAD_REQUEST],
            ['error', '[wp-observability] Spool: 1 of 2 span(s) rejected by the receiver: "late"'],
            ['warning', '[wp-observability] Spool: 2 request(s) failed, 2 item(s) lost, 1 rejected by the receiver, 0 unreadable entry(ies), 0 window(s) left for a later run.'],
        ], $this->lines());
        $this->assertSame(['count' => 3], $this->logger->records[2]['context']);
    }

    #[Test]
    public function noTimeLeftBeforeTheFirstSegmentSendsNothing(): void
    {
        $this->push(Signal::Logs, $this->logs('a'));
        $this->push(Signal::Traces, $this->traces('b'));
        $this->closeWindows();
        $this->push(Signal::Traces, $this->traces('c'));
        $this->closeWindows();

        $result = $this->shipper()->ship(0);

        $this->assertSame([[], []], [$this->logs->sent, $this->traces->sent]);
        $this->assertSame([1, 2, 0], [$result->getRemainingWindowCount(Signal::Logs), $result->getRemainingWindowCount(Signal::Traces), $result->getRemainingWindowCount(Signal::Metrics)]);
        $this->assertSame([[$this->traces('b')], [$this->traces('c')]], $this->waiting(Signal::Traces));
        $this->assertSame([
            ['warning', '[wp-observability] Spool: 0 request(s) failed, 0 item(s) lost, 0 rejected by the receiver, 0 unreadable entry(ies), 3 window(s) left for a later run.'],
        ], $this->lines());
        $this->assertFalse($result->isSuccessful());
    }

    /** @return iterable<string, array{int, int, bool}> nanoseconds spent by the first request, the limit, whether the second is sent */
    public static function limits(): iterable
    {
        yield 'within the limit' => [29 * self::NANOSECONDS, 30, true];
        yield 'just within' => [30 * self::NANOSECONDS - 1, 30, true];
        yield 'at the limit' => [30 * self::NANOSECONDS, 30, false];
        yield 'past the limit' => [31 * self::NANOSECONDS, 30, false];
        yield 'a limit of one second' => [999_999_999, 1, true];
    }

    #[Test]
    #[DataProvider('limits')]
    public function theTimeLimitIsCheckedBeforeEachRequest(int $spent, int $limit, bool $isSent): void
    {
        $this->push(Signal::Logs, $this->logs('a'), $this->logs('b'), $this->logs('c'));
        $this->push(Signal::Traces, $this->traces('t'));
        $this->closeWindows();
        $this->logs->addResponse(function () use ($spent): ?string {
            $this->clock->advance($spent);

            return null;
        });

        $result = $this->shipper(['logsMaxExportBatchSize' => 1])->ship($limit);

        if ($isSent) {
            $this->assertSame([['a'], ['b'], ['c']], $this->sentItems($this->logs));
            $this->assertTrue($result->isSuccessful());

            return;
        }
        $this->assertSame([['a']], $this->sentItems($this->logs));
        $this->assertSame([[$this->logs('b'), $this->logs('c')]], $this->waiting(Signal::Logs));
        $this->assertSame([], $this->traces->sent);
        $this->assertSame([1, 1], [$result->getRemainingWindowCount(Signal::Logs), $result->getRemainingWindowCount(Signal::Traces)]);
        $this->assertSame(0, $result->getFailedRequestCount(Signal::Logs));
    }

    #[Test]
    public function theTimeLimitIsCheckedBeforeEachSegment(): void
    {
        $this->push(Signal::Logs, $this->logs('a'));
        $this->closeWindows();
        $this->push(Signal::Logs, $this->logs('b'));
        $this->closeWindows();
        $this->logs->addResponse(function (): ?string {
            $this->clock->advance(30 * self::NANOSECONDS);

            return null;
        });

        $result = $this->shipper()->ship(30);

        $this->assertSame([['a']], $this->sentItems($this->logs));
        $this->assertSame([[$this->logs('b')]], $this->waiting(Signal::Logs));
        $this->assertSame(1, $result->getRemainingWindowCount(Signal::Logs));
        $this->assertSame(['getSegments:logs', 'delete:logs', 'getSegments:traces', 'getSegments:metrics', 'release'], \array_slice($this->spool->calls, -5));
    }

    #[Test]
    public function aSpoolHeldByAnotherDrainIsNotRead(): void
    {
        $this->push(Signal::Logs, $this->logs('a'));
        $this->closeWindows();
        $this->spool->acquire();
        $this->spool->calls = [];

        $result = $this->shipper()->ship(30);

        $this->assertSame(['acquire'], $this->spool->calls);
        $this->assertFalse($result->isAcquired);
        $this->assertNull($result->exception);
        $this->assertTrue($result->isSuccessful());
        $this->assertSame([], $this->lines());
    }

    #[Test]
    public function aSpoolThatCannotBeTakenStopsTheRun(): void
    {
        $exception = new RuntimeException('The spool cannot open its lock file /spool/spool.lock: Permission denied');
        $this->spool->failOn('acquire', $exception);

        $result = $this->shipper()->ship(30);

        $this->assertSame(['acquire'], $this->spool->calls);
        $this->assertFalse($result->isAcquired);
        $this->assertSame($exception, $result->exception);
        $this->assertFalse($result->isSuccessful());
        $this->assertSame([['error', '[wp-observability] Spool: the drain stopped: The spool cannot open its lock file /spool/spool.lock: Permission denied']], $this->lines());
        $this->assertSame(['count' => 0], $this->logger->records[0]['context']);
    }

    /** @return iterable<string, array{string}> */
    public static function storeFailures(): iterable
    {
        yield 'listing' => ['getSegments'];
        yield 'deleting' => ['delete'];
        yield 'rewriting' => ['requeue'];
    }

    #[Test]
    #[DataProvider('storeFailures')]
    public function aSpoolFailureStopsTheRunAndReleasesTheSpool(string $method): void
    {
        $this->push(Signal::Logs, $this->logs('a'));
        $this->push(Signal::Traces, $this->traces('b'));
        $this->closeWindows();
        if ($method === 'requeue') {
            $this->logs->addResponse(new TransportException(self::UNAVAILABLE, true));
        }
        $this->spool->failOn($method, new RuntimeException('The spool cannot do it.'));

        $result = $this->shipper()->ship(30);

        $this->assertTrue($result->isAcquired);
        $this->assertInstanceOf(RuntimeException::class, $result->exception);
        $this->assertFalse($result->isSuccessful());
        $this->assertSame('release', \end($this->spool->calls));
        $this->assertSame([], $this->traces->sent);
        $this->assertCount($method === 'getSegments' ? 0 : 1, $this->logs->sent);
        // Nothing of it was settled: the segment stays whole, its entry sent again by a later run.
        $this->assertSame($method === 'delete' ? [] : [[$this->logs('a')]], $this->waiting(Signal::Logs));
        $this->assertSame(
            [...($method === 'requeue' ? [['warning', '[wp-observability] Spool: 1 log record(s) kept for a later run: ' . self::UNAVAILABLE]] : []), ['error', '[wp-observability] Spool: the drain stopped: The spool cannot do it.']],
            $this->lines(),
        );
        $this->assertTrue($this->spool->acquire());
    }

    /**
     * Any exception of the package's out of the store is the store's failure: a FileSpool refuses a segment it did not
     * hand out with an InvalidArgumentException, which stops the run as a RuntimeException does, the spool released.
     */
    #[Test]
    public function aPackageExceptionOfTheStoreStopsTheRunAsItsFailure(): void
    {
        $this->push(Signal::Logs, $this->logs('a'));
        $this->closeWindows();
        $exception = new InvalidArgumentException('The segment "x" is not one a FileSpool hands out.');
        $this->spool->failOn('delete', $exception);

        $result = $this->shipper()->ship(30);

        $this->assertSame($exception, $result->exception);
        $this->assertFalse($result->isSuccessful());
        $this->assertSame('release', \end($this->spool->calls));
        $this->assertSame([['error', '[wp-observability] Spool: the drain stopped: The segment "x" is not one a FileSpool hands out.']], $this->lines());
    }

    /** @return iterable<string, array{\Closure(self): void, string}> how the second request fails, what reaches the caller */
    public static function failuresAfterASettledRequest(): iterable
    {
        yield 'a throwable of the client' => [static function (self $test): void {
            $test->logs->addResponse(null);
            $test->logs->addResponse(new \LogicException('A client bug.'));
        }, 'thrown',];
        yield 'a throwable after a refusal for good' => [static function (self $test): void {
            $test->logs->addResponse(new TransportException(self::BAD_REQUEST));
            $test->logs->addResponse(new \LogicException('A client bug.'));
        }, 'thrown',];
        yield 'a requeue that fails once' => [static function (self $test): void {
            $test->logs->addResponse(null);
            $test->logs->addResponse(new TransportException(self::UNAVAILABLE, true));
            $test->spool->failOn('requeue', new RuntimeException('The spool cannot replace it.'));
        }, 'stopped',];
    }

    /**
     * A failure after a request of the segment was settled writes back what was not settled: a later run sends the
     * second and third entries, never the first again.
     *
     * @param \Closure(self): void $fail
     */
    #[Test]
    #[DataProvider('failuresAfterASettledRequest')]
    public function aFailureAfterASettledRequestWritesBackWhatWasNotSettled(\Closure $fail, string $outcome): void
    {
        $this->push(Signal::Logs, $this->logs('a'), $this->logs('b'), $this->logs('c'));
        $this->closeWindows();
        $fail($this);

        try {
            $result = $this->shipper(['logsMaxExportBatchSize' => 1])->ship(30);
            $this->assertSame('stopped', $outcome);
            $this->assertInstanceOf(RuntimeException::class, $result->exception);
        } catch (\LogicException $exception) {
            $this->assertSame(['thrown', 'A client bug.'], [$outcome, $exception->getMessage()]);
        }

        $this->assertSame([[$this->logs('b'), $this->logs('c')]], $this->waiting(Signal::Logs));
        $this->assertSame('release', \end($this->spool->calls));
    }

    /** A delete that fails once every request was settled: the write-back keeps nothing, the segment is gone. */
    #[Test]
    public function aDeleteThatFailsAfterEveryRequestWasSettledKeepsNothing(): void
    {
        $this->push(Signal::Logs, $this->logs('a'), $this->logs('b'));
        $this->closeWindows();
        $this->spool->failOn('delete', new RuntimeException('The spool cannot delete it.'));

        $result = $this->shipper(['logsMaxExportBatchSize' => 1])->ship(30);

        $this->assertSame('The spool cannot delete it.', $result->exception?->getMessage());
        $this->assertSame([], $this->waiting(Signal::Logs));
    }

    /** A spool that fails again in the write-back: the failure reaching the caller is the first, the segment whole. */
    #[Test]
    public function aWriteBackThatFailsLeavesTheSegmentWhole(): void
    {
        $spool = new readonly class ($this->arraySpool) implements SpoolInterface {
            public function __construct(private ArraySpool $spool)
            {
            }

            public function push(Signal $signal, string $payload): void
            {
                $this->spool->push($signal, $payload);
            }

            public function acquire(): bool
            {
                return $this->spool->acquire();
            }

            public function release(): void
            {
                $this->spool->release();
            }

            public function getSegments(Signal $signal): iterable
            {
                return $this->spool->getSegments($signal);
            }

            public function delete(Segment $segment): void
            {
                $this->spool->delete($segment);
            }

            public function requeue(Segment $segment, iterable $payloads): void
            {
                throw new \LogicException('The write-back failed too.');
            }
        };
        $this->push(Signal::Logs, $this->logs('a'), $this->logs('b'));
        $this->closeWindows();
        $this->logs->addResponse(null);
        $this->logs->addResponse(new \LogicException('A client bug.'));

        try {
            $this->shipper(['spool' => $spool, 'logsMaxExportBatchSize' => 1])->ship(30);
            $this->fail('The throwable is not contained by the drain.');
        } catch (\LogicException $exception) {
            $this->assertSame('A client bug.', $exception->getMessage());
        }

        $this->assertSame([[$this->logs('a'), $this->logs('b')]], $this->waiting(Signal::Logs));
        $this->assertTrue($this->arraySpool->acquire(), 'released');
    }

    #[Test]
    public function anUnreadableSegmentStopsTheRun(): void
    {
        $spool = new class implements SpoolInterface {
            public bool $isReleased = false;

            public function push(Signal $signal, string $payload): void
            {
            }

            public function acquire(): bool
            {
                return true;
            }

            public function release(): void
            {
                $this->isReleased = true;
            }

            public function getSegments(Signal $signal): array
            {
                $entries = (static function (): \Generator {
                    yield SpoolShipperTest::class;

                    throw new RuntimeException('The spool cannot read logs-1-2.jsonl.');
                })();

                return [new Segment($signal, 0, 1, $entries, 'a')];
            }

            public function delete(Segment $segment): void
            {
            }

            public function requeue(Segment $segment, iterable $payloads): void
            {
            }
        };

        $result = $this->shipper(['spool' => $spool])->ship(30);

        $this->assertSame('The spool cannot read logs-1-2.jsonl.', $result->exception?->getMessage());
        $this->assertTrue($spool->isReleased);
        $this->assertSame([], $this->logs->sent);
    }

    #[Test]
    public function aThrowableThatIsNoSpoolFailureLeavesTheSpoolReleasedAndItsEntries(): void
    {
        $this->push(Signal::Logs, $this->logs('a'));
        $this->closeWindows();
        $this->logs->addResponse(new \LogicException('A client bug.'));

        try {
            $this->shipper()->ship(30);
            $this->fail('The throwable is not contained by the drain.');
        } catch (\LogicException $exception) {
            $this->assertSame('A client bug.', $exception->getMessage());
        }

        $this->assertSame('release', \end($this->spool->calls));
        $this->assertSame([[$this->logs('a')]], $this->waiting(Signal::Logs));
        $this->assertNotContains('requeue:logs', $this->spool->calls, 'nothing settled, nothing to write back');
        $this->assertSame([['warning', self::summary(0, 0, 0, 1)]], $this->lines(), 'the window it left, said by no line');
    }

    /** The run's summary line, word for word. */
    private static function summary(int $failed, int $lost, int $rejected, int $windows): string
    {
        return \sprintf('[wp-observability] Spool: %d request(s) failed, %d item(s) lost, %d rejected by the receiver, 0 unreadable entry(ies), %d window(s) left for a later run.', $failed, $lost, $rejected, $windows);
    }

    /**
     * @return iterable<string, array{\Closure(self): void, list<array{string, string}>, list<int>}> what the run meets
     *     before the client throws (the last window it pushes is closed by the test), the lines it says, the count of
     *     each line's context
     */
    public static function throwablesOfTheClient(): iterable
    {
        $lost = '[wp-observability] Spool: 1 span(s) lost: ' . self::BAD_REQUEST;
        // The window the throwable left waits, and no line said so: the summary does.
        yield 'before any line' => [static function (self $test): void {
            $test->push(Signal::Traces, $test->traces('a'));
        }, [['warning', self::summary(0, 0, 0, 1)]], [0],];
        yield 'after two refusals for good' => [static function (self $test): void {
            $test->push(Signal::Traces, $test->traces('a'), $test->traces('b'), $test->traces('c'));
            $test->traces->addResponse(new TransportException(self::BAD_REQUEST));
            $test->traces->addResponse(new TransportException(self::BAD_REQUEST));
        }, [['error', $lost], ['warning', self::summary(2, 2, 0, 1)]], [1, 2],];
        yield 'after a partial success its line said' => [static function (self $test): void {
            $test->push(Signal::Traces, $test->traces('a'), $test->traces('b'));
            $test->traces->addResponse('{"partialSuccess":{"rejectedSpans":"1"}}');
        }, [['error', '[wp-observability] Spool: 1 of 1 span(s) rejected by the receiver.'], ['warning', self::summary(0, 0, 1, 1)]], [1, 1],];
        yield 'after two partial successes' => [static function (self $test): void {
            $test->push(Signal::Traces, $test->traces('a'), $test->traces('b'), $test->traces('c'));
            $test->traces->addResponse('{"partialSuccess":{"rejectedSpans":"1"}}');
            $test->traces->addResponse('{"partialSuccess":{"rejectedSpans":"1"}}');
        }, [['error', '[wp-observability] Spool: 1 of 1 span(s) rejected by the receiver.'], ['warning', self::summary(0, 0, 2, 1)]], [1, 2],];
        yield 'in the second signal, after a first that lost more than its line said' => [static function (self $test): void {
            $test->push(Signal::Logs, $test->logs('l1'), $test->logs('l2'));
            $test->push(Signal::Traces, $test->traces('a'));
            $test->logs->addResponse(new TransportException(self::BAD_REQUEST));
            $test->logs->addResponse(new TransportException(self::BAD_REQUEST));
        }, [['error', '[wp-observability] Spool: 1 log record(s) lost: ' . self::BAD_REQUEST], ['warning', self::summary(2, 2, 0, 1)]], [1, 2],];
        // The log records' window was said by its line; the spans' was not.
        yield 'in the second signal, after a first kept for a later run' => [static function (self $test): void {
            $test->push(Signal::Logs, $test->logs('l1'));
            $test->push(Signal::Traces, $test->traces('a'));
            $test->logs->addResponse(new TransportException(self::UNAVAILABLE, true));
        }, [['warning', '[wp-observability] Spool: 1 log record(s) kept for a later run: ' . self::UNAVAILABLE], ['warning', self::summary(1, 0, 0, 2)]], [1, 0],];
        yield 'in the second signal, after a first shipped clean' => [static function (self $test): void {
            $test->push(Signal::Logs, $test->logs('l1'));
            $test->push(Signal::Traces, $test->traces('a'));
        }, [['warning', self::summary(0, 0, 0, 1)]], [0],];
        yield 'during a write-back that fails' => [static function (self $test): void {
            $test->push(Signal::Traces, $test->traces('a'), $test->traces('b'), $test->traces('c'));
            $test->traces->addResponse(new TransportException(self::BAD_REQUEST));
            $test->traces->addResponse(new TransportException(self::BAD_REQUEST));
            $test->spool->failOn('requeue', new RuntimeException('The spool cannot replace it.'));
        }, [['error', $lost], ['warning', self::summary(2, 2, 0, 1)]], [1, 2],];
        yield 'in the first window of several' => [static function (self $test): void {
            $test->push(Signal::Traces, $test->traces('a'));
            $test->closeWindows();
            $test->push(Signal::Traces, $test->traces('b'));
            $test->closeWindows();
            $test->push(Signal::Traces, $test->traces('c'));
        }, [['warning', self::summary(0, 0, 0, 3)]], [0],];
        yield 'in the last window of several' => [static function (self $test): void {
            $test->push(Signal::Traces, $test->traces('a'));
            $test->closeWindows();
            $test->push(Signal::Traces, $test->traces('b'));
            $test->closeWindows();
            $test->push(Signal::Traces, $test->traces('c'));
            $test->traces->addResponse(null);
            $test->traces->addResponse(null);
        }, [['warning', self::summary(0, 0, 0, 1)]], [0],];
        // Every request of the first window settled, then its delete() throws: the write-back leaves nothing of it.
        yield 'after every request of a window was settled' => [static function (self $test): void {
            $test->push(Signal::Traces, $test->traces('a'));
            $test->closeWindows();
            $test->push(Signal::Traces, $test->traces('b'));
            $test->traces->addResponse(null);
            $test->spool->failOn('delete', new \LogicException('A client bug.'));
        }, [['warning', self::summary(0, 0, 0, 1)]], [0],];
    }

    /**
     * A throwable of the client that is no package exception still leaves the run, but only once the run said the
     * summary its lines owe: a loss counted after the first line of its kind is told, and so are the windows the run
     * leaves in the spool, as many as wait there once it is over.
     *
     * @param \Closure(self): void $before
     * @param list<array{string, string}> $lines
     * @param list<int> $counts
     */
    #[Test]
    #[DataProvider('throwablesOfTheClient')]
    public function aThrowableOfTheClientLeavesTheRunAfterItsSummary(\Closure $before, array $lines, array $counts): void
    {
        $before($this);
        $this->closeWindows();
        $this->traces->addResponse(new \LogicException('A client bug.'));

        try {
            $this->shipper(['tracesMaxExportBatchSize' => 1, 'logsMaxExportBatchSize' => 1])->ship(30);
            $this->fail('The throwable is not contained by the drain.');
        } catch (\LogicException $exception) {
            $this->assertSame('A client bug.', $exception->getMessage());
        }

        $this->assertSame($lines, $this->lines());
        $this->assertSame($counts, \array_map(static fn (array $record): mixed => $record['context']['count'] ?? null, $this->logger->records));
        $this->assertSame('release', \end($this->spool->calls));
        \preg_match('/(\d+) window\(s\) left for a later run\.$/', (string) \end($lines)[1], $matches);
        $this->assertSame(
            (int) ($matches[1] ?? 0),
            \count($this->waiting(Signal::Logs)) + \count($this->waiting(Signal::Traces)) + \count($this->waiting(Signal::Metrics)),
            'the summary\'s windows are those waiting in the spool',
        );
    }

    /** @return iterable<string, array{bool}> whether the client throws after the two refusals */
    public static function endsOfARun(): iterable
    {
        yield 'a run that returns' => [false];
        yield 'a run a throwable of the client ends' => [true];
    }

    /** The summary comes once the spool is released, the run's last call to it, whichever way the run ends. */
    #[Test]
    #[DataProvider('endsOfARun')]
    public function theSummaryIsSaidOnceTheSpoolIsReleased(bool $throws): void
    {
        $this->push(Signal::Traces, $this->traces('a'), $this->traces('b'));
        $this->closeWindows();
        $this->traces->addResponse(new TransportException(self::BAD_REQUEST));
        $this->traces->addResponse(new TransportException(self::BAD_REQUEST));
        if ($throws) {
            $this->push(Signal::Traces, $this->traces('c'));
            $this->closeWindows();
            $this->traces->addResponse(new \LogicException('A client bug.'));
        }
        $spool = $this->spool;
        $logger = new class ($spool) extends AbstractLogger {
            /** @var list<array{string, list<string>}> each line and the spool's calls made when it was said */
            public array $lines = [];

            public function __construct(private readonly RecordingSpool $spool)
            {
            }

            /** @param array<mixed> $context */
            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = [(string) $message, $this->spool->calls];
            }
        };

        try {
            $this->shipper(['rescue' => new Rescue($logger), 'tracesMaxExportBatchSize' => 1])->ship(30);
            $this->assertFalse($throws, 'the run returned');
        } catch (\LogicException) {
            $this->assertTrue($throws, 'the throwable left the run');
        }

        $this->assertCount(2, $logger->lines);
        $this->assertStringContainsString('Spool: 2 request(s) failed, 2 item(s) lost,', $logger->lines[1][0]);
        $this->assertSame('release', \end($logger->lines[1][1]), 'the spool was released before the summary');
        $this->assertSame($this->spool->calls, $logger->lines[1][1], 'and not called after it');
    }

    #[Test]
    public function aRunStartsWithItsOwnCountsAndLines(): void
    {
        $this->push(Signal::Traces, $this->traces('a'));
        $this->closeWindows();
        $this->traces->addResponse(new TransportException(self::BAD_REQUEST));
        $shipper = $this->shipper();
        $shipper->ship(30);
        $this->push(Signal::Traces, $this->traces('b'));
        $this->closeWindows();
        $this->traces->addResponse(new TransportException(self::BAD_REQUEST));

        $result = $shipper->ship(30);

        $this->assertSame([1, 1], [$result->getFailedRequestCount(Signal::Traces), $result->getLostCount(Signal::Traces)]);
        $this->assertSame([
            ['error', '[wp-observability] Spool: 1 span(s) lost: ' . self::BAD_REQUEST],
            ['error', '[wp-observability] Spool: 1 span(s) lost: ' . self::BAD_REQUEST],
        ], $this->lines());
    }

    #[Test]
    public function aRunTakesItsTimeFromItsOwnStart(): void
    {
        $shipper = $this->shipper();
        $shipper->ship(30);
        $this->clock->advance(31 * self::NANOSECONDS);
        $this->push(Signal::Logs, $this->logs('a'));
        $this->closeWindows();

        $result = $shipper->ship(30);

        $this->assertSame([['a']], $this->sentItems($this->logs));
        $this->assertTrue($result->isSuccessful());
    }

    #[Test]
    public function theDrainEmptiesAFileSpool(): void
    {
        $directory = \sys_get_temp_dir() . '/wpobs-shipper-' . \bin2hex(\random_bytes(6));
        $spool = new FileSpool($directory, clock: $this->clock);
        try {
            (new SpoolTransport($spool, Signal::Logs))->send($this->logs('a'), 'application/json');
            (new SpoolTransport($spool, Signal::Logs))->send($this->logs('b'), 'application/json');
            (new SpoolTransport($spool, Signal::Logs))->send($this->logs('c'), 'application/json');
            $this->closeWindows();
            $this->logs->addResponse(null);
            $this->logs->addResponse(new TransportException(self::UNAVAILABLE, true));
            $shipper = $this->shipper(['spool' => $spool, 'logsMaxExportBatchSize' => 1]);

            $first = $shipper->ship(30);
            $second = $shipper->ship(30);

            $this->assertSame([['a'], ['b'], ['b'], ['c']], $this->sentItems($this->logs));
            $this->assertFalse($first->isSuccessful());
            $this->assertTrue($second->isSuccessful());
            $this->assertSame([], \iterator_to_array($spool->getSegments(Signal::Logs), false));
        } finally {
            // phpcs:disable WordPress.WP.AlternativeFunctions -- the files of a test's temporary directory, not WordPress's.
            foreach (\array_diff(\scandir($directory) ?: [], ['.', '..']) as $file) {
                \unlink($directory . '/' . $file);
            }
            \rmdir($directory);
            // phpcs:enable
        }
    }

    #[Test]
    public function aBatchSizeBelowOneIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The batch size must be at least 1, 0 given.');

        $this->shipper(['logsMaxExportBatchSize' => 0]);
    }

    #[Test]
    public function aTracesBatchSizeBelowOneIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The batch size must be at least 1, 0 given.');

        $this->shipper(['tracesMaxExportBatchSize' => 0]);
    }

    #[Test]
    public function aNegativeTimeLimitIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The time limit cannot be negative, -1 given.');

        $this->shipper()->ship(-1);
    }

    #[Test]
    public function aTransportIsWhatTheSignalIsGiven(): void
    {
        $this->push(Signal::Logs, $this->logs('a'));
        $this->push(Signal::Traces, $this->traces('b'));
        $this->push(Signal::Metrics, $this->metrics(1));
        $this->closeWindows();

        $this->shipper()->ship(30);

        $this->assertSame([['a']], $this->sentItems($this->logs));
        $this->assertSame([['b']], $this->sentItems($this->traces));
        $this->assertCount(1, $this->metrics->sent);
    }

    #[Test]
    public function aResultCountsZeroForASignalItDidNotTouch(): void
    {
        $result = new ShipResult(true);

        foreach (Signal::cases() as $signal) {
            $this->assertSame(
                [0, 0, 0, 0, 0, 0, 0],
                [$result->getRequestCount($signal), $result->getItemCount($signal), $result->getFailedRequestCount($signal), $result->getLostCount($signal), $result->getRejectedCount($signal), $result->getUnreadableCount($signal), $result->getRemainingWindowCount($signal)],
            );
        }
        $this->assertTrue($result->isSuccessful());
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> */
    public static function results(): iterable
    {
        yield 'requests and items only' => [['requestCounts' => ['logs' => 2], 'itemCounts' => ['logs' => 5]], true];
        yield 'a failed request' => [['failedRequestCounts' => ['traces' => 1]], false];
        yield 'lost items' => [['lostCounts' => ['traces' => 1]], false];
        yield 'rejected items' => [['rejectedCounts' => ['metrics' => 1]], false];
        yield 'unreadable entries' => [['unreadableCounts' => ['logs' => 1]], false];
        yield 'remaining windows' => [['remainingWindowCounts' => ['logs' => 1]], false];
        yield 'zeros' => [['failedRequestCounts' => ['logs' => 0], 'remainingWindowCounts' => ['traces' => 0]], true];
        yield 'a spool failure' => [['exception' => new RuntimeException('x')], false];
    }

    /** @param array<string, mixed> $arguments */
    #[Test]
    #[DataProvider('results')]
    public function aResultIsSuccessfulWhenNothingFailedWasLostOrWaits(array $arguments, bool $isSuccessful): void
    {
        $result = new ShipResult(true, ...$arguments);

        $this->assertSame($isSuccessful, $result->isSuccessful());
    }

    #[Test]
    public function aResultReadsEachCountBySignal(): void
    {
        $result = new ShipResult(
            true,
            ['logs' => 1],
            ['logs' => 2],
            ['logs' => 3],
            ['logs' => 4],
            ['logs' => 5],
            ['logs' => 6],
            ['logs' => 7],
        );

        $this->assertSame(
            [1, 2, 3, 4, 5, 6, 7],
            [$result->getRequestCount(Signal::Logs), $result->getItemCount(Signal::Logs), $result->getFailedRequestCount(Signal::Logs), $result->getLostCount(Signal::Logs), $result->getRejectedCount(Signal::Logs), $result->getUnreadableCount(Signal::Logs), $result->getRemainingWindowCount(Signal::Logs)],
        );
        $this->assertSame(0, $result->getRequestCount(Signal::Traces));
    }
}
