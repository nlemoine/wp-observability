<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Export\Otlp;

use ColinODell\PsrTestLogger\TestLogger;
use Http\Mock\Client;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Exception\TransportException;
use n5s\WpObservability\Export\Otlp\Deadline;
use n5s\WpObservability\Export\Otlp\MetricConverter;
use n5s\WpObservability\Export\Otlp\MetricExporter;
use n5s\WpObservability\Export\Otlp\PsrTransport;
use n5s\WpObservability\Export\Otlp\TransportInterface;
use n5s\WpObservability\Metrics\Data\Histogram;
use n5s\WpObservability\Metrics\Data\HistogramDataPoint;
use n5s\WpObservability\Metrics\Data\Metric;
use n5s\WpObservability\Metrics\Data\NumberDataPoint;
use n5s\WpObservability\Metrics\Data\Sum;
use n5s\WpObservability\Metrics\Data\Temporality;
use n5s\WpObservability\Metrics\MetricExporterInterface;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingTransport;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\InstrumentationScope;
use n5s\WpObservability\Trace\ResourceInfo;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Opentelemetry\Proto\Collector\Metrics\V1\ExportMetricsServiceRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MetricExporterTest extends TestCase
{
    private const string FAILURE = 'OTLP export to https://collector.test/v1/metrics returned HTTP 400.';

    private const int END = 1_795_000_000_184_000_000;

    private RecordingTransport $transport;

    private TestLogger $logger;

    /** How many times the resource closure ran. */
    private int $resourceReads = 0;

    protected function setUp(): void
    {
        $this->transport = new RecordingTransport();
        $this->logger = new TestLogger();
    }

    /** @param ?\Closure(): ResourceInfo $resource */
    private function exporter(?\Closure $resource = null, ?TransportInterface $transport = null, ?Rescue $rescue = null): MetricExporter
    {
        return new MetricExporter(
            $transport ?? $this->transport,
            new MetricConverter(),
            $resource ?? function (): ResourceInfo {
                ++$this->resourceReads;

                return ResourceInfo::defaultResource('s', '1');
            },
            new InstrumentationScope(ResourceInfo::PACKAGE, '1'),
            $rescue ?? new Rescue($this->logger),
        );
    }

    /** A sum of $points points, one per context. */
    private static function sum(string $name = 'wp.db.queries', int $points = 1): Metric
    {
        $dataPoints = [];
        for ($index = 0; $index < $points; ++$index) {
            $dataPoints[] = new NumberDataPoint($index + 1, Attributes::create(['wp.context' => 'c' . $index]), null, self::END);
        }

        return new Metric($name, '{query}', null, new Sum($dataPoints, Temporality::Delta, true));
    }

    private static function histogram(): Metric
    {
        return new Metric('http.server.request.duration', 's', null, new Histogram([
            new HistogramDataPoint(1, 0.2, 0.2, 0.2, [0, 1, 0], [0.1, 0.5], Attributes::create(['http.request.method' => 'GET']), null, self::END),
        ], Temporality::Delta));
    }

    /** @return list<Metric> a histogram of one point and a sum of two: three data points */
    private function batch(): array
    {
        return [self::histogram(), self::sum(points: 2)];
    }

    /** @return array<string, mixed> the decoded request sent at $index */
    private function request(int $index = 0): array
    {
        $this->assertArrayHasKey($index, $this->transport->sent);

        return \json_decode($this->transport->sent[$index][0], true, 512, \JSON_THROW_ON_ERROR);
    }

    /** @return list<string> the names of the metrics a request carried */
    private function names(int $index = 0): array
    {
        return \array_column($this->request($index)['resourceMetrics'][0]['scopeMetrics'][0]['metrics'], 'name');
    }

    /** @return list<array{string, string, array<mixed>}> each log line: level, message, context */
    private function lines(): array
    {
        return \array_map(static fn (array $record): array => [(string) $record['level'], (string) $record['message'], $record['context']], $this->logger->records);
    }

    #[Test]
    public function itIsTheExportPoint(): void
    {
        $this->assertInstanceOf(MetricExporterInterface::class, $this->exporter());
    }

    /** @return iterable<string, array{iterable<Metric>}> */
    public static function emptyBatches(): iterable
    {
        yield 'an empty list' => [[]];
        yield 'an empty generator' => [(static function (): \Generator {
            yield from [];
        })(),];
        yield 'metrics without a data point' => [[
            new Metric('a', null, null, new Sum([], Temporality::Delta, true)),
            new Metric('b', null, null, new Histogram([], Temporality::Delta)),
        ],];
    }

    /** @param iterable<Metric> $batch */
    #[Test]
    #[DataProvider('emptyBatches')]
    public function anEmptyBatchSendsNothingAndReadsNoResource(iterable $batch): void
    {
        $exporter = $this->exporter();

        $exporter->export($batch);
        $exporter->reportDropped();

        $this->assertSame([], $this->transport->sent);
        $this->assertSame(0, $this->resourceReads);
        $this->assertSame([], $this->lines());
    }

    #[Test]
    public function aBatchIsSentInOneRequestWithTheResourceReadAtTheSend(): void
    {
        $this->exporter()->export($this->batch());

        $this->assertCount(1, $this->transport->sent);
        $this->assertSame(MetricConverter::CONTENT_TYPE, $this->transport->sent[0][1]);
        $this->assertSame(1, $this->resourceReads);
        $this->assertSame(['http.server.request.duration', 'wp.db.queries'], $this->names());
        $this->assertSame(
            (new MetricConverter())->toJson((new MetricConverter())->convert(ResourceInfo::defaultResource('s', '1'), new InstrumentationScope(ResourceInfo::PACKAGE, '1'), $this->batch())),
            $this->transport->sent[0][0],
        );
        $request = new ExportMetricsServiceRequest();
        $request->mergeFromJsonString($this->transport->sent[0][0]);
        $this->assertCount(2, $request->getResourceMetrics()[0]->getScopeMetrics()[0]->getMetrics());
        $this->assertSame([], $this->lines());
    }

    #[Test]
    public function aGeneratorIsSentWhole(): void
    {
        $generator = (static function (): \Generator {
            yield self::histogram();
            yield self::sum('a');
            yield self::sum('b');
        })();

        $this->exporter()->export($generator);

        $this->assertCount(1, $this->transport->sent);
        $this->assertSame(['http.server.request.duration', 'a', 'b'], $this->names());
    }

    #[Test]
    public function aGeneratorWithKeysIsSentWhole(): void
    {
        $generator = (static function (): \Generator {
            yield 'x' => self::sum('a');
            yield 'x' => self::sum('b');
        })();

        $this->exporter()->export($generator);

        $this->assertSame(['a', 'b'], $this->names());
    }

    #[Test]
    public function twoExportsAreTwoRequestsEachReadingTheResource(): void
    {
        $names = ['first', 'second'];
        $exporter = $this->exporter(function () use (&$names): ResourceInfo {
            ++$this->resourceReads;

            return ResourceInfo::defaultResource((string) \array_shift($names), '1');
        });

        $exporter->export([self::sum('a')]);
        $exporter->export([self::sum('b')]);

        $this->assertCount(2, $this->transport->sent);
        $this->assertSame(2, $this->resourceReads);
        $this->assertSame([['a'], ['b']], [$this->names(0), $this->names(1)]);
        $this->assertSame('first', $this->request(0)['resourceMetrics'][0]['resource']['attributes'][0]['value']['stringValue']);
        $this->assertSame('second', $this->request(1)['resourceMetrics'][0]['resource']['attributes'][0]['value']['stringValue']);
    }

    /** @return iterable<string, array{bool}> */
    public static function retryable(): iterable
    {
        yield 'not retryable' => [false];
        yield 'retryable' => [true];
    }

    #[Test]
    #[DataProvider('retryable')]
    public function aFailedExportCountsItsDataPointsAndLogsTheFirst(bool $retryable): void
    {
        $exporter = $this->exporter();
        $this->transport->addResponse(new TransportException(self::FAILURE, $retryable));
        $this->transport->addResponse(new TransportException('OTLP export to https://collector.test/v1/metrics returned HTTP 503.', $retryable));

        $exporter->export($this->batch());
        $exporter->export([self::sum(points: 4)]);
        $exporter->export([self::sum()]);

        $this->assertCount(3, $this->transport->sent, 'a failed batch is never sent again: each export sends its own');
        $this->assertSame(['http.server.request.duration', 'wp.db.queries'], $this->names(0));
        $this->assertSame(['wp.db.queries'], $this->names(1));
        $this->assertSame([
            ['error', '[wp-observability] 3 data point(s) lost: ' . self::FAILURE, ['count' => 3]],
        ], $this->lines());

        $exporter->reportDropped();

        $this->assertSame(
            ['warning', '[wp-observability] Metric export: 2 request(s) failed, 7 data point(s) lost, 0 rejected by the receiver, 0 receiver message(s) without rejected data points.', ['count' => 7]],
            $this->lines()[1],
        );
    }

    /** The points of every scope are one batch: one request, every point counted in the line. */
    #[Test]
    public function thePointsOfEveryScopeAreCounted(): void
    {
        $exporter = $this->exporter();
        $this->transport->addResponse(new TransportException(self::FAILURE, false));
        $scoped = static fn (string $name, int $points, InstrumentationScope $scope): Metric => new Metric($name, null, null, self::sum($name, $points)->data, $scope);

        $exporter->export([$scoped('a', 2, new InstrumentationScope('acme')), self::sum(points: 3), $scoped('b', 4, new InstrumentationScope('Redis', '6.3.0'))]);

        $this->assertCount(1, $this->transport->sent);
        $this->assertCount(3, $this->request()['resourceMetrics'][0]['scopeMetrics']);
        $this->assertSame([['error', '[wp-observability] 9 data point(s) lost: ' . self::FAILURE, ['count' => 9]]], $this->lines());
    }

    /** @return iterable<string, array{string}> */
    public static function partialSuccesses(): iterable
    {
        yield 'lowerCamelCase' => ['{"partialSuccess":{"rejectedDataPoints":"2","errorMessage":"too old"}}'];
    }

    #[Test]
    #[DataProvider('partialSuccesses')]
    public function aPartialSuccessIsAnErrorWithItsCountAndItsQuotedMessage(string $response): void
    {
        $exporter = $this->exporter();
        $this->transport->addResponse($response);
        $this->transport->addResponse($response);

        $exporter->export($this->batch());
        $exporter->export($this->batch());

        $this->assertSame([
            ['error', '[wp-observability] 2 of 3 data point(s) rejected by the receiver: "too old"', ['count' => 2]],
        ], $this->lines());

        $exporter->reportDropped();

        $this->assertSame(
            ['warning', '[wp-observability] Metric export: 0 request(s) failed, 0 data point(s) lost, 4 rejected by the receiver, 0 receiver message(s) without rejected data points.', ['count' => 4]],
            $this->lines()[1],
        );
    }

    #[Test]
    public function aPartialSuccessIsNeverSentAgain(): void
    {
        $exporter = $this->exporter();
        $this->transport->addResponse('{"partialSuccess":{"rejectedDataPoints":"3"}}');

        $exporter->export($this->batch());
        $exporter->export([self::sum('next')]);

        $this->assertCount(2, $this->transport->sent);
        $this->assertSame(['next'], $this->names(1));
    }

    #[Test]
    public function aResourceClosureThatThrowsIsThrownWithItsPointsCounted(): void
    {
        $failure = new \RuntimeException('no resource');
        $exporter = $this->exporter(static fn (): ResourceInfo => throw $failure);

        try {
            $exporter->export($this->batch());
            $this->fail('the throwable reaches the caller');
        } catch (\RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame([], $this->transport->sent);
        $this->assertSame([], $this->lines(), 'the caller\'s Rescue tells the throwable');
        $exporter->reportDropped();
        $this->assertSame([
            ['warning', '[wp-observability] Metric export: 0 request(s) failed, 3 data point(s) lost, 0 rejected by the receiver, 0 receiver message(s) without rejected data points.', ['count' => 3]],
        ], $this->lines());
    }

    #[Test]
    public function aTransportThatThrowsSomethingElseIsThrownWithItsPointsCounted(): void
    {
        $failure = new \LogicException('broken');
        $this->transport->addResponse($failure);
        $exporter = $this->exporter();

        try {
            $exporter->export($this->batch());
            $this->fail('the throwable reaches the caller');
        } catch (\LogicException $exception) {
            $this->assertSame($failure, $exception);
        }

        $exporter->reportDropped();
        $this->assertSame([
            ['warning', '[wp-observability] Metric export: 0 request(s) failed, 3 data point(s) lost, 0 rejected by the receiver, 0 receiver message(s) without rejected data points.', ['count' => 3]],
        ], $this->lines());
    }

    #[Test]
    public function aGeneratorThatThrowsSendsNothingAndCountsNothing(): void
    {
        $failure = new \RuntimeException('collection');
        $generator = (static function () use ($failure): \Generator {
            yield self::sum();

            throw $failure;
        })();
        $exporter = $this->exporter();

        try {
            $exporter->export($generator);
            $this->fail('the throwable reaches the caller');
        } catch (\RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $exporter->reportDropped();
        $this->assertSame([], $this->transport->sent);
        $this->assertSame([], $this->lines(), 'no batch was taken: nothing is known to be lost');
    }

    #[Test]
    public function aSpentBudgetSendsNoRequestAndSaysTheTimeoutWasSpent(): void
    {
        $clock = new TestClock(self::END);
        $client = new Client();
        $deadline = new Deadline($clock);
        $deadline->start();
        // What the log records' and the spans' sends did to the budget: past the metrics' 50 ms.
        $clock->advance(50_000_001);

        $this->exporter(transport: $this->psrTransport($client, $clock, $deadline, 50))->export($this->batch());

        $this->assertSame([], $client->getRequests());
        $this->assertSame([
            ['error', '[wp-observability] 3 data point(s) lost: OTLP export to https://collector.test/v1/metrics failed: the export timeout was spent. 0 attempts in 0 ms.', ['count' => 3]],
        ], $this->lines());
    }

    #[Test]
    public function aGzipExportCarriesTheHeaderAndDecodesToTheSameRequest(): void
    {
        if (!\function_exists('gzdecode')) {
            $this->markTestSkipped('zlib is not loaded.');
        }
        $clock = new TestClock(self::END);
        $client = new Client();
        $client->setDefaultResponse(new Response(200));

        $this->exporter(transport: $this->psrTransport($client, $clock, new Deadline($clock), 10_000, compression: true))->export($this->batch());

        $requests = $client->getRequests();
        $this->assertCount(1, $requests);
        $this->assertSame('gzip', $requests[0]->getHeaderLine('Content-Encoding'));
        $this->assertSame(MetricConverter::CONTENT_TYPE, $requests[0]->getHeaderLine('Content-Type'));
        $converter = new MetricConverter();
        $this->assertSame(
            $converter->toJson($converter->convert(ResourceInfo::defaultResource('s', '1'), new InstrumentationScope(ResourceInfo::PACKAGE, '1'), $this->batch())),
            \gzdecode((string) $requests[0]->getBody()),
        );
        $this->assertSame([], $this->lines());
    }

    #[Test]
    public function neitherAKeyOfTheEndpointNorAReceiversRawTextReachesALine(): void
    {
        $clock = new TestClock(self::END);
        $client = new Client();
        $client->addResponse(new Response(400, [], '{"code":3,"message":"bad\nforged https://u:p@x.test/?key=s3cr3t"}'));
        $client->addResponse(new Response(200, [], '{"partialSuccess":{"rejectedDataPoints":"1","errorMessage":"see https://x.test/?key=s3cr3t\n[wp-observability] forged"}}'));
        $exporter = $this->exporter(transport: $this->psrTransport($client, $clock, new Deadline($clock), 10_000, 'https://collector.test/v1/metrics?api_key=s3cr3t'));

        $exporter->export([self::sum()]);
        $exporter->export([self::sum()]);
        $exporter->reportDropped();

        $this->assertCount(2, $client->getRequests());
        $this->assertCount(2, $this->lines());
        foreach ($this->lines() as [, $message]) {
            $this->assertStringNotContainsString('s3cr3t', $message);
            $this->assertStringNotContainsString("\n", $message);
            $this->assertStringNotContainsString('u:p@', $message);
        }
        $this->assertStringContainsString('"bad\nforged', $this->lines()[0][1], 'the receiver\'s text is quoted');
        $this->assertStringStartsWith('[wp-observability] 1 of 1 data point(s) rejected by the receiver: "see ', $this->lines()[1][1]);
    }

    private function psrTransport(Client $client, TestClock $clock, Deadline $deadline, int $timeout, string $endpoint = 'https://collector.test/v1/metrics', bool $compression = false): PsrTransport
    {
        $factory = new Psr17Factory();

        return new PsrTransport(
            $client,
            $factory,
            $factory,
            $endpoint,
            $clock,
            $deadline,
            $timeout,
            compression: $compression,
            maxRetries: 0,
            sleep: static fn (int $nanoseconds) => $clock->advance($nanoseconds),
            random: static fn (int $min, int $max): int => $min,
        );
    }
}
