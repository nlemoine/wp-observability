<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Clock\SystemClock;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\AdminCollector;
use n5s\WpObservability\Collector\AjaxCollector;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\CollectorInterface;
use n5s\WpObservability\Collector\Collectors;
use n5s\WpObservability\Collector\CronCollector;
use n5s\WpObservability\Collector\CustomCollector;
use n5s\WpObservability\Collector\ErrorCollector;
use n5s\WpObservability\Collector\ExceptionDataFactory;
use n5s\WpObservability\Collector\LoginCollector;
use n5s\WpObservability\Collector\RestCollector;
use n5s\WpObservability\Collector\WpCliCollector;
use n5s\WpObservability\Collector\XmlRpcCollector;
use n5s\WpObservability\ErrorHandler\ErrorHandler;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Exception\InvalidLogLevelException;
use n5s\WpObservability\Hook\HooksInterface;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Logs\Logger;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\PsrLogger;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Metrics\CustomMeter;
use n5s\WpObservability\Metrics\Data\Metric;
use n5s\WpObservability\Metrics\Data\Sum;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\Observability;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Request\Constants;
use n5s\WpObservability\Request\Request;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\ErrorHandlerState;
use n5s\WpObservability\Tests\Support\RecordingCliHooks;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Tests\Support\RecordingLogRecordProcessor;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Tests\Support\SensitiveAttributes;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\AttributesFactory;
use n5s\WpObservability\Trace\ExceptionData;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use n5s\WpObservability\Trace\Span;
use n5s\WpObservability\Trace\SpanContext;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanEvent;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpanProcessorInterface;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\StatusCode;
use n5s\WpObservability\Trace\StatusData;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use n5s\WpObservability\Transaction\TransactionNamerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/**
 * The object one boot builds, wired here by hand: a TestClock, a tracer whose root starts before T0, the collector of
 * third-party spans. A call made from a test is package infrastructure, so the attribution is read from the call sites
 * of tests/fixtures/observability/call-sites.php. Every test that sets the accessor resets it.
 */
final class ObservabilityTest extends TestCase
{
    private const int T0 = 10_000_000_000;

    private const int MS = 1_000_000;

    private TestClock $clock;

    private RecordingProcessor $processor;

    private Tracer $tracer;

    private TestLogger $logger;

    protected function setUp(): void
    {
        $this->clock = new TestClock(self::T0);
        $this->processor = new RecordingProcessor();
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET', SpanKind::Server, self::T0 - self::MS);
        $this->logger = new TestLogger();
    }

    protected function tearDown(): void
    {
        Observability::set(null);
    }

    private function observability(?SpansLimit $limit = null, bool $rethrow = false, ?ClockInterface $clock = null, bool $hasCollector = true, bool $messages = true): Observability
    {
        $rescue = new Rescue($this->logger, $rethrow);
        $sanitizer = new ExceptionMessageSanitizer($messages);
        $collector = null;
        if ($hasCollector) {
            $collector = new CustomCollector(new Marks(), $clock ?? $this->clock, $limit ?? new SpansLimit(), new BacktraceFactory(), new AttributesFactory($sanitizer));
            $collector->register($this->tracer);
        }
        $exceptions = new ExceptionDataFactory(new BacktraceFactory(), $sanitizer);

        return new Observability($rescue, $clock ?? $this->clock, new Collectors($rescue), new RecordingHooks(), $this->tracer, $collector, $exceptions);
    }

    /** No tracer: observability disabled, or a failed boot. */
    private function inert(bool $rethrow = false): Observability
    {
        $rescue = new Rescue($this->logger, $rethrow);

        return new Observability($rescue, $this->clock, new Collectors(), new RecordingHooks());
    }

    /** A clock whose reads from the $failing-th on throw. */
    private function failingClock(int $failing): ClockInterface
    {
        return new class ($failing) implements ClockInterface {
            private int $reads = 0;

            public function __construct(private readonly int $failing)
            {
            }

            public function now(): int
            {
                if (++$this->reads >= $this->failing) {
                    throw new \RuntimeException('clock failure');
                }

                return 10_000_000_000 + $this->reads * 1_000_000;
            }
        };
    }

    /** @return object the call sites of the fixture, a file outside the package */
    private function callSites(): object
    {
        $sites = include __DIR__ . '/../fixtures/observability/call-sites.php';
        $this->assertIsObject($sites);

        return $sites;
    }

    private function span(string $name): SpanData
    {
        $this->tracer->end();
        $span = $this->processor->get($name);
        $this->assertInstanceOf(SpanData::class, $span, $name);

        return $span;
    }

    /** @return list<string> the names of the spans delivered once the tracer has ended, the root's last */
    private function names(): array
    {
        $this->tracer->end();

        return \array_map(static fn (SpanData $span): string => $span->name, $this->processor->spans);
    }

    /**
     * The attributes of the span of that name but code.*, which names PHPUnit for a call made from a test.
     *
     * @return array<string, mixed>
     */
    private function attributes(string $name): array
    {
        return \array_filter($this->span($name)->attributes->toArray(), static fn (string $key): bool => !\str_starts_with($key, 'code.'), \ARRAY_FILTER_USE_KEY);
    }

    /** @return list<string> the messages logged */
    private function logged(): array
    {
        return \array_map(static fn (array $record): string => (string) $record['message'], $this->logger->records);
    }

    #[Test]
    public function traceRunsTheCallbackOnceAndRecordsACustomSpanAroundIt(): void
    {
        $observability = $this->observability();
        $calls = 0;

        $result = $observability->trace('checkout', function () use (&$calls): string {
            ++$calls;
            $this->clock->advance(3 * self::MS);

            return 'paid';
        }, ['order.id' => 7, 'order.coupon' => null], SpanKind::Client);

        $this->assertSame('paid', $result);
        $this->assertSame(1, $calls);
        $span = $this->span('checkout');
        $this->assertSame([self::T0, self::T0 + 3 * self::MS], [$span->startEpochNanos, $span->endEpochNanos]);
        $this->assertSame(SpanKind::Client, $span->kind);
        $this->assertSame(7, $span->attributes->get('order.id'));
        $this->assertFalse($span->attributes->has('order.coupon'));
        $this->assertSame(StatusCode::Unset, $span->status->code);
        $this->assertSame([], $span->events);
        $this->assertSame([], $this->logger->records);
    }

    #[Test]
    public function traceDefaultsToAnInternalSpanWithoutAttributes(): void
    {
        $this->observability()->trace('checkout', static fn (): null => null);

        $span = $this->span('checkout');
        $this->assertSame(SpanKind::Internal, $span->kind);
        $this->assertFalse($span->attributes->has('order.id'));
    }

    #[Test]
    public function aSpanIsAttributedToTheCodeThatCalledTrace(): void
    {
        $sites = $this->callSites();
        $file = \realpath(__DIR__ . '/../fixtures/observability/call-sites.php');

        $sites->checkout($this->observability(), static fn (): null => null);

        $attributes = $this->span('checkout')->attributes->toArray();
        $this->assertSame(['code.function.name' => 'class@anonymous->checkout', 'code.file.path' => $file, 'code.line.number' => 11], $attributes);
    }

    #[Test]
    public function aThrowingCallbackGivesAnErrorStatusErrorTypeAndTheExceptionEvent(): void
    {
        $observability = $this->observability();
        $exception = new \LogicException('the card was declined: 4242');

        $thrown = null;
        try {
            $observability->trace('checkout', function () use ($exception): never {
                $this->clock->advance(2 * self::MS);

                throw $exception;
            }, ['order.id' => 7, 'error.type' => 'card_declined']);
        } catch (\LogicException $caught) {
            $thrown = $caught;
        }

        $this->assertSame($exception, $thrown, 'the callback\'s exception, untouched');
        $span = $this->span('checkout');
        $this->assertSame(StatusCode::Error, $span->status->code);
        $this->assertSame('', $span->status->description, 'no description: the message may carry values');
        $this->assertSame(['error.type' => 'card_declined', 'order.id' => 7], $this->attributes('checkout'), 'error.type first, the caller\'s winning');
        // The type and the message, no frame: the exception may be caught further up.
        $this->assertEquals([new SpanEvent('exception', self::T0 + 2 * self::MS, Attributes::create(), new ExceptionData('LogicException', 'the card was declined: 4242'))], $span->events);
        $this->assertSame([], $this->logger->records);
    }

    #[Test]
    public function theMessageOfTheExceptionEventGoesThroughTheMessageRuleOrNotAtAll(): void
    {
        $throw = static function (): never {
            throw new \RuntimeException('Refused by https://user:hunter2@api.example.com/v1/charge?token=hunter2', 0, new \LogicException('inner'));
        };
        try {
            $this->observability()->trace('checkout', $throw);
        } catch (\RuntimeException) {
            // Passed through.
        }
        try {
            $this->observability(messages: false)->trace('refund', $throw);
        } catch (\RuntimeException) {
            // Passed through.
        }

        $checkout = $this->span('checkout')->events[0]->exception;
        $refund = $this->span('refund')->events[0]->exception;
        $this->assertSame(['RuntimeException', 'Refused by https://api.example.com/v1/charge', [], 'inner'], [$checkout?->type, $checkout?->message, $checkout?->frames, $checkout?->previous?->message]);
        $this->assertSame(['RuntimeException', ''], [$refund?->type, $refund?->message], 'messages off: the type alone, as before');
        $this->assertSame(['error.type' => 'RuntimeException'], $this->attributes('refund'));
        $this->assertStringNotContainsString(SensitiveAttributes::SECRET, \serialize($this->processor->spans));
    }

    #[Test]
    public function errorTypeIsTheClassOfTheException(): void
    {
        $observability = $this->observability();

        try {
            $observability->trace('checkout', static function (): never {
                throw new class ('boom') extends \RuntimeException {
                };
            });
        } catch (\RuntimeException) {
            // Passed through.
        }
        try {
            $observability->trace('refund', static function (): never {
                throw new InvalidArgumentException('boom');
            });
        } catch (InvalidArgumentException) {
            // Passed through.
        }

        $this->assertSame(['error.type' => 'RuntimeException@anonymous'], $this->attributes('checkout'));
        $this->assertSame(['error.type' => InvalidArgumentException::class], $this->attributes('refund'));
        $this->assertSame('RuntimeException@anonymous', $this->span('checkout')->events[0]->exception?->type);
    }

    #[Test]
    public function aFailureShorterThanTheMinimumIsKept(): void
    {
        $observability = $this->observability(new SpansLimit(10, ['custom' => 5 * self::MS]));

        $this->assertSame(7, $observability->trace('refused', static fn (): int => 7));
        $exception = new \RuntimeException('boom');
        $thrown = null;
        try {
            $observability->trace('failed', static function () use ($exception): never {
                throw $exception;
            });
        } catch (\RuntimeException $caught) {
            $thrown = $caught;
        }

        $this->assertSame($exception, $thrown);
        $this->assertSame(['failed', 'GET'], $this->names());
    }

    /** @return iterable<string, array{\Closure(self): Observability}> an object that records nothing */
    public static function silentObjects(): iterable
    {
        yield 'no tracer' => [static fn (self $test): Observability => $test->inert()];
        yield 'no collector, a trace nobody receives' => [static fn (self $test): Observability => $test->observability(hasCollector: false)];
        yield 'the limit refuses' => [static fn (self $test): Observability => $test->observability(new SpansLimit(0))];
    }

    /** @param \Closure(self): Observability $create */
    #[Test]
    #[DataProvider('silentObjects')]
    public function theCallbackRunsOnceAndPassesThroughWhenNothingIsRecorded(\Closure $create): void
    {
        $observability = $create($this);
        $calls = 0;
        $exception = new \RuntimeException('boom');

        $result = $observability->trace('checkout', static function () use (&$calls): int {
            return ++$calls;
        });
        $thrown = null;
        try {
            $observability->trace('checkout', static function () use ($exception): never {
                throw $exception;
            });
        } catch (\RuntimeException $caught) {
            $thrown = $caught;
        }

        $this->assertSame(1, $result);
        $this->assertSame(1, $calls);
        $this->assertSame($exception, $thrown);
        $this->assertSame(['GET'], $this->names());
        $this->assertSame([], $this->logger->records);
    }

    /** @return iterable<string, array{int}> the clock read that fails: the start's, the end's */
    public static function failingReads(): iterable
    {
        yield 'the start' => [1];
        yield 'the record' => [2];
    }

    #[Test]
    #[DataProvider('failingReads')]
    public function aFailureOfThePackageIsLoggedAndTheCallbackRunsOnceWhateverItReturns(int $failing): void
    {
        $observability = $this->observability(clock: $this->failingClock($failing));
        $calls = 0;
        $exception = new \RuntimeException('boom');

        $result = $observability->trace('checkout', static function () use (&$calls): int {
            return ++$calls;
        });

        $this->assertSame(1, $result);
        $this->assertSame(1, $calls);
        $this->assertCount(1, $this->logger->records);
        $this->assertStringContainsString('clock failure', $this->logged()[0]);
        $thrown = null;
        try {
            $this->observability(clock: $this->failingClock($failing))->trace('checkout', static function () use ($exception): never {
                throw $exception;
            });
        } catch (\RuntimeException $caught) {
            $thrown = $caught;
        }
        $this->assertSame($exception, $thrown, 'the callback\'s exception, not the package\'s');
        $this->assertSame(['GET'], $this->names());
    }

    #[Test]
    #[DataProvider('failingReads')]
    public function underRethrowAFailureOfThePackageIsThrownAfterTheCallbackRan(int $failing): void
    {
        $calls = 0;
        $thrown = null;
        try {
            $this->observability(rethrow: true, clock: $this->failingClock($failing))->trace('checkout', static function () use (&$calls): int {
                return ++$calls;
            });
        } catch (\RuntimeException $caught) {
            $thrown = $caught;
        }

        $this->assertSame(1, $calls, 'the callback ran, once');
        $this->assertSame('clock failure', $thrown?->getMessage());

        $thrown = null;
        try {
            $this->observability(rethrow: true, clock: $this->failingClock($failing))->trace('checkout', static function (): never {
                throw new \LogicException('callback failure');
            });
        } catch (\Throwable $caught) {
            $thrown = $caught;
        }
        $this->assertSame('clock failure', $thrown?->getMessage(), 'in place of the callback\'s exception');
    }

    #[Test]
    public function nestedCallsNestByTheirWindows(): void
    {
        $observability = $this->observability();

        $observability->trace('outer', function () use ($observability): void {
            $this->clock->advance(self::MS);
            $observability->trace('inner', function (): void {
                $this->clock->advance(self::MS);
            });
            $this->clock->advance(self::MS);
        });

        $outer = $this->span('outer');
        $inner = $this->span('inner');
        $this->assertSame(['inner', 'outer', 'GET'], $this->names());
        $this->assertTrue($inner->parentSpanId?->equals($outer->spanId) ?? false);
        $this->assertSame([self::T0 + self::MS, self::T0 + 2 * self::MS], [$inner->startEpochNanos, $inner->endEpochNanos]);
        $this->assertSame([self::T0, self::T0 + 3 * self::MS], [$outer->startEpochNanos, $outer->endEpochNanos]);
    }

    #[Test]
    public function recordSpanRecordsACustomSpanWithTheStatusAsGiven(): void
    {
        $observability = $this->observability();

        $observability->recordSpan('import', self::T0 + self::MS, self::T0 + 4 * self::MS, ['import.rows' => 12], SpanKind::Consumer, StatusData::error('3 rows rejected'));
        $observability->recordSpan('sync', self::T0 + 5 * self::MS, self::T0 + 6 * self::MS);

        $span = $this->span('import');
        $this->assertSame([self::T0 + self::MS, self::T0 + 4 * self::MS], [$span->startEpochNanos, $span->endEpochNanos]);
        $this->assertSame(SpanKind::Consumer, $span->kind);
        $this->assertSame(12, $span->attributes->get('import.rows'));
        $this->assertSame([StatusCode::Error, '3 rows rejected'], [$span->status->code, $span->status->description]);
        $sync = $this->span('sync');
        $this->assertSame(SpanKind::Internal, $sync->kind);
        $this->assertSame(StatusCode::Unset, $sync->status->code);
    }

    #[Test]
    public function aLongValueIsCutOnTheRecordedSpan(): void
    {
        $observability = $this->observability();
        $long = ['body' => \str_repeat('b', 5000), 'names' => \array_fill(0, 200, \str_repeat('n', 2001))];
        $cut = ['body' => \str_repeat('b', 2000), 'names' => \array_fill(0, 128, \str_repeat('n', 2000))];

        $observability->trace('checkout', static fn (): null => null, $long);
        $observability->recordSpan('import', self::T0 + self::MS, self::T0 + 2 * self::MS, $long);

        $this->assertSame($cut, $this->attributes('checkout'));
        $this->assertSame($cut, $this->attributes('import'));
    }

    /** A span whose size passes the trace's size limit is not recorded, and counted under custom. */
    #[Test]
    public function aSpanPastTheSizeLimitIsCountedUnderCustom(): void
    {
        $limit = new SpansLimit(SpansLimit::DEFAULT_LIMIT, [], 100_000);
        $observability = $this->observability($limit);

        $observability->trace('heavy', static fn (): null => null, ['names' => \array_fill(0, 128, \str_repeat('n', 2000))]);
        $observability->recordSpan('light', self::T0 + self::MS, self::T0 + 2 * self::MS);

        $this->assertSame(['light', 'GET'], $this->names());
        $this->assertSame(['custom' => 1], $limit->getDroppedCounts());
    }

    #[Test]
    public function whatThirdPartyCodeMayNotExportIsDroppedOrRedacted(): void
    {
        $observability = $this->observability();

        $observability->trace('checkout', static fn (): null => null, SensitiveAttributes::GIVEN);
        $observability->recordSpan('import', self::T0 + self::MS, self::T0 + 2 * self::MS, SensitiveAttributes::GIVEN);

        $this->assertSame(SensitiveAttributes::EXPORTED, $this->attributes('checkout'));
        $this->assertSame(SensitiveAttributes::EXPORTED, $this->attributes('import'));
        $this->assertStringNotContainsString(SensitiveAttributes::SECRET, \serialize($this->processor->spans));
    }

    #[Test]
    public function aLogRecordProcessorAddedThroughItReceivesTheRecordsOfTheBootsLoggerAndIsListed(): void
    {
        $logger = new Logger();
        $first = new RecordingLogRecordProcessor();
        $second = new RecordingLogRecordProcessor();
        $rescue = new Rescue($this->logger);
        $observability = new Observability($rescue, $this->clock, new Collectors(), new RecordingHooks(), $this->tracer, logger: $logger);
        $record = new LogRecord(self::T0, Severity::Warn, 'Warning', 'Warning: boom', Attributes::create());

        $observability->addLogRecordProcessor($first);
        $observability->addLogRecordProcessor($second);
        $logger->emit($record);

        $this->assertSame([$first, $second], $observability->getLogRecordProcessors());
        $this->assertSame([$first, $second], $logger->getLogRecordProcessors());
        $this->assertSame([[$record], [$record]], [$first->records, $second->records]);
    }

    #[Test]
    public function withoutALoggerALogRecordProcessorIsNeitherKeptNorListed(): void
    {
        $observability = $this->inert();

        $observability->addLogRecordProcessor(new RecordingLogRecordProcessor());

        $this->assertSame([], $observability->getLogRecordProcessors());
        $this->assertSame([], Observability::get()->getLogRecordProcessors(), 'nor before any boot');
        $this->assertSame([], $this->logger->records);
    }

    #[Test]
    public function aRecordLoggedThroughGetLoggerReachesAProcessorAddedThroughIt(): void
    {
        $logger = new Logger();
        $rescue = new Rescue($this->logger);
        $psrLogger = new PsrLogger($rescue, $this->clock, (new AttributesFactory())->createFromContext(...), static fn (\Throwable $throwable): ExceptionData => new ExceptionData($throwable::class), $logger, $this->tracer);
        $observability = new Observability($rescue, $this->clock, new Collectors(), new RecordingHooks(), $this->tracer, logger: $logger, psrLogger: $psrLogger);
        $processor = new RecordingLogRecordProcessor();
        $observability->addLogRecordProcessor($processor);

        $observability->getLogger()->warning('Stock low', ['sku' => 'A1']);

        $this->assertSame($psrLogger, $observability->getLogger());
        $this->assertSame($observability->getLogger(), $observability->getLogger(), 'the same object at each call');
        $this->assertCount(1, $processor->records);
        $this->assertSame(['Stock low', ['sku' => 'A1']], [$processor->records[0]->body, $processor->records[0]->attributes->toArray()]);
    }

    #[Test]
    public function withNothingSetTheLoggerIsInertAndStillChecksTheLevel(): void
    {
        $observability = Observability::get();
        $logger = $observability->getLogger();
        $this->assertSame($logger, $observability->getLogger());
        $this->assertFalse($logger->isEnabled());
        $this->assertFalse($this->inert()->getLogger()->isEnabled());

        $logger->error('nothing', ['exception' => new \RuntimeException()]);
        $logger->emit(Severity::Fatal, 'FATAL', 'nothing', ['exception' => new \RuntimeException()], new \RuntimeException());
        $this->inert()->getLogger()->emergency('nothing');

        $this->assertSame([], $this->logger->records);
        $this->expectException(InvalidLogLevelException::class);
        $logger->log('verbose', 'nothing');
    }

    #[Test]
    public function getMeterGivesTheBootsMeterAtEachCall(): void
    {
        $meter = new Meter(new TestClock(1));
        $rescue = new Rescue($this->logger);
        $custom = new CustomMeter($meter, new AttributesFactory(), $rescue);
        $observability = new Observability($rescue, $this->clock, new Collectors(), new RecordingHooks(), $this->tracer, meter: $custom);

        $observability->getMeter()->createCounter('orders.placed')->add(2, ['payment.method' => 'card']);

        $this->assertSame($custom, $observability->getMeter());
        $this->assertSame($observability->getMeter(), $observability->getMeter(), 'the same object at each call');
        $metrics = $meter->collect();
        $this->assertSame(['orders.placed'], \array_map(static fn (Metric $metric): string => $metric->name, $metrics));
        $this->assertInstanceOf(Sum::class, $metrics[0]->data);
        $this->assertSame(2, $metrics[0]->data->dataPoints[0]->value);
    }

    /** @return iterable<string, array{\Closure(self): Observability}> */
    public static function withoutAMeter(): iterable
    {
        yield 'before a boot' => [static fn (self $test): Observability => Observability::get()];
        yield 'a disabled site or a failed boot' => [static fn (self $test): Observability => $test->inert(true)];
        yield 'metrics not exported' => [static fn (self $test): Observability => $test->observability(rethrow: true)];
    }

    /** @param \Closure(self): Observability $observability */
    #[Test]
    #[DataProvider('withoutAMeter')]
    public function withoutAMeterGetMeterIsInertAndTheSameObjectAtEachCall(\Closure $observability): void
    {
        Observability::set(null);
        $observability = $observability($this);
        $meter = $observability->getMeter();

        $meter->createCounter('0 not a name')->add(-1);
        $meter->createHistogram('h', "\u{b5}s", null, [2, 1])->record(\NAN);
        $meter->createCounter('c')->add(1, ['k' => new \stdClass()]);

        $this->assertSame($meter, $observability->getMeter());
        $this->assertSame([], $this->logger->records, 'nothing checked, logged or thrown, withRethrow() included');
    }

    #[Test]
    public function aHandBuiltObservabilityWithALoggerButNoPsrLoggerHasAnInertOne(): void
    {
        $logger = new Logger();
        $processor = new RecordingLogRecordProcessor();
        $logger->addLogRecordProcessor($processor);
        $observability = new Observability(new Rescue($this->logger), $this->clock, new Collectors(), new RecordingHooks(), $this->tracer, logger: $logger);

        $observability->getLogger()->error('nothing', ['exception' => new \RuntimeException()]);

        $this->assertSame([], $processor->records);
    }

    #[Test]
    public function withoutATracerThereIsNoSpanContext(): void
    {
        // Under the Mantle bootstrap the suite's own boot set the accessor: "before any boot" starts from none.
        Observability::set(null);

        $this->assertNull($this->inert()->getSpanContext());
        $this->assertNull(Observability::get()->getSpanContext());
    }

    #[Test]
    public function theSpanContextFollowsTheInnermostOpenSpan(): void
    {
        $observability = $this->observability();
        $root = $this->tracer->getRootSpan();

        $this->assertTrue($observability->getSpanContext()?->spanId->equals($root->getSpanId()) ?? false, 'only the root open');
        $work = $this->tracer->startSpan('wp.rest.dispatch');
        $inside = $observability->getSpanContext();
        $work->end();
        $after = $observability->getSpanContext();
        $this->tracer->end();
        $ended = $observability->getSpanContext();

        $this->assertTrue($inside?->spanId->equals($work->getSpanId()) ?? false);
        $this->assertTrue($after?->spanId->equals($root->getSpanId()) ?? false);
        $this->assertTrue($ended?->spanId->equals($root->getSpanId()) ?? false, 'after the tracer ended');
        $this->assertTrue($ended->traceId->equals($this->tracer->getTraceId()));
        $this->assertTrue($ended->sampled);
    }

    #[Test]
    public function theSpanContextCarriesAnUnsampledFlagAndRoundTripsThroughTraceparent(): void
    {
        $this->tracer = new Tracer($this->clock, TraceId::generate(), false);
        $root = $this->tracer->startSpan('GET');

        $context = $this->observability(hasCollector: false)->getSpanContext();

        $this->assertInstanceOf(SpanContext::class, $context);
        $this->assertFalse($context->sampled);
        $this->assertSame(\sprintf('00-%s-%s-00', $this->tracer->getTraceId()->toString(), $root->getSpanId()->toString()), $context->toTraceparent());
        $this->assertEquals($context, SpanContext::fromTraceparent($context->toTraceparent()));
    }

    #[Test]
    public function aTracerWithoutASpanGivesNoSpanContextAndTheFailureIsContained(): void
    {
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);

        $this->assertNull($this->observability(hasCollector: false)->getSpanContext());
        $this->assertCount(1, $this->logger->records);
    }

    #[Test]
    public function withMessagesOffNoExceptionMessageStackTraceOrArgumentIsRecorded(): void
    {
        $observability = $this->observability(messages: false);

        $observability->trace('checkout', static fn (): null => null, SensitiveAttributes::GIVEN);
        try {
            $observability->trace('refund', static function (): never {
                throw new \RuntimeException('Login failed for john.doe@example.com');
            }, SensitiveAttributes::GIVEN);
        } catch (\RuntimeException) {
            // Passed through.
        }

        $exported = \array_diff_key(SensitiveAttributes::EXPORTED, ['exception.message' => true]);
        $this->assertSame($exported, $this->attributes('checkout'));
        $this->assertSame(['error.type' => 'RuntimeException', ...$exported], $this->attributes('refund'));
        $serialized = \serialize($this->processor->spans);
        foreach ([SensitiveAttributes::SECRET, 'Login failed', '#0 '] as $text) {
            $this->assertStringNotContainsString($text, $serialized);
        }
    }

    #[Test]
    public function recordSpanRecordsNothingThatStartsBeforeTheRoot(): void
    {
        $observability = $this->observability();
        $this->tracer->recordSpan('SELECT wp_posts', self::T0 + self::MS, self::T0 + 2 * self::MS, SpanKind::Client);

        // hrtime() in place of the clock: the span would start decades before the trace and adopt the query.
        $observability->recordSpan('import', 1_000_000, self::T0 + 3 * self::MS);

        $this->assertSame(['SELECT wp_posts', 'GET'], $this->names());
        $this->assertSame([], $this->logger->records);
    }

    #[Test]
    public function recordSpanIsAttributedToItsCaller(): void
    {
        $file = \realpath(__DIR__ . '/../fixtures/observability/call-sites.php');

        $this->callSites()->refund($this->observability(), self::T0 + self::MS, self::T0 + 2 * self::MS);

        $this->assertSame(['code.function.name' => 'class@anonymous->refund', 'code.file.path' => $file, 'code.line.number' => 16], $this->span('refund')->attributes->toArray());
    }

    #[Test]
    public function recordSpanRecordsNothingWithoutACollector(): void
    {
        $this->inert()->recordSpan('import', self::T0, self::T0 + self::MS);
        $this->observability(hasCollector: false)->recordSpan('import', self::T0, self::T0 + self::MS);

        $this->assertSame(['GET'], $this->names());
        $this->assertSame([], $this->logger->records);
    }

    #[Test]
    public function aFailingRecordIsContained(): void
    {
        $observability = $this->observability();
        // The span adopts one waiting under the root, which a processor refuses.
        $this->tracer->addSpanProcessor(new class () implements SpanProcessorInterface {
            public function onEnd(SpanData $span): void
            {
                throw new \RuntimeException('processor failure');
            }

            public function forceFlush(): void
            {
            }
        });
        $this->tracer->recordSpan('SELECT wp_posts', self::T0 + 2 * self::MS, self::T0 + 3 * self::MS);

        $observability->recordSpan('import', self::T0 + self::MS, self::T0 + 4 * self::MS);

        $this->assertCount(1, $this->logger->records);
        $this->assertStringContainsString('processor failure', $this->logged()[0]);
    }

    #[Test]
    public function underRethrowAFailingRecordIsLoggedThenThrown(): void
    {
        $observability = $this->observability(rethrow: true);
        $this->tracer->addSpanProcessor(new class () implements SpanProcessorInterface {
            public function onEnd(SpanData $span): void
            {
                throw new \RuntimeException('processor failure');
            }

            public function forceFlush(): void
            {
            }
        });
        $this->tracer->recordSpan('SELECT wp_posts', self::T0 + 2 * self::MS, self::T0 + 3 * self::MS);

        try {
            $observability->recordSpan('import', self::T0 + self::MS, self::T0 + 4 * self::MS);
            $this->fail('the failure was not thrown');
        } catch (\RuntimeException $exception) {
            $this->assertSame('processor failure', $exception->getMessage());
        }
        $this->assertCount(1, $this->logger->records);
    }

    #[Test]
    public function safeCallsBackWithTheTracerInsideRescue(): void
    {
        $observability = $this->observability();

        $result = $observability->safe(static function (Tracer $tracer): string {
            $tracer->getRootSpan()->setAttribute('shop.currency', 'EUR');

            return 'done';
        });
        $failed = $observability->safe(static function (Tracer $tracer): never {
            $tracer->getRootSpan()->setAttribute('', 'an empty key');

            throw new \LogicException('unreachable');
        });

        $this->assertSame('done', $result);
        $this->assertSame('EUR', $this->tracer->getRootSpan()->getAttributes()->get('shop.currency'));
        $this->assertNull($failed);
        $this->assertCount(1, $this->logger->records);
    }

    #[Test]
    public function safeDoesNotCallBackWithoutATracerNorOnceItHasEnded(): void
    {
        $calls = 0;
        $callback = static function () use (&$calls): string {
            ++$calls;

            return 'called';
        };

        $withoutTracer = $this->inert()->safe($callback);
        $this->tracer->end();
        $afterEnd = $this->observability()->safe($callback);

        $this->assertNull($withoutTracer);
        $this->assertNull($afterEnd);
        $this->assertSame(0, $calls);
    }

    #[Test]
    public function safeUnderRethrowThrowsTheFailure(): void
    {
        $this->expectExceptionMessage('callback failure');

        $this->observability(rethrow: true)->safe(static function (): never {
            throw new \LogicException('callback failure');
        });
    }

    #[Test]
    public function setTransactionNameNamesTheRootAtTheCall(): void
    {
        $observability = $this->observability();
        $root = $this->tracer->getRootSpan();

        $observability->setTransactionName('GET /shop/{product}', '/shop/{product}');

        $this->assertSame('GET /shop/{product}', $root->getName());
        $this->assertSame('/shop/{product}', $root->getAttributes()->get('http.route'));
    }

    #[Test]
    public function withoutARouteTheRouteOfTheRootIsLeftAlone(): void
    {
        $observability = $this->observability();
        $root = $this->tracer->getRootSpan();
        $root->setAttribute('http.route', '/wp/v2/posts');

        $observability->setTransactionName('checkout');

        $this->assertSame('checkout', $root->getName());
        $this->assertSame('/wp/v2/posts', $root->getAttributes()->get('http.route'));
    }

    #[Test]
    public function theNameIsAppliedAgainAfterABuiltInNamerAndTheLastCallWins(): void
    {
        $observability = $this->observability();
        $root = $this->tracer->getRootSpan();
        // A built-in namer, as RestCollector names a REST request at the end.
        $namer = new readonly class ($root) implements TransactionNamerInterface {
            public function __construct(private Span $root)
            {
            }

            public function nameTransaction(): void
            {
                $this->root->updateName('POST /wp/v2/orders');
                $this->root->setAttribute('http.route', '/wp/v2/orders');
            }
        };

        $observability->setTransactionName('first', '/first');
        $observability->setTransactionName('checkout', '/checkout');
        $namer->nameTransaction();
        $observability->nameTransaction();

        $this->assertSame('checkout', $root->getName());
        $this->assertSame('/checkout', $root->getAttributes()->get('http.route'));
    }

    #[Test]
    public function nameTransactionDoesNothingUntilANameWasSet(): void
    {
        $observability = $this->observability();
        $root = $this->tracer->getRootSpan();

        $observability->nameTransaction();

        $this->assertSame('GET', $root->getName());
        $this->assertFalse($root->getAttributes()->has('http.route'));
    }

    #[Test]
    public function aRootThatEndedKeepsItsName(): void
    {
        $observability = $this->observability();
        $root = $this->tracer->getRootSpan();
        $root->end();

        $observability->setTransactionName('checkout', '/checkout');
        $observability->nameTransaction();
        $this->tracer->end();
        $observability->nameTransaction();

        $this->assertSame('GET', $root->getName());
        $this->assertSame([], $this->logger->records, 'no misuse to report');
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function emptyNames(): iterable
    {
        yield 'an empty name' => ['', '/empty'];
        yield 'an empty route' => ['empty', ''];
    }

    #[Test]
    #[DataProvider('emptyNames')]
    public function anEmptyNameOrRouteIsRefusedWithoutALogAndTheLastNameKept(string $name, ?string $route): void
    {
        $observability = $this->observability();
        $root = $this->tracer->getRootSpan();

        $observability->setTransactionName('checkout', '/checkout');
        $observability->setTransactionName($name, $route);
        $root->updateName('POST /wp/v2/orders');
        $observability->nameTransaction();

        $this->assertSame('checkout', $root->getName());
        $this->assertSame('/checkout', $root->getAttributes()->get('http.route'));
        $this->assertSame([], $this->logger->records, 'Rescue keeps its one logged failure for a real one');
    }

    #[Test]
    public function aRouteGivenEarlierStaysWhenALaterCallGivesNone(): void
    {
        $observability = $this->observability();
        $root = $this->tracer->getRootSpan();

        $observability->setTransactionName('checkout', '/checkout');
        $observability->setTransactionName('checkout.paid');
        $root->setAttribute('http.route', '/wp/v2/orders');
        $observability->nameTransaction();

        $this->assertSame('checkout.paid', $root->getName());
        $this->assertSame('/checkout', $root->getAttributes()->get('http.route'), 'the model removes no attribute: the earlier route is applied again');
    }

    #[Test]
    public function setTransactionNameWithoutATracerDoesNothing(): void
    {
        $observability = $this->inert();

        $observability->setTransactionName('checkout');
        $observability->nameTransaction();

        $this->assertSame('GET', $this->tracer->getRootSpan()->getName());
        $this->assertSame([], $this->logger->records);
    }

    #[Test]
    public function theGettersReturnWhatTheObjectWasBuiltWith(): void
    {
        $rescue = new Rescue();
        $collectors = new Collectors();
        $hooks = new RecordingHooks();

        $wired = new Observability($rescue, $this->clock, $collectors, $hooks, $this->tracer);
        $inert = new Observability($rescue, $this->clock, $collectors, $hooks);

        $this->assertSame($this->tracer, $wired->getTracer());
        $this->assertSame($this->clock, $wired->getClock());
        $this->assertSame($collectors, $wired->getCollectors());
        $this->assertSame($hooks, $wired->getHooks());
        $this->assertNull($inert->getTracer());
    }

    #[Test]
    public function getWithNothingSetReturnsANewInertObjectEachTime(): void
    {
        Observability::set(null);

        $first = Observability::get();
        $second = Observability::get();

        $this->assertNotSame($first, $second, 'not kept');
        $this->assertNull($first->getTracer());
        $this->assertInstanceOf(SystemClock::class, $first->getClock());
        $this->assertInstanceOf(WpHookKitHooks::class, $first->getHooks());
        $this->assertSame(7, $first->trace('checkout', static fn (): int => 7));
        $this->assertNull($first->safe(static fn (): string => 'called'));
    }

    #[Test]
    public function theRegistryOfTheInertObjectQueuesACollectorThatNeverRuns(): void
    {
        Observability::set(null);
        $registered = false;

        Observability::get()->getCollectors()->add(new class ($registered) implements CollectorInterface {
            public function __construct(private bool &$registered) // phpcs:ignore Syde.Functions.ArgumentTypeDeclaration -- by reference, to see the registration.
            {
            }

            public function register(Tracer $tracer): void
            {
                $this->registered = true;
            }
        });

        $this->assertFalse($registered);
    }

    #[Test]
    public function getReturnsWhatSetWasGivenUntilItIsReset(): void
    {
        $first = $this->inert();
        $second = $this->observability();

        Observability::set($first);
        $this->assertSame($first, Observability::get());
        Observability::set($second);
        $this->assertSame($second, Observability::get());
        Observability::set(null);
        $this->assertNotSame($second, Observability::get());
    }

    #[Test]
    public function aLateCollectorUsesTheSeamAndRecordsThroughTheApi(): void
    {
        $hooks = new RecordingHooks();
        $rescue = new Rescue($this->logger);
        $collector = new CustomCollector(new Marks(), $this->clock, new SpansLimit(), new BacktraceFactory());
        $collector->register($this->tracer);
        $collectors = new Collectors($rescue);
        $collectors->attach($this->tracer);
        $observability = new Observability($rescue, $this->clock, $collectors, $hooks, $this->tracer, $collector);

        $observability->getCollectors()->add(new readonly class ($observability) implements CollectorInterface {
            public function __construct(private Observability $observability)
            {
            }

            public function register(Tracer $tracer): void
            {
                $hooks = $this->observability->getHooks();
                $hooks->addAction('woocommerce_checkout_order_processed', function (): void {
                    $clock = $this->observability->getClock();
                    $this->observability->recordSpan('woocommerce.order', $clock->now() - 1_000_000, $clock->now());
                });
            }
        });
        $observability->getCollectors()->add(new readonly class () implements CollectorInterface {
            public function register(Tracer $tracer): void
            {
                throw new \LogicException('collector failure');
            }
        });
        $hooks->fire('woocommerce_checkout_order_processed');

        $this->assertSame(['woocommerce.order', 'GET'], $this->names());
        $this->assertCount(1, $this->logger->records, 'the throwing collector is logged, not thrown');
        $this->assertStringContainsString('collector failure', $this->logged()[0]);
        $this->assertInstanceOf(HooksInterface::class, $observability->getHooks());
    }

    #[Test]
    public function aSpanRecordedAfterTheTracerEndedIsDroppedSilently(): void
    {
        $observability = $this->observability();
        $this->tracer->end();
        $calls = 0;

        $result = $observability->trace('late', static function () use (&$calls): int {
            return ++$calls;
        });
        $observability->recordSpan('late', self::T0, self::T0 + self::MS);

        $this->assertSame(1, $result);
        $this->assertNull($this->processor->get('late'));
        $this->assertSame([], $this->logger->records);
    }

    #[Test]
    public function theSpanIdsOfTwoCallsDiffer(): void
    {
        $observability = $this->observability();

        $observability->trace('first', static fn (): null => null);
        $observability->trace('second', static fn (): null => null);

        $this->assertFalse($this->span('first')->spanId->equals($this->span('second')->spanId));
        $this->assertInstanceOf(SpanId::class, $this->span('first')->parentSpanId);
    }

    #[Test]
    public function traceReadsTheCallAndTheFunctionItWasMadeInNoFurther(): void
    {
        $observability = $this->observability();
        // A closure of a test, package infrastructure, run by Rescue, package infrastructure too: with two frames the
        // caller is the frame of the closure's call in Rescue, the last one read.
        (new Rescue())->run(static fn (): mixed => $observability->trace('checkout', static fn (): null => null));

        $attributes = $this->span('checkout')->attributes->toArray();
        $file = (string) (new \ReflectionClass(Rescue::class))->getFileName();
        // The line Rescue::wrap() calls the callback on, read from its source so that an edit above it moves nothing.
        $line = \array_search('return $callback(...$args);', \array_map(trim(...), \file($file) ?: []), true);
        $this->assertIsInt($line);
        $this->assertSame($file, $attributes['code.file.path'] ?? null);
        $this->assertSame($line + 1, $attributes['code.line.number'] ?? null, 'the call of the callback in Rescue::wrap(), not of run()');
    }

    /** @return iterable<string, array{RequestContext, \Closure(): TransactionNamerInterface&CollectorInterface, ?string}> each built-in namer that acts without WordPress, the context it names, and the route given with the name */
    public static function builtInNamers(): iterable
    {
        $namers = [
            'REST' => [RequestContext::Rest, static fn (): RestCollector => new RestCollector(new Marks(), new RecordingHooks())],
            'admin' => [RequestContext::Admin, static fn (): AdminCollector => new AdminCollector(Constants::createFromDefined(), Request::createFromGlobals(), new RecordingHooks())],
            'ajax' => [RequestContext::Ajax, static fn (): AjaxCollector => new AjaxCollector()],
            'cron' => [RequestContext::Cron, static fn (): CronCollector => new CronCollector(new Marks(), new RecordingHooks())],
            'login' => [RequestContext::Login, static fn (): LoginCollector => new LoginCollector(new RecordingHooks())],
            'XML-RPC' => [RequestContext::XmlRpc, static fn (): XmlRpcCollector => new XmlRpcCollector()],
            'WP-CLI' => [RequestContext::WpCli, static fn (): WpCliCollector => new WpCliCollector(new Marks(), new RecordingCliHooks(), static fn (): ?string => null, static fn (string $value): bool => true)],
        ];
        foreach ($namers as $name => [$context, $create]) {
            yield $name . ', with a route' => [$context, $create, '/x'];
            yield $name . ', without a route' => [$context, $create, null];
        }
    }

    /** @param \Closure(): (TransactionNamerInterface&CollectorInterface) $create */
    #[Test]
    #[DataProvider('builtInNamers')]
    public function theNameTheSiteSetWinsOverEachBuiltInNamerAtTheEnd(RequestContext $context, \Closure $create, ?string $route): void
    {
        $tracer = new Tracer($this->clock, TraceId::generate(), true);
        // The route the package wrote earlier in the request, as on a front request.
        $root = $tracer->startSpan('POST', SpanKind::Server, self::T0, Attributes::create([RequestContext::ATTRIBUTE => $context->value, 'http.request.method' => 'POST', 'http.route' => '/built-in']));
        $namer = $create();
        $namer->register($tracer);
        $observability = new Observability(new Rescue($this->logger), $this->clock, new Collectors(), new RecordingHooks(), $tracer);

        $observability->setTransactionName('x', $route);
        $root->updateName('POST');
        // handleShutdown(): the built-in namers, then Observability.
        $namer->nameTransaction();
        $this->assertNotSame('POST', $root->getName(), 'the built-in namer acted');
        $builtIn = $root->getAttributes()->get('http.route');
        $observability->nameTransaction();

        $this->assertSame('x', $root->getName());
        $this->assertSame($route ?? $builtIn, $root->getAttributes()->get('http.route'));
        $this->assertNotNull($root->getAttributes()->get('http.route'));
        $this->assertSame([], $this->logger->records);
    }

    #[Test]
    public function aSpanOfTheApiIsCountedUnderTheCustomType(): void
    {
        $limit = new SpansLimit(0);
        $observability = $this->observability($limit);

        $observability->recordSpan('import', self::T0, self::T0 + self::MS);
        $observability->trace('checkout', static fn (): null => null);

        $this->assertSame(['custom' => 2], $limit->getDroppedCounts());
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function aMisuseOfTheSeamBeforeAnyBootIsNotThrownIntoTheSiteCode(): void
    {
        Observability::set(null);

        // An uncaught InvalidArgumentException, a fatal in an mu-plugin, before the seam ran its registrations in Rescue.
        Observability::get()->getHooks()->addFilterSideEffectLast('the_title', static fn (): null => null, 0);
    }

    /**
     * The object with the error collector of a boot, its handlers registered above a bottom handler of the test, and a
     * recording log processor.
     *
     * @return array{Observability, ErrorCollector, RecordingLogRecordProcessor, ErrorHandler}
     */
    private function withErrors(bool $rethrow = false, ?LoggerInterface $errorLogger = null): array
    {
        $rescue = new Rescue($this->logger, $rethrow);
        $logger = new Logger();
        $records = new RecordingLogRecordProcessor();
        $logger->addLogRecordProcessor($records);
        $handler = new ErrorHandler();
        $backtraces = new BacktraceFactory();
        $errors = new ErrorCollector(new RecordingHooks(), $this->clock, new ExceptionDataFactory($backtraces), $backtraces, $logger, $rescue, handler: $handler, errorLogger: $errorLogger);
        $errors->register($this->tracer);

        return [new Observability($rescue, $this->clock, new Collectors($rescue), new RecordingHooks(), $this->tracer, null, new ExceptionDataFactory($backtraces), $logger, $errors), $errors, $records, $handler];
    }

    #[Test]
    public function aRecordedExceptionIsOneRecordAndAnEventWithoutAStatus(): void
    {
        $errorHandlers = ErrorHandlerState::getErrorHandlers();
        $exceptionHandlers = ErrorHandlerState::getExceptionHandlers();
        try {
            [$observability, $errors, $records] = $this->withErrors();
            $default = new \RuntimeException('handled');
            $fatal = new \LogicException('rendered by an owner');

            $observability->recordException($default, ['order.id' => 7, 'db.statement' => 'SELECT 1']);
            $observability->recordException($fatal, [], Severity::Fatal);
            $errors->end();
            $this->tracer->end();
        } finally {
            ErrorHandlerState::restore($errorHandlers, $exceptionHandlers);
        }

        $this->assertSame([SpanEvent::EXCEPTION_EVENT_NAME, SpanEvent::EXCEPTION_EVENT_NAME], \array_map(static fn (LogRecord $record): ?string => $record->eventName, $records->records));
        $this->assertSame([Severity::Error, Severity::Fatal], \array_map(static fn (LogRecord $record): Severity => $record->severity, $records->records));
        $this->assertSame(['RuntimeException: handled', 'LogicException: rendered by an owner'], \array_map(static fn (LogRecord $record): string => $record->body, $records->records));
        $this->assertSame(7, $records->records[0]->attributes->get('order.id'));
        $this->assertFalse($records->records[0]->attributes->has('db.statement'));
        $root = $this->processor->get('GET');
        $this->assertInstanceOf(SpanData::class, $root);
        $this->assertSame(['handled', 'rendered by an owner'], \array_map(static fn (SpanEvent $event): ?string => $event->exception?->message, $root->events));
        $this->assertSame(StatusCode::Unset, $root->status->code);
    }

    #[Test]
    public function theSameThrowableUncaughtLaterMakesNoSecondRecordAndMarksTheRoot(): void
    {
        $errorHandlers = ErrorHandlerState::getErrorHandlers();
        $exceptionHandlers = ErrorHandlerState::getExceptionHandlers();
        try {
            \set_exception_handler(static fn (): null => null);
            [$observability, $errors, $records] = $this->withErrors();
            $exception = new \RuntimeException('recorded, then uncaught');
            $observability->recordException($exception);
            $top = \set_exception_handler(static fn (): null => null);
            \restore_exception_handler();
            $this->assertIsCallable($top);

            $top($exception);
            $errors->end();
            $this->tracer->end();
        } finally {
            ErrorHandlerState::restore($errorHandlers, $exceptionHandlers);
        }

        $this->assertCount(1, $records->records);
        $root = $this->processor->get('GET');
        $this->assertSame(StatusCode::Error, $root?->status->code);
        $this->assertSame('RuntimeException', $root->attributes->get('error.type'));
    }

    #[Test]
    public function aFailingRecordIsLoggedAndThrownUnderRethrowOnly(): void
    {
        $failing = new class extends AbstractLogger {
            /** @param array<mixed> $context */
            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                throw new \DomainException('site logger failure');
            }
        };
        $errorHandlers = ErrorHandlerState::getErrorHandlers();
        $exceptionHandlers = ErrorHandlerState::getExceptionHandlers();
        try {
            [$observability] = $this->withErrors(false, $failing);
            $observability->recordException(new \RuntimeException('first'));
            $this->assertTrue($this->logger->hasErrorThatContains('site logger failure'));

            [$observability] = $this->withErrors(true, $failing);
            $this->expectException(\DomainException::class);
            $observability->recordException(new \RuntimeException('second'));
        } finally {
            ErrorHandlerState::restore($errorHandlers, $exceptionHandlers);
        }
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function recordExceptionDoesNothingBeforeABootAndOnADisabledSite(): void
    {
        Observability::set(null);

        Observability::get()->recordException(new \RuntimeException('before a boot'));
        $this->inert(true)->recordException(new \RuntimeException('on a disabled site'));
    }
}
