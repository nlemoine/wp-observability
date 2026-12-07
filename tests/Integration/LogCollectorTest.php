<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use ColinODell\PsrTestLogger\TestLogger;
use Mantle\Testkit\TestCase;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\ExceptionDataFactory;
use n5s\WpObservability\Collector\LogCollector;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Logs\Logger;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\PsrLogger;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingLogRecordProcessor;
use n5s\WpObservability\Trace\AttributesFactory;
use n5s\WpObservability\Trace\ExceptionData;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\Test;

/**
 * The action fired by the real do_action() on the real WP_Hook, through the seam the package registers with and its
 * Rescue.
 */
final class LogCollectorTest extends TestCase
{
    private const int T0 = 10_000_000_000;

    private const string LOG = 'wp_observability/log';

    private RecordingLogRecordProcessor $processor;

    private TestLogger $logged;

    protected function setUp(): void
    {
        parent::setUp();
        $clock = new TestClock(self::T0);
        $tracer = new Tracer($clock, TraceId::generate(), true);
        $tracer->startSpan('GET', startEpochNanos: self::T0);
        $logger = new Logger();
        $this->processor = new RecordingLogRecordProcessor();
        $logger->addLogRecordProcessor($this->processor);
        $this->logged = new TestLogger();
        $rescue = new Rescue($this->logged);
        $exceptions = new ExceptionDataFactory();
        // The package booted by tests/bootstrap.php listens first, under rethrow: its listener is removed, and Mantle's
        // per-test restore puts it back.
        \remove_all_actions(self::LOG);
        $psrLogger = new PsrLogger(
            $rescue,
            $clock,
            (new AttributesFactory())->createFromContext(...),
            static fn (\Throwable $throwable): ExceptionData => $exceptions->createFromThrowable($throwable, 16),
            $logger,
            $tracer,
        );
        (new LogCollector(new WpHookKitHooks($rescue), $psrLogger))->register($tracer);
    }

    /** @return list<array{string, string, array<string, mixed>}> */
    private function records(): array
    {
        return \array_map(static fn (LogRecord $record): array => [$record->severityText, $record->body, $record->attributes->toArray()], $this->processor->records);
    }

    #[Test]
    public function aCallWithThreeArgumentsIsOneRecord(): void
    {
        \do_action(self::LOG, 'warning', 'Payment refused', ['order.id' => 7, 'exception' => new \RuntimeException('declined')]);

        $this->assertSame([['warning', 'Payment refused', ['order.id' => 7]]], $this->records());
        $this->assertSame(\RuntimeException::class, $this->processor->records[0]->exception?->type);
        $this->assertSame([], $this->logged->records);
    }

    #[Test]
    public function aCallWithOneArgumentOrNoneDoesNothing(): void
    {
        \do_action(self::LOG, 'error');
        // do_action() passes an empty string for a missing first argument.
        \do_action(self::LOG);

        $this->assertSame([], $this->records());
        $this->assertSame([], $this->logged->records);
    }

    #[Test]
    public function aCallWithMoreArgumentsReadsTheFirstThree(): void
    {
        \do_action(self::LOG, 'info', 'Cache warmed', ['keys' => 3], 'a fourth');

        $this->assertSame([['info', 'Cache warmed', ['keys' => 3]]], $this->records());
    }

    #[Test]
    public function aStringableLevelIsNotRead(): void
    {
        $level = new class implements \Stringable {
            public function __toString(): string
            {
                throw new \RuntimeException('no level');
            }
        };

        \do_action(self::LOG, $level, 'message');

        $this->assertSame([], $this->records());
        $this->assertSame([], $this->logged->records, 'its __toString() never runs');
    }

    #[Test]
    public function aStringableLevelIsNotReadUnderRethrowEither(): void
    {
        \remove_all_actions(self::LOG);
        $tracer = new Tracer(new TestClock(self::T0), TraceId::generate(), true);
        $rescue = new Rescue($this->logged, rethrow: true);
        $psrLogger = new PsrLogger($rescue, new TestClock(self::T0), (new AttributesFactory())->createFromContext(...), static fn (\Throwable $throwable): ExceptionData => new ExceptionData($throwable::class));
        (new LogCollector(new WpHookKitHooks($rescue), $psrLogger))->register($tracer);
        $level = new class implements \Stringable {
            public function __toString(): string
            {
                throw new \RuntimeException('no level');
            }
        };

        // Under rethrow a cast that threw would reach this call.
        \do_action(self::LOG, $level, 'message');

        $this->assertSame([], $this->logged->records);
    }

    #[Test]
    public function theOtherCallbacksOfTheActionKeepTheirOrderAndArguments(): void
    {
        $received = [];
        $before = static function (mixed ...$arguments) use (&$received): void {
            $received[] = ['before', $arguments];
        };
        $after = static function (mixed ...$arguments) use (&$received): void {
            $received[] = ['after', $arguments];
        };
        \add_action(self::LOG, $after, 10, 3);
        // Added after the collector at its priority: it runs after it, as WP_Hook orders a priority.
        \add_action(self::LOG, $before, \PHP_INT_MIN, 3);

        \do_action(self::LOG, 'info', 'message', ['a' => 1]);

        $this->assertSame([['before', ['info', 'message', ['a' => 1]]], ['after', ['info', 'message', ['a' => 1]]]], $received);
        $this->assertSame([['info', 'message', ['a' => 1]]], $this->records());
    }
}
