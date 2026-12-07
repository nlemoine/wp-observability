<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\ExceptionDataFactory;
use n5s\WpObservability\Collector\LogCollector;
use n5s\WpObservability\Logs\Logger;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\LogRecordProcessorInterface;
use n5s\WpObservability\Logs\PsrLogger;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\ContextAttributes;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Tests\Support\RecordingLogRecordProcessor;
use n5s\WpObservability\Trace\AttributesFactory;
use n5s\WpObservability\Trace\ExceptionData;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The action fired through RecordingHooks, which passes a callback at most its accepted arguments, as WP_Hook does.
 * RecordingHooks does not wrap a callback in Rescue as the seam does: a throw from the collector would reach the test.
 * What the PSR-3 logger's Rescue logs is read from $logged, so "nothing" means no record, no log and no throw.
 */
final class LogCollectorTest extends TestCase
{
    private const int T0 = 10_000_000_000;

    private const string LOG = 'wp_observability/log';

    private RecordingHooks $hooks;

    private Tracer $tracer;

    private Logger $logger;

    private RecordingLogRecordProcessor $processor;

    private TestLogger $logged;

    private bool $isLogging = false;

    protected function setUp(): void
    {
        $this->hooks = new RecordingHooks();
        $clock = new TestClock(self::T0);
        $this->tracer = new Tracer($clock, TraceId::generate(), true);
        $this->tracer->startSpan('GET', startEpochNanos: self::T0);
        $this->logger = new Logger();
        $this->processor = new RecordingLogRecordProcessor();
        $this->logger->addLogRecordProcessor($this->processor);
        $this->logged = new TestLogger();
    }

    private function collector(Severity $minimumSeverity = Severity::Debug, bool $hasLogger = true): void
    {
        $exceptions = new ExceptionDataFactory();
        $psrLogger = new PsrLogger(
            new Rescue($this->logged),
            new TestClock(self::T0),
            // The context rule the boot gives the PSR-3 logger.
            (new AttributesFactory())->createFromContext(...),
            static fn (\Throwable $throwable): ExceptionData => $exceptions->createFromThrowable($throwable, 16),
            $hasLogger ? $this->logger : null,
            $this->tracer,
            fn (): bool => $this->isLogging,
            minimumSeverity: $minimumSeverity,
        );
        (new LogCollector($this->hooks, $psrLogger))->register($this->tracer);
    }

    private function log(mixed ...$arguments): void
    {
        $this->hooks->fire(self::LOG, null, ...$arguments);
    }

    private function record(): LogRecord
    {
        $this->assertCount(1, $this->processor->records);

        return $this->processor->records[0];
    }

    private function assertNothing(): void
    {
        $this->assertSame([], $this->processor->records, 'no record');
        $this->assertSame([], $this->logged->records, 'no log');
    }

    private function stringable(string $text): \Stringable
    {
        return new readonly class ($text) implements \Stringable {
            public function __construct(private string $text)
            {
            }

            public function __toString(): string
            {
                return $this->text;
            }
        };
    }

    #[Test]
    public function itListensFirstOnTheActionWithThreeArguments(): void
    {
        $this->collector();

        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities(self::LOG));
        $this->assertSame([3], $this->hooks->acceptedArgs(self::LOG));
    }

    #[Test]
    public function aCallWithThreeArgumentsIsOneRecordOfThePsrLogger(): void
    {
        $this->collector();

        $this->log('warning', 'Payment {id} refused', ['order.id' => 7, 'gateway' => 'stripe']);

        $record = $this->record();
        $this->assertSame(Severity::Warn, $record->severity);
        $this->assertSame('warning', $record->severityText);
        $this->assertSame('Payment {id} refused', $record->body, 'no placeholder replaced');
        $this->assertSame(['order.id' => 7, 'gateway' => 'stripe'], $record->attributes->toArray());
        $this->assertSame(self::T0, $record->epochNanos);
        $this->assertNull($record->eventName);
        $this->assertNull($record->exception);
        $this->assertNull($record->scopeName, 'the package\'s scope');
        $this->assertEquals($this->tracer->getSpanContext()?->traceId, $record->traceId, 'the trace context of the moment');
        $this->assertEquals($this->tracer->getSpanContext()?->spanId, $record->spanId);
        $this->assertSame([], $this->logged->records);
    }

    #[Test]
    public function aCallWithTwoArgumentsHasNoContext(): void
    {
        $this->collector();

        $this->log('info', 'Cache warmed');

        $record = $this->record();
        $this->assertSame('Cache warmed', $record->body);
        $this->assertSame([], $record->attributes->toArray());
    }

    #[Test]
    public function aCallWithMoreThanThreeArgumentsReadsTheFirstThree(): void
    {
        $this->collector();

        $this->log('info', 'Cache warmed', ['keys' => 3], 'a fourth', ['a fifth']);

        $this->assertSame(['keys' => 3], $this->record()->attributes->toArray());
    }

    /** @return iterable<string, list<mixed>> */
    public static function callsWithoutAMessage(): iterable
    {
        yield 'no argument' => [];
        // do_action() without an argument passes an empty string as the first one.
        yield 'the empty string do_action() passes' => [''];
        yield 'a level alone' => ['error'];
    }

    /** @param list<mixed> $arguments */
    #[Test]
    #[DataProvider('callsWithoutAMessage')]
    public function aCallWithoutAMessageDoesNothing(mixed ...$arguments): void
    {
        $this->collector();

        $this->log(...$arguments);

        $this->assertNothing();
    }

    /** @return iterable<string, array{mixed}> */
    public static function unknownLevels(): iterable
    {
        yield 'another word' => ['verbose'];
        yield 'an empty string' => [''];
        yield 'padded' => [' error'];
        yield 'Monolog\'s name of a level it has and PSR-3 not' => ['trace'];
        yield 'Monolog\'s number' => [300];
        yield 'Monolog\'s number as a string' => ['300'];
        yield 'a float' => [4.0];
        yield 'a bool' => [true];
        yield 'null' => [null];
        yield 'an array' => [['error']];
        yield 'an object' => [new \stdClass()];
        yield 'an enum' => [Severity::Error];
    }

    #[Test]
    #[DataProvider('unknownLevels')]
    public function aLevelThatIsNoneOfTheEightDoesNothing(mixed $level): void
    {
        $this->collector();

        $this->log($level, 'message', ['a' => 1]);

        $this->assertNothing();
    }

    /** @return iterable<string, array{mixed, Severity, string}> */
    public static function levels(): iterable
    {
        yield 'debug' => ['debug', Severity::Debug, 'debug'];
        yield 'info' => ['info', Severity::Info, 'info'];
        yield 'notice' => ['notice', Severity::Info2, 'notice'];
        yield 'warning' => ['warning', Severity::Warn, 'warning'];
        yield 'error' => ['error', Severity::Error, 'error'];
        yield 'critical' => ['critical', Severity::Error2, 'critical'];
        yield 'alert' => ['alert', Severity::Error3, 'alert'];
        yield 'emergency' => ['emergency', Severity::Fatal, 'emergency'];
        yield 'in upper case' => ['WARNING', Severity::Warn, 'warning'];
        yield 'capitalized' => ['Error', Severity::Error, 'error'];
    }

    #[Test]
    #[DataProvider('levels')]
    public function eachOfTheEightLevelsInAnyCaseIsARecord(string $level, Severity $severity, string $text): void
    {
        $this->collector();

        $this->log($level, 'message');

        $this->assertSame([$severity, $text], [$this->record()->severity, $this->record()->severityText]);
    }

    /** The level is read as the Monolog handler reads a level name: a string alone, no code of the site run. */
    #[Test]
    public function aStringableLevelDoesNothingAndIsNeverCast(): void
    {
        $this->collector();
        $level = new class implements \Stringable {
            public int $calls = 0;

            public function __toString(): string
            {
                ++$this->calls;

                return 'NOTICE';
            }
        };

        $this->log($level, 'message');

        $this->assertNothing();
        $this->assertSame(0, $level->calls);
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidMessages(): iterable
    {
        yield 'null' => [null];
        yield 'an integer' => [42];
        yield 'a float' => [4.2];
        yield 'a bool' => [false];
        yield 'an array' => [['message']];
        yield 'an object without __toString()' => [new \stdClass()];
        yield 'a closure' => [static fn (): string => 'message'];
        yield 'an enum' => [Severity::Error];
    }

    #[Test]
    #[DataProvider('invalidMessages')]
    public function aMessageThatIsNeitherAStringNorAStringableDoesNothing(mixed $message): void
    {
        $this->collector();

        $this->log('error', $message, ['a' => 1]);

        $this->assertNothing();
    }

    #[Test]
    public function aStringableMessageIsCastIntoTheBody(): void
    {
        $this->collector();

        $this->log('info', $this->stringable('from an object'));

        $this->assertSame('from an object', $this->record()->body);
    }

    #[Test]
    public function aStringableMessageThatThrowsIsContainedByThePsrLoggersRescue(): void
    {
        $this->collector();
        $message = new class implements \Stringable {
            public function __toString(): string
            {
                throw new \RuntimeException('no text');
            }
        };

        $this->log('info', $message);

        $this->assertSame([], $this->processor->records);
        $this->assertCount(1, $this->logged->records, 'a failure inside emit(), logged as any');
    }

    /** RecordingHooks has no Rescue: a cast would reach the test. */
    #[Test]
    public function aStringableLevelThatWouldThrowDoesNothing(): void
    {
        $this->collector();
        $level = new class implements \Stringable {
            public function __toString(): string
            {
                throw new \RuntimeException('no level');
            }
        };

        $this->log($level, 'message');

        $this->assertNothing();
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidContexts(): iterable
    {
        yield 'null' => [null];
        yield 'a string' => ['order.id=7'];
        yield 'an integer' => [7];
        yield 'an object' => [(object) ['order.id' => 7]];
        yield 'an ArrayAccess' => [new \ArrayObject(['order.id' => 7, 'exception' => new \RuntimeException('boom')])];
    }

    #[Test]
    #[DataProvider('invalidContexts')]
    public function aContextThatIsNoArrayCountsAsNone(mixed $context): void
    {
        $this->collector();

        $this->log('error', 'message', $context);

        $record = $this->record();
        $this->assertSame([], $record->attributes->toArray());
        $this->assertNull($record->exception);
        $this->assertSame([], $this->logged->records);
    }

    #[Test]
    public function aThrowableUnderExceptionIsTheRecordsException(): void
    {
        $this->collector();

        $this->log('error', 'Payment failed', ['exception' => new \LogicException('declined'), 'order.id' => 7]);

        $record = $this->record();
        $this->assertSame(\LogicException::class, $record->exception?->type);
        $this->assertSame(['order.id' => 7], $record->attributes->toArray(), 'no exception attribute');
    }

    #[Test]
    public function anotherValueUnderExceptionIsAnOrdinaryEntry(): void
    {
        $this->collector();

        $this->log('error', 'Payment failed', ['exception' => 'declined']);

        $record = $this->record();
        $this->assertNull($record->exception);
        $this->assertSame(['exception' => 'declined'], $record->attributes->toArray());
    }

    #[Test]
    public function theMinimumLevelApplies(): void
    {
        $this->collector(Severity::Warn);

        $this->log('notice', 'below');
        $this->log('warning', 'at');
        $this->log('emergency', 'above');

        $this->assertSame(['at', 'above'], \array_map(static fn (LogRecord $record): string => $record->body, $this->processor->records));
        $this->assertSame([], $this->logged->records);
    }

    #[Test]
    public function nothingIsRecordedWithoutALogger(): void
    {
        $this->collector(hasLogger: false);

        $this->log('error', 'message');

        $this->assertNothing();
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $exported
     */
    #[Test]
    #[DataProviderExternal(ContextAttributes::class, 'contexts')]
    public function aContextExportsWhatEveryPlaceExports(array $context, array $exported): void
    {
        $this->collector();

        $this->log('info', 'message', $context);

        $this->assertSame($exported, $this->record()->attributes->toArray());
        $this->assertSame([], $this->logged->records);
    }

    /** Nothing is built either: the context is not encoded. A processor added later gets the calls that follow. */
    #[Test]
    public function nothingIsRecordedWithoutAProcessor(): void
    {
        $this->logger = new Logger();
        $this->collector();
        $value = new class implements \JsonSerializable {
            public int $calls = 0;

            public function jsonSerialize(): mixed
            {
                ++$this->calls;

                return ['id' => 7];
            }
        };

        $this->log('error', 'before', ['value' => $value]);
        $this->assertSame(0, $value->calls);
        $this->logger->addLogRecordProcessor($this->processor);
        $this->log('error', 'after', ['value' => $value]);

        $this->assertSame(['after'], \array_map(static fn (LogRecord $record): string => $record->body, $this->processor->records));
        $this->assertSame(1, $value->calls);
        $this->assertSame([], $this->logged->records);
    }

    #[Test]
    public function nothingIsRecordedWhileThePackageLogsIntoTheSitesLogger(): void
    {
        $this->collector();
        $this->isLogging = true;

        $this->log('error', 'message');

        $this->assertNothing();
    }

    #[Test]
    public function theActionFiredFromAProcessorOfTheRecordIsNotCalledBack(): void
    {
        $this->collector();
        $this->logger->addLogRecordProcessor(new class ($this->hooks) implements LogRecordProcessorInterface {
            public int $calls = 0;

            public function __construct(private readonly RecordingHooks $hooks)
            {
            }

            public function onEmit(LogRecord $record): void
            {
                ++$this->calls;
                $this->hooks->fire('wp_observability/log', null, 'error', 'from the processor');
            }

            public function forceFlush(): void
            {
            }
        });

        $this->log('error', 'message');

        $this->assertSame(['message'], \array_map(static fn (LogRecord $record): string => $record->body, $this->processor->records));
        $this->assertSame([], $this->logged->records);
    }

    #[Test]
    public function theOtherCallbacksOfTheActionRunWithTheirArguments(): void
    {
        $received = [];
        $this->hooks->addAction(self::LOG, static function (mixed ...$arguments) use (&$received): void {
            $received[] = $arguments;
        }, 10, 3);
        $this->collector();

        $this->log('info', 'message', ['a' => 1]);

        $this->assertSame([['info', 'message', ['a' => 1]]], $received);
        $this->assertCount(1, $this->processor->records);
    }
}
