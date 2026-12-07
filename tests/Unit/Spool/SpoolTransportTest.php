<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Spool;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Exception\RuntimeException;
use n5s\WpObservability\Exception\TransportException;
use n5s\WpObservability\Export\Otlp\LogRecordExporter;
use n5s\WpObservability\Export\Otlp\LogsConverter;
use n5s\WpObservability\Export\Otlp\MetricConverter;
use n5s\WpObservability\Export\Otlp\MetricExporter;
use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Export\Otlp\SpanConverter;
use n5s\WpObservability\Export\Otlp\SpanExporter;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Metrics\Data\Metric;
use n5s\WpObservability\Metrics\Data\NumberDataPoint;
use n5s\WpObservability\Metrics\Data\Sum;
use n5s\WpObservability\Metrics\Data\Temporality;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Spool\Segment;
use n5s\WpObservability\Spool\SpoolInterface;
use n5s\WpObservability\Spool\SpoolTransport;
use n5s\WpObservability\Tests\Support\ArraySpool;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\InstrumentationScope;
use n5s\WpObservability\Trace\ResourceInfo;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SpoolTransportTest extends TestCase
{
    private const int NANOSECONDS = 1_000_000_000;

    private TestClock $clock;

    private ArraySpool $spool;

    private TestLogger $logger;

    protected function setUp(): void
    {
        $this->clock = new TestClock(1_800_000_000 * self::NANOSECONDS);
        $this->spool = new ArraySpool($this->clock);
        $this->logger = new TestLogger();
    }

    /** A spool whose push() throws, and that holds nothing. */
    private function failingSpool(\Throwable $throwable): SpoolInterface
    {
        return new readonly class ($throwable) implements SpoolInterface {
            public function __construct(private \Throwable $throwable)
            {
            }

            public function push(Signal $signal, string $payload): void
            {
                throw $this->throwable;
            }

            public function acquire(): bool
            {
                return true;
            }

            public function release(): void
            {
            }

            /** @return list<Segment> */
            public function getSegments(Signal $signal): array
            {
                return [];
            }

            public function delete(Segment $segment): void
            {
            }

            public function requeue(Segment $segment, iterable $payloads): void
            {
            }
        };
    }

    /** @return list<string> what waits in the spool for a signal, once its window is over */
    private function entries(Signal $signal): array
    {
        $this->clock->advance(60 * self::NANOSECONDS);
        $entries = [];
        foreach ($this->spool->getSegments($signal) as $segment) {
            foreach ($segment->entries as $entry) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /** @return list<array{string, string}> each log line: level, message */
    private function lines(): array
    {
        return \array_map(static fn (array $record): array => [(string) $record['level'], (string) $record['message']], $this->logger->records);
    }

    private function resource(): \Closure
    {
        return static fn (): ResourceInfo => ResourceInfo::defaultResource('wpobs', '1.2.3');
    }

    private function scope(): InstrumentationScope
    {
        return new InstrumentationScope(ResourceInfo::PACKAGE, '1');
    }

    private function spanExporter(SpoolInterface $spool): SpanExporter
    {
        return new SpanExporter(new SpoolTransport($spool, Signal::Traces), new SpanConverter(), $this->resource(), $this->scope(), true, 512, new Rescue($this->logger));
    }

    private function logRecordExporter(SpoolInterface $spool): LogRecordExporter
    {
        return new LogRecordExporter(new SpoolTransport($spool, Signal::Logs), new LogsConverter(), $this->resource(), $this->scope(), 512, new Rescue($this->logger));
    }

    private function metricExporter(SpoolInterface $spool): MetricExporter
    {
        return new MetricExporter(new SpoolTransport($spool, Signal::Metrics), new MetricConverter(), $this->resource(), $this->scope(), new Rescue($this->logger));
    }

    private function span(int $index): SpanData
    {
        return SpanData::fromTimestamps(TraceId::generate(), SpanId::generate(), null, (string) $index, SpanKind::Internal, 1, 2, Attributes::create());
    }

    private function record(string $body): LogRecord
    {
        return new LogRecord(5, Severity::Warn, 'Warning', $body, Attributes::create());
    }

    private function metric(): Metric
    {
        return new Metric('wp.db.queries', '{query}', null, new Sum([new NumberDataPoint(3, Attributes::create(['wp.context' => 'front']), null, 5)], Temporality::Delta, true));
    }

    /**
     * The resource's string attributes in an OTLP/JSON request.
     *
     * @return array<string, string>
     */
    private function resourceOf(string $entry, string $list): array
    {
        $decoded = \json_decode($entry, true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $attributes = [];
        foreach ($decoded[$list][0]['resource']['attributes'] as $attribute) {
            $attributes[$attribute['key']] = $attribute['value']['stringValue'] ?? null;
        }

        return $attributes;
    }

    #[Test]
    public function theBodyReachesTheSpoolUnchangedUnderItsSignal(): void
    {
        $transport = new SpoolTransport($this->spool, Signal::Logs);

        $this->assertNull($transport->send('{"resourceLogs":[]}', 'application/json'));
        $this->assertNull($transport->send('{"a":"é"}', 'application/json'));

        $this->assertSame(['{"resourceLogs":[]}', '{"a":"é"}'], $this->entries(Signal::Logs));
        $this->assertSame([], $this->spool->getSegments(Signal::Traces));
        $this->assertSame([], $this->spool->getSegments(Signal::Metrics));
    }

    #[Test]
    public function anotherContentTypeIsRefusedForGood(): void
    {
        $transport = new SpoolTransport($this->spool, Signal::Traces);

        try {
            $transport->send("\x0a\x00", 'application/x-protobuf');
            $this->fail('A protobuf body was kept.');
        } catch (TransportException $exception) {
            $this->assertSame('the spool keeps OTLP/JSON only, application/x-protobuf given.', $exception->getMessage());
            $this->assertFalse($exception->isRetryable());
        }
        $this->assertSame([], $this->entries(Signal::Traces));
    }

    #[Test]
    public function aSpoolThatCannotTakeTheEntryGivesAFailureThatMayPass(): void
    {
        $transport = new SpoolTransport($this->failingSpool(new RuntimeException('The spool cannot open /x/traces.jsonl: Permission denied')), Signal::Traces);

        try {
            $transport->send('{"secret":"payload"}', 'application/json');
            $this->fail('The failure was swallowed.');
        } catch (TransportException $exception) {
            $this->assertSame('the spool did not take the entry: The spool cannot open /x/traces.jsonl: Permission denied', $exception->getMessage());
            $this->assertTrue($exception->isRetryable());
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString('secret', $exception->getMessage());
        }
    }

    #[Test]
    public function anotherThrowableIsNotTheSpoolsRefusal(): void
    {
        $failure = new \LogicException('a bug');
        $transport = new SpoolTransport($this->failingSpool($failure), Signal::Traces);

        try {
            $transport->send('{}', 'application/json');
            $this->fail('The failure was swallowed.');
        } catch (\LogicException $exception) {
            $this->assertSame($failure, $exception);
        }
    }

    #[Test]
    public function aSpanExporterWritesOneEntryPerBatchEachWithItsResource(): void
    {
        $exporter = $this->spanExporter($this->spool);
        for ($index = 0; $index < 513; ++$index) {
            $exporter->onEnd($this->span($index));
        }

        $exporter->forceFlush();

        $entries = $this->entries(Signal::Traces);
        $this->assertCount(2, $entries);
        $names = [];
        foreach ($entries as $entry) {
            $this->assertSame('wpobs', $this->resourceOf($entry, 'resourceSpans')['service.name']);
            $decoded = \json_decode($entry, true, flags: \JSON_THROW_ON_ERROR);
            $names[] = \count($decoded['resourceSpans'][0]['scopeSpans'][0]['spans']);
        }
        $this->assertSame([512, 1], $names);
        $this->assertSame([], $this->logger->records);
    }

    #[Test]
    public function aLogRecordExporterAndAMetricExporterWriteUnderTheirSignals(): void
    {
        $logs = $this->logRecordExporter($this->spool);
        $logs->onEmit($this->record('a'));
        $logs->onEmit($this->record('b'));
        $logs->forceFlush();
        $this->metricExporter($this->spool)->export([$this->metric()]);

        $entries = $this->entries(Signal::Logs);
        $this->assertCount(1, $entries);
        $this->assertSame('wpobs', $this->resourceOf($entries[0], 'resourceLogs')['service.name']);
        $metrics = $this->spool->getSegments(Signal::Metrics);
        $this->assertCount(1, $metrics);
        foreach ($metrics[0]->entries as $entry) {
            $this->assertSame('wpobs', $this->resourceOf($entry, 'resourceMetrics')['service.name']);
            $this->assertStringContainsString('"wp.db.queries"', $entry);
        }
        $this->assertSame([], $this->spool->getSegments(Signal::Traces));
    }

    #[Test]
    public function aSpoolThatCannotTakeTheEntriesGivesTheExportersOwnLines(): void
    {
        $spool = $this->failingSpool(new RuntimeException('The spool cannot create its directory /x: Permission denied'));
        $spans = $this->spanExporter($spool);
        for ($index = 0; $index < 513; ++$index) {
            $spans->onEnd($this->span($index));
        }
        $logs = $this->logRecordExporter($spool);
        $logs->onEmit($this->record('a'));
        $metrics = $this->metricExporter($spool);

        $spans->forceFlush();
        $logs->forceFlush();
        $metrics->export([$this->metric()]);
        $spans->reportDropped();
        $logs->reportDropped();
        $metrics->reportDropped();

        $reason = 'the spool did not take the entry: The spool cannot create its directory /x: Permission denied';
        $this->assertSame([
            ['error', '[wp-observability] 513 span(s) lost, 1 of them in 1 request(s) not attempted after this one: ' . $reason],
            ['error', '[wp-observability] 1 log record(s) lost: ' . $reason],
            ['error', '[wp-observability] 1 data point(s) lost: ' . $reason],
        ], $this->lines());
    }
}
