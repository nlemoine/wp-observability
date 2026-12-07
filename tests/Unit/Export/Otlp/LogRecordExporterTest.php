<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Export\Otlp;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Exception\TransportException;
use n5s\WpObservability\Export\Otlp\LogRecordExporter;
use n5s\WpObservability\Export\Otlp\LogsConverter;
use n5s\WpObservability\Export\Otlp\TransportInterface;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingTransport;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\ExceptionData;
use n5s\WpObservability\Trace\InstrumentationScope;
use n5s\WpObservability\Trace\ResourceInfo;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\TraceId;
use Opentelemetry\Proto\Collector\Logs\V1\ExportLogsServiceRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class LogRecordExporterTest extends TestCase
{
    private const string FAILURE = 'OTLP export to https://collector.test/v1/logs returned HTTP 400.';

    private RecordingTransport $transport;

    private TestLogger $logger;

    protected function setUp(): void
    {
        $this->transport = new RecordingTransport();
        $this->logger = new TestLogger();
    }

    /**
     * @param ?\Closure(): ResourceInfo $resource
     * @param ?\Closure(): Attributes $requestAttributes
     */
    private function exporter(?\Closure $resource = null, ?\Closure $requestAttributes = null, ?TransportInterface $transport = null, int $batchSize = 512, ?Rescue $rescue = null): LogRecordExporter
    {
        return new LogRecordExporter(
            $transport ?? $this->transport,
            new LogsConverter(),
            $resource ?? static fn (): ResourceInfo => ResourceInfo::defaultResource('s', '1'),
            new InstrumentationScope(ResourceInfo::PACKAGE, '1'),
            $batchSize,
            $rescue ?? new Rescue($this->logger),
            $requestAttributes,
        );
    }

    /** @param array<string, string|int> $attributes */
    private function record(string $body, bool $sampled = false, array $attributes = []): LogRecord
    {
        return new LogRecord(5, Severity::Warn, 'Warning', $body, Attributes::create($attributes), TraceId::generate(), SpanId::generate(), $sampled);
    }

    private function add(LogRecordExporter $exporter, int $count, int $from = 0): void
    {
        for ($index = $from; $index < $from + $count; ++$index) {
            $exporter->onEmit($this->record((string) $index));
        }
    }

    /** @return array<string, mixed> the decoded request sent at $index */
    private function request(int $index = 0): array
    {
        $this->assertArrayHasKey($index, $this->transport->sent);

        return \json_decode($this->transport->sent[$index][0], true, 512, \JSON_THROW_ON_ERROR);
    }

    /** @return list<list<string>> the bodies of each request's records, request by request, every scope in turn */
    private function sentBodies(): array
    {
        $bodies = [];
        foreach (\array_keys($this->transport->sent) as $index) {
            $records = [];
            foreach ($this->request($index)['resourceLogs'][0]['scopeLogs'] as $scopeLogs) {
                $records = [...$records, ...\array_column(\array_column($scopeLogs['logRecords'], 'body'), 'stringValue')];
            }
            $bodies[] = $records;
        }

        return $bodies;
    }

    /** @return list<string> the bodies from $from to $to - 1 */
    private function bodies(int $from, int $to): array
    {
        return \array_map(\strval(...), \range($from, $to - 1));
    }

    /** @return list<array{string, string, array<mixed>}> each log line: level, message, context */
    private function lines(): array
    {
        return \array_map(static fn (array $record): array => [(string) $record['level'], (string) $record['message'], $record['context']], $this->logger->records);
    }

    /**
     * @param array<string, mixed> $request
     * @return list<array<string, array<string, mixed>>> the attributes of each record, by key
     */
    private function attributes(array $request): array
    {
        return \array_map(
            static fn (array $record): array => \array_column($record['attributes'], 'value', 'key'),
            $request['resourceLogs'][0]['scopeLogs'][0]['logRecords'],
        );
    }

    #[Test]
    public function everyRecordIsKeptSampledOrNotAndSentInOneRequest(): void
    {
        $exporter = $this->exporter();
        $exporter->onEmit($this->record('a', true));
        $exporter->onEmit($this->record('b', false));

        $exporter->forceFlush();
        $exporter->forceFlush();

        $this->assertCount(1, $this->transport->sent);
        $this->assertSame('application/json', $this->transport->sent[0][1]);
        $records = $this->request()['resourceLogs'][0]['scopeLogs'][0]['logRecords'];
        $this->assertSame([['stringValue' => 'a'], ['stringValue' => 'b']], \array_column($records, 'body'));
        $this->assertSame([1, 0], \array_column($records, 'flags'));
    }

    #[Test]
    public function fiveHundredThirteenRecordsSampledOrNotAreSentInTwoRequests(): void
    {
        $exporter = $this->exporter();
        for ($index = 0; $index < 513; ++$index) {
            $exporter->onEmit($this->record((string) $index, $index % 2 === 0));
        }

        $exporter->forceFlush();
        $exporter->forceFlush();

        $this->assertSame([$this->bodies(0, 512), ['512']], $this->sentBodies());
        $this->assertSame(['application/json', 'application/json'], \array_column($this->transport->sent, 1));
        $this->assertSame([1, 0], \array_slice(\array_column($this->request()['resourceLogs'][0]['scopeLogs'][0]['logRecords'], 'flags'), 0, 2));
        $this->assertSame([1], \array_column($this->request(1)['resourceLogs'][0]['scopeLogs'][0]['logRecords'], 'flags'));
    }

    /** @return iterable<string, array{int, int, list<int>}> the records, the batch size, the records of each request */
    public static function batches(): iterable
    {
        yield '512 records: one request' => [512, 512, [512]];
        yield '513 records: two' => [513, 512, [512, 1]];
        yield '1,025 records: three' => [1025, 512, [512, 512, 1]];
        yield '2,048 records: four' => [2048, 512, [512, 512, 512, 512]];
        yield 'a batch size of 1' => [3, 1, [1, 1, 1]];
        yield 'a multiple of the batch size' => [4, 2, [2, 2]];
        yield 'the largest batch size' => [5, \PHP_INT_MAX, [5]];
        yield 'one record' => [1, 512, [1]];
    }

    /** @param list<int> $expected */
    #[Test]
    #[DataProvider('batches')]
    public function theRecordsLeaveInBatchesOfTheBatchSizeInOrder(int $count, int $batchSize, array $expected): void
    {
        $exporter = $this->exporter(batchSize: $batchSize);
        $this->add($exporter, $count);

        $exporter->forceFlush();

        $bodies = $this->sentBodies();
        $this->assertSame($expected, \array_map(\count(...), $bodies));
        $this->assertSame($this->bodies(0, $count), \array_merge(...$bodies), 'every record once, in order');
        $this->assertSame([], $this->lines());
    }

    #[Test]
    public function eachRequestIsACompleteBodyWithTheResourceAndTheRequestsAttributes(): void
    {
        $exporter = $this->exporter(
            static fn (): ResourceInfo => ResourceInfo::defaultResource('shop', '2'),
            static fn (): Attributes => Attributes::create(['wp.context' => 'front']),
        );
        $this->add($exporter, 1025);

        $exporter->forceFlush();

        $this->assertCount(3, $this->transport->sent);
        foreach ($this->transport->sent as [$payload]) {
            $request = new ExportLogsServiceRequest();
            $request->mergeFromJsonString($payload);
            $resourceLogs = $request->getResourceLogs()[0];
            $attributes = [];
            foreach ($resourceLogs->getResource()?->getAttributes() ?? [] as $attribute) {
                $attributes[$attribute->getKey()] = $attribute->getValue()?->getStringValue();
            }
            $this->assertSame('shop', $attributes['service.name'] ?? null);
            $scopeLogs = $resourceLogs->getScopeLogs()[0];
            $this->assertSame(ResourceInfo::PACKAGE, $scopeLogs->getScope()?->getName());
            foreach ($scopeLogs->getLogRecords() as $record) {
                $this->assertSame('wp.context', $record->getAttributes()[0]->getKey(), 'on every record of every batch');
            }
        }
    }

    #[Test]
    public function aFlushWithThreeScopesSendsOneRequest(): void
    {
        $exporter = $this->exporter(requestAttributes: static fn (): Attributes => Attributes::create(['wp.context' => 'front']));
        $exporter->onEmit(new LogRecord(5, Severity::Info, 'INFO', 'a', Attributes::create(), scopeName: 'app'));
        $exporter->onEmit($this->record('b'));
        $exporter->onEmit(new LogRecord(5, Severity::Info, 'INFO', 'c', Attributes::create(), scopeName: 'security'));
        $exporter->onEmit(new LogRecord(5, Severity::Info, 'INFO', 'd', Attributes::create(), scopeName: 'app'));

        $exporter->forceFlush();

        $this->assertCount(1, $this->transport->sent);
        $scopeLogs = $this->request()['resourceLogs'][0]['scopeLogs'];
        $this->assertSame([['name' => ResourceInfo::PACKAGE, 'version' => '1'], ['name' => 'app'], ['name' => 'security']], \array_column($scopeLogs, 'scope'));
        $this->assertSame(
            [['b'], ['a', 'd'], ['c']],
            \array_map(static fn (array $entry): array => \array_column(\array_column($entry['logRecords'], 'body'), 'stringValue'), $scopeLogs),
        );
    }

    /** Each body has one scope entry per scope name found in its own batch. */
    #[Test]
    public function aFlushWithThreeScopesOverTwoBatchesGroupsEachBatchByItsOwnScopes(): void
    {
        $exporter = $this->exporter(batchSize: 2);
        $exporter->onEmit(new LogRecord(5, Severity::Info, 'INFO', 'a', Attributes::create(), scopeName: 'app'));
        $exporter->onEmit($this->record('b'));
        $exporter->onEmit(new LogRecord(5, Severity::Info, 'INFO', 'c', Attributes::create(), scopeName: 'security'));
        $exporter->onEmit(new LogRecord(5, Severity::Info, 'INFO', 'd', Attributes::create(), scopeName: 'app'));
        $exporter->onEmit(new LogRecord(5, Severity::Info, 'INFO', 'e', Attributes::create(), scopeName: 'app'));

        $exporter->forceFlush();

        $scopes = [];
        foreach (\array_keys($this->transport->sent) as $index) {
            $scopes[] = \array_map(
                static fn (array $entry): array => [$entry['scope']['name'], \array_column(\array_column($entry['logRecords'], 'body'), 'stringValue')],
                $this->request($index)['resourceLogs'][0]['scopeLogs'],
            );
        }
        $this->assertSame([
            [[ResourceInfo::PACKAGE, ['b']], ['app', ['a']]],
            [['security', ['c']], ['app', ['d']]],
            [['app', ['e']]],
        ], $scopes);
    }

    #[Test]
    public function nothingIsSentForAnEmptyBuffer(): void
    {
        $calls = 0;
        $exporter = $this->exporter(
            static function () use (&$calls): ResourceInfo {
                ++$calls;

                return ResourceInfo::defaultResource('s', '1');
            },
            static function () use (&$calls): Attributes {
                ++$calls;

                return Attributes::create();
            },
        );

        $exporter->forceFlush();

        $this->assertSame([], $this->transport->sent);
        $this->assertSame(0, $calls, 'nothing read for nothing to send');
    }

    /** Was aFailedFlushIsThrownToTheCallerAndNeverSendsTheSameRecordsAgain: the failure is now the exporter's line. */
    #[Test]
    public function aFailedFlushIsLoggedNotThrownAndNeverSendsTheSameRecordsAgain(): void
    {
        $this->transport->addResponse(new TransportException(self::FAILURE));
        $exporter = $this->exporter();
        $exporter->onEmit($this->record('a'));

        $thrown = null;
        try {
            $exporter->forceFlush();
        } catch (\Throwable $throwable) {
            $thrown = $throwable;
        }
        $exporter->forceFlush();

        $this->assertNull($thrown, 'not thrown');
        $this->assertCount(1, $this->transport->sent);
        $this->assertSame([['error', '[wp-observability] 1 log record(s) lost: ' . self::FAILURE, ['count' => 1]]], $this->lines());
    }

    #[Test]
    public function aClosureFailingAtFlushHasClearedTheBufferFirst(): void
    {
        $exporter = $this->exporter(requestAttributes: static fn (): never => throw new \RuntimeException('root gone'));
        $exporter->onEmit($this->record('a'));

        try {
            $exporter->forceFlush();
            $this->fail('thrown to the caller');
        } catch (\RuntimeException) {
            // handleShutdown() contains it.
        }
        $exporter->forceFlush();
        $exporter->reportDropped();

        $this->assertSame([], $this->transport->sent);
        $this->assertSame([['warning', '[wp-observability] Log record export: 0 request(s) failed, 0 not attempted, 1 log record(s) lost, 0 rejected by the receiver, 0 receiver message(s) without rejected log records.', ['count' => 1]]], $this->lines(), 'Rescue reports the failure, the count what it cost');
    }

    #[Test]
    public function aRecordEmittedAfterAFlushLeavesWithTheNextOne(): void
    {
        $exporter = $this->exporter();
        $exporter->onEmit($this->record('a'));
        $exporter->forceFlush();
        $exporter->onEmit($this->record('b'));

        $exporter->forceFlush();

        $this->assertCount(2, $this->transport->sent);
        $this->assertSame([['stringValue' => 'b']], \array_column($this->request(1)['resourceLogs'][0]['scopeLogs'][0]['logRecords'], 'body'));
    }

    #[Test]
    public function theRequestsAttributesAreAddedToEveryRecordTheRecordsOwnWinning(): void
    {
        $calls = 0;
        $exporter = $this->exporter(requestAttributes: static function () use (&$calls): Attributes {
            ++$calls;

            return Attributes::create(['wp.transaction.name' => 'GET single.post', 'url.path' => '/hello']);
        });
        $exporter->onEmit($this->record('a', attributes: ['code.line.number' => 3]));
        $exporter->onEmit($this->record('b', attributes: ['url.path' => '/mine']));

        $exporter->forceFlush();

        $this->assertSame([
            ['wp.transaction.name' => ['stringValue' => 'GET single.post'], 'url.path' => ['stringValue' => '/hello'], 'code.line.number' => ['intValue' => '3']],
            ['wp.transaction.name' => ['stringValue' => 'GET single.post'], 'url.path' => ['stringValue' => '/mine']],
        ], $this->attributes($this->request()));
        $this->assertSame(1, $calls, 'read once per flush, not per record');
    }

    /**
     * A POST to a REST route makes a GET to another host that fails: the http record describes the call, and the
     * request's method, path and route beside its own would be taken for the call's. The rest of the request's
     * attributes stay; a record without a method of its own keeps the whole group.
     */
    #[Test]
    public function aRecordWithItsOwnHttpMethodGetsNoneOfTheRequestsHttpAttributes(): void
    {
        $exporter = $this->exporter(requestAttributes: static fn (): Attributes => Attributes::create([
            'wp.transaction.name' => 'POST /wc/store/v1/checkout',
            'wp.context' => 'rest',
            'http.request.method' => 'POST',
            'url.path' => '/wp-json/wc/store/v1/checkout',
            'http.route' => '/wc/store/v1/checkout',
        ]));
        $exporter->onEmit($this->record('http', attributes: ['http.request.method' => 'GET', 'url.full' => 'https://api.example.com/rates', 'server.address' => 'api.example.com', 'error.type' => 'http_request_failed']));
        $exporter->onEmit($this->record('site', attributes: ['code.line.number' => 3]));
        $exporter->onEmit($this->record('route only', attributes: ['http.route' => '/mine']));

        $exporter->forceFlush();

        [$http, $site, $route] = $this->attributes($this->request());
        $this->assertSame([
            'wp.transaction.name' => ['stringValue' => 'POST /wc/store/v1/checkout'],
            'wp.context' => ['stringValue' => 'rest'],
            'http.request.method' => ['stringValue' => 'GET'],
            'url.full' => ['stringValue' => 'https://api.example.com/rates'],
            'server.address' => ['stringValue' => 'api.example.com'],
            'error.type' => ['stringValue' => 'http_request_failed'],
        ], $http);
        $this->assertSame(['wp.transaction.name', 'wp.context', 'http.request.method', 'url.path', 'http.route', 'code.line.number'], \array_keys($site));
        $this->assertSame(['stringValue' => 'POST'], $site['http.request.method']);
        $this->assertSame(['stringValue' => '/mine'], $route['http.route'], 'only a method of its own takes the group off; the record\'s own still wins');
        $this->assertSame(['stringValue' => '/wp-json/wc/store/v1/checkout'], $route['url.path']);
    }

    #[Test]
    public function theResourceAndTheRequestsAttributesAreReadOncePerFlushNotPerBatch(): void
    {
        $calls = ['resource' => 0, 'attributes' => 0];
        $exporter = $this->exporter(
            static function () use (&$calls): ResourceInfo {
                ++$calls['resource'];

                return ResourceInfo::defaultResource('s', '1');
            },
            static function () use (&$calls): Attributes {
                ++$calls['attributes'];

                return Attributes::create(['wp.context' => 'front']);
            },
            batchSize: 1,
        );
        $this->add($exporter, 3);

        $exporter->forceFlush();

        $this->assertCount(3, $this->transport->sent);
        $this->assertSame(['resource' => 1, 'attributes' => 1], $calls);
    }

    #[Test]
    public function withoutRequestAttributesARecordKeepsItsOwnAlone(): void
    {
        $exporter = $this->exporter();
        $exporter->onEmit($this->record('a', attributes: ['code.line.number' => 3]));

        $exporter->forceFlush();

        $this->assertSame([['code.line.number' => ['intValue' => '3']]], $this->attributes($this->request()));
    }

    #[Test]
    public function theRecordItselfIsLeftAsItWas(): void
    {
        $record = $this->record('a', attributes: ['code.line.number' => 3]);
        $exporter = $this->exporter(requestAttributes: static fn (): Attributes => Attributes::create(['wp.context' => 'front']));
        $exporter->onEmit($record);

        $exporter->forceFlush();

        $this->assertSame(['code.line.number' => 3], $record->attributes->toArray());
        $request = $this->request()['resourceLogs'][0]['scopeLogs'][0]['logRecords'][0];
        $this->assertSame([$record->traceId?->toString(), $record->spanId?->toString(), 'Warning', 13], [$request['traceId'], $request['spanId'], $request['severityText'], $request['severityNumber']]);
    }

    #[Test]
    public function theScopeNameSurvivesTheRequestsAttributes(): void
    {
        $exporter = $this->exporter(requestAttributes: static fn (): Attributes => Attributes::create(['wp.context' => 'front']));
        $exporter->onEmit(new LogRecord(5, Severity::Info, 'INFO', 'a', Attributes::create(['order' => 42]), scopeName: 'app'));

        $exporter->forceFlush();

        $scopeLogs = $this->request()['resourceLogs'][0]['scopeLogs'];
        $this->assertSame([['name' => 'app']], \array_column($scopeLogs, 'scope'), 'not moved under the package\'s scope');
        $this->assertSame(
            ['wp.context' => ['stringValue' => 'front'], 'order' => ['intValue' => '42']],
            $this->attributes(['resourceLogs' => [['scopeLogs' => [$scopeLogs[0]]]]])[0],
        );
    }

    /** Every field of the record survives the copy that adds the request's attributes. */
    #[Test]
    public function theCopyKeepsEveryFieldOfTheRecord(): void
    {
        $record = new LogRecord(
            7,
            Severity::Error,
            'ERROR',
            'body',
            Attributes::create(),
            TraceId::generate(),
            SpanId::generate(),
            true,
            'exception',
            new ExceptionData('RuntimeException', 'boom'),
            'app',
        );
        $converter = new LogsConverter();
        $exporter = new LogRecordExporter(
            $this->transport,
            $converter,
            static fn (): ResourceInfo => ResourceInfo::defaultResource('s', '1'),
            new InstrumentationScope(ResourceInfo::PACKAGE, '1'),
            512,
            new Rescue($this->logger),
            static fn (): Attributes => Attributes::create(['wp.context' => 'front']),
        );
        $exporter->onEmit($record);

        $exporter->forceFlush();

        $expected = new LogRecord(7, Severity::Error, 'ERROR', 'body', Attributes::create(['wp.context' => 'front']), $record->traceId, $record->spanId, true, 'exception', $record->exception, 'app');
        $this->assertSame(
            $converter->serialize(ResourceInfo::defaultResource('s', '1'), new InstrumentationScope(ResourceInfo::PACKAGE, '1'), [$expected]),
            $this->transport->sent[0][0],
        );
    }

    #[Test]
    public function theResourceIsReadAtFlushNotAtConstruction(): void
    {
        $environment = null;
        $exporter = $this->exporter(static function () use (&$environment): ResourceInfo {
            return ResourceInfo::defaultResource('s', '1')->merge(Attributes::create(['deployment.environment.name' => $environment ?? 'unset']));
        });
        $exporter->onEmit($this->record('a'));
        $environment = 'staging';

        $exporter->forceFlush();

        $resource = \array_column($this->request()['resourceLogs'][0]['resource']['attributes'], 'value', 'key');
        $this->assertSame(['stringValue' => 'staging'], $resource['deployment.environment.name']);
    }

    /** @return iterable<string, array{bool}> */
    public static function withAndWithoutRequestAttributes(): iterable
    {
        yield 'without the request\'s attributes' => [false];
        yield 'with them: the copies replace the originals' => [true];
    }

    /** A sent batch is let go before the next one is built: only the records still to send stay in memory. */
    #[Test]
    #[DataProvider('withAndWithoutRequestAttributes')]
    public function eachBatchIsLetGoBeforeTheNextIsSent(bool $requestAttributes): void
    {
        $exporter = $this->exporter(requestAttributes: $requestAttributes ? static fn (): Attributes => Attributes::create(['wp.context' => 'front']) : null);
        $references = [];
        for ($index = 0; $index < 1025; ++$index) {
            $record = $this->record((string) $index);
            $references[] = \WeakReference::create($record);
            $exporter->onEmit($record);
        }
        unset($record);
        $alive = static fn (): int => \count(\array_filter($references, static fn (\WeakReference $reference): bool => $reference->get() !== null));
        $seen = [];
        for ($request = 0; $request < 3; ++$request) {
            $this->transport->addResponse(static function () use (&$seen, $alive): null {
                $seen[] = $alive();

                return null;
            });
        }

        $exporter->forceFlush();

        // With the request's attributes the batch holds copies, so its originals are gone before it is sent.
        $this->assertSame($requestAttributes ? [513, 1, 0] : [1025, 513, 1], $seen);
        $this->assertSame(0, $alive());
    }

    /** The request's attributes are copied onto one batch's records at a time, never onto all of them at once. */
    #[Test]
    public function theRequestsAttributesAreCopiedOntoOneBatchAtATime(): void
    {
        $held = [];
        foreach ([512, 2048] as $batchSize) {
            $exporter = $this->exporter(
                requestAttributes: static fn (): Attributes => Attributes::create(\array_combine(
                    \array_map(static fn (int $index): string => 'request.' . $index, \range(1, 20)),
                    \array_map(static fn (int $index): string => \str_repeat('v', 40) . $index, \range(1, 20)),
                )),
                transport: $transport = new RecordingTransport(),
                batchSize: $batchSize,
            );
            for ($index = 0; $index < 2048; ++$index) {
                $exporter->onEmit($this->record((string) $index, attributes: ['index' => $index]));
            }
            // PHP's table of live objects doubles when their count passes a power of two (512 KiB more at 65,536
            // objects, 2 MiB at 262,144), and a doubling during the flush would be read as held memory. Objects made
            // and let go here leave the table the room the flush's copies take.
            $spare = [];
            for ($index = 0; $index < 4 * 2048; ++$index) {
                $spare[] = new \stdClass();
            }
            unset($spare);
            // The cycles earlier tests left are collected first, as LogsConverterTest's measures do.
            \gc_collect_cycles();
            $before = \memory_get_usage();
            $transport->addResponse(static function (string $payload) use (&$held, $before, $batchSize): null {
                $held[$batchSize] = \memory_get_usage() - $before - \strlen($payload);

                return null;
            });

            $exporter->forceFlush();
        }

        $this->assertLessThan($held[2048] / 2, $held[512], 'a quarter of the copies at the first request');
    }

    #[Test]
    public function afterAFailureThatIsNotRetryableTheNextBatchIsSent(): void
    {
        $this->transport->addResponse(new TransportException(self::FAILURE));
        $exporter = $this->exporter();
        $this->add($exporter, 1025);

        $exporter->forceFlush();
        $exporter->reportDropped();

        $this->assertSame([$this->bodies(0, 512), $this->bodies(512, 1024), ['1024']], $this->sentBodies());
        $this->assertSame([['error', '[wp-observability] 512 log record(s) lost: ' . self::FAILURE, ['count' => 512]]], $this->lines(), 'the first line said it all');
    }

    #[Test]
    public function afterARetryableFailureTheRestOfTheFlushIsNotAttemptedAndTheNextFlushStartsAgain(): void
    {
        $this->transport->addResponse(new TransportException(self::FAILURE, true));
        $exporter = $this->exporter();
        $this->add($exporter, 2048);

        $exporter->forceFlush();
        $exporter->onEmit($this->record('next'));
        $exporter->forceFlush();
        $exporter->reportDropped();

        $this->assertSame([$this->bodies(0, 512), ['next']], $this->sentBodies(), 'nothing sent twice');
        $this->assertSame(
            [['error', '[wp-observability] 2048 log record(s) lost, 1536 of them in 3 request(s) not attempted after this one: ' . self::FAILURE, ['count' => 2048]]],
            $this->lines(),
            'the first line said it all',
        );
    }

    #[Test]
    public function aRetryableFailureOnTheLastBatchCountsNothingAsNotAttempted(): void
    {
        $this->transport->addResponse(null);
        $this->transport->addResponse(new TransportException(self::FAILURE, true));
        $exporter = $this->exporter();
        $this->add($exporter, 513);

        $exporter->forceFlush();
        $exporter->reportDropped();

        $this->assertCount(2, $this->transport->sent);
        $this->assertSame([['error', '[wp-observability] 1 log record(s) lost: ' . self::FAILURE, ['count' => 1]]], $this->lines());
    }

    #[Test]
    public function theCountsAddUpAcrossFlushes(): void
    {
        $this->transport->addResponse(new TransportException('first', true));
        $exporter = $this->exporter(batchSize: 2);
        $this->add($exporter, 5);
        $exporter->forceFlush();
        $exporter->reportDropped();

        $this->transport->addResponse(new TransportException('second'));
        $this->transport->addResponse(null);
        $this->transport->addResponse('{"partialSuccess":{"rejectedLogRecords":"1","errorMessage":"one"}}');
        $this->add($exporter, 5, 5);
        $exporter->forceFlush();
        $exporter->reportDropped();

        $this->assertSame([
            ['error', '[wp-observability] 5 log record(s) lost, 3 of them in 2 request(s) not attempted after this one: first', ['count' => 5]],
            ['error', '[wp-observability] 1 of 1 log record(s) rejected by the receiver: "one"', ['count' => 1]],
            ['warning', '[wp-observability] Log record export: 2 request(s) failed, 2 not attempted, 7 log record(s) lost, 1 rejected by the receiver, 0 receiver message(s) without rejected log records.', ['count' => 8]],
        ], $this->lines());
    }

    /** What a receiver partly rejected is said with the batch's own count, and never sent again by a later flush. */
    #[Test]
    public function aPartialSuccessIsNeverSentAgain(): void
    {
        $this->transport->addResponse('{"partialSuccess":{"rejectedLogRecords":"3","errorMessage":"bad record"}}');
        $exporter = $this->exporter();
        $this->add($exporter, 5);

        $exporter->forceFlush();
        $exporter->onEmit($this->record('next'));
        $exporter->forceFlush();

        $this->assertSame([$this->bodies(0, 5), ['next']], $this->sentBodies(), 'the first batch once, then the new record');
        $this->assertSame([['error', '[wp-observability] 3 of 5 log record(s) rejected by the receiver: "bad record"', ['count' => 3]]], $this->lines());
    }

    /** @return iterable<string, array{\Throwable}> */
    public static function otherThrowables(): iterable
    {
        yield 'a RuntimeException' => [new \RuntimeException('not a transport failure')];
        yield 'an Error' => [new \Error('a bug')];
    }

    /**
     * The package's own failure, not the endpoint's: thrown to the caller's Rescue, which reports it, the rest of that
     * flush with it, counted as lost.
     */
    #[Test]
    #[DataProvider('otherThrowables')]
    public function aThrowableOfTheTransportThatIsNoTransportExceptionIsThrown(\Throwable $throwable): void
    {
        $this->transport->addResponse(null);
        $this->transport->addResponse($throwable);
        $exporter = $this->exporter(batchSize: 1);
        $this->add($exporter, 3);

        try {
            $exporter->forceFlush();
            $this->fail('thrown to the caller');
        } catch (\Throwable $thrown) {
            $this->assertSame($throwable, $thrown);
        }
        $exporter->onEmit($this->record('next'));
        $exporter->forceFlush();
        $this->assertSame([], $this->lines(), 'nothing said at once: Rescue reports the failure');
        $exporter->reportDropped();

        $this->assertSame([['0'], ['1'], ['next']], $this->sentBodies(), 'the buffer was taken: the rest of the flush is not sent');
        $this->assertSame([['warning', '[wp-observability] Log record export: 0 request(s) failed, 0 not attempted, 2 log record(s) lost, 0 rejected by the receiver, 0 receiver message(s) without rejected log records.', ['count' => 2]]], $this->lines(), 'the batch that threw and the one after it');
    }

    /** What a foreign throwable loses adds to what an earlier failure of the same flush lost. */
    #[Test]
    public function aThrowableAfterAFailedRequestAddsItsLossToTheCount(): void
    {
        $this->transport->addResponse(new TransportException(self::FAILURE));
        $this->transport->addResponse(new \RuntimeException('not a transport failure'));
        $exporter = $this->exporter(batchSize: 1);
        $this->add($exporter, 3);

        try {
            $exporter->forceFlush();
            $this->fail('thrown to the caller');
        } catch (\RuntimeException) {
            // handleShutdown() contains it.
        }
        $exporter->reportDropped();

        $this->assertSame([
            ['error', '[wp-observability] 1 log record(s) lost: ' . self::FAILURE, ['count' => 1]],
            ['warning', '[wp-observability] Log record export: 1 request(s) failed, 0 not attempted, 3 log record(s) lost, 0 rejected by the receiver, 0 receiver message(s) without rejected log records.', ['count' => 3]],
        ], $this->lines());
    }

    #[Test]
    public function aRecordEmittedWhileABatchIsSentWaitsForTheNextFlush(): void
    {
        $exporter = $this->exporter(batchSize: 1);
        $this->transport->addResponse(function () use ($exporter): null {
            $exporter->onEmit($this->record('during'));

            return null;
        });
        $this->add($exporter, 2);

        $exporter->forceFlush();
        $this->assertSame([['0'], ['1']], $this->sentBodies());

        $exporter->forceFlush();
        $this->assertSame([['0'], ['1'], ['during']], $this->sentBodies());
    }

    #[Test]
    public function aFlushFromInsideASendSendsOnlyWhatWasQueuedMeanwhile(): void
    {
        $calls = 0;
        $exporter = $this->exporter(requestAttributes: static function () use (&$calls): Attributes {
            ++$calls;

            return Attributes::create();
        }, batchSize: 2);
        $this->transport->addResponse(function () use ($exporter): null {
            $exporter->onEmit($this->record('during'));
            $exporter->forceFlush();

            return null;
        });
        // The nested flush's request: a failure that ends the nested flush only.
        $this->transport->addResponse(new TransportException(self::FAILURE, true));
        $this->add($exporter, 3);

        $exporter->forceFlush();
        $exporter->reportDropped();

        $this->assertSame([['0', '1'], ['during'], ['2']], $this->sentBodies());
        $this->assertSame([['error', '[wp-observability] 1 log record(s) lost: ' . self::FAILURE, ['count' => 1]]], $this->lines());
        $this->assertSame(2, $calls, 'the nested flush reads them again');
    }

    /**
     * The site's logger feeds the package, and a send starts as soon as a record arrives (as a WP-CLI threshold would):
     * the failure line becomes a record, its flush fails too, and only the first failure is logged, so nothing loops.
     */
    #[Test]
    public function aFailureLineThatComesBackAsARecordAndIsFlushedAtOnceDoesNotLoop(): void
    {
        $exporter = null;
        $lines = [];
        $logger = new class ($lines, $exporter, $this->record(...)) extends AbstractLogger {
            /**
             * @param list<string> $lines
             * @param \Closure(string): LogRecord $record
             */
            public function __construct(
                private array &$lines,
                private ?LogRecordExporter &$exporter,
                private readonly \Closure $record,
            ) {
            }

            /** @param array<mixed> $context */
            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = (string) $message;
                $this->exporter?->onEmit(($this->record)((string) $message));
                $this->exporter?->forceFlush();
            }
        };
        $exporter = $this->exporter(rescue: new Rescue($logger));
        for ($request = 0; $request < 5; ++$request) {
            $this->transport->addResponse(new TransportException(self::FAILURE));
        }
        $exporter->onEmit($this->record('a'));

        $exporter->forceFlush();

        $this->assertSame(['[wp-observability] 1 log record(s) lost: ' . self::FAILURE], $lines);
        $this->assertSame([['a'], ['[wp-observability] 1 log record(s) lost: ' . self::FAILURE]], $this->sentBodies(), 'the line sent once, and lost');
    }

    /** @return iterable<string, array{int}> */
    public static function invalidBatchSizes(): iterable
    {
        yield 'zero' => [0];
    }

    #[Test]
    #[DataProvider('invalidBatchSizes')]
    public function aBatchSizeBelowOneIsRefused(int $batchSize): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The batch size must be at least 1, ' . $batchSize . ' given.');

        $this->exporter(batchSize: $batchSize);
    }
}
