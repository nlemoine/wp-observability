<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Spool\Segment;
use n5s\WpObservability\Spool\SpoolInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The contract of SpoolInterface, run on every store: each store's test extends this class and builds its spool on the
 * clock given, with windows of a minute (as cache/integration-tests run one suite of PSR-6 cases on every pool).
 */
abstract class SpoolTestCase extends TestCase
{
    protected const int NANOSECONDS = 1_000_000_000;

    /** A window's start: 30,000,000 minutes after the epoch. */
    protected const int START = 1_800_000_000;

    protected TestClock $clock;

    abstract protected function createSpool(): SpoolInterface;

    protected function setUp(): void
    {
        $this->clock = new TestClock(self::START * self::NANOSECONDS);
    }

    protected function advance(int $seconds): void
    {
        $this->clock->advance($seconds * self::NANOSECONDS);
    }

    /**
     * Each segment as its window in seconds and its entries.
     *
     * @return list<array{int, int, list<string>}>
     */
    protected static function describe(SpoolInterface $spool, Signal $signal): array
    {
        $segments = [];
        foreach ($spool->getSegments($signal) as $segment) {
            self::assertSame($signal, $segment->signal);
            $segments[] = [\intdiv($segment->startEpochNanos, self::NANOSECONDS), \intdiv($segment->epochNanos, self::NANOSECONDS), self::entries($segment)];
        }

        return $segments;
    }

    /** @return list<string> */
    protected static function entries(Segment $segment): array
    {
        $entries = [];
        foreach ($segment->entries as $entry) {
            $entries[] = $entry;
        }

        return $entries;
    }

    protected static function first(SpoolInterface $spool, Signal $signal): Segment
    {
        foreach ($spool->getSegments($signal) as $segment) {
            return $segment;
        }

        self::fail('No segment of ' . $signal->value . ' handed out.');
    }

    #[Test]
    public function anEntryIsHandedOutOnlyOnceItsWindowIsOver(): void
    {
        $spool = $this->createSpool();
        $this->advance(5);
        $spool->push(Signal::Traces, '{"a":1}');

        $this->assertSame([], self::describe($spool, Signal::Traces));
        $this->clock->advance(55 * self::NANOSECONDS - 1);
        $this->assertSame([], self::describe($spool, Signal::Traces), 'the window ends at its last nanosecond');
        $this->clock->advance(1);
        $this->assertSame([[self::START, self::START + 60, ['{"a":1}']]], self::describe($spool, Signal::Traces));
    }

    #[Test]
    public function anEntryPushedAtTheWindowsEndGoesToTheNextWindow(): void
    {
        $spool = $this->createSpool();
        $this->clock->advance(60 * self::NANOSECONDS - 1);
        $spool->push(Signal::Traces, 'a');
        $this->clock->advance(1);
        $spool->push(Signal::Traces, 'b');
        $this->advance(60);

        $this->assertSame([[self::START, self::START + 60, ['a']], [self::START + 60, self::START + 120, ['b']]], self::describe($spool, Signal::Traces));
    }

    #[Test]
    public function segmentsComeOldestFirstWithTheirEntriesInOrder(): void
    {
        $spool = $this->createSpool();
        $spool->push(Signal::Logs, 'a');
        $spool->push(Signal::Logs, 'b');
        $this->advance(125);
        $spool->push(Signal::Logs, 'd');
        $this->advance(-65);
        $spool->push(Signal::Logs, 'c');
        $this->advance(125);

        $this->assertSame(
            [[self::START, self::START + 60, ['a', 'b']], [self::START + 60, self::START + 120, ['c']], [self::START + 120, self::START + 180, ['d']]],
            self::describe($spool, Signal::Logs),
        );
    }

    #[Test]
    public function getSegmentsHandsOutOneSignalOnly(): void
    {
        $spool = $this->createSpool();
        $spool->push(Signal::Traces, 't');
        $spool->push(Signal::Logs, 'l');
        $spool->push(Signal::Metrics, 'm');
        $this->advance(60);

        $this->assertSame([[self::START, self::START + 60, ['t']]], self::describe($spool, Signal::Traces));
        $this->assertSame([[self::START, self::START + 60, ['l']]], self::describe($spool, Signal::Logs));
        $this->assertSame([[self::START, self::START + 60, ['m']]], self::describe($spool, Signal::Metrics));
    }

    #[Test]
    public function aSegmentHandedOutIsNeverAddedTo(): void
    {
        $spool = $this->createSpool();
        $spool->push(Signal::Traces, 'a');
        $this->advance(60);
        $segment = self::first($spool, Signal::Traces);
        $spool->push(Signal::Traces, 'b');

        $this->assertSame(['a'], self::entries($segment));
        $this->assertSame(['a'], self::entries($segment), 'entries may be read again');
    }

    #[Test]
    public function payloadsComeBackByteForByte(): void
    {
        $spool = $this->createSpool();
        $payloads = ['', ' ', "\r", "\t{\"é\":\"\\u0000\"}\r", \str_repeat('x', 100_000), "\0\x01\xff"];
        foreach ($payloads as $payload) {
            $spool->push(Signal::Metrics, $payload);
        }
        $this->advance(60);

        $this->assertSame($payloads, self::entries(self::first($spool, Signal::Metrics)));
    }

    #[Test]
    public function deleteSettlesTheSegment(): void
    {
        $spool = $this->createSpool();
        $spool->push(Signal::Traces, 'a');
        $this->advance(60);
        $spool->push(Signal::Traces, 'b');
        $this->advance(60);
        $segment = self::first($spool, Signal::Traces);

        $spool->delete($segment);
        $spool->delete($segment);

        $this->assertSame([[self::START + 60, self::START + 120, ['b']]], self::describe($spool, Signal::Traces));
    }

    #[Test]
    public function requeueKeepsTheGivenEntriesInOrderUnderTheSameWindow(): void
    {
        $spool = $this->createSpool();
        $spool->push(Signal::Logs, 'a');
        $spool->push(Signal::Logs, 'b');
        $spool->push(Signal::Logs, 'c');
        $this->advance(60);
        $segment = self::first($spool, Signal::Logs);

        $spool->requeue($segment, (static function (): \Generator {
            yield 'c';
            yield 'a';
        })());

        $this->assertSame([[self::START, self::START + 60, ['c', 'a']]], self::describe($spool, Signal::Logs));
        $this->assertSame($segment->id, self::first($spool, Signal::Logs)->id);
    }

    #[Test]
    public function requeueOfItsOwnEntriesKeepsThem(): void
    {
        $spool = $this->createSpool();
        $spool->push(Signal::Logs, 'a');
        $spool->push(Signal::Logs, 'b');
        $this->advance(60);
        $segment = self::first($spool, Signal::Logs);

        $spool->requeue($segment, $segment->entries);

        $this->assertSame([[self::START, self::START + 60, ['a', 'b']]], self::describe($spool, Signal::Logs));
    }

    #[Test]
    public function requeueWithoutEntriesDeletesTheSegment(): void
    {
        $spool = $this->createSpool();
        $spool->push(Signal::Metrics, 'a');
        $this->advance(60);

        $spool->requeue(self::first($spool, Signal::Metrics), []);

        $this->assertSame([], self::describe($spool, Signal::Metrics));
    }

    #[Test]
    public function requeueOfADeletedSegmentLeavesItDeleted(): void
    {
        $spool = $this->createSpool();
        $spool->push(Signal::Metrics, 'a');
        $this->advance(60);
        $segment = self::first($spool, Signal::Metrics);
        $spool->delete($segment);

        $spool->requeue($segment, ['b']);

        $this->assertSame([], self::describe($spool, Signal::Metrics));
    }

    #[Test]
    public function acquireIsRefusedUntilReleased(): void
    {
        $spool = $this->createSpool();
        $spool->push(Signal::Traces, 'a');
        $spool->release();

        $this->assertTrue($spool->acquire());
        $this->assertFalse($spool->acquire());
        $spool->release();
        $spool->release();
        $this->assertTrue($spool->acquire());
        $spool->release();
    }
}
