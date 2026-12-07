<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Spool;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Exception\RuntimeException;
use n5s\WpObservability\Exception\TransportException;
use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Spool\FlushCommand;
use n5s\WpObservability\Spool\SpoolShipper;
use n5s\WpObservability\Tests\Support\ArraySpool;
use n5s\WpObservability\Tests\Support\RecordingCliHooks;
use n5s\WpObservability\Tests\Support\RecordingSpool;
use n5s\WpObservability\Tests\Support\RecordingTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WP_CLI\ExitException;

/**
 * The command's invocation in process, against WP-CLI's real WP_CLI class: its output through a recording logger,
 * its exit through WP-CLI's own capture_exit, which turns exit() into an ExitException (the switch runcommand() uses).
 * Registered by the real WP-CLI and run as a command in WpCliRequestTest, which Infection cannot see.
 */
final class FlushCommandTest extends TestCase
{
    private const int NANOSECONDS = 1_000_000_000;

    private TestClock $clock;

    private ArraySpool $arraySpool;

    private RecordingSpool $spool;

    private RecordingTransport $traces;

    private RecordingTransport $logs;

    private RecordingTransport $metrics;

    private TestLogger $logger;

    /** @var object{lines: list<array{string, string}>} */
    private object $output;

    private mixed $previousLogger;

    protected function setUp(): void
    {
        $this->clock = new TestClock(1_800_000_000 * self::NANOSECONDS);
        $this->arraySpool = new ArraySpool($this->clock);
        $this->spool = new RecordingSpool($this->arraySpool);
        $this->traces = new RecordingTransport();
        $this->logs = new RecordingTransport();
        $this->metrics = new RecordingTransport();
        $this->logger = new TestLogger();
        // WP-CLI's logger interface, duck-typed: what WP_CLI::log() and WP_CLI::error() write.
        $this->output = new class {
            /** @var list<array{string, string}> */
            public array $lines = [];

            /** @var list<string> */
            public array $warnings = [];

            public function info(string $message): void
            {
                $this->lines[] = ['info', $message];
            }

            public function error(string $message): void
            {
                $this->lines[] = ['error', $message];
            }

            /**
             * Kept apart from the command's lines: before it exits, WP-CLI 3 reads its --debug setting, and warns
             * that it is unknown where no run loaded WP-CLI's configuration, as here.
             */
            public function warning(string $message): void
            {
                $this->warnings[] = $message;
            }
        };
        $this->previousLogger = \WP_CLI::get_logger();
        \WP_CLI::set_logger($this->output);
        (new \ReflectionProperty(\WP_CLI::class, 'capture_exit'))->setValue(null, true);
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(\WP_CLI::class, 'capture_exit'))->setValue(null, false);
        \WP_CLI::set_logger($this->previousLogger);
    }

    private function command(): FlushCommand
    {
        $rescue = new Rescue($this->logger);

        return new FlushCommand(new RecordingCliHooks(), new SpoolShipper($this->spool, $rescue, $this->clock, 512, 512, $this->traces, $this->logs, $this->metrics), $rescue);
    }

    /** @return ?int the exit code, null when the command returned */
    private function invoke(): ?int
    {
        try {
            ($this->command())();
        } catch (ExitException $exception) {
            return (int) $exception->getCode();
        }

        return null;
    }

    /** A record, a span and a point, each in a window that is over. */
    private function pushClosed(): void
    {
        $this->spool->push(Signal::Logs, '{"resourceLogs":[{"resource":{},"scopeLogs":[{"scope":{"name":"s"},"logRecords":[{"body":{"stringValue":"r"}},{"body":{"stringValue":"q"}}]}]}]}');
        $this->spool->push(Signal::Traces, '{"resourceSpans":[{"resource":{},"scopeSpans":[{"scope":{"name":"s"},"spans":[{"name":"a"}]}]}]}');
        $this->spool->push(Signal::Metrics, '{"resourceMetrics":[{"resource":{},"scopeMetrics":[{"scope":{"name":"s"},"metrics":[{"name":"c","sum":{"aggregationTemporality":1,"isMonotonic":true,"dataPoints":[{"asInt":"1"}]}}]}]}]}');
        $this->clock->advance(60 * self::NANOSECONDS);
    }

    /** @return list<array{string, string}> the three lines of counts, as the command prints them */
    private function counts(string $logs, string $traces, string $metrics): array
    {
        return [['info', 'logs: ' . $logs], ['info', 'traces: ' . $traces], ['info', 'metrics: ' . $metrics]];
    }

    private const string NOTHING_LOGS = '0 request(s) sent with 0 log record(s); 0 request(s) failed, 0 log record(s) lost, 0 rejected by the receiver, 0 unreadable entry(ies), 0 window(s) left.';

    private const string NOTHING_TRACES = '0 request(s) sent with 0 span(s); 0 request(s) failed, 0 span(s) lost, 0 rejected by the receiver, 0 unreadable entry(ies), 0 window(s) left.';

    private const string NOTHING_METRICS = '0 request(s) sent with 0 data point(s); 0 request(s) failed, 0 data point(s) lost, 0 rejected by the receiver, 0 unreadable entry(ies), 0 window(s) left.';

    private const string NOT_EVERYTHING = 'Not everything was sent: the lines above say what waits or was lost.';

    private const string NOTHING_METRICS_ONE_LEFT = '0 request(s) sent with 0 data point(s); 0 request(s) failed, 0 data point(s) lost, 0 rejected by the receiver, 0 unreadable entry(ies), 1 window(s) left.';

    #[Test]
    public function aRunThatSentEverythingPrintsItsCountsAndExitsZero(): void
    {
        $this->pushClosed();

        $this->assertNull($this->invoke());

        $this->assertSame($this->counts('1 request(s) sent with 2 log record(s); 0 request(s) failed, 0 log record(s) lost, 0 rejected by the receiver, 0 unreadable entry(ies), 0 window(s) left.', '1 request(s) sent with 1 span(s); 0 request(s) failed, 0 span(s) lost, 0 rejected by the receiver, 0 unreadable entry(ies), 0 window(s) left.', '1 request(s) sent with 1 data point(s); 0 request(s) failed, 0 data point(s) lost, 0 rejected by the receiver, 0 unreadable entry(ies), 0 window(s) left.'), $this->output->lines);
        $this->assertSame([], $this->logger->records);
    }

    #[Test]
    public function anEmptySpoolExitsZero(): void
    {
        $this->assertNull($this->invoke());

        $this->assertSame($this->counts(self::NOTHING_LOGS, self::NOTHING_TRACES, self::NOTHING_METRICS), $this->output->lines);
    }

    #[Test]
    public function aSpoolHeldByAnotherDrainExitsZeroAndSaysSo(): void
    {
        $this->pushClosed();
        $this->assertTrue($this->arraySpool->acquire());

        $this->assertNull($this->invoke());

        $this->assertSame([['info', 'Another drain holds the spool: it sends what waits.']], $this->output->lines);
        $this->assertSame([], $this->traces->sent);
    }

    #[Test]
    public function aFailureThatMayPassExitsOne(): void
    {
        $this->pushClosed();
        $this->logs->addResponse(new TransportException('OTLP export to https://collector.test/v1/logs returned HTTP 503.', true));

        $this->assertSame(1, $this->invoke());

        $this->assertSame([
            ...$this->counts('0 request(s) sent with 0 log record(s); 1 request(s) failed, 0 log record(s) lost, 0 rejected by the receiver, 0 unreadable entry(ies), 1 window(s) left.', '1 request(s) sent with 1 span(s); 0 request(s) failed, 0 span(s) lost, 0 rejected by the receiver, 0 unreadable entry(ies), 0 window(s) left.', '1 request(s) sent with 1 data point(s); 0 request(s) failed, 0 data point(s) lost, 0 rejected by the receiver, 0 unreadable entry(ies), 0 window(s) left.'),
            ['error', self::NOT_EVERYTHING],
        ], $this->output->lines);
    }

    #[Test]
    public function aRefusalForGoodExitsOne(): void
    {
        $this->pushClosed();
        $this->traces->addResponse(new TransportException('OTLP export to https://collector.test/v1/traces returned HTTP 400.', false));

        $this->assertSame(1, $this->invoke());

        $this->assertSame('traces: 0 request(s) sent with 0 span(s); 1 request(s) failed, 1 span(s) lost, 0 rejected by the receiver, 0 unreadable entry(ies), 0 window(s) left.', $this->output->lines[1][1]);
        $this->assertSame(['error', self::NOT_EVERYTHING], $this->output->lines[3]);
    }

    /**
     * Items a receiver rejected in a partial success are data it refused: lost as surely as a refused request's, so the
     * run exits 1 as cboxdk's does when anything was refused.
     */
    #[Test]
    public function itemsRejectedByAReceiverExitOne(): void
    {
        $this->pushClosed();
        $this->logs->addResponse('{"partialSuccess":{"rejectedLogRecords":"1","errorMessage":"too old"}}');

        $this->assertSame(1, $this->invoke());

        $this->assertSame('logs: 1 request(s) sent with 2 log record(s); 0 request(s) failed, 0 log record(s) lost, 1 rejected by the receiver, 0 unreadable entry(ies), 0 window(s) left.', $this->output->lines[0][1]);
        $this->assertSame(['error', self::NOT_EVERYTHING], $this->output->lines[3]);
    }

    #[Test]
    public function anUnreadableEntryExitsOne(): void
    {
        $this->spool->push(Signal::Traces, 'not a request');
        $this->clock->advance(60 * self::NANOSECONDS);

        $this->assertSame(1, $this->invoke());

        $this->assertSame('traces: 0 request(s) sent with 0 span(s); 0 request(s) failed, 0 span(s) lost, 0 rejected by the receiver, 1 unreadable entry(ies), 0 window(s) left.', $this->output->lines[1][1]);
    }

    /** A spool that cannot be reached: no count, since nothing was read, and why. */
    #[Test]
    public function aSpoolThatCannotBeTakenExitsOneWithItsReason(): void
    {
        $this->spool->failOn('acquire', new RuntimeException('Cannot open the lock file /spool/spool.lock: Permission denied'));

        $this->assertSame(1, $this->invoke());

        $this->assertSame([['error', 'The drain stopped: Cannot open the lock file /spool/spool.lock: Permission denied']], $this->output->lines);
    }

    /** A spool that fails during the run: the counts of what it did, then why. */
    #[Test]
    public function aSpoolThatFailsDuringTheRunExitsOneAfterItsCounts(): void
    {
        $this->pushClosed();
        $this->spool->failOn('getSegments', new RuntimeException('Cannot list /spool.'));

        $this->assertSame(1, $this->invoke());

        $this->assertSame([
            ...$this->counts(self::NOTHING_LOGS, self::NOTHING_TRACES, self::NOTHING_METRICS),
            ['error', 'The drain stopped: Cannot list /spool.'],
        ], $this->output->lines);
    }

    /** A failure of the package or of the client, which the drain lets through: contained, logged, exit 1. */
    #[Test]
    public function aDrainThatThrowsExitsOne(): void
    {
        $this->pushClosed();
        $this->logs->addResponse(new \LogicException('the client failed'));

        $this->assertSame(1, $this->invoke());

        $this->assertSame([['error', 'The drain failed: the site\'s log says why.']], $this->output->lines);
        $this->assertTrue($this->logger->hasErrorThatContains('LogicException: the client failed'));
    }

    /** The command waits for the end of the wp-config.php the boot runs in, and a boot after it catches up. */
    #[Test]
    public function theRegistrationWaitsForTheConfigurationToLoad(): void
    {
        $hooks = new RecordingCliHooks();
        $rescue = new Rescue($this->logger);

        (new FlushCommand($hooks, new SpoolShipper($this->spool, $rescue, $this->clock, 512, 512), $rescue))->register();

        $this->assertTrue($hooks->has('after_wp_config_load'));
        $this->assertSame([], $hooks->replayed, 'nothing to catch up');
        $this->assertSame([], $this->output->lines, 'nothing printed');
        $this->assertSame([], $this->spool->calls, 'nothing read');
    }

    /** A boot after the configuration loaded (a late boot) still adds the command: the hook is replayed. */
    #[Test]
    public function aRegistrationAfterTheConfigurationLoadedCatchesUp(): void
    {
        $hooks = new RecordingCliHooks();
        $rescue = new Rescue($this->logger);
        $hooks->fire('after_wp_config_load');

        (new FlushCommand($hooks, new SpoolShipper($this->spool, $rescue, $this->clock, 512, 512), $rescue))->register();

        $this->assertSame(['after_wp_config_load'], $hooks->replayed);
        $this->assertSame([], $this->logger->records, 'WP_CLI::add_command() called without a failure');
    }

    /** @return iterable<string, array{int, bool}> seconds the first request takes, whether the next segment is sent */
    public static function timeLimits(): iterable
    {
        yield 'a second before the limit' => [FlushCommand::TIME_LIMIT - 1, true];
        yield 'at the limit' => [FlushCommand::TIME_LIMIT, false];
    }

    #[Test]
    #[DataProvider('timeLimits')]
    public function theTimeLimitIsFiftySeconds(int $seconds, bool $isSent): void
    {
        // A segment that waits while a request takes its time: past the limit the next is left for a later run.
        $this->pushClosed();
        $this->logs->addResponse(function () use ($seconds): null {
            $this->clock->advance($seconds * self::NANOSECONDS);

            return null;
        });

        $this->assertSame($isSent ? null : 1, $this->invoke());

        $this->assertSame(\sprintf('traces: %d request(s) sent with %1$d span(s); 0 request(s) failed, 0 span(s) lost, 0 rejected by the receiver, 0 unreadable entry(ies), %d window(s) left.', (int) $isSent, (int) !$isSent), $this->output->lines[1][1]);
        $this->assertSame(50, FlushCommand::TIME_LIMIT);
    }

    /** A signal the command's process does not export: its windows are left, and the run exits 1. */
    #[Test]
    public function aSignalTheCommandDoesNotExportExitsOne(): void
    {
        $this->pushClosed();
        $rescue = new Rescue($this->logger);
        $command = new FlushCommand(new RecordingCliHooks(), new SpoolShipper($this->spool, $rescue, $this->clock, 512, 512, $this->traces, $this->logs), $rescue);

        try {
            $command();
            $this->fail('The command exited 0.');
        } catch (ExitException $exception) {
            $this->assertSame(1, $exception->getCode());
        }

        $this->assertSame([
            ...$this->counts('1 request(s) sent with 2 log record(s); 0 request(s) failed, 0 log record(s) lost, 0 rejected by the receiver, 0 unreadable entry(ies), 0 window(s) left.', '1 request(s) sent with 1 span(s); 0 request(s) failed, 0 span(s) lost, 0 rejected by the receiver, 0 unreadable entry(ies), 0 window(s) left.', self::NOTHING_METRICS_ONE_LEFT),
            ['error', self::NOT_EVERYTHING],
        ], $this->output->lines);
    }
}
