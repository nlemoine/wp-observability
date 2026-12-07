<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Monolog;

use ColinODell\PsrTestLogger\TestLogger;
use Monolog\ErrorHandler as MonologErrorHandler;
use Monolog\Handler\TestHandler;
use Monolog\Logger as MonologLogger;
use Monolog\LogRecord as MonologRecord;
use Monolog\ResettableInterface;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\Collectors;
use n5s\WpObservability\Collector\CustomCollector;
use n5s\WpObservability\Collector\ErrorCollector;
use n5s\WpObservability\Collector\ExceptionDataFactory;
use n5s\WpObservability\ErrorHandler\ErrorHandler;
use n5s\WpObservability\Logs\Logger;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\LogRecordLimits;
use n5s\WpObservability\Logs\LogRecordProcessorInterface;
use n5s\WpObservability\Logs\PsrLogger;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Monolog\Handler;
use n5s\WpObservability\Monolog\TraceContextProcessor;
use n5s\WpObservability\Observability;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Fixtures\Monolog\UntypedDatetime;
use n5s\WpObservability\Tests\Support\ContextAttributes;
use n5s\WpObservability\Tests\Support\ErrorHandlerState;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Tests\Support\RecordingLogRecordProcessor;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\AttributesFactory;
use n5s\WpObservability\Trace\ExceptionData;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

// phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler, WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- the handler stacks and the mask are what the paths of the error capture drive.

/**
 * The Monolog handler on real Monolog loggers, with a TestHandler below it, records read through array access only, so
 * the same tests run on both majors: Monolog 2 in the main suite, 3 in the monolog-3 CI job, without WordPress and
 * without Mantle. The package side is wired as a boot wires it (one Rescue, the PSR-3 logger sharing its bounds with
 * recordException(), the real ErrorCollector and, for the paths that need them, the package's error handlers). A record
 * Monolog 3's LogRecord cannot carry (a missing key, a field of another type) is a Monolog 2 array, skipped under 3.
 */
final class HandlerTest extends TestCase // phpcs:ignore Syde.Classes.PropertyLimit.TooManyProperties -- the wiring of a boot and the handler stacks to restore.
{
    private const int T0 = 10_000_000_000;

    private TestClock $clock;

    private Tracer $tracer;

    private RecordingProcessor $spans;

    private Logger $logger;

    private RecordingLogRecordProcessor $records;

    /** The Monolog handler below the package's on every logger of these tests. */
    private TestHandler $below;

    /** What Rescue logs, unless a test gives it a Monolog logger. */
    private TestLogger $logged;

    private ?ErrorCollector $errors = null;

    private int $errorReporting;

    /** @var list<callable> */
    private array $errorHandlers = [];

    /** @var list<callable> */
    private array $exceptionHandlers = [];

    protected function setUp(): void
    {
        $this->errorHandlers = ErrorHandlerState::getErrorHandlers();
        $this->exceptionHandlers = ErrorHandlerState::getExceptionHandlers();
        $this->errorReporting = \error_reporting(\E_ALL);
        // Under the Mantle bootstrap the suite's own boot set the accessor: "before any boot" starts from none.
        Observability::set(null);
        $this->clock = new TestClock(self::T0);
        $this->spans = new RecordingProcessor();
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->spans);
        $this->tracer->startSpan('GET', SpanKind::Server, self::T0);
        $this->logger = new Logger();
        $this->records = new RecordingLogRecordProcessor();
        $this->logger->addLogRecordProcessor($this->records);
        $this->below = new TestHandler();
        $this->logged = new TestLogger();
    }

    protected function tearDown(): void
    {
        Observability::set(null);
        ErrorHandlerState::restore($this->errorHandlers, $this->exceptionHandlers);
        \error_reporting($this->errorReporting);
        // PHPUnit keeps every test object to the end of the run: thousands of records would stay with it.
        $this->records->records = [];
        $this->below->clear();
    }

    /**
     * The objects a boot wires for the site's records, as Bootstrap does: one Rescue, one LogRecordLimits shared by the
     * PSR-3 logger and recordException(), the PSR-3 logger reading the collector's loop guard, the frames of an error the
     * request survives.
     *
     * @param array{rescue?: Rescue, limits?: LogRecordLimits, logger?: Logger, errorHandler?: bool, bottom?: bool, errorLogger?: LoggerInterface, attributes?: \Closure(array<mixed>): Attributes} $options
     */
    private function observability(array $options = []): Observability
    {
        $rescue = $options['rescue'] ?? new Rescue($this->logged);
        $limits = $options['limits'] ?? new LogRecordLimits();
        $logger = $options['logger'] ?? $this->logger;
        $backtraces = new BacktraceFactory();
        $exceptions = new ExceptionDataFactory($backtraces);
        $handler = null;
        if ($options['errorHandler'] ?? false) {
            if ($options['bottom'] ?? true) {
                // A bottom handler of the test's own: nothing reaches PHP's output or PHPUnit's handler.
                \set_error_handler(static fn (): bool => true);
                \set_exception_handler(static fn (): null => null);
            }
            $handler = new ErrorHandler();
        }
        $this->errors = new ErrorCollector(new RecordingHooks(), $this->clock, $exceptions, $backtraces, $logger, $rescue, handler: $handler, errorLogger: $options['errorLogger'] ?? null, limits: $limits);
        $this->errors->register($this->tracer);
        $psrLogger = new PsrLogger(
            $rescue,
            $this->clock,
            $options['attributes'] ?? (new AttributesFactory())->createFromContext(...),
            static fn (\Throwable $throwable): ExceptionData => $exceptions->createFromThrowable($throwable, CustomCollector::FRAME_COUNT_LIMIT),
            $logger,
            $this->tracer,
            $this->errors->isLogging(...),
            $limits,
        );

        return new Observability($rescue, $this->clock, new Collectors(), new RecordingHooks(), $this->tracer, exceptions: $exceptions, logger: $logger, errors: $this->errors, psrLogger: $psrLogger);
    }

    /** An Observability as get() gives it before any boot: no tracer, no Logger. */
    private function inert(): Observability
    {
        return new Observability(new Rescue(), $this->clock, new Collectors(), new RecordingHooks());
    }

    private function monolog(Handler $handler, string $channel = 'app'): MonologLogger
    {
        return new MonologLogger($channel, [$handler, $this->below]);
    }

    private function record(): LogRecord
    {
        $this->assertCount(1, $this->records->records);

        return $this->records->records[0];
    }

    /** @return list<string> */
    private function bodies(): array
    {
        return \array_map(static fn (LogRecord $record): string => $record->body, $this->records->records);
    }

    /**
     * A record as the installed Monolog builds it: an array under Monolog 2, a LogRecord under 3.
     *
     * @param array<mixed> $context
     * @return array<mixed>|MonologRecord
     */
    private function createRecord(string $level = LogLevel::INFO, string $message = 'Order paid', array $context = [], string $channel = 'app'): array|MonologRecord
    {
        $handler = new TestHandler();
        (new MonologLogger($channel, [$handler]))->log($level, $message, $context);
        $record = $handler->getRecords()[0] ?? null;
        $this->assertNotNull($record);

        return $record;
    }

    /**
     * A Monolog 2 record built by hand, with fields replaced or missing; skipped under Monolog 3, whose typed LogRecord
     * cannot carry such a shape.
     *
     * @param array<string, mixed> $fields
     * @param list<string> $missing
     * @return array<mixed>
     */
    private function createMonolog2Record(array $fields = [], array $missing = []): array
    {
        $record = $this->createRecord();
        if (!\is_array($record)) {
            $this->markTestSkipped('Monolog 3\'s LogRecord types forbid this shape: only a Monolog 2 record, an array, carries it.');
        }
        foreach ($missing as $key) {
            unset($record[$key]);
        }

        return [...$record, ...$fields];
    }

    /** A Monolog processor replacing one field of every record, in the form of the installed Monolog. */
    private static function replacing(string $field, mixed $value): \Closure
    {
        return static function (array|MonologRecord $record) use ($field, $value): array|MonologRecord {
            if (\is_array($record)) {
                $record[$field] = $value;

                return $record;
            }

            return $record->with(...[$field => $value]);
        };
    }

    /** A throwable thrown $depth calls deep. */
    private static function deep(int $depth): \RuntimeException
    {
        return $depth === 0 ? new \RuntimeException('Card declined') : self::deep($depth - 1);
    }

    /** Gives an error to the error handler on top, as PHP does. */
    private function error(int $level, string $message): void
    {
        $top = \set_error_handler(static fn (): bool => false);
        \restore_error_handler();
        $this->assertIsCallable($top);
        $top($level, $message, '/srv/www/file.php', 10);
    }

    /** Gives a throwable to the exception handler on top, as PHP does for one no code caught. */
    private function uncaught(\Throwable $throwable): void
    {
        $top = \set_exception_handler(static fn (): null => null);
        \restore_exception_handler();
        $this->assertIsCallable($top);
        $top($throwable);
    }

    /** Ends the collector and the tracer, as the final step does, and returns the root as exported. */
    private function finish(): SpanData
    {
        $this->errors?->end();
        $this->tracer->end();
        $root = $this->spans->get('GET');
        $this->assertInstanceOf(SpanData::class, $root);

        return $root;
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

    // The mapping.

    /** @return iterable<string, array{string, Severity, string}> */
    public static function levels(): iterable
    {
        yield 'debug' => [LogLevel::DEBUG, Severity::Debug, 'DEBUG'];
        yield 'info' => [LogLevel::INFO, Severity::Info, 'INFO'];
        yield 'notice' => [LogLevel::NOTICE, Severity::Info2, 'NOTICE'];
        yield 'warning' => [LogLevel::WARNING, Severity::Warn, 'WARNING'];
        yield 'error' => [LogLevel::ERROR, Severity::Error, 'ERROR'];
        yield 'critical' => [LogLevel::CRITICAL, Severity::Error2, 'CRITICAL'];
        yield 'alert' => [LogLevel::ALERT, Severity::Error3, 'ALERT'];
        yield 'emergency' => [LogLevel::EMERGENCY, Severity::Fatal, 'EMERGENCY'];
    }

    #[Test]
    #[DataProvider('levels')]
    public function eachLevelGivesItsSeverityAndTheNameMonologWrites(string $level, Severity $severity, string $text): void
    {
        Observability::set($this->observability());

        $this->monolog(new Handler())->{$level}('Order paid');

        $this->assertSame($severity, $this->record()->severity);
        $this->assertSame($text, $this->record()->severityText);
        $this->assertNull($this->record()->eventName);
    }

    #[Test]
    public function theBodyIsTheRawMessageWithItsPlaceholdersAsWritten(): void
    {
        Observability::set($this->observability());

        $this->monolog(new Handler())->info('Order {id} paid by {user}', ['id' => 12]);

        $this->assertSame('Order {id} paid by {user}', $this->record()->body);
        $this->assertSame(['id' => 12], $this->record()->attributes->toArray());
    }

    #[Test]
    public function theChannelIsTheScopeName(): void
    {
        Observability::set($this->observability());

        $this->monolog(new Handler(), 'payments')->info('Order paid');

        $this->assertSame('payments', $this->record()->scopeName);
    }

    #[Test]
    public function anEmptyChannelGivesThePackageScope(): void
    {
        Observability::set($this->observability());

        $this->monolog(new Handler(), '')->info('Order paid');

        $this->assertNull($this->record()->scopeName);
    }

    #[Test]
    public function aLongChannelIsKeptWhole(): void
    {
        Observability::set($this->observability());
        $channel = \str_repeat('c', 100_000);

        $this->monolog(new Handler(), $channel)->info('Order paid');

        $this->assertSame($channel, $this->record()->scopeName);
    }

    #[Test]
    public function oneMonologHandlerOnTwoLoggersGivesTwoScopes(): void
    {
        Observability::set($this->observability());
        $handler = new Handler();

        $this->monolog($handler, 'payments')->info('Order paid');
        $this->monolog($handler, 'mail')->info('Receipt sent');

        $this->assertSame(['payments', 'mail'], \array_map(static fn (LogRecord $record): ?string => $record->scopeName, $this->records->records));
    }

    #[Test]
    public function theTimeIsTheDatetimeMonologWrote(): void
    {
        Observability::set($this->observability());

        $this->monolog(new Handler())->info('Order paid');

        $datetime = $this->below->getRecords()[0]['datetime'];
        $this->assertInstanceOf(\DateTimeInterface::class, $datetime);
        $this->assertSame((int) $datetime->format('U') * 1_000_000_000 + (int) $datetime->format('u') * 1_000, $this->record()->epochNanos);
        $this->assertGreaterThan(self::T0, $this->record()->epochNanos, 'not the clock');
    }

    /** @return iterable<string, array{string, int}> */
    public static function datetimes(): iterable
    {
        yield 'microseconds' => ['@1700000000.123456', 1_700_000_000_123_456_000];
        yield 'the epoch' => ['@0', 0];
        yield 'another time zone' => ['2023-11-14 23:13:20.5 +01:00', 1_700_000_000_500_000_000];
        yield 'the last nanosecond count an int holds' => ['@9223372036.854775', 9_223_372_036_854_775_000];
        yield 'one microsecond past it' => ['@9223372036.854776', self::T0];
        yield 'a second past it' => ['@9223372037', self::T0];
        yield 'far in the future' => ['9999-12-31 23:59:59.999999 UTC', self::T0];
        yield 'half a second before the epoch' => ['1969-12-31 23:59:59.5 UTC', self::T0];
        yield 'before the epoch' => ['1900-01-01 00:00:00 UTC', self::T0];
    }

    #[Test]
    #[DataProvider('datetimes')]
    public function aPlainDatetimeGivesItsTimeOrTheClock(string $datetime, int $epochNanos): void
    {
        Observability::set($this->observability());
        $logger = $this->monolog(new Handler());
        $logger->pushProcessor(self::replacing('datetime', new \DateTimeImmutable($datetime)));

        $logger->info('Order paid');

        $this->assertSame($epochNanos, $this->record()->epochNanos);
    }

    #[Test]
    public function aDatetimeWhoseMethodsThrowTakesTheClock(): void
    {
        Observability::set($this->observability());
        $logger = $this->monolog(new Handler());
        $logger->pushProcessor(self::replacing('datetime', new class ('@1700000000') extends \DateTimeImmutable {
            public function getTimestamp(): int
            {
                throw new \LogicException('site code');
            }
        }));

        $logger->info('Order paid');

        $this->assertSame(self::T0, $this->record()->epochNanos);
        $this->assertSame([], $this->logged->records, 'nothing failed');
    }

    /** @return iterable<string, array{mixed, mixed, int}> what getTimestamp() and format('u') return, and the time */
    public static function datetimeReturns(): iterable
    {
        yield 'microseconds past what an int holds' => [1_700_000_000, '99999999999999999999', self::T0];
        yield 'microseconds with an exponent' => [1_700_000_000, '1e30', self::T0];
        yield 'a million microseconds' => [1_700_000_000, '1000000', self::T0];
        yield 'microseconds below zero' => [1_700_000_000, '-1', self::T0];
        yield 'microseconds that are no string' => [1_700_000_000, 12, self::T0];
        yield 'seconds as a float' => [1.7e9, '000000', self::T0];
        yield 'seconds that are no number' => ['soon', '000000', self::T0];
        yield 'the last microsecond of a second' => [1_700_000_000, '999999', 1_700_000_000_999_999_000];
        yield 'no microsecond' => [1_700_000_000, '000000', 1_700_000_000_000_000_000];
    }

    /**
     * A subclass declared without the tentative return types may return anything: the Monolog handler throws none of
     * it into the call that logged, and a time it cannot read is the clock's.
     */
    #[Test]
    #[DataProvider('datetimeReturns')]
    public function aDatetimeReturningWhatNoDateHoldsTakesTheClock(mixed $seconds, mixed $microseconds, int $epochNanos): void
    {
        require_once __DIR__ . '/../../fixtures/monolog/datetime.php';
        Observability::set($this->observability());
        $logger = $this->monolog(new Handler());
        $datetime = new UntypedDatetime('@1700000000');
        $datetime->seconds = $seconds;
        $datetime->microseconds = $microseconds;
        $logger->pushProcessor(self::replacing('datetime', $datetime));

        $logger->info('Order paid');

        $this->assertSame($epochNanos, $this->record()->epochNanos);
        $this->assertSame([], $this->logged->records, 'nothing failed');
    }

    #[Test]
    public function aMutableDatetimeIsADatetimeToo(): void
    {
        Observability::set($this->observability());

        (new Handler())->handle($this->createMonolog2Record(['datetime' => new \DateTime('@1700000000.25')]));

        $this->assertSame(1_700_000_000_250_000_000, $this->record()->epochNanos);
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> */
    public static function noDatetimes(): iterable
    {
        yield 'missing' => [[], ['datetime']];
        yield 'a string' => [['datetime' => '2026-11-17 10:00:00'], []];
        yield 'a timestamp' => [['datetime' => 1_700_000_000], []];
        yield 'null' => [['datetime' => null], []];
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<string> $missing
     */
    #[Test]
    #[DataProvider('noDatetimes')]
    public function aRecordWithoutADatetimeTakesTheClock(array $fields, array $missing): void
    {
        Observability::set($this->observability());

        (new Handler())->handle($this->createMonolog2Record($fields, $missing));

        $this->assertSame(self::T0, $this->record()->epochNanos);
    }

    #[Test]
    public function theContextIsTheAttributesUnprefixed(): void
    {
        Observability::set($this->observability());

        $this->monolog(new Handler())->info('Order paid', ['order' => 12, 'paid' => true, 'items' => ['a', 'b']]);

        $this->assertSame(['order' => 12, 'paid' => true, 'items' => ['a', 'b']], $this->record()->attributes->toArray());
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $exported
     */
    #[Test]
    #[DataProviderExternal(ContextAttributes::class, 'contexts')]
    public function aContextExportsWhatEveryPlaceExports(array $context, array $exported): void
    {
        Observability::set($this->observability());

        // Alone on its logger: the TestHandler's formatter calls the throwing jsonSerialize() and lets it out, Monolog's
        // own behaviour.
        (new MonologLogger('app', [new Handler()]))->info('message', $context);

        $this->assertSame($exported, $this->record()->attributes->toArray());
        $this->assertSame([], $this->logged->records);
    }

    #[Test]
    public function aNestedValueAProcessorAddsToExtraIsItsJsonText(): void
    {
        Observability::set($this->observability());
        $logger = $this->monolog(new Handler());
        $logger->pushProcessor(self::replacing('extra', ['request' => ['id' => 'r-1', 'ip' => '203.0.113.7', 'headers' => ['accept' => 'text/html']]]));

        $logger->info('Order paid', ['order' => 12]);

        $this->assertSame(['order' => 12, 'request' => '{"id":"r-1","ip":"203.0.113.7","headers":{"accept":"text/html"}}'], $this->record()->attributes->toArray());
    }

    #[Test]
    public function aProcessorPushedOnItMasksANestedValueForThisTransportOnly(): void
    {
        Observability::set($this->observability());
        $handler = new Handler();
        $handler->pushProcessor(static function (array|MonologRecord $record): array|MonologRecord {
            $context = $record['context'];
            \assert(\is_array($context) && \is_array($context['user'] ?? null));
            $context['user']['email'] = '***';

            return self::replacing('context', $context)($record);
        });

        $this->monolog($handler)->info('Signed in', ['user' => ['id' => 7, 'email' => 'ann@example.com']]);

        $this->assertSame(['user' => '{"id":7,"email":"***"}'], $this->record()->attributes->toArray());
        $this->assertSame(['user' => ['id' => 7, 'email' => 'ann@example.com']], $this->below->getRecords()[0]['context'], 'the Monolog handler below still gets it');
    }

    #[Test]
    public function theContextWinsOverExtraAndItsEntriesComeFirst(): void
    {
        Observability::set($this->observability());
        $logger = $this->monolog(new Handler());
        $logger->pushProcessor(self::replacing('extra', ['request_id' => 'r-1', 'order' => 99]));

        $logger->info('Order paid', ['order' => 12, 'user' => 'u-1']);

        $this->assertSame(['order' => 12, 'user' => 'u-1', 'request_id' => 'r-1'], $this->record()->attributes->toArray());
    }

    #[Test]
    public function theFirst128EntriesAreTheContextsFirst(): void
    {
        Observability::set($this->observability());
        $context = [];
        for ($index = 0; $index < 100; ++$index) {
            $context['c' . $index] = $index;
        }
        $extra = [];
        for ($index = 0; $index < 50; ++$index) {
            $extra['e' . $index] = $index;
        }
        $logger = $this->monolog(new Handler());
        $logger->pushProcessor(self::replacing('extra', $extra));

        $logger->info('Order paid', $context);
        $logger->info('Order paid', [...$context, ...\array_combine(\array_map(static fn (int $index): string => 'd' . $index, \range(0, 29)), \range(0, 29))]);

        $keys = \array_keys($this->records->records[0]->attributes->toArray());
        $this->assertCount(128, $keys);
        $this->assertSame([...\array_keys($context), ...\array_slice(\array_keys($extra), 0, 28)], $keys);
        $keys = \array_keys($this->records->records[1]->attributes->toArray());
        $this->assertCount(128, $keys);
        $this->assertSame('d27', $keys[127], 'the context alone');
    }

    #[Test]
    public function theTraceContextKeysLeaveExtraOnly(): void
    {
        $observability = $this->observability();
        Observability::set($observability);
        $logger = $this->monolog(new Handler());
        $logger->pushProcessor(new TraceContextProcessor());

        $logger->info('Order paid');
        $logger->pushProcessor(self::replacing('extra', ['request_id' => 'r-1']));
        $logger->info('Order paid', ['trace_id' => 'theirs', 'span_id' => 'theirs too', 'trace_flags' => 'x']);

        $this->assertSame([], $this->records->records[0]->attributes->toArray(), 'an extra holding only the three keys');
        $this->assertSame(['trace_id' => 'theirs', 'span_id' => 'theirs too', 'trace_flags' => 'x', 'request_id' => 'r-1'], $this->records->records[1]->attributes->toArray());
        $this->assertSame($this->tracer->getTraceId()->toString(), $this->records->records[0]->traceId?->toString(), 'the record carries the ids natively');
        $extra = $this->below->getRecords()[0]['extra'];
        $this->assertIsArray($extra);
        $this->assertSame(['trace_id', 'span_id', 'trace_flags'], \array_keys($extra), 'the Monolog handler below still gets them');
    }

    #[Test]
    public function aThrowableUnderExceptionIsTheRecordsExceptionWith16Frames(): void
    {
        Observability::set($this->observability());
        $exception = self::deep(30);

        $this->monolog(new Handler())->error('Payment failed', ['exception' => $exception, 'order' => 12]);

        $record = $this->record();
        $this->assertSame(['order' => 12], $record->attributes->toArray());
        $this->assertInstanceOf(ExceptionData::class, $record->exception);
        $this->assertSame([\RuntimeException::class, 'Card declined'], [$record->exception->type, $record->exception->message]);
        $this->assertCount(16, $record->exception->frames);
        $this->assertNull($record->eventName);
        $this->assertSame($exception, $this->below->getRecords()[0]['context']['exception'], 'the Monolog handler below still gets it');
    }

    #[Test]
    public function theAttributeRuleNeverSeesTheThrowable(): void
    {
        $given = [];
        // What the rule is given, not what it keeps: a rule that encodes objects would export the throwable as {}.
        $attributes = static function (array $values) use (&$given): Attributes {
            $given[] = $values;

            return Attributes::create();
        };
        Observability::set($this->observability(['attributes' => $attributes]));

        $this->monolog(new Handler())->error('Payment failed', ['exception' => new \RuntimeException(), 'order' => 12]);

        $this->assertSame([['order' => 12]], $given);
    }

    #[Test]
    public function anotherValueUnderExceptionIsAnOrdinaryEntry(): void
    {
        Observability::set($this->observability());

        $this->monolog(new Handler())->error('Payment failed', ['exception' => 'timeout']);

        $this->assertSame(['exception' => 'timeout'], $this->record()->attributes->toArray());
        $this->assertNull($this->record()->exception);
    }

    #[Test]
    public function extrasExceptionIsNeitherTheRecordsExceptionNorWinsOverTheContexts(): void
    {
        Observability::set($this->observability());
        $logger = $this->monolog(new Handler());
        $logger->pushProcessor(self::replacing('extra', ['exception' => 'from extra', 'request_id' => 'r-1']));
        $other = $this->monolog(new Handler());
        $other->pushProcessor(self::replacing('extra', ['exception' => new \LogicException('from extra')]));

        $logger->error('Payment failed', ['exception' => new \RuntimeException('Card declined')]);
        $other->error('Payment failed');

        $this->assertSame(['request_id' => 'r-1'], $this->records->records[0]->attributes->toArray());
        $this->assertSame(\RuntimeException::class, $this->records->records[0]->exception?->type);
        $this->assertSame(['exception' => '{}'], $this->records->records[1]->attributes->toArray(), 'an object without public properties: neither its message nor its trace');
        $this->assertNull($this->records->records[1]->exception);
    }

    #[Test]
    public function integerKeysAreRefusedByTheAttributeRule(): void
    {
        Observability::set($this->observability());
        $logger = $this->monolog(new Handler());
        $logger->pushProcessor(self::replacing('extra', [0 => 'from extra', 'e' => 1]));

        $logger->info('Order paid', ['first', 'second', 'k' => 2]);

        $this->assertSame(['k' => 2, 'e' => 1], $this->record()->attributes->toArray());
    }

    #[Test]
    public function aContextOrAnExtraThatIsNoArrayCountsAsNone(): void
    {
        Observability::set($this->observability());

        (new Handler())->handle($this->createMonolog2Record(['context' => 'oops', 'extra' => ['e' => 1]]));
        (new Handler())->handle($this->createMonolog2Record(['context' => ['c' => 1], 'extra' => 'oops']));
        (new Handler())->handle($this->createMonolog2Record([], ['context', 'extra']));

        $this->assertSame([['e' => 1], ['c' => 1], []], \array_map(static fn (LogRecord $record): array => $record->attributes->toArray(), $this->records->records));
    }

    #[Test]
    public function theTraceContextIsTheOneOfTheMoment(): void
    {
        Observability::set($this->observability());
        $logger = $this->monolog(new Handler());

        $logger->info('before');
        $work = $this->tracer->startSpan('wp.rest.dispatch');
        $logger->info('inside');
        $work->end();

        $this->assertSame($this->tracer->getRootSpan()->getSpanId()->toString(), $this->records->records[0]->spanId?->toString());
        $this->assertSame($work->getSpanId()->toString(), $this->records->records[1]->spanId?->toString());
        $this->assertTrue($this->records->records[1]->sampled);
    }

    #[Test]
    public function aStringableMessageGivenByHandIsItsText(): void
    {
        Observability::set($this->observability());
        $message = new class implements \Stringable {
            public function __toString(): string
            {
                return 'Order paid';
            }
        };

        $this->assertFalse((new Handler())->handle($this->createMonolog2Record(['message' => $message])));

        $this->assertSame('Order paid', $this->record()->body);
    }

    #[Test]
    public function aStringableMessageThatThrowsIsContained(): void
    {
        Observability::set($this->observability());
        $message = new class implements \Stringable {
            public function __toString(): string
            {
                throw new \LogicException('site code');
            }
        };

        $this->assertTrue((new Handler(bubble: false))->handle($this->createMonolog2Record(['message' => $message])), 'taken: the package handled it');

        $this->assertSame([], $this->records->records);
        $this->assertCount(1, $this->logged->records, 'logged once by Rescue');
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> */
    public static function unhandledRecords(): iterable
    {
        yield 'a level name none of the eight' => [['level_name' => 'VERBOSE'], []];
        yield 'a level name missing' => [[], ['level_name']];
        yield 'a level name that is no string' => [['level_name' => 300], []];
        yield 'a message that is no string' => [['message' => 12], []];
        yield 'a message that is an array' => [['message' => ['Order paid']], []];
        yield 'a message missing' => [[], ['message']];
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<string> $missing
     */
    #[Test]
    #[DataProvider('unhandledRecords')]
    public function aRecordItCannotReadIsNotHandledWhateverBubbleSays(array $fields, array $missing): void
    {
        Observability::set($this->observability());

        $this->assertFalse((new Handler(bubble: false))->handle($this->createMonolog2Record($fields, $missing)));

        $this->assertSame([], $this->records->records);
        $this->assertSame([], $this->logged->records);
    }

    #[Test]
    public function aStringableLevelNameIsNotRead(): void
    {
        Observability::set($this->observability());
        $level = new class implements \Stringable {
            public int $calls = 0;

            public function __toString(): string
            {
                ++$this->calls;

                return 'WARNING';
            }
        };

        $this->assertFalse((new Handler(bubble: false))->handle($this->createMonolog2Record(['level_name' => $level])));

        $this->assertSame(0, $level->calls);
        $this->assertSame([], $this->records->records);
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> */
    public static function noChannels(): iterable
    {
        yield 'missing' => [[], ['channel']];
        yield 'an integer' => [['channel' => 12], []];
        yield 'a Stringable' => [['channel' => new class implements \Stringable {
            public function __toString(): string
            {
                return 'payments';
            }
        },], [],];
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<string> $missing
     */
    #[Test]
    #[DataProvider('noChannels')]
    public function aChannelThatIsNoStringGivesThePackageScope(array $fields, array $missing): void
    {
        Observability::set($this->observability());

        (new Handler())->handle($this->createMonolog2Record($fields, $missing));

        $this->assertNull($this->record()->scopeName);
    }

    // Level and bubble.

    #[Test]
    public function theDefaultsAreDebugAndBubbling(): void
    {
        $handler = new Handler();

        $this->assertSame(MonologLogger::toMonologLevel(LogLevel::DEBUG), $handler->getLevel());
        $this->assertTrue($handler->getBubble());
    }

    /** @return iterable<string, array{int|string}> */
    public static function warningLevels(): iterable
    {
        yield 'a Monolog name' => ['WARNING'];
        yield 'a PSR-3 name' => [LogLevel::WARNING];
        yield 'an integer' => [300];
    }

    #[Test]
    #[DataProvider('warningLevels')]
    public function aLevelIsGivenTheMonologWay(int|string $level): void
    {
        Observability::set($this->observability());
        $logger = $this->monolog(new Handler($level));

        $logger->info('below');
        $logger->warning('at');
        $logger->error('above');

        $this->assertSame(['at', 'above'], $this->bodies());
    }

    #[Test]
    public function setLevelChangesTheLevel(): void
    {
        Observability::set($this->observability());
        $handler = new Handler();
        $handler->setLevel(LogLevel::ERROR);

        $this->monolog($handler)->warning('below');

        $this->assertSame([], $this->records->records);
    }

    #[Test]
    public function aRecordBelowTheLevelIsNotHandledAndNotBuilt(): void
    {
        Observability::set($this->observability());
        $handler = new Handler(LogLevel::WARNING, false);
        $calls = 0;
        // Alone on its logger: Monolog runs the logger's processors only once a Monolog handler takes the record.
        $logger = new MonologLogger('app', [$handler]);
        $logger->pushProcessor(static function (array|MonologRecord $record) use (&$calls): array|MonologRecord {
            ++$calls;

            return $record;
        });

        $logger->info('below');

        $this->assertSame(0, $calls);
        $this->assertFalse($handler->isHandling($this->createRecord()));
        $this->assertFalse($handler->handle($this->createRecord()), 'not handled, whatever bubble says');
        $this->assertSame([], $this->records->records);
    }

    #[Test]
    public function bubbleFalseStopsTheMonologHandlersBelow(): void
    {
        Observability::set($this->observability());

        $this->monolog(new Handler(bubble: false))->info('Order paid');

        $this->assertCount(1, $this->records->records);
        $this->assertSame([], $this->below->getRecords());
    }

    #[Test]
    public function bubbleTrueLetsThemRun(): void
    {
        Observability::set($this->observability());

        $this->monolog(new Handler())->info('Order paid');

        $this->assertCount(1, $this->records->records);
        $this->assertCount(1, $this->below->getRecords());
    }

    #[Test]
    public function aRecordTheBoundsDroppedStillStopsThemUnderBubbleFalse(): void
    {
        Observability::set($this->observability(['limits' => new LogRecordLimits(0)]));

        $this->assertTrue((new Handler(bubble: false))->handle($this->createRecord()));

        $this->assertSame([], $this->records->records);
    }

    // Not enabled.

    /** @return iterable<string, array{string, bool}> */
    public static function noReceivers(): iterable
    {
        foreach (['no boot' => 'none', 'an inert object' => 'inert', 'no log record processor' => 'no processor', 'an inert object given' => 'inert given'] as $name => $state) {
            yield $name . ', bubbling' => [$state, true];
            yield $name . ', not bubbling' => [$state, false];
        }
    }

    #[Test]
    #[DataProvider('noReceivers')]
    public function aRecordNobodyReceivesGoesOnBelowWhateverBubbleSays(string $state, bool $bubble): void
    {
        match ($state) {
            'inert' => Observability::set($this->inert()),
            'no processor' => Observability::set($this->observability(['logger' => new Logger()])),
            'inert given' => Observability::set($this->observability()),
            default => null,
        };
        $handler = new Handler(bubble: $bubble, observability: $state === 'inert given' ? $this->inert() : null);

        $this->monolog($handler)->error('Payment failed', ['exception' => new \RuntimeException()]);

        $this->assertFalse($handler->isHandling($this->createRecord()));
        $this->assertFalse($handler->handle($this->createRecord()));
        $this->assertCount(1, $this->below->getRecords());
        $this->assertSame([], $this->records->records);
    }

    /** @return iterable<string, array{bool}> */
    public static function bubbles(): iterable
    {
        yield 'bubbling' => [true];
        yield 'not bubbling' => [false];
    }

    #[Test]
    #[DataProvider('bubbles')]
    public function anObservabilityGivenReplacesTheAccessor(bool $bubble): void
    {
        Observability::set($this->inert());

        $this->assertSame(!$bubble, (new Handler(bubble: $bubble, observability: $this->observability()))->handle($this->createRecord()));

        $this->assertCount(1, $this->records->records);
    }

    #[Test]
    public function oneBuiltBeforeTheBootRecordsAfterIt(): void
    {
        $logger = $this->monolog(new Handler());
        $logger->info('before the boot');
        Observability::set($this->observability());

        $logger->info('after the boot');

        $this->assertSame(['after the boot'], $this->bodies());
        $this->assertCount(2, $this->below->getRecords());
    }

    #[Test]
    #[DataProvider('bubbles')]
    public function aRecordAfterTheFinalStepIsTakenUnderTheRoot(bool $bubble): void
    {
        Observability::set($this->observability());
        $handler = new Handler(bubble: $bubble);
        $this->finish();

        $this->monolog($handler)->info('late');

        $this->assertTrue($handler->isHandling($this->createRecord()));
        $this->assertSame($this->tracer->getRootSpan()->getSpanId()->toString(), $this->record()->spanId?->toString());
        $this->assertCount($bubble ? 1 : 0, $this->below->getRecords());
    }

    // Processors, batches, reset and close.

    #[Test]
    public function aProcessorPushedOnItMasksForThisTransportOnly(): void
    {
        Observability::set($this->observability());
        $handler = new Handler();
        $handler->pushProcessor(static function (array|MonologRecord $record): array|MonologRecord {
            $context = $record['context'];
            \assert(\is_array($context));
            $context['password'] = '***';

            return self::replacing('context', $context)($record);
        });

        $this->monolog($handler)->info('Signed in', ['user' => 'u-1', 'password' => 'hunter2']);

        $this->assertSame(['user' => 'u-1', 'password' => '***'], $this->record()->attributes->toArray());
        $this->assertSame(['user' => 'u-1', 'password' => 'hunter2'], $this->below->getRecords()[0]['context']);
    }

    #[Test]
    public function aProcessorPushedOnItRunsOnlyForTheRecordsItHandles(): void
    {
        Observability::set($this->observability());
        $handler = new Handler(LogLevel::WARNING);
        $calls = 0;
        $handler->pushProcessor(static function (array|MonologRecord $record) use (&$calls): array|MonologRecord {
            ++$calls;

            return $record;
        });
        $logger = $this->monolog($handler);

        $logger->info('below');
        $logger->warning('at');

        $this->assertSame(1, $calls);
    }

    #[Test]
    public function aProcessorPushedOnItThatThrowsIsTheSitesFailure(): void
    {
        Observability::set($this->observability());
        $handler = new Handler();
        $handler->pushProcessor(static function (): never {
            throw new \LogicException('site processor');
        });
        $logger = $this->monolog($handler);

        try {
            $logger->info('Order paid');
            $this->fail('Monolog hands a failing processor\'s exception to the code that logged.');
        } catch (\LogicException $exception) {
            $this->assertSame('site processor', $exception->getMessage());
        }
        $handler->popProcessor();
        $logger->info('next');

        $this->assertSame(['next'], $this->bodies());
        $this->assertSame([], $this->logged->records, 'no failure of the package');
    }

    #[Test]
    public function resetReachesAResettableProcessor(): void
    {
        $processor = new class implements ResettableInterface {
            public int $resets = 0;

            /**
             * @param array<mixed>|MonologRecord $record
             * @return array<mixed>|MonologRecord
             */
            public function __invoke(array|MonologRecord $record): array|MonologRecord
            {
                return $record;
            }

            public function reset(): void
            {
                ++$this->resets;
            }
        };
        $handler = new Handler();
        $handler->pushProcessor($processor);

        $handler->reset();
        $this->monolog($handler)->reset();

        $this->assertSame(2, $processor->resets);
    }

    #[Test]
    public function handleBatchHandlesEachRecordAtOrAboveTheLevel(): void
    {
        Observability::set($this->observability());

        (new Handler(LogLevel::WARNING))->handleBatch([
            $this->createRecord(LogLevel::DEBUG, 'debug'),
            $this->createRecord(LogLevel::WARNING, 'warning'),
            $this->createRecord(LogLevel::INFO, 'info'),
            $this->createRecord(LogLevel::CRITICAL, 'critical'),
        ]);

        $this->assertSame(['warning', 'critical'], $this->bodies());
    }

    #[Test]
    public function closeLeavesTheRecordsWhereTheyAre(): void
    {
        Observability::set($this->observability());
        $handler = new Handler();
        $logger = $this->monolog($handler);
        $logger->info('first');
        $logger->info('second');

        $handler->close();
        $logger->close();

        $this->assertSame(['first', 'second'], $this->bodies());
        $this->assertSame(0, $this->records->flushes);
    }

    // Duplicates and loops, on the real collector, Rescue and Logger.

    #[Test]
    public function aCapturedErrorLoggedToALoggerHoldingItIsOneRecord(): void
    {
        $logger = $this->monolog(new Handler());
        Observability::set($this->observability(['errorHandler' => true, 'errorLogger' => $logger]));

        $this->error(\E_USER_WARNING, 'Undefined index');

        $this->assertCount(1, $this->below->getRecords(), 'the site\'s logger gets the error');
        $this->assertSame([], $this->records->records, 'the Monolog handler\'s record is dropped');
        $this->finish();
        $this->assertSame('exception', $this->record()->eventName, 'the captured error\'s');
    }

    #[Test]
    public function aRecordedThrowableLoggedToALoggerHoldingItIsOneRecord(): void
    {
        $logger = $this->monolog(new Handler());
        $observability = $this->observability(['errorLogger' => $logger]);
        Observability::set($observability);

        $observability->recordException(new \RuntimeException('Card declined'));

        $this->assertCount(1, $this->below->getRecords());
        $this->assertSame([], $this->records->records);
        $this->finish();
        $this->assertSame('exception', $this->record()->eventName);
    }

    #[Test]
    public function aThrowableLoggedThenUncaughtGivesTwoRecords(): void
    {
        Observability::set($this->observability(['errorHandler' => true]));
        $exception = new \RuntimeException('Card declined');

        $this->monolog(new Handler())->error('Payment failed', ['exception' => $exception]);
        $this->uncaught($exception);
        $root = $this->finish();

        $this->assertCount(2, $this->records->records);
        [$logged, $uncaught] = $this->records->records;
        $this->assertSame([Severity::Error, 'ERROR', null, 'Payment failed'], [$logged->severity, $logged->severityText, $logged->eventName, $logged->body]);
        $this->assertSame(\RuntimeException::class, $logged->exception?->type);
        $this->assertSame([Severity::Fatal, 'exception'], [$uncaught->severity, $uncaught->eventName]);
        $this->assertSame(1, $root->attributes->get('php.error.count'));
        $this->assertFalse($root->attributes->has('php.error.dropped_count'), 'no counter below zero');
    }

    #[Test]
    public function aPackageFailureLoggedThroughItIsOneMoreRecord(): void
    {
        $logger = $this->monolog(new Handler());
        $observability = $this->observability(['rescue' => new Rescue($logger)]);
        Observability::set($observability);

        $observability->safe(static function (): never {
            throw new \RuntimeException('boom');
        });

        $record = $this->record();
        $this->assertSame([Severity::Error, 'ERROR'], [$record->severity, $record->severityText]);
        $this->assertStringStartsWith('[wp-observability] RuntimeException: boom', $record->body);
        $this->assertSame(\RuntimeException::class, $record->exception?->type);
        $this->assertCount(1, $this->below->getRecords());
    }

    #[Test]
    public function aFailureOnTheLogPathIsLoggedOnceThenCounted(): void
    {
        $logger = $this->monolog(new Handler());
        $rescue = new Rescue($logger);
        $this->logger->addLogRecordProcessor($this->failing());
        Observability::set($this->observability(['rescue' => $rescue]));

        $logger->info('first');
        $logger->info('second');

        $this->assertCount(3, $this->records->records);
        $this->assertSame('first', $this->records->records[0]->body);
        $this->assertStringStartsWith('[wp-observability] RuntimeException: processor failure', $this->records->records[1]->body);
        $this->assertSame('second', $this->records->records[2]->body);
        $failures = \array_filter($this->below->getRecords(), static fn (array|MonologRecord $record): bool => \str_starts_with((string) $record['message'], '[wp-observability]'));
        $this->assertCount(1, $failures, 'logged once');

        $this->below->clear();
        $rescue->reportDropped();
        // The failure of the logged failure's own record, then the second record's.
        $this->assertSame(['[wp-observability] 2 further failure(s) dropped in this request.'], \array_map(static fn (array|MonologRecord $record): string => (string) $record['message'], $this->below->getRecords()));
        $this->assertSame(['count' => 2], $this->below->getRecords()[0]['context']);
    }

    #[Test]
    public function underRethrowAFailureOnTheLogPathReachesTheCodeThatLogged(): void
    {
        $logger = $this->monolog(new Handler());
        $this->logger->addLogRecordProcessor($this->failing());
        Observability::set($this->observability(['rescue' => new Rescue($logger, true)]));

        try {
            $logger->info('first');
            $this->fail('Under withRethrow() a package failure reaches the code that logged.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('processor failure', $exception->getMessage());
        }
        $this->assertSame('first', $this->records->records[0]->body);
    }

    #[Test]
    public function aMonologRecordWhoseProcessorLogsThroughPsr3IsOneRecord(): void
    {
        $observability = $this->observability();
        $this->logger->addLogRecordProcessor(new readonly class ($observability) implements LogRecordProcessorInterface {
            public function __construct(private Observability $observability)
            {
            }

            public function onEmit(LogRecord $record): void
            {
                $this->observability->getLogger()->info('from the processor');
            }

            public function forceFlush(): void
            {
            }
        });
        Observability::set($observability);

        $this->monolog(new Handler())->info('Order paid');

        $this->assertSame(['Order paid'], $this->bodies());
    }

    #[Test]
    public function aPsr3RecordWhoseProcessorLogsThroughTheMonologHandlerIsOneRecord(): void
    {
        $logger = $this->monolog(new Handler());
        $this->logger->addLogRecordProcessor(new readonly class ($logger) implements LogRecordProcessorInterface {
            public function __construct(private MonologLogger $logger)
            {
            }

            public function onEmit(LogRecord $record): void
            {
                $this->logger->info('from the processor');
            }

            public function forceFlush(): void
            {
            }
        });
        $observability = $this->observability();
        Observability::set($observability);

        $observability->getLogger()->info('Order paid');

        $this->assertSame(['Order paid'], $this->bodies());
        $this->assertCount(1, $this->below->getRecords(), 'the site\'s other Monolog handlers get it');
    }

    #[Test]
    public function aCycleThroughOneLoggerStopsAtMonologsDepthOfThree(): void
    {
        Observability::set($this->observability());
        $handler = new Handler();
        $logger = $this->monolog($handler);
        $handler->pushProcessor(static function (array|MonologRecord $record) use ($logger): array|MonologRecord {
            $logger->info('from the processor');

            return $record;
        });

        $logger->info('Order paid');

        $this->assertCount(3, $this->records->records);
        $this->assertStringStartsWith('A possible infinite logging loop was detected and aborted.', $this->records->records[0]->body);
        $this->assertSame(Severity::Warn, $this->records->records[0]->severity);
        $this->assertSame(['from the processor', 'Order paid'], \array_slice($this->bodies(), 1));
    }

    #[Test]
    public function aCycleAcrossTwoLoggersGivesSixRecords(): void
    {
        Observability::set($this->observability());
        $handler = new Handler();
        $payments = $this->monolog($handler, 'payments');
        $mail = $this->monolog($handler, 'mail');
        $handler->pushProcessor(static function (array|MonologRecord $record) use ($payments, $mail): array|MonologRecord {
            ($record['channel'] === 'payments' ? $mail : $payments)->info('from the processor');

            return $record;
        });

        $payments->info('Order paid');

        $this->assertCount(6, $this->records->records);
    }

    /** @return iterable<string, array{bool}> */
    public static function monologOnTop(): iterable
    {
        yield 'Monolog\'s ErrorHandler on top' => [true];
        yield 'the package\'s error handlers on top' => [false];
    }

    #[Test]
    #[DataProvider('monologOnTop')]
    public function monologsErrorHandlerBesideThePackagesGivesTwoRecordsPerError(bool $isMonologOnTop): void
    {
        $logger = $this->monolog(new Handler());
        if (!$isMonologOnTop) {
            \set_error_handler(static fn (): bool => true);
            \set_exception_handler(static fn (): null => null);
            (new MonologErrorHandler($logger))->registerErrorHandler([], true);
        }
        Observability::set($this->observability(['errorHandler' => true, 'bottom' => $isMonologOnTop]));
        if ($isMonologOnTop) {
            (new MonologErrorHandler($logger))->registerErrorHandler([], true);
        }

        $this->error(\E_USER_WARNING, 'Undefined index');
        $this->finish();

        $this->assertCount(2, $this->records->records);
        $this->assertSame([null, 'exception'], [$this->records->records[0]->eventName, $this->records->records[1]->eventName]);
        $this->assertStringContainsString('Undefined index', $this->records->records[0]->body);
    }

    // The bounds shared with the PSR-3 logger.

    #[Test]
    public function the2049thRecordAcrossBothPlacesIsDroppedAndReportedOnce(): void
    {
        $observability = $this->observability();
        Observability::set($observability);
        $logger = $this->monolog(new Handler());

        for ($index = 0; $index < 1024; ++$index) {
            $observability->getLogger()->info('psr-3');
        }
        for ($index = 0; $index < 1025; ++$index) {
            $logger->info('monolog');
        }
        $observability->getLogger()->reportDropped();
        $observability->getLogger()->reportDropped();

        $this->assertCount(LogRecordLimits::RECORD_COUNT_LIMIT, $this->records->records);
        $this->assertCount(1, $this->logged->records);
        $this->assertSame(['count' => 1], $this->logged->records[0]['context']);
    }

    #[Test]
    public function theSizeBudgetIsSharedAndCountsTheChannel(): void
    {
        $limits = new LogRecordLimits(sizeLimit: 1_200);
        $observability = $this->observability(['limits' => $limits]);
        Observability::set($observability);

        $observability->getLogger()->info('a');
        // 513 bytes without its channel, which would fit in the 687 the PSR-3 call left; 200 more with it, which do not.
        $this->monolog(new Handler(), \str_repeat('c', 200))->info('b');

        $this->assertSame(['a'], $this->bodies());
        $this->assertSame(1, $limits->getDroppedCount());
    }

    /** A record the size budget refused, from either place, spends it for both: the next ones are dropped unbuilt. */
    #[Test]
    public function aRefusalBySizeSpendsTheBudgetForBothPlaces(): void
    {
        $limits = new LogRecordLimits(sizeLimit: 1_200);
        $calls = 0;
        $attributes = static function (array $values) use (&$calls): Attributes {
            ++$calls;

            return Attributes::create();
        };
        $observability = $this->observability(['limits' => $limits, 'attributes' => $attributes]);
        Observability::set($observability);
        $handler = new Handler(bubble: false);

        $this->monolog($handler)->info(\str_repeat('b', 1_000));
        $this->assertTrue($handler->handle($this->createRecord(message: 'small')), 'taken, under bubble false');
        $observability->getLogger()->info('small');

        $this->assertSame([], $this->records->records);
        $this->assertSame(1, $calls, 'the refused record alone was built');
        $this->assertSame(3, $limits->getDroppedCount());
        $this->assertSame([], $this->below->getRecords());
    }

    #[Test]
    public function aChannelPastTheWholeBudgetDropsItsRecord(): void
    {
        $limits = new LogRecordLimits();
        Observability::set($this->observability(['limits' => $limits]));

        $this->monolog(new Handler(), \str_repeat('c', LogRecordLimits::SIZE_LIMIT))->info('Order paid');

        $this->assertSame([], $this->records->records);
        $this->assertSame(1, $limits->getDroppedCount());
    }
}

// phpcs:enable
