<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\ErrorCollector;
use n5s\WpObservability\Collector\ExceptionDataFactory;
use n5s\WpObservability\ErrorHandler\ErrorHandler;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Logs\Logger;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\LogRecordLimits;
use n5s\WpObservability\Logs\LogRecordProcessorInterface;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\ErrorHandlerState;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Tests\Support\RecordingLogRecordProcessor;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanEvent;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\StatusCode;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

// phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler, WordPress.PHP.DevelopmentFunctions.error_log_trigger_error, WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- the handler stacks, the mask and the errors raised are what these tests drive.

/**
 * Errors are given the way PHP gives them: through the handlers the collector registered, called directly (the top of
 * each stack) or reached by trigger_error(), above a bottom handler of the test that returns true; fatal errors through
 * ErrorHandler::handleFatalError() given the array error_get_last() would hold. Both stacks are put back after each test.
 */
final class ErrorCollectorTest extends TestCase
{
    private const int START = 1_000_000_000_000;

    private RecordingHooks $hooks;

    private TestClock $clock;

    private Tracer $tracer;

    private RecordingProcessor $spans;

    private Logger $logger;

    private RecordingLogRecordProcessor $records;

    private ErrorHandler $handler;

    private int $errorReporting;

    /** @var list<callable> */
    private array $errorHandlers = [];

    /** @var list<callable> */
    private array $exceptionHandlers = [];

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../fixtures/errors/functions.php';
    }

    protected function setUp(): void
    {
        $this->errorHandlers = ErrorHandlerState::getErrorHandlers();
        $this->exceptionHandlers = ErrorHandlerState::getExceptionHandlers();
        // PHPUnit's handler narrows the mask to the levels no handler sees while a test runs: every level is reported here.
        $this->errorReporting = \error_reporting(\E_ALL);
        $this->hooks = new RecordingHooks();
        $this->clock = new TestClock(self::START);
        $this->spans = new RecordingProcessor();
        $this->records = new RecordingLogRecordProcessor();
        $this->logger = new Logger();
        $this->logger->addLogRecordProcessor($this->records);
        $this->handler = new ErrorHandler();
        $this->tracer = $this->tracer(true);
        // A bottom handler of the test's own: nothing reaches PHP's output or PHPUnit's handler.
        \set_error_handler(static fn (): bool => true);
        \set_exception_handler(static fn (): null => null);
    }

    protected function tearDown(): void
    {
        ErrorHandlerState::restore($this->errorHandlers, $this->exceptionHandlers);
        \error_reporting($this->errorReporting);
        // PHPUnit keeps every test object to the end of the run: the handler's reserve and the records go now.
        unset($this->handler, $this->tracer, $this->spans, $this->logger, $this->records);
    }

    private function tracer(bool $sampled): Tracer
    {
        $tracer = new Tracer($this->clock, TraceId::generate(), $sampled);
        $tracer->addSpanProcessor($this->spans);
        $tracer->startSpan('GET', SpanKind::Server, self::START);

        return $tracer;
    }

    /**
     * A collector registered on the tracer, with the handler of the test unless $handler is false.
     *
     * @param array{handler?: bool, limit?: int, errorLogger?: ?LoggerInterface, messages?: bool, rescue?: Rescue, limits?: LogRecordLimits, clock?: ClockInterface} $options
     */
    private function collector(array $options = []): ErrorCollector
    {
        $sanitizer = new ExceptionMessageSanitizer($options['messages'] ?? true);
        $backtraces = new BacktraceFactory();
        $collector = new ErrorCollector(
            $this->hooks,
            $options['clock'] ?? $this->clock,
            new ExceptionDataFactory($backtraces, $sanitizer),
            $backtraces,
            $this->logger,
            $options['rescue'] ?? new Rescue(),
            handler: ($options['handler'] ?? true) ? $this->handler : null,
            limit: $options['limit'] ?? ErrorCollector::DEFAULT_LIMIT,
            errorLogger: $options['errorLogger'] ?? null,
            limits: $options['limits'] ?? new LogRecordLimits(),
        );
        $collector->register($this->tracer);

        return $collector;
    }

    /** Gives an error to the error handler on top, as PHP does. */
    private function error(int $level, string $message, string $file = '/srv/www/file.php', int $line = 10): void
    {
        $top = \set_error_handler(static fn (): bool => false);
        \restore_error_handler();
        $this->assertIsCallable($top);
        $top($level, $message, $file, $line);
    }

    /** Gives a throwable to the exception handler on top, as PHP does for one no code caught. */
    private function uncaught(\Throwable $throwable): void
    {
        $top = \set_exception_handler(static fn (): null => null);
        \restore_exception_handler();
        $this->assertIsCallable($top);
        $top($throwable);
    }

    /** Ends the collector and the tracer, and returns the root as exported. */
    private function finish(ErrorCollector $collector): SpanData
    {
        $collector->end();
        $this->tracer->end();
        $root = $this->spans->get('GET');
        $this->assertInstanceOf(SpanData::class, $root);

        return $root;
    }

    /** @return list<SpanEvent> */
    private function events(SpanData $span): array
    {
        return $span->events;
    }

    #[Test]
    public function aRequestRecordsAHundredDistinctErrorsByDefault(): void
    {
        $this->assertSame(100, ErrorCollector::DEFAULT_LIMIT);
        $collector = $this->collector();
        for ($index = 0; $index < 101; ++$index) {
            $this->error(\E_USER_WARNING, 'distinct ' . $index);
        }

        $root = $this->finish($collector);

        $this->assertCount(100, $this->records->records);
        $this->assertSame([101, 1], [$root->attributes->get('php.error.count'), $root->attributes->get('php.error.dropped_count')]);
    }

    #[Test]
    public function aNegativeLimitIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->collector(['limit' => -1]);
    }

    #[Test]
    public function theHandlersRegisterAtOnceAndAgainLastOnFiveHooks(): void
    {
        $errors = \count($this->errorHandlers) + 1;
        $this->collector();

        $this->assertSame(['muplugins_loaded', 'plugins_loaded', 'after_setup_theme', 'init', 'wp_loaded'], ErrorCollector::HOOKS);
        foreach (ErrorCollector::HOOKS as $hook) {
            $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities($hook), $hook);
            $this->assertSame([0], $this->hooks->acceptedArgs($hook), $hook);
            // Armed at the first firing: the check itself takes no argument.
            $this->hooks->fire($hook);
            $this->assertSame([0], $this->hooks->acceptedArgs($hook), $hook);
        }
        $this->assertTrue(ErrorHandlerState::isPackage($this->top()));
        $this->assertCount($errors + 1, ErrorHandlerState::getErrorHandlers());
    }

    #[Test]
    public function aCheckRegistersAgainOnlyUnderAnotherHandler(): void
    {
        $this->collector();
        $count = \count(ErrorHandlerState::getErrorHandlers());

        $this->hooks->fire('muplugins_loaded');
        $this->assertCount($count, ErrorHandlerState::getErrorHandlers());

        \set_error_handler(static fn (): bool => true);
        $this->hooks->fire('plugins_loaded');
        $this->assertCount($count + 2, ErrorHandlerState::getErrorHandlers());
        $this->assertTrue(ErrorHandlerState::isPackage($this->top()));
        // Armed once: after the first firing the check runs at PHP_INT_MAX.
        $this->assertSame([\PHP_INT_MAX], $this->hooks->priorities('plugins_loaded'));
    }

    #[Test]
    public function withoutAHandlerNothingIsRegistered(): void
    {
        $errors = ErrorHandlerState::getErrorHandlers();
        $exceptions = ErrorHandlerState::getExceptionHandlers();

        $collector = $this->collector(['handler' => false]);
        $collector->recordException(new \RuntimeException('still recorded'));
        $this->error(\E_USER_WARNING, 'not seen');
        $this->finish($collector);

        foreach (ErrorCollector::HOOKS as $hook) {
            $this->assertFalse($this->hooks->has($hook));
        }
        $this->assertSame($errors, ErrorHandlerState::getErrorHandlers());
        $this->assertSame($exceptions, ErrorHandlerState::getExceptionHandlers());
        $this->assertSame(['RuntimeException: still recorded'], \array_map(static fn (LogRecord $record): string => $record->body, $this->records->records));
    }

    private function top(): callable
    {
        $top = \set_error_handler(static fn (): bool => false);
        \restore_error_handler();
        $this->assertIsCallable($top);

        return $top;
    }

    #[Test]
    public function aRepeatedErrorIsOneRecordWithItsCountTheFirstTimeAndOneEvent(): void
    {
        $collector = $this->collector();
        $this->error(\E_USER_WARNING, 'again');
        $this->clock->advance(5);
        $this->error(\E_USER_WARNING, 'again');
        $this->error(\E_USER_WARNING, 'again');

        $root = $this->finish($collector);

        $this->assertCount(1, $this->records->records);
        $this->assertSame(3, $this->records->records[0]->attributes->get('log_count'));
        $this->assertSame(self::START, $this->records->records[0]->epochNanos);
        $this->assertCount(1, $this->events($root));
        $this->assertSame(3, $root->attributes->get('php.error.count'));
        $this->assertFalse($root->attributes->has('php.error.dropped_count'));
    }

    /** @return iterable<string, array{int, string, string, int}> one of the four parts of the key changed */
    public static function otherErrors(): iterable
    {
        yield 'another level' => [\E_USER_NOTICE, 'message', '/srv/www/file.php', 10];
        yield 'another message' => [\E_USER_WARNING, 'other', '/srv/www/file.php', 10];
        yield 'another file' => [\E_USER_WARNING, 'message', '/srv/www/other.php', 10];
        yield 'another line' => [\E_USER_WARNING, 'message', '/srv/www/file.php', 11];
    }

    #[Test]
    #[DataProvider('otherErrors')]
    public function aDifferenceInAnyPartOfTheKeyIsAnotherError(int $level, string $message, string $file, int $line): void
    {
        $collector = $this->collector();
        $this->error(\E_USER_WARNING, 'message', '/srv/www/file.php', 10);
        $this->error($level, $message, $file, $line);

        $this->finish($collector);

        $this->assertCount(2, $this->records->records);
        $this->assertNull($this->records->records[0]->attributes->get('log_count'));
    }

    #[Test]
    public function aLongMessageIsTheSameErrorOnlyWhenItIsTheSameToTheEnd(): void
    {
        $collector = $this->collector();
        $long = \str_repeat('x', 3000);
        $this->error(\E_USER_WARNING, $long . 'a');
        $this->error(\E_USER_WARNING, $long . 'a');
        $this->error(\E_USER_WARNING, $long . 'b');
        $this->error(\E_USER_WARNING, \str_repeat('x', 2000));
        $this->error(\E_USER_WARNING, \str_repeat('x', 2000));
        $collector->recordException(new \RuntimeException($long));
        $collector->recordException(new \RuntimeException($long . 'c'));
        $this->error(\E_USER_ERROR, $long, '/srv/www/file.php', 5);
        $this->handler->handleFatalError(['type' => \E_USER_ERROR, 'message' => $long, 'file' => '/srv/www/file.php', 'line' => 5]);

        $root = $this->finish($collector);

        $this->assertSame([2, null, 2, null, null, null], \array_map(static fn (LogRecord $record): mixed => $record->attributes->get('log_count'), $this->records->records));
        $this->assertSame(8, $root->attributes->get('php.error.count'));
    }

    /**
     * A message of a megabyte is kept no longer than the message rule reads, and its key is a hash: twenty of them add
     * a few hundred kilobytes, not twenty megabytes. The site's logger still gets each whole, at capture.
     */
    #[Test]
    public function aLongMessageIsKeptNoLongerThanTheRuleReads(): void
    {
        $site = new class extends AbstractLogger {
            /** @var list<int> */
            public array $lengths = [];

            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                $this->lengths[] = \strlen((string) $message);
            }
        };
        $collector = $this->collector(['errorLogger' => $site]);
        $before = \memory_get_usage();
        for ($index = 0; $index < 20; ++$index) {
            $this->error(\E_USER_WARNING, \str_repeat('x', 1 << 20) . $index, '/srv/www/file.php', $index);
            $exception = new \RuntimeException(\str_repeat('y', 1 << 20) . $index);
            $collector->recordException($exception);
            // The throwable goes, its message with it, unless the collector kept it.
            unset($exception);
        }
        $growth = \memory_get_usage() - $before;

        $this->assertLessThan(4 * 1024 * 1024, $growth, 'forty messages of a megabyte');
        $this->assertCount(40, $site->lengths);
        $this->assertGreaterThan(1 << 20, \min($site->lengths), 'the site\'s logger gets the raw message');
        $this->finish($collector);
        $this->assertCount(40, $this->records->records);
        $this->assertSame(2000, \strlen($this->records->records[0]->body) - \strlen('Warning: '));
    }

    /**
     * The message kept holds one byte past what the rule reads: the rule then knows the message goes on, and drops a URL
     * the read limit cuts, whose credentials lie past it. Behind a comment the rule strips, it would reach the export.
     */
    #[Test]
    public function aMessageKeptCutTellsTheRuleItGoesOn(): void
    {
        $collector = $this->collector();
        $tail = 'https://user:hunter2@host/ then the text';
        $read = 'https://user:hun';
        $head = '<!--' . \str_repeat('c', ExceptionMessageSanitizer::MAX_INPUT_LENGTH - \strlen('<!---->') - 1 - \strlen($read)) . '--> ';
        $this->error(\E_USER_WARNING, $head . $tail);

        $this->finish($collector);

        $this->assertSame('Warning:  ', $this->records->records[0]->body);
    }

    #[Test]
    public function anErrorPastTheLimitIsCountedAndDroppedWithoutAnEventOrALogLine(): void
    {
        $site = new TestLogger();
        $collector = $this->collector(['limit' => 2, 'errorLogger' => $site]);
        $this->error(\E_USER_WARNING, 'first');
        $this->error(\E_USER_WARNING, 'second');
        $this->error(\E_USER_WARNING, 'third');
        $this->error(\E_USER_WARNING, 'third');
        // A repeat of a kept error is still a repeat.
        $this->error(\E_USER_WARNING, 'first');

        $root = $this->finish($collector);

        $this->assertSame(['Warning: first', 'Warning: second'], \array_map(static fn (LogRecord $record): string => $record->body, $this->records->records));
        $this->assertSame(2, $this->records->records[0]->attributes->get('log_count'));
        $this->assertCount(2, $this->events($root));
        $this->assertCount(2, $site->records);
        $this->assertSame(5, $root->attributes->get('php.error.count'));
        $this->assertSame(2, $root->attributes->get('php.error.dropped_count'));
    }

    #[Test]
    public function aLimitOfZeroKeepsOnlyWhatEndsTheRequest(): void
    {
        $collector = $this->collector(['limit' => 0]);
        $this->error(\E_USER_WARNING, 'dropped');
        $collector->recordException(new \RuntimeException('dropped'));
        $this->uncaught(new \LogicException('kept'));
        $this->handler->handleFatalError(['type' => \E_COMPILE_ERROR, 'message' => 'kept too', 'file' => '/srv/www/file.php', 'line' => 3]);

        $root = $this->finish($collector);

        $this->assertSame(['Uncaught LogicException: kept', 'Fatal error: kept too'], \array_map(static fn (LogRecord $record): string => $record->body, $this->records->records));
        $this->assertSame(4, $root->attributes->get('php.error.count'));
        $this->assertSame(2, $root->attributes->get('php.error.dropped_count'));
    }

    #[Test]
    public function aRecordedThrowableSharesTheLimitAndIsRepeatedByClassFileLineAndMessage(): void
    {
        $collector = $this->collector(['limit' => 2]);
        $first = new \RuntimeException('same');
        $collector->recordException($first);
        $collector->recordException(new \RuntimeException('same'), [], Severity::Fatal); // another line
        $collector->recordException($first, ['dropped' => 'as a repeat']);
        $this->error(\E_USER_WARNING, 'over the limit');

        $root = $this->finish($collector);

        $this->assertCount(2, $this->records->records);
        $this->assertSame(2, $this->records->records[0]->attributes->get('log_count'));
        $this->assertFalse($this->records->records[0]->attributes->has('dropped'));
        $this->assertSame(Severity::Fatal, $this->records->records[1]->severity);
        $this->assertSame(4, $root->attributes->get('php.error.count'));
        $this->assertSame(1, $root->attributes->get('php.error.dropped_count'));
    }

    #[Test]
    public function theCountersAreAbsentAtZeroAndWrittenOnAnUnsampledRoot(): void
    {
        $collector = $this->collector();
        $root = $this->finish($collector);
        $this->assertFalse($root->attributes->has('php.error.count'));
        $this->assertFalse($root->attributes->has('php.error.dropped_count'));

        $this->spans->spans = [];
        $this->tracer = $this->tracer(false);
        $collector = $this->collector(['limit' => 0]);
        $this->error(\E_USER_DEPRECATED, 'unsampled');
        $live = $this->tracer->getRootSpan();
        $collector->end();

        $this->assertSame(1, $live->getAttributes()->get('php.error.count'));
        $this->assertSame(1, $live->getAttributes()->get('php.error.dropped_count'));
    }

    #[Test]
    public function theEventGoesToTheInnermostOpenSpanWithTheTypeAndTheMessageAndNoFrame(): void
    {
        $collector = $this->collector();
        $dispatch = $this->tracer->startSpan('wp.rest.dispatch');
        $this->clock->advance(7);
        $this->error(\E_USER_WARNING, 'Undefined array key "x" <b>in</b> https://user:secret@example.com/?token=1');
        $dispatch->end();
        $this->error(\E_USER_NOTICE, 'on the root');

        $root = $this->finish($collector);

        $dispatched = $this->spans->get('wp.rest.dispatch');
        $this->assertInstanceOf(SpanData::class, $dispatched);
        $this->assertCount(1, $dispatched->events);
        $event = $dispatched->events[0];
        $this->assertSame(SpanEvent::EXCEPTION_EVENT_NAME, $event->name);
        $this->assertSame(self::START + 7, $event->epochNanos);
        $this->assertSame('E_USER_WARNING', $event->exception?->type);
        $this->assertSame('Undefined array key "x" in https://example.com/', $event->exception->message);
        $this->assertSame([], $event->exception->frames);
        $this->assertSame(['on the root'], \array_map(static fn (SpanEvent $event): ?string => $event->exception?->message, $root->events));
        // The records carry the span each error happened in.
        $this->assertTrue($this->records->records[0]->spanId?->equals($dispatched->spanId));
        $this->assertTrue($this->records->records[1]->spanId?->equals($root->spanId));
    }

    #[Test]
    public function anUncaughtThrowableAndAFatalCarryTheirFramesOnTheEvent(): void
    {
        $collector = $this->collector();
        $this->uncaught(new \RuntimeException('uncaught'));
        $shutdown = $this->tracer->startSpan('wp.shutdown');
        $this->handler->handleFatalError(['type' => \E_ERROR, 'message' => 'Maximum execution time of 30 seconds exceeded', 'file' => '/srv/www/slow.php', 'line' => 4]);
        $shutdown->end();

        $root = $this->finish($collector);

        $this->assertCount(1, $root->events);
        $this->assertNotSame([], $root->events[0]->exception?->frames);
        $this->assertSame(__FILE__, $root->events[0]->exception->frames[0]->file);
        $fatal = $this->spans->get('wp.shutdown');
        $this->assertInstanceOf(SpanData::class, $fatal);
        $this->assertSame('E_ERROR', $fatal->events[0]->exception?->type);
        $this->assertSame('/srv/www/slow.php', $fatal->events[0]->exception->frames[0]->file);
    }

    #[Test]
    public function anUnsampledTraceGetsNoEventButItsRecords(): void
    {
        $this->tracer = $this->tracer(false);
        $collector = $this->collector();
        $this->error(\E_USER_WARNING, 'unsampled');
        $this->uncaught(new \RuntimeException('unsampled'));
        $collector->recordException(new \LogicException('unsampled'));

        $root = $this->finish($collector);

        $this->assertSame([], $root->events);
        $this->assertCount(3, $this->records->records);
        $this->assertFalse($this->records->records[0]->sampled);
        $this->assertTrue($this->records->records[0]->traceId?->equals($this->tracer->getTraceId()));
    }

    #[Test]
    public function onceTheRootHasEndedThereIsNoEventAndTheRecordCarriesTheRootsIds(): void
    {
        $collector = $this->collector();
        $dispatch = $this->tracer->startSpan('wp.rest.dispatch');
        $root = $this->tracer->getRootSpan();
        $root->end();
        $this->error(\E_USER_WARNING, 'after the root');
        $this->uncaught(new \RuntimeException('after the root'));
        $dispatch->end();
        $collector->end();

        $this->assertSame([], $this->spans->get('wp.rest.dispatch')?->events);
        $this->assertSame(StatusCode::Unset, $this->spans->get('wp.rest.dispatch')->status->code);
        $this->assertCount(2, $this->records->records);
        foreach ($this->records->records as $record) {
            $this->assertTrue($record->spanId?->equals($root->getSpanId()));
        }
    }

    #[Test]
    public function onceTheTracerHasEndedTheRecordIsStillMade(): void
    {
        $collector = $this->collector();
        $this->tracer->end();
        $this->error(\E_USER_WARNING, 'after the tracer');
        $collector->end();

        $this->assertCount(1, $this->records->records);
        $this->assertTrue($this->records->records[0]->spanId?->equals($this->tracer->getRootSpan()->getSpanId()));
        $this->assertSame([], $this->spans->get('GET')?->events);
    }

    /** @return iterable<string, array{int}> */
    public static function survivableLevels(): iterable
    {
        yield 'a warning' => [\E_USER_WARNING];
        yield 'a notice' => [\E_USER_NOTICE];
        yield 'a deprecation' => [\E_USER_DEPRECATED];
        yield 'an E_USER_ERROR the request survived' => [\E_USER_ERROR];
    }

    #[Test]
    #[DataProvider('survivableLevels')]
    public function anErrorTheRequestSurvivesLeavesEveryStatusAlone(int $level): void
    {
        $collector = $this->collector();
        $dispatch = $this->tracer->startSpan('wp.rest.dispatch');
        $this->error($level, 'survived');
        $dispatch->end();

        $root = $this->finish($collector);

        $this->assertSame(StatusCode::Unset, $root->status->code);
        $this->assertSame(StatusCode::Unset, $this->spans->get('wp.rest.dispatch')?->status->code);
        $this->assertFalse($root->attributes->has('error.type'));
    }

    #[Test]
    public function anUncaughtThrowableFailsItsSpanAndTheRoot(): void
    {
        $collector = $this->collector();
        $dispatch = $this->tracer->startSpan('wp.rest.dispatch');
        $this->uncaught(new \DomainException('failed https://example.com/?key=secret'));
        $dispatch->end();

        $root = $this->finish($collector);
        $dispatched = $this->spans->get('wp.rest.dispatch');

        foreach ([$root, $dispatched] as $span) {
            $this->assertInstanceOf(SpanData::class, $span);
            $this->assertSame(StatusCode::Error, $span->status->code);
            $this->assertSame('failed https://example.com/', $span->status->description);
            $this->assertSame('DomainException', $span->attributes->get('error.type'));
            $this->assertFalse($span->attributes->has('http.response.status_code'));
        }
        $this->assertCount(1, $dispatched?->events ?? []);
        $this->assertSame([], $root->events);
    }

    #[Test]
    public function aRecordedThrowablesAttributesAreCutAsAPsr3RecordsAre(): void
    {
        $collector = $this->collector();
        $collector->recordException(new \RuntimeException('api failed'), ['response.body' => \str_repeat('r', 1 << 20), 'ids' => \range(1, 5000), 'status' => 502]);

        $this->finish($collector);

        $attributes = $this->records->records[0]->attributes;
        $this->assertSame(\str_repeat('r', 2000), $attributes->get('response.body'));
        $this->assertSame(\range(1, 128), $attributes->get('ids'));
        $this->assertSame(502, $attributes->get('status'));
    }

    /**
     * Past the budget of the records built from the site's input, a recorded throwable is dropped as the limit drops an
     * error: no record, no event, counted among the dropped and by the limits, kept when it ends the request.
     */
    #[Test]
    public function aRecordedThrowablePastTheBudgetIsDroppedAndKeptWhenItEndsTheRequest(): void
    {
        $limits = new LogRecordLimits(sizeLimit: 10_000);
        $collector = $this->collector(['limits' => $limits]);
        $collector->recordException(new \RuntimeException('fits'));
        $exception = new \RuntimeException('too large');
        $collector->recordException($exception, ['response.body' => \str_repeat('r', 2000), 'more' => \str_repeat('m', 2000), 'and' => \str_repeat('a', 2000), 'again' => \str_repeat('g', 2000), 'last' => \str_repeat('l', 2000)]);

        $this->assertSame(1, $limits->getDroppedCount());
        $this->uncaught($exception);
        $root = $this->finish($collector);

        $this->assertSame(['RuntimeException: fits', 'Uncaught RuntimeException: too large'], \array_map(static fn (LogRecord $record): string => $record->body, $this->records->records));
        $this->assertCount(2, $root->events, 'no event for the refused record, one when it ended the request');
        $this->assertSame(2, $root->attributes->get('php.error.count'));
        $this->assertFalse($root->attributes->has('php.error.dropped_count'));
    }

    #[Test]
    public function aRecordedThrowablePastTheBudgetIsCountedAmongTheDropped(): void
    {
        $limits = new LogRecordLimits(sizeLimit: 0);
        $collector = $this->collector(['limits' => $limits]);
        $collector->recordException(new \RuntimeException('dropped'));

        $root = $this->finish($collector);

        $this->assertSame([], $this->records->records);
        $this->assertSame([], $root->events);
        $this->assertSame([1, 1], [$root->attributes->get('php.error.count'), $root->attributes->get('php.error.dropped_count')]);
    }

    /** @return iterable<string, array{int}> */
    public static function longMessages(): iterable
    {
        yield 'one byte past the read' => [ExceptionMessageSanitizer::MAX_INPUT_LENGTH + 1];
        yield 'two bytes past the read' => [ExceptionMessageSanitizer::MAX_INPUT_LENGTH + 2];
    }

    /**
     * A recorded throwable's size is what it holds until the end: the raw message as kept (the bytes the rule reads and
     * one more), its attributes and its exception data. A budget of exactly that size keeps it, one byte less drops it.
     */
    #[Test]
    #[DataProvider('longMessages')]
    public function aRecordedThrowableIsSizedByWhatItHolds(int $length): void
    {
        $exception = new \RuntimeException(\str_repeat('m', $length));
        $limits = new LogRecordLimits();
        $data = (new ExceptionDataFactory(new BacktraceFactory(), new ExceptionMessageSanitizer()))->createFromThrowable($exception, ErrorCollector::FRAME_COUNT_LIMIT);
        $size = $limits->size(\str_repeat('m', ExceptionMessageSanitizer::MAX_INPUT_LENGTH + 1), Attributes::create(['k' => 'v']), $data);

        $kept = new LogRecordLimits(sizeLimit: $size);
        $this->collector(['limits' => $kept])->recordException($exception, ['k' => 'v']);
        $dropped = new LogRecordLimits(sizeLimit: $size - 1);
        $this->collector(['limits' => $dropped])->recordException($exception, ['k' => 'v']);

        $this->assertSame([0, 1], [$kept->getDroppedCount(), $dropped->getDroppedCount()]);
    }

    #[Test]
    public function capturedErrorsAreNeverRefusedByTheBudget(): void
    {
        $limits = new LogRecordLimits(recordCountLimit: 0, sizeLimit: 0);
        $collector = $this->collector(['limits' => $limits]);
        $this->error(\E_USER_WARNING, 'captured');
        $this->uncaught(new \LogicException('ended the request'));
        $this->handler->handleFatalError(['type' => \E_PARSE, 'message' => 'syntax error', 'file' => '/srv/www/broken.php', 'line' => 2]);

        $this->finish($collector);

        $this->assertCount(3, $this->records->records);
        $this->assertSame(0, $limits->getDroppedCount());
    }

    #[Test]
    public function capturedErrorsAreRecordedOnceARefusalSpentTheBudget(): void
    {
        $limits = new LogRecordLimits(sizeLimit: 1_000);
        $collector = $this->collector(['limits' => $limits]);
        $collector->recordException(new \RuntimeException('too large'), ['response.body' => \str_repeat('r', 2000)]);
        $this->assertTrue($limits->isFull());

        $this->error(\E_USER_WARNING, 'captured');
        $this->finish($collector);

        $this->assertCount(1, $this->records->records);
        $this->assertSame('exception', $this->records->records[0]->eventName);
        $this->assertSame(1, $limits->getDroppedCount());
    }

    /**
     * Once a record was refused for its size, a recorded throwable is dropped and counted before its attributes are cut:
     * cutting the 128 strings given takes 256 KB, which the refused one shows.
     */
    #[Test]
    public function aThrowableRecordedOnceTheBudgetIsSpentIsDroppedBeforeItIsBuilt(): void
    {
        $strings = [];
        for ($index = 0; $index < 128; ++$index) {
            $strings[] = \str_repeat('s', 3000) . $index;
        }
        $limits = new LogRecordLimits(sizeLimit: 10_000);
        $collector = $this->collector(['limits' => $limits]);

        $refused = $this->peakOfRecording($collector, new \RuntimeException('refused for its size'), ['lines' => $strings]);
        $spent = $this->peakOfRecording($collector, new \RuntimeException('after'), ['lines' => $strings]);
        $root = $this->finish($collector);

        $this->assertGreaterThan(200 * 1024, $refused, 'built, then refused: the measure sees the cut');
        $this->assertLessThan(64 * 1024, $spent);
        $this->assertSame(2, $limits->getDroppedCount());
        $this->assertSame(2, $root->attributes->get('php.error.dropped_count'));
        $this->assertSame([], $root->events);
    }

    /**
     * What recordException() takes at its peak above what the test holds.
     *
     * @param array<string, mixed> $attributes
     */
    private function peakOfRecording(ErrorCollector $collector, \Throwable $exception, array $attributes): int
    {
        \gc_collect_cycles();
        \memory_reset_peak_usage();
        $before = \memory_get_usage();
        $collector->recordException($exception, $attributes);

        return \memory_get_peak_usage() - $before;
    }

    /** A site handler keeps the throwable and a shutdown function throws it again: it reaches the handler twice. */
    #[Test]
    public function aThrowableUncaughtTwiceMakesOneRecordAndOneEvent(): void
    {
        $collector = $this->collector();
        $exception = new \RuntimeException('thrown twice');
        $this->uncaught($exception);
        $this->uncaught($exception);

        $root = $this->finish($collector);

        $this->assertSame(['Uncaught RuntimeException: thrown twice'], \array_map(static fn (LogRecord $record): string => $record->body, $this->records->records));
        $this->assertCount(1, $root->events);
        $this->assertSame(1, $root->attributes->get('php.error.count'));
        $this->assertFalse($root->attributes->has('php.error.dropped_count'));
    }

    #[Test]
    public function aRecordedThrowableTheLimitRefusedAndUncaughtTwiceIsKeptOnce(): void
    {
        $collector = $this->collector(['limit' => 0]);
        $exception = new \RuntimeException('recorded, refused, then uncaught twice');
        $collector->recordException($exception);
        $this->uncaught($exception);
        $this->uncaught($exception);

        $root = $this->finish($collector);

        $this->assertCount(1, $this->records->records);
        $this->assertCount(1, $root->events);
        $this->assertSame(1, $root->attributes->get('php.error.count'));
        $this->assertFalse($root->attributes->has('php.error.dropped_count'));
    }

    #[Test]
    public function aFatalFailsTheRootWithoutADescriptionWhenMessagesAreOff(): void
    {
        $collector = $this->collector(['messages' => false]);
        $this->handler->handleFatalError(['type' => \E_PARSE, 'message' => 'syntax error, unexpected token', 'file' => '/srv/www/broken.php', 'line' => 2]);

        $root = $this->finish($collector);

        $this->assertSame(StatusCode::Error, $root->status->code);
        $this->assertSame('', $root->status->description);
        $this->assertSame('E_PARSE', $root->attributes->get('error.type'));
        $this->assertSame('Fatal error', $this->records->records[0]->body);
    }

    #[Test]
    #[WithoutErrorHandler]
    public function anOwnersExceptionMarksTheRootAndMakesNoRecord(): void
    {
        $collector = $this->collector();
        // An owner registered after the package, which registered again above it.
        \set_error_handler(static function (int $level, string $message, string $file, int $line): never {
            throw new \ErrorException($message, 0, $level, $file, $line);
        });
        $this->handler->register();

        try {
            \trigger_error('Undefined variable $x', \E_USER_WARNING);
            $this->fail('The owner did not throw.');
        } catch (\ErrorException $exception) {
            $this->uncaught($exception);
        }
        $root = $this->finish($collector);

        $this->assertSame(['Warning: Undefined variable $x'], \array_map(static fn (LogRecord $record): string => $record->body, $this->records->records));
        $this->assertSame(Severity::Warn, $this->records->records[0]->severity);
        $this->assertSame(StatusCode::Error, $root->status->code);
        $this->assertSame('ErrorException', $root->attributes->get('error.type'));
        $this->assertSame('Undefined variable $x', $root->status->description);
        $this->assertSame(1, $root->attributes->get('php.error.count'));
        $this->assertCount(1, $root->events);
    }

    #[Test]
    public function aCapturedUserErrorMetAgainByTheFatalReadMarksTheRootAndMakesNoSecondRecord(): void
    {
        $collector = $this->collector();
        $this->error(\E_USER_ERROR, 'ended the script', '/srv/www/file.php', 5);
        $this->handler->handleFatalError(['type' => \E_USER_ERROR, 'message' => 'ended the script', 'file' => '/srv/www/file.php', 'line' => 5]);

        $root = $this->finish($collector);

        $this->assertCount(1, $this->records->records);
        $this->assertSame(Severity::Error, $this->records->records[0]->severity);
        $this->assertSame(17, $this->records->records[0]->severity->value);
        $this->assertSame(StatusCode::Error, $root->status->code);
        $this->assertSame('E_USER_ERROR', $root->attributes->get('error.type'));
        $this->assertSame(1, $root->attributes->get('php.error.count'));
    }

    #[Test]
    public function aCapturedUserErrorDroppedByTheLimitIsKeptByTheFatalRead(): void
    {
        $collector = $this->collector(['limit' => 0]);
        $this->error(\E_USER_ERROR, 'ended the script', '/srv/www/file.php', 5);
        $this->handler->handleFatalError(['type' => \E_USER_ERROR, 'message' => 'ended the script', 'file' => '/srv/www/file.php', 'line' => 5]);

        $root = $this->finish($collector);

        $this->assertSame(['Error: ended the script'], \array_map(static fn (LogRecord $record): string => $record->body, $this->records->records));
        $this->assertSame(StatusCode::Error, $root->status->code);
        // One error, refused then kept: counted once, and no longer among the dropped.
        $this->assertSame(1, $root->attributes->get('php.error.count'));
        $this->assertFalse($root->attributes->has('php.error.dropped_count'));
    }

    #[Test]
    public function aRecordedThrowableTheLimitRefusedIsKeptWhenItEndsTheRequest(): void
    {
        $collector = $this->collector(['limit' => 1]);
        $this->error(\E_USER_WARNING, 'fills the limit');
        $exception = new \RuntimeException('recorded, refused, then uncaught');
        $collector->recordException($exception);
        $this->uncaught($exception);

        $root = $this->finish($collector);

        $this->assertSame(['Warning: fills the limit', 'Uncaught RuntimeException: recorded, refused, then uncaught'], \array_map(static fn (LogRecord $record): string => $record->body, $this->records->records));
        $this->assertSame(Severity::Fatal, $this->records->records[1]->severity);
        $this->assertSame(StatusCode::Error, $root->status->code);
        $this->assertSame('RuntimeException', $root->attributes->get('error.type'));
        $this->assertCount(2, $root->events);
        $this->assertSame(2, $root->attributes->get('php.error.count'));
        $this->assertFalse($root->attributes->has('php.error.dropped_count'));
    }

    #[Test]
    #[WithoutErrorHandler]
    public function anOwnersExceptionForAnErrorTheLimitRefusedKeepsTheErrorsRecord(): void
    {
        $site = new TestLogger();
        $collector = $this->collector(['limit' => 1, 'errorLogger' => $site]);
        $this->error(\E_USER_WARNING, 'fills the limit');
        // Outside the tests' namespace, as a site's owner is: its frame is no package frame.
        \set_error_handler(\wpobs_errors_owner(...));
        $this->handler->register();
        $line = __LINE__ + 2;
        try {
            \wpobs_errors_deep(2, static fn (): true => \trigger_error('refused, then ended the request', \E_USER_WARNING), 'argument');
            $this->fail('The owner did not throw.');
        } catch (\ErrorException $exception) {
            $this->uncaught($exception);
        }
        $root = $this->finish($collector);

        $this->assertSame(['Warning: fills the limit', 'Warning: refused, then ended the request'], \array_map(static fn (LogRecord $record): string => $record->body, $this->records->records));
        $record = $this->records->records[1];
        // The error's record, with the severity of the error it wraps, as when it was kept (design §16).
        $this->assertSame(Severity::Warn, $record->severity);
        $this->assertSame('E_USER_WARNING', $record->exception?->type);
        // Its frames, from the error down, the owner's and the package's cut: an error that ends the request keeps them.
        $this->assertSame('trigger_error', $record->exception->frames[0]->function);
        $this->assertSame([__FILE__, $line], [$record->exception->frames[0]->file, $record->exception->frames[0]->line]);
        $this->assertGreaterThan(3, \count($record->exception->frames));
        // Its event, with the frames of an error that ends the request, on the span open when it arrived.
        $this->assertSame(['E_USER_WARNING', 'E_USER_WARNING'], \array_map(static fn (SpanEvent $event): ?string => $event->exception?->type, $root->events));
        $this->assertEquals($record->exception->frames, $root->events[1]->exception?->frames);
        // The site's logger, which got nothing past the limit, gets the error now.
        $this->assertSame([LogLevel::WARNING, 'refused, then ended the request', ['code' => \E_USER_WARNING, 'file' => __FILE__, 'line' => $line]], [$site->records[1]['level'], $site->records[1]['message'], $site->records[1]['context']]);
        $this->assertSame(StatusCode::Error, $root->status->code);
        $this->assertSame('ErrorException', $root->attributes->get('error.type'));
        $this->assertSame(2, $root->attributes->get('php.error.count'));
        $this->assertFalse($root->attributes->has('php.error.dropped_count'));
    }

    #[Test]
    public function anOutOfMemoryErrorIsKeptAsItIsUntilTheEnd(): void
    {
        $collector = $this->collector();
        $dispatch = $this->tracer->startSpan('wp.rest.dispatch');
        $error = ['type' => \E_ERROR, 'message' => 'Allowed memory size of 134217728 bytes exhausted (tried to allocate 20480 bytes)', 'file' => '/srv/www/big.php', 'line' => 8];
        $this->handler->handleFatalError($error);
        $dispatch->end();
        $this->assertSame([], $this->spans->get('wp.rest.dispatch')?->events);
        $this->assertSame(StatusCode::Unset, $this->spans->get('wp.rest.dispatch')->status->code);
        $this->clock->advance(100);

        $root = $this->finish($collector);

        $this->assertCount(1, $root->events);
        $this->assertSame(1, $root->attributes->get('php.error.count'));
        $this->assertSame('/srv/www/big.php', $root->events[0]->exception?->frames[0]->file);
        $this->assertSame(StatusCode::Error, $root->status->code);
        $this->assertSame('E_ERROR', $root->attributes->get('error.type'));
        $this->assertCount(1, $this->records->records);
        $this->assertSame('Fatal error: ' . $error['message'], $this->records->records[0]->body);
        $this->assertSame(self::START + 100, $this->records->records[0]->epochNanos);
        $this->assertTrue($this->records->records[0]->spanId?->equals($root->spanId));
    }

    /** @return iterable<string, array{int, string}> */
    public static function psr3Levels(): iterable
    {
        yield 'a deprecation' => [\E_USER_DEPRECATED, LogLevel::INFO];
        yield 'a notice' => [\E_USER_NOTICE, LogLevel::NOTICE];
        yield 'a warning' => [\E_USER_WARNING, LogLevel::WARNING];
        yield 'an error' => [\E_USER_ERROR, LogLevel::ERROR];
    }

    #[Test]
    #[DataProvider('psr3Levels')]
    public function theSitesLoggerGetsAPhpErrorAtCaptureWithItsRawMessage(int $level, string $psr3): void
    {
        $site = new TestLogger();
        $collector = $this->collector(['errorLogger' => $site, 'messages' => false]);

        $this->error($level, 'raw <b>message</b> https://user:pass@example.com/', '/srv/www/file.php', 3);
        $this->error($level, 'raw <b>message</b> https://user:pass@example.com/', '/srv/www/file.php', 3);

        $this->assertSame([['level' => $psr3, 'message' => 'raw <b>message</b> https://user:pass@example.com/', 'context' => ['code' => $level, 'file' => '/srv/www/file.php', 'line' => 3]]], $site->records);
        $collector->end();
        $this->assertCount(1, $site->records);
    }

    #[Test]
    public function theSitesLoggerGetsAThrowableUnderExceptionAndAFatalAtTheEnd(): void
    {
        $site = new TestLogger();
        $collector = $this->collector(['errorLogger' => $site]);
        $uncaught = new \RuntimeException('uncaught');
        $recorded = new \LogicException('recorded');

        $this->uncaught($uncaught);
        $collector->recordException($recorded, [], Severity::Warn);
        $this->handler->handleFatalError(['type' => \E_COMPILE_ERROR, 'message' => 'fatal', 'file' => '/srv/www/file.php', 'line' => 3]);
        $this->assertCount(2, $site->records);
        $collector->end();

        $this->assertSame(
            [
                ['level' => LogLevel::EMERGENCY, 'message' => 'uncaught', 'context' => ['exception' => $uncaught]],
                ['level' => LogLevel::WARNING, 'message' => 'recorded', 'context' => ['exception' => $recorded]],
                ['level' => LogLevel::EMERGENCY, 'message' => 'fatal', 'context' => ['code' => \E_COMPILE_ERROR, 'file' => '/srv/www/file.php', 'line' => 3]],
            ],
            $site->records,
        );
    }

    #[Test]
    public function aFailingSiteLoggerIsContainedAndTheErrorsCaptureStands(): void
    {
        $logger = new TestLogger();
        $collector = $this->collector(['errorLogger' => $this->failingLogger(), 'rescue' => new Rescue($logger, true)]);

        $this->error(\E_USER_WARNING, 'captured');
        $root = $this->finish($collector);

        $this->assertCount(1, $this->records->records);
        $this->assertCount(1, $root->events);
        $this->assertCount(1, $logger->records, 'one Rescue line');
        $this->assertTrue($logger->hasErrorThatContains('site logger failure'));
        $this->assertFalse($collector->isLogging());
    }

    #[Test]
    public function aFailingSiteLoggerIsContainedAndTheFatalsCaptureStands(): void
    {
        $logger = new TestLogger();
        $collector = $this->collector(['errorLogger' => $this->failingLogger(), 'rescue' => new Rescue($logger, true)]);

        $this->handler->handleFatalError(['type' => \E_ERROR, 'message' => 'fatal', 'file' => '/srv/www/file.php', 'line' => 3]);
        $root = $this->finish($collector);

        $this->assertCount(1, $this->records->records);
        $this->assertCount(1, $root->events);
        $this->assertCount(1, $logger->records, 'one Rescue line');
        $this->assertTrue($logger->hasErrorThatContains('site logger failure'));
        $this->assertFalse($collector->isLogging());
    }

    #[Test]
    public function aFailingSiteLoggerIsContainedAndTheUncaughtsCaptureStands(): void
    {
        $logger = new TestLogger();
        $collector = $this->collector(['errorLogger' => $this->failingLogger(), 'rescue' => new Rescue($logger)]);

        $this->uncaught(new \RuntimeException('uncaught'));
        $root = $this->finish($collector);

        $this->assertCount(1, $this->records->records);
        $this->assertCount(1, $root->events);
        $this->assertCount(1, $logger->records, 'one Rescue line');
        $this->assertTrue($logger->hasErrorThatContains('site logger failure'));
        $this->assertFalse($collector->isLogging());
    }

    /** A failure inside the fatal read's listener is the Rescue's: one line. ErrorHandler would swallow it unsaid. */
    #[Test]
    public function aFailingFatalListenerIsOneRescueLine(): void
    {
        $logger = new TestLogger();
        $clock = new class implements ClockInterface {
            public function now(): int
            {
                throw new \RuntimeException('clock failure');
            }
        };
        $this->collector(['rescue' => new Rescue($logger), 'clock' => $clock]);

        $this->handler->handleFatalError(['type' => \E_ERROR, 'message' => 'fatal', 'file' => '/srv/www/file.php', 'line' => 3]);

        $this->assertCount(1, $logger->records, 'one Rescue line');
        $this->assertTrue($logger->hasErrorThatContains('clock failure'));
    }

    private function failingLogger(): LoggerInterface
    {
        return $this->probingLogger(static function (): never {
            throw new \RuntimeException('site logger failure');
        });
    }

    /** A site logger that calls $probe at each call. */
    private function probingLogger(\Closure $probe): LoggerInterface
    {
        return new class ($probe) extends AbstractLogger {
            public function __construct(private readonly \Closure $probe)
            {
            }

            /** @param array<mixed> $context */
            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                ($this->probe)();
            }
        };
    }

    /**
     * The text of the severity given to recordException() is its PSR-3 level, error by default, as the PSR-3 logger
     * writes it and as the same throwable is logged into withErrorLogger()'s logger; never the label of a PHP level the
     * throwable never had.
     *
     * @return iterable<string, array{Severity, string}>
     */
    public static function recordedSeverities(): iterable
    {
        yield 'the default' => [Severity::Error, 'error'];
        yield 'info' => [Severity::Info, 'info'];
        yield 'warn' => [Severity::Warn, 'warning'];
        yield 'error2' => [Severity::Error2, 'critical'];
        yield 'fatal' => [Severity::Fatal, 'emergency'];
        // A case PSR-3 has no level for takes the nearest level below it: the number stays exact, the text does not.
        yield 'warn2' => [Severity::Warn2, 'warning'];
        yield 'info3' => [Severity::Info3, 'notice'];
    }

    #[Test]
    #[DataProvider('recordedSeverities')]
    public function aRecordedThrowableHasTheTextOfItsSeverity(Severity $severity, string $text): void
    {
        $collector = $this->collector();
        $collector->recordException(new \RuntimeException('recorded'), [], $severity);

        $this->finish($collector);

        $this->assertSame([$severity, $text], [$this->records->records[0]->severity, $this->records->records[0]->severityText]);
    }

    #[Test]
    public function aRepeatOfARecordedThrowableRaisesItsSeverityAndNeverLowersIt(): void
    {
        $collector = $this->collector();
        $exception = new \RuntimeException('recorded');
        $collector->recordException($exception, [], Severity::Warn);
        $collector->recordException($exception, [], Severity::Fatal);
        $collector->recordException($exception, [], Severity::Info);

        $this->finish($collector);

        $this->assertCount(1, $this->records->records);
        $this->assertSame([Severity::Fatal, 'emergency', 3], [$this->records->records[0]->severity, $this->records->records[0]->severityText, $this->records->records[0]->attributes->get('log_count')]);
    }

    /** A site logger that records the captured throwable it receives makes no second record of it. */
    #[Test]
    public function aThrowableTheSitesLoggerRecordsWhileItIsLoggedIsNoSecondRecord(): void
    {
        $collector = null;
        $site = new class ($collector) extends AbstractLogger {
            public function __construct(private ?ErrorCollector &$collector)
            {
            }

            /** @param array<mixed> $context */
            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                if (($context['exception'] ?? null) instanceof \Throwable) {
                    $this->collector?->recordException($context['exception']);
                }
            }
        };
        $collector = $this->collector(['errorLogger' => $site]);
        $this->uncaught(new \RuntimeException('uncaught'));
        $collector->recordException(new \LogicException('recorded'));

        $root = $this->finish($collector);

        $this->assertSame(['Uncaught RuntimeException: uncaught', 'LogicException: recorded'], \array_map(static fn (LogRecord $record): string => $record->body, $this->records->records));
        $this->assertSame(2, $root->attributes->get('php.error.count'));
    }

    #[Test]
    public function isLoggingIsTrueDuringTheCallOnly(): void
    {
        $seen = [];
        $collector = null;
        $site = $this->probingLogger(static function () use (&$seen, &$collector): void {
            $seen[] = $collector instanceof ErrorCollector && $collector->isLogging();
        });
        $collector = $this->collector(['errorLogger' => $site]);

        $this->assertFalse($collector->isLogging());
        $this->error(\E_USER_WARNING, 'logged');

        $this->assertSame([true], $seen);
        $this->assertFalse($collector->isLogging());
    }

    #[Test]
    #[WithoutErrorHandler]
    public function anErrorTheSitesLoggerRaisesInTheFinalStepIsCapturedWithinTheLimit(): void
    {
        $site = $this->probingLogger(static function (): void {
            \trigger_error('raised by the site logger', \E_USER_NOTICE);
        });
        $collector = $this->collector(['errorLogger' => $site, 'limit' => 2]);
        $this->handler->handleFatalError(['type' => \E_ERROR, 'message' => 'fatal', 'file' => '/srv/www/file.php', 'line' => 3]);

        $root = $this->finish($collector);

        $this->assertSame(['Fatal error: fatal', 'Notice: raised by the site logger'], \array_map(static fn (LogRecord $record): string => $record->body, $this->records->records));
        $this->assertSame(2, $root->attributes->get('php.error.count'));
    }

    #[Test]
    public function aRecordCarriesTheEventNameTheSeverityTheCodeAndTheTraceContext(): void
    {
        $collector = $this->collector();
        $this->clock->advance(3);
        $line = __LINE__ + 1;
        $this->error(\E_USER_DEPRECATED, 'Function old() is deprecated', __FILE__, $line);

        $root = $this->finish($collector);

        $record = $this->records->records[0];
        $this->assertSame(SpanEvent::EXCEPTION_EVENT_NAME, $record->eventName);
        $this->assertSame(self::START + 3, $record->epochNanos);
        $this->assertSame(Severity::Info, $record->severity);
        $this->assertSame('Deprecated', $record->severityText);
        $this->assertSame('Deprecated: Function old() is deprecated', $record->body);
        $this->assertSame('E_USER_DEPRECATED', $record->exception?->type);
        $this->assertSame(
            [
                // The test's frames are in the package's namespace, so cut with the handler's: the first frame outside
                // it is PHPUnit's.
                'code.function.name' => TestCase::class . '->invokeTestMethod',
                'code.file.path' => __FILE__,
                'code.line.number' => $line,
            ],
            $record->attributes->toArray(),
        );
        $this->assertTrue($record->traceId?->equals($this->tracer->getTraceId()));
        $this->assertTrue($record->spanId?->equals($root->spanId));
        $this->assertTrue($record->sampled);
    }

    /** @return iterable<string, array{bool, list<string>}> */
    public static function bodies(): iterable
    {
        yield 'messages on' => [true, ['Warning: a warning', 'Uncaught RuntimeException: uncaught', 'LogicException: recorded', 'Fatal error: fatal']];
        yield 'messages off' => [false, ['Warning', 'Uncaught RuntimeException', 'LogicException', 'Fatal error']];
    }

    /** @param list<string> $expected */
    #[Test]
    #[DataProvider('bodies')]
    public function theBodyIsADisplayLineForEachKind(bool $messages, array $expected): void
    {
        $collector = $this->collector(['messages' => $messages]);
        $this->error(\E_USER_WARNING, 'a warning');
        $this->uncaught(new \RuntimeException('uncaught'));
        $collector->recordException(new \LogicException('recorded'));
        $this->handler->handleFatalError(['type' => \E_ERROR, 'message' => 'fatal', 'file' => '/srv/www/file.php', 'line' => 3]);

        $this->finish($collector);

        $this->assertSame($expected, \array_map(static fn (LogRecord $record): string => $record->body, $this->records->records));
        $this->assertSame([Severity::Warn, Severity::Fatal, Severity::Error, Severity::Fatal], \array_map(static fn (LogRecord $record): Severity => $record->severity, $this->records->records));
        $this->assertSame(['Warning', 'Fatal error', 'error', 'Fatal error'], \array_map(static fn (LogRecord $record): string => $record->severityText, $this->records->records));
    }

    #[Test]
    public function aRecordedThrowableKeepsItsAttributesThroughTheRuleAndWinsOnASharedKey(): void
    {
        $collector = $this->collector();
        $collector->recordException(new \RuntimeException('recorded'), ['order.id' => 12, 'code.line.number' => 1, 'db.statement' => 'SELECT 1', 'exception.stacktrace' => 'trace']);

        $this->finish($collector);

        $attributes = $this->records->records[0]->attributes;
        $this->assertSame(12, $attributes->get('order.id'));
        $this->assertSame(1, $attributes->get('code.line.number'));
        $this->assertFalse($attributes->has('db.statement'));
        $this->assertFalse($attributes->has('exception.stacktrace'));
    }

    #[Test]
    public function noRecordCarriesTheRequestsAttributes(): void
    {
        $collector = $this->collector();
        $this->tracer->getRootSpan()->setAttribute('url.path', '/page');
        $this->tracer->getRootSpan()->setAttribute('wp.context', 'front');
        $this->error(\E_USER_WARNING, 'warning');

        $this->finish($collector);

        foreach (['url.path', 'wp.context', 'wp.transaction.name', 'http.request.method'] as $key) {
            $this->assertFalse($this->records->records[0]->attributes->has($key), $key);
        }
    }

    #[Test]
    public function withoutAProcessorNoRecordIsBuiltAndTheCountersAreWritten(): void
    {
        $logger = new Logger();
        $backtraces = new BacktraceFactory();
        $collector = new ErrorCollector($this->hooks, $this->clock, new ExceptionDataFactory($backtraces), $backtraces, $logger, new Rescue(), handler: $this->handler);
        $collector->register($this->tracer);
        $this->error(\E_USER_WARNING, 'warning');
        // Added before the end: it gets what follows.
        $collector->end();
        $late = new RecordingLogRecordProcessor();
        $logger->addLogRecordProcessor($late);
        $collector->end();
        $this->tracer->end();

        $this->assertSame([], $late->records);
        $this->assertSame(1, $this->spans->get('GET')?->attributes->get('php.error.count'));
    }

    #[Test]
    public function aProcessorAddedDuringTheRequestGetsTheRecords(): void
    {
        $logger = new Logger();
        $backtraces = new BacktraceFactory();
        $collector = new ErrorCollector($this->hooks, $this->clock, new ExceptionDataFactory($backtraces), $backtraces, $logger, new Rescue(), handler: $this->handler);
        $collector->register($this->tracer);
        $this->error(\E_USER_WARNING, 'before the processor');
        $logger->addLogRecordProcessor($this->records);

        $collector->end();

        $this->assertCount(1, $this->records->records);
    }

    #[Test]
    public function endEmitsOnceAndCapturesNothingAfter(): void
    {
        $collector = $this->collector();
        $this->error(\E_USER_WARNING, 'warning');
        $collector->end();
        $this->error(\E_USER_WARNING, 'after the end');
        $this->uncaught(new \RuntimeException('after the end'));
        $collector->recordException(new \RuntimeException('after the end'));
        $this->handler->handleFatalError(['type' => \E_ERROR, 'message' => 'after the end', 'file' => '/srv/www/file.php', 'line' => 3]);
        $collector->end();
        $this->tracer->end();

        $this->assertCount(1, $this->records->records);
        $root = $this->spans->get('GET');
        $this->assertCount(1, $root?->events ?? []);
        $this->assertSame(StatusCode::Unset, $root?->status->code);
        $this->assertSame(1, $root?->attributes->get('php.error.count'));
    }

    #[Test]
    public function withoutAProcessorNoRecordIsEvenBuilt(): void
    {
        // A time before the epoch: building its record would throw.
        $this->clock = new TestClock(-1);
        $this->tracer = $this->tracer(true);
        $logger = new Logger();
        $backtraces = new BacktraceFactory();
        $collector = new ErrorCollector($this->hooks, $this->clock, new ExceptionDataFactory($backtraces), $backtraces, $logger, new Rescue(), handler: $this->handler);
        $collector->register($this->tracer);
        $this->error(\E_USER_WARNING, 'never built');

        $collector->end();

        $this->assertSame(1, $this->tracer->getRootSpan()->getAttributes()->get('php.error.count'));
    }

    #[Test]
    public function aThrowableRecordedBeforeRegisterHasNoTraceContext(): void
    {
        $backtraces = new BacktraceFactory();
        $collector = new ErrorCollector($this->hooks, $this->clock, new ExceptionDataFactory($backtraces), $backtraces, $this->logger, new Rescue());

        $collector->recordException(new \RuntimeException('before register'));
        $collector->end();

        $this->assertCount(1, $this->records->records);
        $this->assertNull($this->records->records[0]->traceId);
        $this->assertNull($this->records->records[0]->spanId);
        $this->assertFalse($this->records->records[0]->sampled);
    }

    #[Test]
    public function partsThatWouldRunTogetherStayApartInTheKey(): void
    {
        $collector = $this->collector();
        // Without the separators each pair would make one key.
        $this->error(2, 'm', '4/f', 3);
        $this->error(24, 'm', '/f', 3);
        $this->error(\E_USER_WARNING, 'm', '/f1', 2);
        $this->error(\E_USER_WARNING, 'm', '/f', 12);
        $this->error(\E_USER_WARNING, '2m', '/g', 1);
        $this->error(\E_USER_WARNING, 'm', '/g', 12);

        $this->finish($collector);

        $this->assertCount(6, $this->records->records);
    }

    #[Test]
    public function aFailingProcessorKeepsTheOtherRecordsFromNone(): void
    {
        $logger = new Logger();
        $logger->addLogRecordProcessor(new class implements LogRecordProcessorInterface {
            private int $calls = 0;

            public function onEmit(LogRecord $record): void
            {
                if (++$this->calls <= 2) {
                    throw new \RuntimeException('processor failure ' . $this->calls);
                }
            }

            public function forceFlush(): void
            {
            }
        });
        $logger->addLogRecordProcessor($this->records);
        $backtraces = new BacktraceFactory();
        $collector = new ErrorCollector($this->hooks, $this->clock, new ExceptionDataFactory($backtraces), $backtraces, $logger, new Rescue(), handler: $this->handler);
        $collector->register($this->tracer);
        $this->error(\E_USER_WARNING, 'first');
        $this->error(\E_USER_WARNING, 'second');
        $this->error(\E_USER_WARNING, 'third');

        try {
            $collector->end();
            $this->fail('The failure was not rethrown.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('processor failure 1', $exception->getMessage());
        }
        $this->assertCount(3, $this->records->records);
    }

    #[Test]
    public function aPhpErrorKeepsAtMostSixteenFramesOfFiveKeysAndNoArgument(): void
    {
        $collector = $this->collector();
        \wpobs_errors_deep(30, static function (string $secret): void {
            \trigger_error($secret === '' ? 'empty' : 'deep', \E_USER_WARNING);
        }, 'p4ssw0rd-secret');

        $this->finish($collector);

        $this->assertSame(16, ErrorCollector::FRAME_COUNT_LIMIT);
        $this->assertCount(ErrorCollector::FRAME_COUNT_LIMIT, $this->records->records[0]->exception?->frames ?? []);
        $this->assertKept($collector, ErrorCollector::FRAME_COUNT_LIMIT, 'p4ssw0rd-secret');
        $this->assertStringNotContainsString('p4ssw0rd-secret', \serialize($this->records->records));
    }

    #[Test]
    public function anUncaughtThrowableKeepsAtMostFiftyFramesAndNoArgument(): void
    {
        $collector = $this->collector();
        try {
            \wpobs_errors_deep(60, static function (string $secret): never {
                throw new \RuntimeException('deep ' . \strlen($secret));
            }, 'p4ssw0rd-secret');
        } catch (\RuntimeException $exception) {
            $this->uncaught($exception);
        }

        $root = $this->finish($collector);

        $this->assertSame(50, ErrorCollector::FATAL_FRAME_COUNT_LIMIT);
        $this->assertCount(ErrorCollector::FATAL_FRAME_COUNT_LIMIT, $this->records->records[0]->exception?->frames ?? []);
        $this->assertCount(ErrorCollector::FATAL_FRAME_COUNT_LIMIT, $root->events[0]->exception?->frames ?? []);
        $this->assertKept($collector, ErrorCollector::FATAL_FRAME_COUNT_LIMIT, 'p4ssw0rd-secret');
        $this->assertSame([$this->flattened($exception->getTrace(), ErrorCollector::FATAL_FRAME_COUNT_LIMIT)], $this->kept($collector));
        $this->assertStringNotContainsString('p4ssw0rd-secret', \serialize([$this->records->records, $root]));
    }

    #[Test]
    public function aRecordedThrowableKeepsAtMostSixteenFrames(): void
    {
        $collector = $this->collector();
        try {
            \wpobs_errors_deep(30, static function (string $secret): never {
                throw new \RuntimeException('deep ' . \strlen($secret));
            }, 'p4ssw0rd-secret');
        } catch (\RuntimeException $exception) {
            $collector->recordException($exception);
        }

        $root = $this->finish($collector);

        $this->assertCount(ErrorCollector::FRAME_COUNT_LIMIT, $this->records->records[0]->exception?->frames ?? []);
        $this->assertKept($collector, ErrorCollector::FRAME_COUNT_LIMIT, 'p4ssw0rd-secret');
        $this->assertSame([$this->flattened($exception->getTrace(), ErrorCollector::FRAME_COUNT_LIMIT)], $this->kept($collector));
        // The event of an error the request survives carries no frame.
        $this->assertSame([], $root->events[0]->exception?->frames);
    }

    #[Test]
    public function aThrowableIsReducedWhenItIsCapturedNotAtTheEnd(): void
    {
        // A production php.ini keeps the arguments out of every trace: the test would then prove nothing.
        $ignored = \ini_set('zend.exception_ignore_args', '0'); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restored below.
        try {
            $throwables = [];
            foreach (['recorded', 'uncaught'] as $kind) {
                try {
                    \wpobs_errors_deep(3, static function (string $secret) use ($kind): never {
                        throw new \RuntimeException($kind . ' ' . \strlen($secret));
                    }, 'p4ssw0rd-secret');
                } catch (\RuntimeException $exception) {
                    $throwables[$kind] = $exception;
                }
            }
        } finally {
            \ini_set('zend.exception_ignore_args', (string) $ignored); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restores the setting.
        }
        $collector = $this->collector();
        $this->assertStringContainsString('p4ssw0rd-secret', \print_r(\array_column($throwables['recorded']->getTrace(), 'args'), true), 'the trace holds it');

        $collector->recordException($throwables['recorded']);
        $this->uncaught($throwables['uncaught']);

        // Before end(): what the request keeps until then holds no argument and no object.
        $this->assertCount(2, $this->kept($collector));
        $this->assertKept($collector, ErrorCollector::FATAL_FRAME_COUNT_LIMIT, 'p4ssw0rd-secret');
        $this->finish($collector);
    }

    #[Test]
    public function aFatalErrorKeepsTheFramesOfItsTraceWithoutArguments(): void
    {
        $collector = $this->collector();
        $trace = [
            ['function' => 'wpobs_render', 'file' => '/srv/www/a.php', 'line' => 3, 'args' => ['p4ssw0rd-secret']],
            ['function' => 'run', 'class' => 'App\\Kernel', 'type' => '->', 'file' => '/srv/www/b.php', 'line' => 9, 'args' => []],
            'not a frame',
            ['function' => '{main}', 'line' => 'not a line', 'file' => 7, 'class' => null],
        ];

        $this->handler->handleFatalError(['type' => \E_ERROR, 'message' => 'fatal', 'file' => '/srv/www/a.php', 'line' => 5, 'trace' => $trace]);
        $this->finish($collector);

        $this->assertSame([[
            ['function' => 'wpobs_render', 'file' => '/srv/www/a.php', 'line' => 3],
            ['function' => 'run', 'class' => 'App\\Kernel', 'type' => '->', 'file' => '/srv/www/b.php', 'line' => 9],
            ['function' => '{main}'],
        ],], $this->kept($collector));
    }

    /**
     * The frames a trace is flattened to: the five keys, in the order the collector writes them.
     *
     * @param array<mixed> $trace
     * @return list<array<string, mixed>>
     */
    private function flattened(array $trace, int $limit): array
    {
        $frames = [];
        foreach (\array_slice($trace, 0, $limit) as $frame) {
            $this->assertIsArray($frame);
            $flat = ['function' => $frame['function']];
            foreach (['class', 'type', 'file', 'line'] as $key) {
                if (isset($frame[$key])) {
                    $flat[$key] = $frame[$key];
                }
            }
            $frames[] = $flat;
        }

        return $frames;
    }

    /** @return list<mixed> the frames the collector keeps, per error */
    private function kept(ErrorCollector $collector): array
    {
        $errors = (new \ReflectionProperty(ErrorCollector::class, 'errors'))->getValue($collector);
        $this->assertIsArray($errors);

        return \array_values(\array_map(static fn (mixed $error): mixed => \is_array($error) ? $error['frames'] : null, $errors));
    }

    /** What the collector keeps of each error: at most $limit frames of the five keys, and nothing of the argument. */
    private function assertKept(ErrorCollector $collector, int $limit, string $secret): void
    {
        $errors = (new \ReflectionProperty(ErrorCollector::class, 'errors'))->getValue($collector);
        $this->assertIsArray($errors);
        foreach ($errors as $error) {
            $this->assertIsArray($error);
            $this->assertIsArray($error['frames']);
            $this->assertLessThanOrEqual($limit, \count($error['frames']));
            foreach ($error['frames'] as $frame) {
                $this->assertIsArray($frame);
                $this->assertSame([], \array_diff(\array_keys($frame), ['function', 'class', 'type', 'file', 'line']));
            }
            $this->assertStringNotContainsString($secret, \serialize($error));
        }
    }
}

// phpcs:enable
