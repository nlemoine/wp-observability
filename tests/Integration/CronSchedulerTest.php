<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use ColinODell\PsrTestLogger\TestLogger;
use Mantle\Testkit\TestCase;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Spool\CronScheduler;
use n5s\WpObservability\Spool\SpoolShipper;
use n5s\WpObservability\Tests\Support\ArraySpool;
use n5s\WpObservability\Tests\Support\RecordingTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The WP-Cron side of the drain on the real WordPress: the single event in the cron option through the real
 * wp_next_scheduled() and wp_schedule_single_event(), its run as core makes it (unscheduled, then fired) scheduling the
 * next one, all through the seam the package registers with and its Rescue. What wp-cron.php itself does with the
 * event, and with one left behind without its callback, is the HTTP suite's (SpoolTest). Mantle restores the hooks
 * after each test; the cron option is the test's database, rolled back too.
 */
final class CronSchedulerTest extends TestCase
{
    private const int NANOSECONDS = 1_000_000_000;

    private TestClock $clock;

    private ArraySpool $spool;

    private RecordingTransport $transport;

    private TestLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new TestClock(1_800_000_000 * self::NANOSECONDS);
        $this->spool = new ArraySpool($this->clock);
        $this->transport = new RecordingTransport();
        $this->logger = new TestLogger();
        // Only the scheduler on init: core's own callbacks would register everything a second time.
        \remove_all_actions('init');
        \wp_clear_scheduled_hook(CronScheduler::HOOK);
    }

    private function scheduler(): CronScheduler
    {
        $rescue = new Rescue($this->logger);

        return new CronScheduler(new WpHookKitHooks($rescue), new SpoolShipper($this->spool, $rescue, $this->clock, 512, 512, $this->transport));
    }

    /** A spans request of one span, in a window that is over. */
    private function pushClosed(string $name): void
    {
        $this->spool->push(Signal::Traces, '{"resourceSpans":[{"resource":{},"scopeSpans":[{"scope":{"name":"s"},"spans":[{"name":"' . $name . '"}]}]}]}');
        $this->clock->advance(60 * self::NANOSECONDS);
    }

    /** @return list<array{int, array<string, mixed>}> the event's timestamps and their entries in the cron option */
    private function events(): array
    {
        $events = [];
        foreach (\_get_cron_array() as $timestamp => $hooks) {
            foreach ($hooks[CronScheduler::HOOK] ?? [] as $event) {
                $events[] = [$timestamp, $event];
            }
        }

        return $events;
    }

    /** The event's run as wp-cron.php and WP-CLI's run_event() make it: removed from the option, then fired. */
    private function runEvent(): void
    {
        $timestamp = \wp_next_scheduled(CronScheduler::HOOK);
        if ($timestamp !== false) {
            \wp_unschedule_event($timestamp, CronScheduler::HOOK);
        }
        \do_action(CronScheduler::HOOK);
    }

    #[Test]
    public function theEventIsScheduledOnceOverTwoInits(): void
    {
        $this->scheduler()->register();
        $before = \time();

        \do_action('init');
        \do_action('init');

        $events = $this->events();
        $this->assertCount(1, $events);
        [$timestamp, $event] = $events[0];
        $this->assertGreaterThanOrEqual($before, $timestamp, 'due now');
        $this->assertLessThanOrEqual(\time(), $timestamp);
        $this->assertSame(['schedule' => false, 'args' => []], $event, 'a single event: nothing recurs once the callback is gone');
        $this->assertSame([], $this->logger->records);
    }

    /** Past core's ten minutes, where its own rule for identical single events would not see it. */
    #[Test]
    public function anEventAlreadyScheduledIsLeftAlone(): void
    {
        $this->scheduler()->register();
        \wp_schedule_single_event(\time() + 3600, CronScheduler::HOOK);

        \do_action('init');

        $events = $this->events();
        $this->assertCount(1, $events);
        $this->assertGreaterThan(\time() + 3000, $events[0][0]);
    }

    #[Test]
    public function aRunSchedulesTheNextOneAMinuteAhead(): void
    {
        $this->scheduler()->register();
        \do_action('init');
        $before = \time();

        $this->runEvent();

        $after = \time();
        $events = $this->events();
        $this->assertCount(1, $events);
        [$timestamp, $event] = $events[0];
        $this->assertGreaterThanOrEqual($before + 60, $timestamp);
        $this->assertLessThanOrEqual($after + 60, $timestamp);
        $this->assertSame(['schedule' => false, 'args' => []], $event);
        $this->assertSame([], $this->logger->records);
    }

    /** A run fired by hand while the next one waits: core refuses an identical single event within ten minutes. */
    #[Test]
    public function aRunWhileTheNextOneWaitsAddsNone(): void
    {
        $this->scheduler()->register();
        $next = \time() + 30;
        \wp_schedule_single_event($next, CronScheduler::HOOK);

        \do_action(CronScheduler::HOOK);

        $events = $this->events();
        $this->assertCount(1, $events);
        $this->assertSame($next, $events[0][0]);
    }

    /** The next run is scheduled before the drain: a drain that throws, or is killed, does not end the runs. */
    #[Test]
    public function aDrainThatThrowsLeavesTheNextRun(): void
    {
        $this->scheduler()->register();
        $this->pushClosed('a');
        $this->transport->addResponse(new \LogicException('the client failed'));

        $this->runEvent();

        $this->assertTrue($this->logger->hasErrorThatContains('LogicException: the client failed'));
        $this->assertCount(1, $this->events());
    }

    #[Test]
    public function theEventsFiringRunsOneDrain(): void
    {
        $this->scheduler()->register();
        $this->pushClosed('a');

        \do_action(CronScheduler::HOOK);

        $this->assertCount(1, $this->transport->sent);
        $this->assertStringContainsString('"name":"a"', $this->transport->sent[0][0]);
        $this->assertSame([], $this->spool->getSegments(Signal::Traces), 'the segment settled');
        $this->assertSame([], $this->logger->records);
    }

    /** @return iterable<string, array{int, bool}> seconds the first request takes, whether the next segment is sent */
    public static function timeLimits(): iterable
    {
        yield 'a second before the limit' => [CronScheduler::TIME_LIMIT - 1, true];
        yield 'at the limit' => [CronScheduler::TIME_LIMIT, false];
    }

    /** The event's run starts no request after thirty seconds: what is left waits for the next run. */
    #[Test]
    #[DataProvider('timeLimits')]
    public function theEventsRunStopsAfterThirtySeconds(int $seconds, bool $isSent): void
    {
        $this->scheduler()->register();
        $this->pushClosed('a');
        $this->pushClosed('b');
        $this->transport->addResponse(function () use ($seconds): null {
            $this->clock->advance($seconds * self::NANOSECONDS);

            return null;
        });

        \do_action(CronScheduler::HOOK);

        $this->assertCount($isSent ? 2 : 1, $this->transport->sent);
        $this->assertCount($isSent ? 0 : 1, $this->spool->getSegments(Signal::Traces));
        $this->assertSame(30, CronScheduler::TIME_LIMIT);
    }

    #[Test]
    public function aDrainThatThrowsIsContained(): void
    {
        $this->scheduler()->register();
        $this->pushClosed('a');
        // A client bug, not a failed export: SpoolShipper lets it through, the seam's Rescue contains it.
        $this->transport->addResponse(new \LogicException('the client failed'));

        \do_action(CronScheduler::HOOK);

        $this->assertTrue($this->logger->hasErrorThatContains('LogicException: the client failed'));
        $this->assertCount(1, $this->spool->getSegments(Signal::Traces), 'the segment kept whole');
        $this->assertTrue($this->spool->acquire(), 'the spool released');
    }
}
