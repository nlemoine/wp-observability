<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Export\Otlp;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Exception\TransportException;
use n5s\WpObservability\Export\Otlp\SpanConverter;
use n5s\WpObservability\Export\Otlp\SpanExporter;
use n5s\WpObservability\Export\Otlp\TransportInterface;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingTransport;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\InstrumentationScope;
use n5s\WpObservability\Trace\ResourceInfo;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use Opentelemetry\Proto\Collector\Trace\V1\ExportTraceServiceRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SpanExporterTest extends TestCase
{
    private const string FAILURE = 'OTLP export to https://collector.test/v1/traces returned HTTP 400.';

    private RecordingTransport $transport;

    private TestLogger $logger;

    protected function setUp(): void
    {
        $this->transport = new RecordingTransport();
        $this->logger = new TestLogger();
    }

    /** @param ?\Closure(): ResourceInfo $resource */
    private function exporter(bool $sampled = true, ?TransportInterface $transport = null, ?\Closure $resource = null, int $batchSize = 512, ?Rescue $rescue = null): SpanExporter
    {
        return new SpanExporter(
            $transport ?? $this->transport,
            new SpanConverter(),
            $resource ?? static fn (): ResourceInfo => ResourceInfo::defaultResource('s', '1'),
            new InstrumentationScope(ResourceInfo::PACKAGE, '1'),
            $sampled,
            $batchSize,
            $rescue ?? new Rescue($this->logger),
        );
    }

    private function span(string $name): SpanData
    {
        return SpanData::fromTimestamps(TraceId::generate(), SpanId::generate(), null, $name, SpanKind::Internal, 1, 2, Attributes::create());
    }

    private function add(SpanExporter $exporter, int $count, int $from = 0): void
    {
        for ($index = $from; $index < $from + $count; ++$index) {
            $exporter->onEnd($this->span((string) $index));
        }
    }

    /** @return list<list<string>> the names of each request's spans, request by request */
    private function sentNames(): array
    {
        return \array_map(static function (array $sent): array {
            $decoded = \json_decode($sent[0], true, 512, \JSON_THROW_ON_ERROR);

            return \array_column($decoded['resourceSpans'][0]['scopeSpans'][0]['spans'], 'name');
        }, $this->transport->sent);
    }

    /** @return list<string> the names from $from to $to - 1 */
    private function names(int $from, int $to): array
    {
        return \array_map(\strval(...), \range($from, $to - 1));
    }

    /** @return list<array{string, string, array<mixed>}> each log line: level, message, context */
    private function lines(): array
    {
        return \array_map(static fn (array $record): array => [(string) $record['level'], (string) $record['message'], $record['context']], $this->logger->records);
    }

    #[Test]
    public function flushSendsEveryBufferedSpanInOneRequestThenClears(): void
    {
        $exporter = $this->exporter();
        $exporter->onEnd($this->span('a'));
        $exporter->onEnd($this->span('b'));

        $exporter->forceFlush();
        $exporter->forceFlush();

        $this->assertCount(1, $this->transport->sent);
        $this->assertSame('application/json', $this->transport->sent[0][1]);
        $decoded = \json_decode($this->transport->sent[0][0], true, 512, \JSON_THROW_ON_ERROR);
        $this->assertCount(2, $decoded['resourceSpans'][0]['scopeSpans'][0]['spans']);
    }

    #[Test]
    public function flushSendsFiveHundredThirteenSpansInTwoRequestsThenClears(): void
    {
        $exporter = $this->exporter();
        $this->add($exporter, 513);

        $exporter->forceFlush();
        $exporter->forceFlush();

        $this->assertSame([$this->names(0, 512), ['512']], $this->sentNames());
        $this->assertSame(['application/json', 'application/json'], \array_column($this->transport->sent, 1));
    }

    /** @return iterable<string, array{int, int, list<int>}> the spans, the batch size, the spans of each request */
    public static function batches(): iterable
    {
        yield '512 spans: one request' => [512, 512, [512]];
        yield '513 spans: two' => [513, 512, [512, 1]];
        yield '1,025 spans: three' => [1025, 512, [512, 512, 1]];
        yield 'a batch size of 1' => [3, 1, [1, 1, 1]];
        yield 'a multiple of the batch size' => [4, 2, [2, 2]];
        yield 'the largest batch size' => [5, \PHP_INT_MAX, [5]];
        yield 'one span' => [1, 512, [1]];
    }

    /** @param list<int> $expected */
    #[Test]
    #[DataProvider('batches')]
    public function theSpansLeaveInBatchesOfTheBatchSizeInOrder(int $count, int $batchSize, array $expected): void
    {
        $exporter = $this->exporter(batchSize: $batchSize);
        $this->add($exporter, $count);

        $exporter->forceFlush();

        $names = $this->sentNames();
        $this->assertSame($expected, \array_map(\count(...), $names));
        $this->assertSame($this->names(0, $count), \array_merge(...$names), 'every span once, in order');
        $this->assertSame([], $this->lines());
    }

    #[Test]
    public function eachRequestIsACompleteBodyWithTheResourceAndTheScope(): void
    {
        $exporter = $this->exporter(resource: static fn (): ResourceInfo => ResourceInfo::defaultResource('shop', '2'));
        $this->add($exporter, 1025);

        $exporter->forceFlush();

        $this->assertCount(3, $this->transport->sent);
        foreach ($this->transport->sent as [$payload]) {
            $request = new ExportTraceServiceRequest();
            $request->mergeFromJsonString($payload);
            $resourceSpans = $request->getResourceSpans()[0];
            $attributes = [];
            foreach ($resourceSpans->getResource()?->getAttributes() ?? [] as $attribute) {
                $attributes[$attribute->getKey()] = $attribute->getValue()?->getStringValue();
            }
            $this->assertSame('shop', $attributes['service.name'] ?? null);
            $this->assertSame(ResourceInfo::PACKAGE, $resourceSpans->getScopeSpans()[0]->getScope()?->getName());
        }
    }

    /** A batch is cut at the count, whatever the scopes: each request groups its own spans by scope. */
    #[Test]
    public function eachBatchCarriesTheScopeEntriesOfItsOwnSpans(): void
    {
        $exporter = $this->exporter(batchSize: 3);
        $redis = new InstrumentationScope('Redis', '6.3.0');
        foreach ([['a', $redis], ['b', null], ['c', $redis], ['d', $redis], ['e', new InstrumentationScope('acme')]] as [$name, $scope]) {
            $exporter->onEnd(SpanData::fromTimestamps(TraceId::generate(), SpanId::generate(), null, $name, SpanKind::Internal, 1, 2, Attributes::create(), instrumentationScope: $scope));
        }

        $exporter->forceFlush();

        $requests = \array_map(static function (array $sent): array {
            $decoded = \json_decode($sent[0], true, 512, \JSON_THROW_ON_ERROR);

            return \array_map(
                static fn (array $scopeSpans): array => [$scopeSpans['scope'], \array_column($scopeSpans['spans'], 'name')],
                $decoded['resourceSpans'][0]['scopeSpans'],
            );
        }, $this->transport->sent);
        $this->assertSame([
            [
                [['name' => ResourceInfo::PACKAGE, 'version' => '1'], ['b']],
                [['name' => 'Redis', 'version' => '6.3.0'], ['a', 'c']],
            ],
            [
                [['name' => 'Redis', 'version' => '6.3.0'], ['d']],
                [['name' => 'acme'], ['e']],
            ],
        ], $requests);
    }

    #[Test]
    public function theResourceIsReadOncePerFlushAndNotForAnEmptyBuffer(): void
    {
        $calls = 0;
        $exporter = $this->exporter(resource: static function () use (&$calls): ResourceInfo {
            ++$calls;

            return ResourceInfo::defaultResource('s', '1');
        }, batchSize: 1);

        $exporter->forceFlush();
        $this->assertSame(0, $calls, 'nothing read for nothing to send');

        $this->add($exporter, 3);
        $exporter->forceFlush();
        $this->assertSame(1, $calls, 'once for three batches');
    }

    /** A sent batch is let go before the next one is built: only the spans still to send stay in memory. */
    #[Test]
    public function eachBatchIsLetGoBeforeTheNextIsSent(): void
    {
        $exporter = $this->exporter();
        $references = [];
        for ($index = 0; $index < 1025; ++$index) {
            $span = $this->span((string) $index);
            $references[] = \WeakReference::create($span);
            $exporter->onEnd($span);
        }
        unset($span);
        $alive = static fn (): int => \count(\array_filter($references, static fn (\WeakReference $reference): bool => $reference->get() !== null));
        $seen = [];
        for ($request = 0; $request < 3; ++$request) {
            $this->transport->addResponse(static function () use (&$seen, $alive): null {
                $seen[] = $alive();

                return null;
            });
        }

        $exporter->forceFlush();

        $this->assertSame([1025, 513, 1], $seen);
        $this->assertSame(0, $alive());
    }

    #[Test]
    public function nothingIsSentWhenNotSampled(): void
    {
        $exporter = $this->exporter(false);
        $exporter->onEnd($this->span('a'));

        $exporter->forceFlush();
        $exporter->reportDropped();

        $this->assertSame([], $this->transport->sent);
        $this->assertSame([], $this->lines(), 'nothing reported');
    }

    #[Test]
    public function nothingIsSentWhenTheBufferIsEmpty(): void
    {
        $this->exporter()->forceFlush();

        $this->assertSame([], $this->transport->sent);
    }

    #[Test]
    public function theResourceIsReadAtFlushNotAtConstruction(): void
    {
        $environment = null;
        $exporter = $this->exporter(resource: static function () use (&$environment): ResourceInfo {
            return ResourceInfo::defaultResource('s', '1')->merge(Attributes::create(['deployment.environment.name' => $environment ?? 'unset']));
        });
        $exporter->onEnd($this->span('a'));
        $environment = 'staging';

        $exporter->forceFlush();

        $decoded = \json_decode($this->transport->sent[0][0], true, 512, \JSON_THROW_ON_ERROR);
        $resource = \array_column($decoded['resourceSpans'][0]['resource']['attributes'], 'value', 'key');
        $this->assertSame(['stringValue' => 'staging'], $resource['deployment.environment.name']);
    }

    /** Was aFailedFlushPropagatesAndNeverSendsTheSameSpansAgain: the failure is now the exporter's line, not a throw. */
    #[Test]
    public function aFailedFlushIsLoggedNotThrownAndNeverSendsTheSameSpansAgain(): void
    {
        $this->transport->addResponse(new TransportException(self::FAILURE));
        $exporter = $this->exporter();
        $exporter->onEnd($this->span('a'));

        $thrown = null;
        try {
            $exporter->forceFlush();
        } catch (\Throwable $throwable) {
            $thrown = $throwable;
        }
        $exporter->forceFlush();

        $this->assertNull($thrown, 'not thrown');
        $this->assertCount(1, $this->transport->sent);
        $this->assertSame([['error', '[wp-observability] 1 span(s) lost: ' . self::FAILURE, ['count' => 1]]], $this->lines());
    }

    #[Test]
    public function afterAFailureThatIsNotRetryableTheNextBatchIsSent(): void
    {
        $this->transport->addResponse(new TransportException(self::FAILURE));
        $exporter = $this->exporter();
        $this->add($exporter, 1025);

        $exporter->forceFlush();
        $exporter->reportDropped();

        $this->assertSame([$this->names(0, 512), $this->names(512, 1024), ['1024']], $this->sentNames());
        $this->assertSame([['error', '[wp-observability] 512 span(s) lost: ' . self::FAILURE, ['count' => 512]]], $this->lines(), 'the first line said it all');
    }

    #[Test]
    public function afterARetryableFailureTheRestOfTheFlushIsNotAttemptedAndTheNextFlushStartsAgain(): void
    {
        $this->transport->addResponse(new TransportException(self::FAILURE, true));
        $exporter = $this->exporter();
        $this->add($exporter, 1025);

        $exporter->forceFlush();
        $exporter->onEnd($this->span('next'));
        $exporter->forceFlush();
        $exporter->reportDropped();

        $this->assertSame([$this->names(0, 512), ['next']], $this->sentNames(), 'nothing sent twice');
        $this->assertSame(
            [['error', '[wp-observability] 1025 span(s) lost, 513 of them in 2 request(s) not attempted after this one: ' . self::FAILURE, ['count' => 1025]]],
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
        $this->assertSame([['error', '[wp-observability] 1 span(s) lost: ' . self::FAILURE, ['count' => 1]]], $this->lines());
    }

    #[Test]
    public function theCountsAddUpAcrossFlushes(): void
    {
        $this->transport->addResponse(new TransportException('first', true));
        $exporter = $this->exporter(batchSize: 1);
        $this->add($exporter, 3);
        $exporter->forceFlush();
        $exporter->reportDropped();

        $this->transport->addResponse(new TransportException('second'));
        $this->transport->addResponse(null);
        $this->transport->addResponse('{"partialSuccess":{"rejectedSpans":"1","errorMessage":"one"}}');
        $this->add($exporter, 3, 3);
        $exporter->forceFlush();
        $exporter->reportDropped();

        $this->assertSame([
            ['error', '[wp-observability] 3 span(s) lost, 2 of them in 2 request(s) not attempted after this one: first', ['count' => 3]],
            ['error', '[wp-observability] 1 of 1 span(s) rejected by the receiver: "one"', ['count' => 1]],
            ['warning', '[wp-observability] Span export: 2 request(s) failed, 2 not attempted, 4 span(s) lost, 1 rejected by the receiver, 0 receiver message(s) without rejected spans.', ['count' => 5]],
        ], $this->lines());
    }

    /** What a receiver partly rejected is said with the batch's own count, and never sent again by a later flush. */
    #[Test]
    public function aPartialSuccessIsNeverSentAgain(): void
    {
        $this->transport->addResponse('{"partialSuccess":{"rejectedSpans":"3","errorMessage":"bad span"}}');
        $exporter = $this->exporter();
        $this->add($exporter, 5);

        $exporter->forceFlush();
        $exporter->onEnd($this->span('next'));
        $exporter->forceFlush();

        $this->assertSame([$this->names(0, 5), ['next']], $this->sentNames(), 'the first batch once, then the new span');
        $this->assertSame([['error', '[wp-observability] 3 of 5 span(s) rejected by the receiver: "bad span"', ['count' => 3]]], $this->lines());
    }

    #[Test]
    public function aClosureFailingAtFlushIsThrownTheBufferTaken(): void
    {
        $exporter = $this->exporter(resource: static fn (): never => throw new \RuntimeException('resource gone'));
        $exporter->onEnd($this->span('a'));

        try {
            $exporter->forceFlush();
            $this->fail('thrown to the caller');
        } catch (\RuntimeException $exception) {
            $this->assertSame('resource gone', $exception->getMessage());
        }
        $exporter->forceFlush();

        $this->assertSame([], $this->transport->sent);
        $this->assertSame([], $this->lines(), 'nothing said before the end: Rescue reports the failure');
        $exporter->reportDropped();
        $this->assertSame([['warning', '[wp-observability] Span export: 0 request(s) failed, 0 not attempted, 1 span(s) lost, 0 rejected by the receiver, 0 receiver message(s) without rejected spans.', ['count' => 1]]], $this->lines(), 'the count says what it cost');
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
        $exporter->onEnd($this->span('next'));
        $exporter->forceFlush();
        $this->assertSame([], $this->lines(), 'nothing said at once: Rescue reports the failure');
        $exporter->reportDropped();

        $this->assertSame([['0'], ['1'], ['next']], $this->sentNames(), 'the buffer was taken: the rest of the flush is not sent');
        $this->assertSame([['warning', '[wp-observability] Span export: 0 request(s) failed, 0 not attempted, 2 span(s) lost, 0 rejected by the receiver, 0 receiver message(s) without rejected spans.', ['count' => 2]]], $this->lines(), 'the batch that threw and the one after it');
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
            ['error', '[wp-observability] 1 span(s) lost: ' . self::FAILURE, ['count' => 1]],
            ['warning', '[wp-observability] Span export: 1 request(s) failed, 0 not attempted, 3 span(s) lost, 0 rejected by the receiver, 0 receiver message(s) without rejected spans.', ['count' => 3]],
        ], $this->lines());
    }

    #[Test]
    public function aSpanReceivedWhileABatchIsSentWaitsForTheNextFlush(): void
    {
        $exporter = $this->exporter(batchSize: 1);
        $this->transport->addResponse(function () use ($exporter): null {
            $exporter->onEnd($this->span('during'));

            return null;
        });
        $this->add($exporter, 2);

        $exporter->forceFlush();
        $this->assertSame([['0'], ['1']], $this->sentNames());

        $exporter->forceFlush();
        $this->assertSame([['0'], ['1'], ['during']], $this->sentNames());
    }

    #[Test]
    public function aFlushFromInsideASendSendsOnlyWhatWasQueuedMeanwhile(): void
    {
        $exporter = $this->exporter(batchSize: 2);
        $this->transport->addResponse(function () use ($exporter): null {
            $exporter->onEnd($this->span('during'));
            $exporter->forceFlush();

            return null;
        });
        // The nested flush's request: a failure that ends the nested flush only.
        $this->transport->addResponse(new TransportException(self::FAILURE, true));
        $this->add($exporter, 3);

        $exporter->forceFlush();
        $exporter->reportDropped();

        $this->assertSame([['0', '1'], ['during'], ['2']], $this->sentNames());
        $this->assertSame([['error', '[wp-observability] 1 span(s) lost: ' . self::FAILURE, ['count' => 1]]], $this->lines());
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
