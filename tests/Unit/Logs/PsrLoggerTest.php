<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Logs;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\ErrorCollector;
use n5s\WpObservability\Collector\ExceptionDataFactory;
use n5s\WpObservability\Exception\InvalidLogLevelException;
use n5s\WpObservability\Logs\Logger;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\LogRecordLimits;
use n5s\WpObservability\Logs\LogRecordProcessorInterface;
use n5s\WpObservability\Logs\PsrLogger;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\ContextAttributes;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Tests\Support\RecordingLogRecordProcessor;
use n5s\WpObservability\Tests\Support\SensitiveAttributes;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\AttributesFactory;
use n5s\WpObservability\Trace\ExceptionData;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

final class PsrLoggerTest extends TestCase
{
    private const int T0 = 10_000_000_000;

    private TestClock $clock;

    private Tracer $tracer;

    private Logger $logger;

    private RecordingLogRecordProcessor $processor;

    private TestLogger $logged;

    /** @var array{attributes: int, exceptions: int, isLogging: int} the calls each closure received */
    private array $calls = ['attributes' => 0, 'exceptions' => 0, 'isLogging' => 0];

    private bool $isLogging = false;

    protected function setUp(): void
    {
        $this->clock = new TestClock(self::T0);
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $this->tracer->startSpan('GET', startEpochNanos: self::T0);
        $this->logger = new Logger();
        $this->processor = new RecordingLogRecordProcessor();
        $this->logger->addLogRecordProcessor($this->processor);
        $this->logged = new TestLogger();
    }

    protected function tearDown(): void
    {
        // PHPUnit keeps every test object to the end of the run: thousands of records would stay with it.
        $this->processor->records = [];
    }

    private function psrLogger(bool $hasLogger = true, bool $hasTracer = true, bool $rethrow = false, ?\Closure $attributes = null, ?Tracer $tracer = null, ?LogRecordLimits $limits = null, Severity $minimumSeverity = Severity::Debug, bool $isCounting = false): PsrLogger
    {
        if ($limits instanceof LogRecordLimits && !$isCounting) {
            return new PsrLogger(new Rescue($this->logged, $rethrow), $this->clock, (new AttributesFactory())->createFromContext(...), static fn (\Throwable $throwable): ExceptionData => new ExceptionData($throwable::class), $this->logger, $this->tracer, limits: $limits, minimumSeverity: $minimumSeverity);
        }
        $factory = new AttributesFactory();
        $exceptions = new ExceptionDataFactory();

        return new PsrLogger(
            new Rescue($this->logged, $rethrow),
            $this->clock,
            $attributes ?? function (array $values) use ($factory): Attributes {
                ++$this->calls['attributes'];

                return $factory->createFromContext($values);
            },
            function (\Throwable $throwable) use ($exceptions): ExceptionData {
                ++$this->calls['exceptions'];

                return $exceptions->createFromThrowable($throwable, 2);
            },
            $hasLogger ? $this->logger : null,
            $hasTracer ? ($tracer ?? $this->tracer) : null,
            function (): bool {
                ++$this->calls['isLogging'];

                return $this->isLogging;
            },
            $limits ?? new LogRecordLimits(),
            $minimumSeverity,
        );
    }

    private function record(): LogRecord
    {
        $this->assertCount(1, $this->processor->records);

        return $this->processor->records[0];
    }

    private function failing(): LogRecordProcessorInterface
    {
        return new class implements LogRecordProcessorInterface {
            public function onEmit(LogRecord $record): void
            {
                throw new \RuntimeException('processor failure');
            }

            public function forceFlush(): void
            {
            }
        };
    }

    /** @return list<string> the messages Rescue logged */
    private function failures(): array
    {
        return \array_map(static fn (array $record): string => (string) $record['message'], $this->logged->records);
    }

    /** @return iterable<string, array{string, Severity}> */
    public static function levels(): iterable
    {
        yield 'debug' => [LogLevel::DEBUG, Severity::Debug];
        yield 'info' => [LogLevel::INFO, Severity::Info];
        yield 'notice' => [LogLevel::NOTICE, Severity::Info2];
        yield 'warning' => [LogLevel::WARNING, Severity::Warn];
        yield 'error' => [LogLevel::ERROR, Severity::Error];
        yield 'critical' => [LogLevel::CRITICAL, Severity::Error2];
        yield 'alert' => [LogLevel::ALERT, Severity::Error3];
        yield 'emergency' => [LogLevel::EMERGENCY, Severity::Fatal];
    }

    #[Test]
    #[DataProvider('levels')]
    public function eachLevelGivesItsSeverityAndItselfAsText(string $level, Severity $severity): void
    {
        $this->psrLogger()->log($level, 'message');

        $this->assertSame($severity, $this->record()->severity);
        $this->assertSame($level, $this->record()->severityText);
    }

    #[Test]
    #[DataProvider('levels')]
    public function eachLevelMethodLogsAtItsLevel(string $level, Severity $severity): void
    {
        $this->psrLogger()->{$level}('message');

        $this->assertSame($severity, $this->record()->severity);
    }

    #[Test]
    public function aStringableLevelInAnotherCaseIsReadAsItsText(): void
    {
        $level = new class implements \Stringable {
            public function __toString(): string
            {
                return 'WARNING';
            }
        };

        $this->psrLogger()->log($level, 'message');

        $this->assertSame(Severity::Warn, $this->record()->severity);
        $this->assertSame('warning', $this->record()->severityText);
    }

    /** @return iterable<string, array{mixed}> */
    public static function unknownLevels(): iterable
    {
        yield 'another word' => ['verbose'];
        yield 'an integer' => [3];
        yield 'null' => [null];
    }

    #[Test]
    #[DataProvider('unknownLevels')]
    public function anUnknownLevelThrowsBeforeAnythingElse(mixed $level): void
    {
        try {
            $this->psrLogger()->log($level, 'message', ['exception' => new \RuntimeException()]);
            $this->fail('An unknown level must throw.');
        } catch (InvalidLogLevelException $exception) {
            $this->assertInstanceOf(InvalidArgumentException::class, $exception, 'PSR-3\'s own exception');
        }

        $this->assertSame([], $this->processor->records);
        $this->assertSame(['attributes' => 0, 'exceptions' => 0, 'isLogging' => 0], $this->calls);
        $this->assertSame([], $this->failures(), 'not a failure of the package: the caller\'s');
    }

    #[Test]
    public function anUnknownLevelThrowsOnTheInertLogger(): void
    {
        $this->expectException(InvalidLogLevelException::class);
        $this->psrLogger(hasLogger: false, hasTracer: false)->log('verbose', 'message');
    }

    #[Test]
    public function anUnknownLevelThrowsWithAFailingLogger(): void
    {
        $this->logger->addLogRecordProcessor($this->failing());

        $this->expectException(InvalidLogLevelException::class);
        $this->psrLogger()->log('verbose', 'message');
    }

    #[Test]
    public function anUnknownLevelThrowsWhileTheGuardIsOn(): void
    {
        $this->isLogging = true;

        $this->expectException(InvalidLogLevelException::class);
        $this->psrLogger()->log('verbose', 'message');
    }

    /** @return iterable<string, array{string|\Stringable, string}> */
    public static function messages(): iterable
    {
        yield 'a string' => ['Order 12 paid', 'Order 12 paid'];
        yield 'an empty one' => ['', ''];
        yield 'placeholders left as written' => ['Order {id} paid by {user}', 'Order {id} paid by {user}'];
        $stringable = new class implements \Stringable {
            public function __toString(): string
            {
                return 'stringable {id}';
            }
        };
        yield 'a Stringable' => [$stringable, 'stringable {id}'];
    }

    #[Test]
    #[DataProvider('messages')]
    public function theMessageIsTheBodyAsWritten(string|\Stringable $message, string $body): void
    {
        $this->psrLogger()->info($message, ['id' => 12, 'user' => 'jane']);

        $this->assertSame($body, $this->record()->body);
        $this->assertSame(['id' => 12, 'user' => 'jane'], $this->record()->attributes->toArray());
    }

    #[Test]
    public function aRecordIsStampedNowWithNoEventName(): void
    {
        $this->clock->advance(5);

        $this->psrLogger()->info('message');

        $this->assertSame(self::T0 + 5, $this->record()->epochNanos);
        $this->assertNull($this->record()->eventName);
        $this->assertNull($this->record()->exception);
    }

    #[Test]
    public function anEntryUnderAnIntegerKeyIsDroppedAlone(): void
    {
        $this->psrLogger()->info('message', ['object' => new \stdClass(), 'kept' => 'yes', 7 => 'integer key', 'nested' => [['a']]]);

        $this->assertSame(['object' => '{}', 'kept' => 'yes', 'nested' => '[["a"]]'], $this->record()->attributes->toArray());
    }

    /**
     * With the context rule the boot gives the logger (AttributesFactory::createFromContext()), a nested value and an
     * object reach the record as JSON text, the throwable under "exception" stays the record's exception, and a value
     * whose own code throws costs its entry alone, without a failure logged.
     */
    #[Test]
    public function aNestedValueAndAnObjectInTheContextReachTheRecordAsText(): void
    {
        $customer = new class {
            public int $id = 7;

            private string $password = 'hunter2';

            public function password(): string
            {
                return $this->password;
            }
        };
        $throwing = new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                throw new \RuntimeException('hunter2');
            }
        };

        $this->psrLogger()->error('Checkout failed', ['exception' => new \RuntimeException('Payment refused'), 'order' => ['id' => 12, 'items' => ['a', 'b']], 'customer' => $customer, 'throwing' => $throwing, 'ids' => [1, 2]]);

        $this->assertSame(['order' => '{"id":12,"items":["a","b"]}', 'customer' => '{"id":7}', 'throwing' => 'JsonSerializable@anonymous', 'ids' => [1, 2]], $this->record()->attributes->toArray());
        $this->assertSame(\RuntimeException::class, $this->record()->exception?->type);
        $this->assertSame([], $this->failures());
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $exported
     */
    #[Test]
    #[DataProviderExternal(ContextAttributes::class, 'contexts')]
    public function aContextExportsWhatEveryPlaceExports(array $context, array $exported): void
    {
        $this->psrLogger()->info('message', $context);

        $this->assertSame($exported, $this->record()->attributes->toArray());
        $this->assertSame([], $this->failures());
    }

    #[Test]
    public function theContextKeepsItsFirst128Entries(): void
    {
        $context = [];
        for ($index = 0; $index < 200; ++$index) {
            $context['key.' . $index] = $index;
        }

        $this->psrLogger()->info('message', $context);

        $attributes = $this->record()->attributes->toArray();
        $this->assertCount(128, $attributes);
        $this->assertSame(127, $attributes['key.127']);
    }

    #[Test]
    public function aSensitiveKeyIsDroppedAndAUrlRedacted(): void
    {
        $this->psrLogger()->info('message', SensitiveAttributes::GIVEN);

        $this->assertSame(SensitiveAttributes::EXPORTED, $this->record()->attributes->toArray());
        $this->assertStringNotContainsString(SensitiveAttributes::SECRET, (string) \json_encode($this->record()->attributes->toArray()));
    }

    #[Test]
    public function aThrowableUnderExceptionIsFlattenedAndIsNoAttribute(): void
    {
        $previous = new \LogicException('inner');
        $throwable = new \RuntimeException('Payment refused', 0, $previous);

        $this->psrLogger()->error('Checkout failed', ['exception' => $throwable, 'order' => 12]);

        $exception = $this->record()->exception;
        $this->assertInstanceOf(ExceptionData::class, $exception);
        $this->assertSame(\RuntimeException::class, $exception->type);
        $this->assertSame('Payment refused', $exception->message);
        $this->assertSame(\LogicException::class, $exception->previous?->type);
        $this->assertCount(2, $exception->frames, 'the closure\'s frame limit');
        $this->assertSame(['order' => 12], $this->record()->attributes->toArray());
        $this->assertNull($this->record()->eventName, 'a record the site logged, even with an exception');
    }

    #[Test]
    public function anExceptionEntryHoldingNoThrowableIsAnOrdinaryEntry(): void
    {
        $this->psrLogger()->error('message', ['exception' => 'a plain text']);

        $this->assertNull($this->record()->exception);
        $this->assertSame(['exception' => 'a plain text'], $this->record()->attributes->toArray());
        $this->assertSame(0, $this->calls['exceptions']);
    }

    #[Test]
    public function aRecordCarriesTheContextOfTheMoment(): void
    {
        $logger = $this->psrLogger();
        $root = $this->tracer->getRootSpan();
        $work = $this->tracer->startSpan('wp.rest.dispatch');

        $logger->info('inside');
        $work->end();
        $logger->info('after');

        [$inside, $after] = $this->processor->records;
        $this->assertTrue($inside->traceId?->equals($this->tracer->getTraceId()) ?? false);
        $this->assertTrue($inside->spanId?->equals($work->getSpanId()) ?? false);
        $this->assertTrue($after->spanId?->equals($root->getSpanId()) ?? false);
        $this->assertTrue($inside->sampled);
    }

    #[Test]
    public function anUnsampledTraceGivesTheFlagOff(): void
    {
        $tracer = new Tracer($this->clock, TraceId::generate(), false);
        $tracer->startSpan('GET');

        $this->psrLogger(tracer: $tracer)->info('message');

        $this->assertTrue($this->record()->traceId?->equals($tracer->getTraceId()) ?? false);
        $this->assertFalse($this->record()->sampled);
    }

    #[Test]
    public function onceTheTracerEndedARecordCarriesTheRootsId(): void
    {
        $this->tracer->startSpan('wp.shutdown');
        $this->tracer->end();

        $this->psrLogger()->info('late');

        $this->assertTrue($this->record()->spanId?->equals($this->tracer->getRootSpan()->getSpanId()) ?? false);
    }

    #[Test]
    public function withoutATracerARecordStandsAlone(): void
    {
        $this->psrLogger(hasTracer: false)->info('message');

        $this->assertNull($this->record()->traceId);
        $this->assertNull($this->record()->spanId);
        $this->assertFalse($this->record()->sampled);
    }

    #[Test]
    public function theInertLoggerBuildsNothing(): void
    {
        $logger = $this->psrLogger(hasLogger: false);

        foreach (self::levels() as [$level]) {
            $logger->log($level, 'message', ['exception' => new \RuntimeException()]);
        }

        $this->assertSame(['attributes' => 0, 'exceptions' => 0, 'isLogging' => 0], $this->calls);
        $this->assertSame([], $this->failures());
    }

    #[Test]
    public function aLoggerWithoutAProcessorBuildsNothing(): void
    {
        $this->logger = new Logger();

        $this->psrLogger()->error('message', ['exception' => new \RuntimeException()]);

        $this->assertSame(['attributes' => 0, 'exceptions' => 0, 'isLogging' => 0], $this->calls);
    }

    #[Test]
    public function aProcessorAddedLaterGetsTheRecordsThatFollow(): void
    {
        $this->logger = new Logger();
        $logger = $this->psrLogger();
        $logger->info('before');
        $this->logger->addLogRecordProcessor($this->processor);

        $logger->info('after');

        $this->assertSame('after', $this->record()->body);
    }

    #[Test]
    public function aRecordComingBackWhileThePackageLogsIsDropped(): void
    {
        $logger = $this->psrLogger();
        $this->isLogging = true;
        $logger->error('message', ['exception' => new \RuntimeException()]);
        $this->assertSame([], $this->processor->records);
        $this->assertSame(['attributes' => 0, 'exceptions' => 0, 'isLogging' => 1], $this->calls);

        $this->isLogging = false;
        $logger->error('message');
        $this->assertCount(1, $this->processor->records);
    }

    #[Test]
    public function aProcessorLoggingHereIsNotCalledBack(): void
    {
        $echo = new class implements LogRecordProcessorInterface {
            public int $calls = 0;

            public ?LoggerInterface $logger = null;

            public function onEmit(LogRecord $record): void
            {
                ++$this->calls;
                $this->logger?->warning('from the processor: ' . $record->body);
            }

            public function forceFlush(): void
            {
            }
        };
        $this->logger->addLogRecordProcessor($echo);
        $logger = $this->psrLogger();
        $echo->logger = $logger;

        $logger->info('first');
        $logger->info('second');

        $this->assertSame(2, $echo->calls, 'one call per record, never its own');
        $this->assertSame(['first', 'second'], \array_map(static fn (LogRecord $record): string => $record->body, $this->processor->records));
    }

    #[Test]
    public function aFailingClosureIsLoggedOnceAndNotThrown(): void
    {
        $logger = $this->psrLogger(attributes: static fn (): Attributes => throw new \RuntimeException('attribute failure'));

        $logger->info('first');
        $logger->info('second');

        $this->assertSame([], $this->processor->records);
        $this->assertCount(1, $this->failures());
        $this->assertStringContainsString('attribute failure', $this->failures()[0]);
    }

    #[Test]
    public function aFailingGuardIsContained(): void
    {
        $logger = new PsrLogger(
            new Rescue($this->logged),
            $this->clock,
            static fn (array $values): Attributes => Attributes::create(),
            static fn (\Throwable $throwable): ExceptionData => new ExceptionData($throwable::class),
            $this->logger,
            $this->tracer,
            static fn (): bool => throw new \RuntimeException('guard failure'),
        );

        $logger->info('message');

        $this->assertSame([], $this->processor->records);
        $this->assertStringContainsString('guard failure', $this->failures()[0] ?? '');
    }

    #[Test]
    public function aFailingProcessorIsLoggedAndTheOthersStillGetTheRecord(): void
    {
        $this->logger = new Logger();
        $this->logger->addLogRecordProcessor($this->failing());
        $this->logger->addLogRecordProcessor($this->processor);
        $logger = $this->psrLogger();

        $logger->info('message');
        $logger->info('again');

        $this->assertCount(2, $this->processor->records);
        $this->assertCount(1, $this->failures(), 'the first failure of the request only');
        $this->assertStringContainsString('processor failure', $this->failures()[0]);
    }

    #[Test]
    public function aFailingProcessorIsThrownUnderRethrow(): void
    {
        $this->logger->addLogRecordProcessor($this->failing());

        $this->expectExceptionMessage('processor failure');
        $this->psrLogger(rethrow: true)->info('message');
    }

    #[Test]
    public function aFailingProcessorDoesNotLeaveTheLoggerSilent(): void
    {
        $this->logger = new Logger();
        $calls = 0;
        $this->logger->addLogRecordProcessor(new class ($calls) implements LogRecordProcessorInterface {
            public function __construct(private int &$calls)
            {
            }

            public function onEmit(LogRecord $record): void
            {
                if (++$this->calls === 1) {
                    throw new \RuntimeException('once');
                }
            }

            public function forceFlush(): void
            {
            }
        });
        $this->logger->addLogRecordProcessor($this->processor);
        $logger = $this->psrLogger(rethrow: true);

        try {
            $logger->info('first');
        } catch (\RuntimeException) {
        }
        $logger->info('second');

        $this->assertSame(2, $calls, 'the emitting flag is reset after a failure');
        $this->assertCount(2, $this->processor->records);
    }

    #[Test]
    public function aRequestKeepsTheFirst2048RecordsAndReportsTheOthersOnce(): void
    {
        $this->assertSame(2048, LogRecordLimits::RECORD_COUNT_LIMIT);
        $logger = $this->psrLogger();
        for ($index = 0; $index < 2050; ++$index) {
            $logger->debug('record ' . $index);
        }

        $this->assertCount(2048, $this->processor->records);
        $this->assertSame('record 2047', $this->processor->records[2047]->body);
        $this->assertSame([], $this->failures(), 'nothing said before the end');
        $this->assertSame(2048, $this->calls['attributes'], 'a dropped call builds nothing');

        $logger->reportDropped();
        $logger->reportDropped();

        $this->assertSame(['[wp-observability] 2 log record(s) past the limit of 2048 records or 4194304 bytes dropped in this request.'], $this->failures());
        $this->assertSame([['count' => 2]], \array_column($this->logged->records, 'context'));
        $this->assertSame(LogLevel::WARNING, $this->logged->records[0]['level']);
    }

    /**
     * A record that would pass the budget is dropped and counted before any processor sees it, and spends the budget:
     * the next ones, however small, are dropped and counted before anything is built.
     */
    #[Test]
    public function aRecordPastTheSizeBudgetSpendsItAndTheNextOnesAreDroppedUnbuilt(): void
    {
        $limits = new LogRecordLimits(sizeLimit: 3 * 512);
        $logger = $this->psrLogger(limits: $limits, isCounting: true);

        $logger->info('first');
        $logger->info(\str_repeat('b', 1112));
        $logger->info('second');
        $logger->info('third');
        $logger->reportDropped();

        $this->assertSame(['first'], \array_map(static fn (LogRecord $record): string => $record->body, $this->processor->records));
        $this->assertSame(2, $this->calls['attributes'], 'the first record and the one refused for its size');
        $this->assertTrue($limits->isFull());
        $this->assertSame(['[wp-observability] 3 log record(s) past the limit of 2048 records or 1536 bytes dropped in this request.'], $this->failures());
    }

    #[Test]
    public function theSummaryNamesTheLimitsOfTheInstanceItWasGiven(): void
    {
        $limits = new LogRecordLimits(512, 1000);
        $logger = $this->psrLogger(limits: $limits, isCounting: true);
        $logger->info('first');
        $limits->drop();

        $logger->reportDropped();

        $this->assertSame(['[wp-observability] 1 log record(s) past the limit of 512 records or 1000 bytes dropped in this request.'], $this->failures());
        $this->assertSame([['count' => 1]], \array_column($this->logged->records, 'context'));
    }

    /** Limits of $count records that send through the Logger when one does not fit, as a WP-CLI boot builds them. */
    private function flushingLimits(int $count, int $size = LogRecordLimits::SIZE_LIMIT): LogRecordLimits
    {
        return new LogRecordLimits($count, $size, flushOnOverflow: fn () => $this->logger->forceFlush());
    }

    /** A processor whose flush runs $onFlush, once: what code of the site can do while a batch is sent. */
    private function onFlush(\Closure $onFlush): LogRecordProcessorInterface
    {
        return new class ($onFlush) implements LogRecordProcessorInterface {
            public int $flushes = 0;

            public function __construct(private readonly \Closure $onFlush)
            {
            }

            public function onEmit(LogRecord $record): void
            {
            }

            public function forceFlush(): void
            {
                if (++$this->flushes === 1) {
                    ($this->onFlush)();
                }
            }
        };
    }

    #[Test]
    public function aFullBatchIsSentInsteadOfDroppingTheNextRecord(): void
    {
        $limits = $this->flushingLimits(512);
        $logger = $this->psrLogger(limits: $limits, isCounting: true);

        for ($index = 0; $index < 513; ++$index) {
            $logger->debug('record ' . $index);
        }
        $logger->reportDropped();

        $this->assertSame(1, $this->processor->flushes, 'the 513th record sent the first 512');
        $this->assertCount(513, $this->processor->records);
        $this->assertSame('record 512', $this->processor->records[512]->body, 'then taken');
        $this->assertSame(0, $limits->getDroppedCount());
        $this->assertSame([], $this->failures());
    }

    #[Test]
    public function theRecordThatMadeTheSendReachesTheProcessorsAfterIt(): void
    {
        $seen = [];
        $this->logger->addLogRecordProcessor($this->onFlush(function () use (&$seen): void {
            $seen = \array_map(static fn (LogRecord $record): string => $record->body, $this->processor->records);
        }));
        $logger = $this->psrLogger(limits: $this->flushingLimits(2), isCounting: true);

        $logger->info('a');
        $logger->info('b');
        $logger->info('c');

        $this->assertSame(['a', 'b'], $seen, 'the send held the full batch, not the record that made it');
        $this->assertSame(['a', 'b', 'c'], \array_map(static fn (LogRecord $record): string => $record->body, $this->processor->records));
    }

    /**
     * Question 1 of the plan: a send started from emit() runs with the entry closed, as everything inside a record of
     * this logger: a record given meanwhile (the site's logger called by the HTTP client, a failure line of the package
     * coming back through it) is neither kept nor counted.
     */
    #[Test]
    public function aRecordGivenDuringASendStartedByEmitIsNeitherKeptNorCounted(): void
    {
        $limits = $this->flushingLimits(2);
        $logger = $this->psrLogger(limits: $limits, isCounting: true);
        $this->logger->addLogRecordProcessor($this->onFlush(static function () use ($logger): void {
            $logger->warning('from the send');
            $logger->emit(Severity::Warn, 'WARNING', 'from the send', scopeName: 'http');
        }));

        $logger->info('a');
        $logger->info('b');
        $logger->info('c');
        $logger->reportDropped();

        $this->assertSame(['a', 'b', 'c'], \array_map(static fn (LogRecord $record): string => $record->body, $this->processor->records));
        $this->assertSame(0, $limits->getDroppedCount());
        $this->assertSame(3, $this->calls['isLogging'], 'stopped before the loop guard');
        $this->assertSame([], $this->failures());
    }

    /** A throwable recorded while a send runs does not go through this logger's entry: the limits of before the send measure it. */
    #[Test]
    public function aThrowableRecordedDuringASendIsMeasuredByTheLimitsOfBeforeIt(): void
    {
        $limits = $this->flushingLimits(2);
        $errors = $this->errorCollector($limits);
        $logger = $this->psrLogger(limits: $limits, isCounting: true);
        $this->logger->addLogRecordProcessor($this->onFlush(static fn () => $errors->recordException(new \RuntimeException('from the send'))));

        $logger->info('a');
        $logger->info('b');
        $logger->info('c');
        $logger->reportDropped();

        $this->assertSame(['a', 'b', 'c'], \array_map(static fn (LogRecord $record): string => $record->body, $this->processor->records));
        $this->assertSame(1, $limits->getDroppedCount(), 'the count of before the send was reached');
        $this->assertSame(['[wp-observability] 1 log record(s) dropped in this run: larger than 4194304 bytes, logged as a batch was being sent, or lost with a send that failed.'], $this->failures());
    }

    /**
     * A send started by recordException() leaves the entry open: a record that fits what the send has not freed yet is
     * taken and waits for the next one; one that does not is dropped and counted, and no second send starts.
     */
    #[Test]
    public function aRecordGivenDuringASendStartedByRecordExceptionGoesThroughTheLimits(): void
    {
        // Each recorded throwable carries about 256 KB of attributes: two do not fit, one and a small record do.
        $limits = $this->flushingLimits(100, 400 * 1024);
        $errors = $this->errorCollector($limits);
        $logger = $this->psrLogger(limits: $limits, isCounting: true);
        $flush = $this->onFlush(static function () use ($logger): void {
            $logger->info('fits');
            $logger->info(\str_repeat('x', 2000), ['large' => \array_fill(0, 128, \str_repeat('y', 2000))]);
        });
        $this->logger->addLogRecordProcessor($flush);
        $large = ['payload' => \array_fill(0, 128, \str_repeat('z', 2000))];

        $errors->recordException(new \RuntimeException('first'), $large);
        $errors->recordException(new \RuntimeException('second'), $large);

        $this->assertSame(1, $flush->flushes, 'the second throwable sent');
        $this->assertSame(['fits'], \array_map(static fn (LogRecord $record): string => $record->body, $this->processor->records));
        $this->assertSame(1, $limits->getDroppedCount(), 'the large record, measured against the budget of before the send');
        $this->assertSame([], $this->failures());
    }

    #[Test]
    public function aFailedSendIsContainedAndTheRecordThatMadeItIsLost(): void
    {
        $this->logger->addLogRecordProcessor($this->onFlush(static fn (): never => throw new \RuntimeException('send failure')));
        $limits = $this->flushingLimits(2);
        $logger = $this->psrLogger(limits: $limits, isCounting: true);

        $logger->info('a');
        $logger->info('b');
        $logger->info('c');
        $logger->info('d');

        $this->assertSame(['a', 'b', 'd'], \array_map(static fn (LogRecord $record): string => $record->body, $this->processor->records));
        $this->assertCount(1, $this->failures());
        $this->assertStringContainsString('send failure', $this->failures()[0]);
        $this->assertSame(1, $limits->getDroppedCount(), 'the failure says why, the count that the record was lost');

        $logger->reportDropped();

        $this->assertSame('[wp-observability] 1 log record(s) dropped in this run: larger than 4194304 bytes, logged as a batch was being sent, or lost with a send that failed.', $this->failures()[1]);
    }

    #[Test]
    public function aFailedSendIsThrownUnderRethrowAndTheEntryOpensAgain(): void
    {
        $this->logger->addLogRecordProcessor($this->onFlush(static fn (): never => throw new \RuntimeException('send failure')));
        $logger = $this->psrLogger(rethrow: true, limits: $this->flushingLimits(1), isCounting: true);
        $logger->info('a');

        try {
            $logger->info('b');
            $this->fail('The failure must be rethrown.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('send failure', $exception->getMessage());
        }
        $logger->info('c');

        $this->assertSame(['a', 'c'], \array_map(static fn (LogRecord $record): string => $record->body, $this->processor->records));
    }

    private function errorCollector(LogRecordLimits $limits): ErrorCollector
    {
        $backtraces = new BacktraceFactory();
        $collector = new ErrorCollector(new RecordingHooks(), $this->clock, new ExceptionDataFactory($backtraces), $backtraces, $this->logger, new Rescue($this->logged), limits: $limits);
        $collector->register($this->tracer);

        return $collector;
    }

    /**
     * A value encoded for each record costs nothing once the budget is spent: the records past it are dropped before
     * their context reaches the encoder.
     */
    #[Test]
    public function noContextValueIsEncodedOnceTheBudgetIsSpent(): void
    {
        $limits = new LogRecordLimits(sizeLimit: 4 * 512);
        $logger = $this->psrLogger(limits: $limits, isCounting: true);
        $value = new class implements \JsonSerializable {
            public int $calls = 0;

            public function jsonSerialize(): mixed
            {
                ++$this->calls;

                return ['text' => \str_repeat('x', 3000)];
            }
        };

        for ($index = 0; $index < 1000; ++$index) {
            $logger->info('row read', ['payload' => $value]);
        }

        $this->assertCount(0, $this->processor->records, 'the first record is past the budget already');
        $this->assertSame(1, $value->calls, 'encoded for the first record only');
        $this->assertSame(1000, $limits->getDroppedCount());
    }

    #[Test]
    public function aCallOnceNoRecordCanFitBuildsNothing(): void
    {
        // A byte less than the 512 a record costs before its strings.
        $limits = new LogRecordLimits(sizeLimit: 511);
        $logger = $this->psrLogger();
        $counting = new PsrLogger(new Rescue($this->logged), $this->clock, function (array $values): Attributes {
            ++$this->calls['attributes'];

            return Attributes::create();
        }, static fn (\Throwable $throwable): ExceptionData => new ExceptionData($throwable::class), $this->logger, $this->tracer, limits: $limits);

        $counting->info('dropped', ['a' => 1]);

        $this->assertSame(0, $this->calls['attributes']);
        $this->assertSame(1, $limits->getDroppedCount());
        $this->assertSame([], $this->processor->records);
        $logger->reportDropped();
        $this->assertSame([], $this->failures(), 'each logger reports the limits it was given');
    }

    #[Test]
    public function nothingIsReportedBelowTheLimit(): void
    {
        $logger = $this->psrLogger();
        for ($index = 0; $index < 2048; ++$index) {
            $logger->debug('record');
        }

        $logger->reportDropped();

        $this->assertCount(2048, $this->processor->records);
        $this->assertSame([], $this->failures());
    }

    #[Test]
    public function aCallTheGuardDropsTakesNoPlace(): void
    {
        $logger = $this->psrLogger();
        $this->isLogging = true;
        for ($index = 0; $index < 2048; ++$index) {
            $logger->debug('dropped by the guard');
        }
        $this->isLogging = false;

        $logger->info('kept');
        $logger->reportDropped();

        $this->assertSame(['kept'], \array_map(static fn (LogRecord $record): string => $record->body, $this->processor->records));
        $this->assertSame([], $this->failures());
    }

    /**
     * The body at most the length the limits give, each string value, in a list too, at most the attribute rule's, never
     * cut inside a UTF-8 sequence: what every processor receives, the exporter and a site's own alike.
     */
    #[Test]
    public function theBodyAndEachStringValueAreCutOnACharacter(): void
    {
        $logger = $this->psrLogger(limits: new LogRecordLimits(attributeValueLengthLimit: 10));
        // Two bytes short of the attribute rule's 2,000.
        $filler = \str_repeat('a', 1998);

        $logger->info('123456789é and more', ['short' => 'kept', 'long' => $filler . '€€', 'list' => [$filler . 'abcd', 'ok'], 'number' => 12345678901, 'exactly' => $filler . 'ab']);

        $record = $this->record();
        $this->assertSame('123456789', $record->body);
        $this->assertSame(['short' => 'kept', 'long' => $filler, 'list' => [$filler . 'ab', 'ok'], 'number' => 12345678901, 'exactly' => $filler . 'ab'], $record->attributes->toArray());
    }

    #[Test]
    public function byDefaultTextsAreCutAt2000BytesAndListsAt128Items(): void
    {
        $long = \str_repeat('a', 100_000);
        $this->psrLogger()->info($long, ['value' => $long, 'ids' => \range(1, 5000), 'names' => \array_fill(0, 200, $long)]);

        $record = $this->record();
        $this->assertSame(\str_repeat('a', 2000), $record->body);
        $this->assertSame(\str_repeat('a', 2000), $record->attributes->get('value'));
        $this->assertSame(\range(1, 128), $record->attributes->get('ids'));
        $this->assertSame(\array_fill(0, 128, \str_repeat('a', 2000)), $record->attributes->get('names'));
    }

    /** @return iterable<string, array{int}> */
    public static function givenTimes(): iterable
    {
        yield 'a time' => [1_234_567_890_123];
        yield 'the epoch itself' => [0];
        yield 'the clock\'s now' => [self::T0];
    }

    #[Test]
    #[DataProvider('givenTimes')]
    public function emitUsesTheTimeItIsGiven(int $epochNanos): void
    {
        $this->clock->advance(5);

        $this->psrLogger()->emit(Severity::Info, 'INFO', 'message', epochNanos: $epochNanos);

        $this->assertSame($epochNanos, $this->record()->epochNanos);
    }

    /** @return iterable<string, array{?int}> */
    public static function noTimes(): iterable
    {
        yield 'none' => [null];
        yield 'one before the epoch' => [-1];
        yield 'the lowest integer' => [\PHP_INT_MIN];
    }

    #[Test]
    #[DataProvider('noTimes')]
    public function emitTakesTheClockWithoutATimeOrForOneBeforeTheEpoch(?int $epochNanos): void
    {
        $this->clock->advance(5);

        $this->psrLogger()->emit(Severity::Info, 'INFO', 'message', epochNanos: $epochNanos);

        $this->assertSame(self::T0 + 5, $this->record()->epochNanos);
    }

    #[Test]
    public function emitKeepsTheSeverityAndItsTextAsGiven(): void
    {
        $this->psrLogger()->emit(Severity::Warn, 'WARNING', 'Disk almost full', ['disk' => '/var']);

        $record = $this->record();
        $this->assertSame([Severity::Warn, 'WARNING', 'Disk almost full', ['disk' => '/var'], null], [$record->severity, $record->severityText, $record->body, $record->attributes->toArray(), $record->eventName]);
        $this->assertTrue($record->spanId?->equals($this->tracer->getRootSpan()->getSpanId()) ?? false, 'the trace context of the moment');
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function scopeNames(): iterable
    {
        yield 'a channel' => ['app.billing', 'app.billing'];
        yield 'none' => [null, null];
        yield 'an empty one' => ['', null];
        yield 'a falsy one' => ['0', '0'];
    }

    #[Test]
    #[DataProvider('scopeNames')]
    public function emitPutsTheScopeNameOnTheRecordAndAnEmptyOneGivesNone(?string $scopeName, ?string $expected): void
    {
        $this->psrLogger()->emit(Severity::Info, 'INFO', 'message', scopeName: $scopeName);

        $this->assertSame($expected, $this->record()->scopeName);
    }

    #[Test]
    public function aPsr3CallNamesNoScope(): void
    {
        $this->psrLogger()->info('message');

        $this->assertNull($this->record()->scopeName, 'the exporter\'s scope');
    }

    #[Test]
    public function emitFlattensTheExceptionItIsGivenWithTheFrameLimit(): void
    {
        $throwable = new \RuntimeException('Payment refused', 0, new \LogicException('inner'));

        $this->psrLogger()->emit(Severity::Error, 'ERROR', 'Checkout failed', ['order' => 12], $throwable);

        $exception = $this->record()->exception;
        $this->assertSame([\RuntimeException::class, 'Payment refused', \LogicException::class], [$exception?->type, $exception?->message, $exception?->previous?->type]);
        $this->assertCount(2, $exception->frames ?? [], 'the closure\'s frame limit');
        $this->assertSame(['order' => 12], $this->record()->attributes->toArray());
        $this->assertSame(1, $this->calls['exceptions']);
    }

    /** The move of a throwable out of the context is log()'s: emit() takes the context as it is given. */
    #[Test]
    public function emitLeavesAThrowableInTheContextToTheAttributeRule(): void
    {
        $this->psrLogger()->emit(Severity::Error, 'ERROR', 'message', ['exception' => new \RuntimeException(), 'order' => 12]);

        $this->assertNull($this->record()->exception);
        $this->assertSame(0, $this->calls['exceptions']);
        $this->assertSame(['exception' => '{}', 'order' => 12], $this->record()->attributes->toArray(), 'an object without public properties');
    }

    #[Test]
    public function aStringableBodyIsCastInsideTheRescueAndOneThatThrowsIsContained(): void
    {
        $throwing = new class implements \Stringable {
            public int $casts = 0;

            public function __toString(): string
            {
                ++$this->casts;

                throw new \RuntimeException('body failure');
            }
        };
        $logger = $this->psrLogger();

        $logger->emit(Severity::Info, 'INFO', $throwing, ['a' => 1]);
        $logger->info($throwing);
        $logger->info('kept');

        $this->assertSame(2, $throwing->casts);
        $this->assertSame(['kept'], \array_map(static fn (LogRecord $record): string => $record->body, $this->processor->records));
        $this->assertSame(1, $this->calls['attributes'], 'nothing built for a body that throws');
        $this->assertCount(1, $this->failures(), 'the first failure logged, the second counted');
        $this->assertStringContainsString('body failure', $this->failures()[0]);
    }

    #[Test]
    public function aStringableBodyThatThrowsIsThrownUnderRethrow(): void
    {
        $this->expectExceptionMessage('body failure');

        $this->psrLogger(rethrow: true)->info(new class implements \Stringable {
            public function __toString(): string
            {
                throw new \RuntimeException('body failure');
            }
        });
    }

    /**
     * Code of the site runs while the record is built (the cast of a body, the encoding of a context value). What it
     * logs then is dropped, as what a processor of the record logs: a body that logged a new body of its class would
     * otherwise never end.
     */
    #[Test]
    public function aStringableBodyThatLogsIsNotCalledBack(): void
    {
        $logger = $this->psrLogger();
        $body = new class ($logger) implements \Stringable {
            public int $casts = 0;

            public function __construct(private readonly LoggerInterface $logger)
            {
            }

            public function __toString(): string
            {
                ++$this->casts;
                $this->logger->info(new self($this->logger));

                return 'outer';
            }
        };

        $logger->warning($body);
        $logger->info('next');

        $this->assertSame(1, $body->casts);
        $this->assertSame(['outer', 'next'], \array_map(static fn (LogRecord $record): string => $record->body, $this->processor->records));
        $this->assertSame(2, $this->calls['isLogging'], 'the record logged from the body is stopped before the loop guard');
        $this->assertSame([], $this->failures());
    }

    #[Test]
    public function aContextValueThatLogsWhileItIsEncodedIsNotCalledBack(): void
    {
        $logger = $this->psrLogger();
        $value = new class ($logger) implements \JsonSerializable {
            public int $calls = 0;

            public function __construct(private readonly LoggerInterface $logger)
            {
            }

            public function jsonSerialize(): mixed
            {
                ++$this->calls;
                $this->logger->info('from the value', ['value' => new self($this->logger)]);

                return ['id' => 7];
            }
        };

        $logger->warning('outer', ['value' => $value]);
        $logger->info('next');

        $this->assertSame(1, $value->calls);
        $this->assertSame(['outer', 'next'], \array_map(static fn (LogRecord $record): string => $record->body, $this->processor->records));
        $this->assertSame(['value' => '{"id":7}'], $this->processor->records[0]->attributes->toArray());
        $this->assertSame([], $this->failures());
    }

    /**
     * The next record reaches the limits, which drop and count it before it is built: the re-entry flag raised for the
     * refused one came down.
     */
    #[Test]
    public function aRecordTheSizeBudgetRefusesStopsTheNextOneBeforeItIsBuilt(): void
    {
        $limits = new LogRecordLimits(sizeLimit: 600);
        $logger = $this->psrLogger(limits: $limits, isCounting: true);

        $logger->info(\str_repeat('a', 700));
        $logger->info('next');

        $this->assertSame([], $this->processor->records);
        $this->assertSame(['attributes' => 1, 'exceptions' => 0, 'isLogging' => 2], $this->calls);
        $this->assertSame(2, $limits->getDroppedCount());
    }

    #[Test]
    public function emitDoesNothingWithoutALoggerOrAProcessor(): void
    {
        $this->psrLogger(hasLogger: false)->emit(Severity::Fatal, 'FATAL', 'message', ['a' => 1], new \RuntimeException());
        $this->logger = new Logger();
        $this->psrLogger()->emit(Severity::Fatal, 'FATAL', 'message', ['a' => 1], new \RuntimeException());

        $this->assertSame(['attributes' => 0, 'exceptions' => 0, 'isLogging' => 0], $this->calls, 'not even the loop guard is asked');
        $this->assertSame([], $this->failures());
    }

    #[Test]
    public function aProcessorEmittingHereIsNotCalledBack(): void
    {
        $echo = new class implements LogRecordProcessorInterface {
            public int $calls = 0;

            public ?PsrLogger $logger = null;

            public function onEmit(LogRecord $record): void
            {
                ++$this->calls;
                $this->logger?->emit(Severity::Warn, 'WARNING', 'from the processor: ' . $record->body, scopeName: 'echo');
            }

            public function forceFlush(): void
            {
            }
        };
        $this->logger->addLogRecordProcessor($echo);
        $logger = $this->psrLogger();
        $echo->logger = $logger;

        $logger->emit(Severity::Info, 'INFO', 'first', scopeName: 'app');

        $this->assertSame(1, $echo->calls);
        $this->assertSame(1, $this->calls['isLogging'], 'stopped before the loop guard');
        $this->assertSame(['first'], \array_map(static fn (LogRecord $record): string => $record->body, $this->processor->records));
    }

    #[Test]
    public function emitDropsARecordWhileThePackageLogsBeforeTheLimitsAreAsked(): void
    {
        $limits = new LogRecordLimits(recordCountLimit: 0);
        $logger = $this->psrLogger(limits: $limits, isCounting: true);
        $this->isLogging = true;

        $logger->emit(Severity::Error, 'ERROR', 'message', ['a' => 1], new \RuntimeException());

        $this->assertSame(['attributes' => 0, 'exceptions' => 0, 'isLogging' => 1], $this->calls);
        $this->assertSame(0, $limits->getDroppedCount(), 'the guard comes first: nothing is counted');
    }

    #[Test]
    public function emitDropsARecordOnceTheLimitsAreFullBeforeBuildingAnything(): void
    {
        $limits = new LogRecordLimits(recordCountLimit: 0);
        $logger = $this->psrLogger(limits: $limits, isCounting: true);

        $logger->emit(Severity::Error, 'ERROR', 'message', ['a' => 1], new \RuntimeException());

        $this->assertSame(['attributes' => 0, 'exceptions' => 0, 'isLogging' => 1], $this->calls);
        $this->assertSame(1, $limits->getDroppedCount());
        $this->assertSame([], $this->processor->records);
    }

    /** Body 'x', no attribute: 513 bytes without a scope name, three more with 'app'. */
    #[Test]
    public function theScopeNameCountsInTheSizeBudget(): void
    {
        $dropped = new LogRecordLimits(sizeLimit: 515);
        $this->psrLogger(limits: $dropped, isCounting: true)->emit(Severity::Info, 'INFO', 'x', scopeName: 'app');
        $this->assertSame([], $this->processor->records);
        $this->assertSame(1, $dropped->getDroppedCount());

        $kept = new LogRecordLimits(sizeLimit: 515);
        $this->psrLogger(limits: $kept, isCounting: true)->emit(Severity::Info, 'INFO', 'x', scopeName: 'ap');
        $this->assertSame('ap', $this->record()->scopeName, 'exactly the budget');
        $this->assertSame(0, $kept->getDroppedCount());
    }

    #[Test]
    public function aScopeNameIsNeverCutAndAHugeOneDropsItsRecord(): void
    {
        $limits = new LogRecordLimits();
        $logger = $this->psrLogger(limits: $limits, isCounting: true);

        $logger->emit(Severity::Info, 'INFO', 'kept', scopeName: \str_repeat('c', 100_000));
        $logger->emit(Severity::Info, 'INFO', 'dropped', scopeName: \str_repeat('c', LogRecordLimits::SIZE_LIMIT));

        $this->assertSame(1, $limits->getDroppedCount());
        $this->assertSame(\str_repeat('c', 100_000), $this->record()->scopeName, 'whole');
    }

    #[Test]
    public function isEnabledAsksForALoggerWithAProcessor(): void
    {
        $this->assertFalse($this->psrLogger(hasLogger: false)->isEnabled(), 'the inert logger');
        $enabled = $this->psrLogger();
        $this->assertTrue($enabled->isEnabled());
        $this->processor->forceFlush();
        $this->assertTrue($enabled->isEnabled(), 'after a flush too: the final step changes nothing');

        $this->logger = new Logger();
        $logger = $this->psrLogger();
        $this->assertFalse($logger->isEnabled(), 'no processor');
        $this->logger->addLogRecordProcessor($this->processor);
        $this->assertTrue($logger->isEnabled(), 'a processor added later');
        $this->assertSame(['attributes' => 0, 'exceptions' => 0, 'isLogging' => 0], $this->calls);
    }

    /**
     * Each level against each minimum: recorded when the level comes at or after the minimum in PSR-3's order, the
     * order levels() lists them in, read from that list and not from the severities.
     *
     * @return iterable<string, array{string, Severity, bool}>
     */
    public static function levelsAndMinimums(): iterable
    {
        $levels = \array_values(\iterator_to_array(self::levels()));
        $names = \array_keys(\iterator_to_array(self::levels()));
        foreach ($levels as $position => [$level]) {
            foreach ($levels as $minimumPosition => [, $minimum]) {
                yield $names[$position] . ' at ' . $names[$minimumPosition] => [$level, $minimum, $position >= $minimumPosition];
            }
        }
    }

    #[Test]
    #[DataProvider('levelsAndMinimums')]
    public function aLevelBelowTheMinimumDoesNothing(string $level, Severity $minimum, bool $isRecorded): void
    {
        $this->psrLogger(minimumSeverity: $minimum)->log($level, 'message', ['exception' => new \RuntimeException()]);

        $this->assertCount($isRecorded ? 1 : 0, $this->processor->records);
        $this->assertSame($isRecorded ? 1 : 0, $this->calls['isLogging'], 'below the minimum, not even the guard is asked');
    }

    /** @return iterable<string, array{Severity}> */
    public static function minimums(): iterable
    {
        yield 'the lowest' => [Severity::Debug];
        yield 'the highest' => [Severity::Fatal];
    }

    #[Test]
    #[DataProvider('minimums')]
    public function anUnknownLevelThrowsWhateverTheMinimum(Severity $minimum): void
    {
        foreach ([$this->psrLogger(minimumSeverity: $minimum), $this->psrLogger(hasLogger: false, minimumSeverity: $minimum)] as $logger) {
            try {
                $logger->log('verbose', 'message');
                $this->fail('An unknown level must throw.');
            } catch (InvalidLogLevelException) {
            }
        }
        $this->assertSame([], $this->processor->records);
    }

    #[Test]
    public function emitReadsNoMinimum(): void
    {
        $logger = $this->psrLogger(minimumSeverity: Severity::Fatal);

        $logger->debug('below');
        $logger->emit(Severity::Debug, 'DEBUG', 'a record of another place');

        $this->assertSame('a record of another place', $this->record()->body);
    }

    #[Test]
    public function aThrowableUnderExceptionLeavesTheContextOtherKeysStay(): void
    {
        $throwable = new \RuntimeException('Payment refused');
        $context = ['order' => 12, 'exception' => $throwable, 'exception.type' => 'Given', 'url.full' => 'https://u:p@shop.test/?key=x'];

        $this->psrLogger()->error('Checkout failed', $context);

        $record = $this->record();
        $this->assertSame(\RuntimeException::class, $record->exception?->type);
        $this->assertSame(['order' => 12, 'exception.type' => 'Given', 'url.full' => 'https://REDACTED:REDACTED@shop.test/?key=REDACTED'], $record->attributes->toArray());
        $this->assertSame($throwable, $context['exception'], 'the caller\'s array is left as it is');
    }

    /**
     * A context with 100,000 entries is about 5 MB of hash table: a copy shows in memory_get_usage(), read while the
     * attribute rule runs. None without a throwable; one with it, which proves the measure sees a copy.
     */
    #[Test]
    public function theContextIsCopiedOnlyToTakeAThrowableOut(): void
    {
        $context = [];
        for ($index = 0; $index < 100_000; ++$index) {
            $context['key.' . $index] = $index;
        }
        $during = 0;
        $logger = $this->psrLogger(attributes: static function (array $values) use (&$during): Attributes {
            $during = \memory_get_usage();

            return Attributes::create();
        });

        // Cycles earlier tests left would be collected inside a measure and lower it.
        \gc_collect_cycles();
        $before = \memory_get_usage();
        $logger->info('message', $context);
        $withoutThrowable = $during - $before;
        $context['exception'] = new \RuntimeException();
        \gc_collect_cycles();
        $before = \memory_get_usage();
        $logger->info('message', $context);
        $withThrowable = $during - $before;

        $this->assertLessThan(1024 * 1024, $withoutThrowable, 'the context passed on as it is');
        $this->assertGreaterThan(1024 * 1024, $withThrowable);
        $this->assertCount(2, $this->processor->records);
    }
}
