<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Export\Otlp;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Export\Otlp\Deadline;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DeadlineTest extends TestCase
{
    private const int NOW = 1_784_000_000_000_000_000;

    private const int TIMEOUT = 10_000_000_000;

    #[Test]
    public function aNewDeadlineHasNotStarted(): void
    {
        $this->assertFalse((new Deadline(new TestClock(self::NOW)))->hasStarted());
    }

    #[Test]
    public function whatIsLeftCannotBeAskedBeforeTheStart(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Call Deadline::start() before getRemaining().');

        (new Deadline(new TestClock(self::NOW)))->getRemaining(self::TIMEOUT);
    }

    /** @return iterable<string, array{int, int}> the time passed since the start, and what is left of the timeout */
    public static function elapsed(): iterable
    {
        yield 'at the start' => [0, self::TIMEOUT];
        yield 'one nanosecond before its end' => [self::TIMEOUT - 1, 1];
        yield 'at its end' => [self::TIMEOUT, 0];
        yield 'one nanosecond after it' => [self::TIMEOUT + 1, 0];
        yield 'long after it' => [10 * self::TIMEOUT, 0];
    }

    #[Test]
    #[DataProvider('elapsed')]
    public function whatIsLeftCountsFromTheStartOnTheClock(int $elapsed, int $remaining): void
    {
        $clock = new TestClock(self::NOW);
        $deadline = new Deadline($clock);
        $deadline->start();
        $clock->advance($elapsed);

        $this->assertTrue($deadline->hasStarted());
        $this->assertSame($remaining, $deadline->getRemaining(self::TIMEOUT));
    }

    #[Test]
    public function theStartIsTheClocksNowWhenStartIsCalled(): void
    {
        $clock = new TestClock(self::NOW);
        $deadline = new Deadline($clock);
        $clock->advance(5);
        $deadline->start();
        $clock->advance(3);

        $this->assertSame(self::TIMEOUT - 3, $deadline->getRemaining(self::TIMEOUT));
    }

    #[Test]
    public function twoTimeoutsAreReadFromOneStart(): void
    {
        $clock = new TestClock(self::NOW);
        $deadline = new Deadline($clock);
        $deadline->start();
        $clock->advance(3_000_000_000);

        $this->assertSame(0, $deadline->getRemaining(3_000_000_000));
        $this->assertSame(7_000_000_000, $deadline->getRemaining(self::TIMEOUT));
    }

    #[Test]
    public function aSecondStartKeepsTheFirstInstant(): void
    {
        $clock = new TestClock(self::NOW);
        $deadline = new Deadline($clock);
        $deadline->start();
        $clock->advance(4);
        $deadline->start();

        $this->assertSame(self::TIMEOUT - 4, $deadline->getRemaining(self::TIMEOUT));
    }
}
