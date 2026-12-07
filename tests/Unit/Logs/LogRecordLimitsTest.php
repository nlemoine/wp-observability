<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Logs;

use n5s\WpObservability\Component\Frame;
use n5s\WpObservability\Database\SqlStatementSanitizer;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Logs\LogRecordLimits;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\AttributesFactory;
use n5s\WpObservability\Trace\ExceptionData;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LogRecordLimitsTest extends TestCase
{
    #[Test]
    public function theDefaultsComeFromTheirPrecedents(): void
    {
        $this->assertSame(2048, LogRecordLimits::RECORD_COUNT_LIMIT);
        $this->assertSame(LogRecordLimits::SIZE_LIMIT, 4 * 1024 * 1024);
        $this->assertSame(SqlStatementSanitizer::MAX_TEXT_LENGTH, LogRecordLimits::ATTRIBUTE_VALUE_LENGTH_LIMIT);
        $this->assertSame(AttributesFactory::ATTRIBUTE_VALUE_LENGTH_LIMIT, LogRecordLimits::ATTRIBUTE_VALUE_LENGTH_LIMIT, 'the body is cut as each attribute value');
    }

    /** @return iterable<string, array{int, int, int}> */
    public static function negativeLimits(): iterable
    {
        yield 'record count' => [-1, 0, 0];
        yield 'size' => [0, -1, 0];
        yield 'value length' => [0, 0, -1];
    }

    #[Test]
    #[DataProvider('negativeLimits')]
    public function aNegativeLimitIsRefused(int $count, int $size, int $length): void
    {
        $this->expectException(InvalidArgumentException::class);
        new LogRecordLimits($count, $size, $length);
    }

    #[Test]
    public function zeroLimitsAreAccepted(): void
    {
        $limits = new LogRecordLimits(0, 0, 0);

        $this->assertTrue($limits->isFull());
        $this->assertSame('', $limits->cut('é'));
    }

    #[Test]
    public function aRecordIsKeptWhileTheTotalStaysWithinTheBudget(): void
    {
        $limits = new LogRecordLimits(sizeLimit: 2000);

        $this->assertTrue($limits->consume(1000));
        $this->assertTrue($limits->consume(1000), 'exactly the budget');
        $this->assertFalse($limits->consume(1));
        $this->assertSame(1, $limits->getDroppedCount());
    }

    /** The first record refused for its size spends what is left: no later one fits, however small, and it is full. */
    #[Test]
    public function aRecordRefusedForItsSizeSpendsTheBudget(): void
    {
        $limits = new LogRecordLimits(sizeLimit: 2000);

        $this->assertTrue($limits->consume(600));
        $this->assertFalse($limits->isFull(), '1,400 bytes left');
        $this->assertFalse($limits->consume(1401));
        $this->assertTrue($limits->isFull());
        $this->assertFalse($limits->consume(512), 'a record of the smallest size');
        $this->assertFalse($limits->consume(1));
        $this->assertSame(3, $limits->getDroppedCount());
    }

    #[Test]
    public function aRecordPastTheWholeBudgetSpendsItToo(): void
    {
        $limits = new LogRecordLimits(sizeLimit: 2000);

        $this->assertFalse($limits->consume(2001));
        $this->assertTrue($limits->isFull());
        $this->assertFalse($limits->consume(2000));
        $this->assertSame(2, $limits->getDroppedCount());
    }

    #[Test]
    public function theRecordCountLimitRefusesWhateverTheSize(): void
    {
        $limits = new LogRecordLimits(recordCountLimit: 2);

        $this->assertFalse($limits->isFull());
        $this->assertTrue($limits->consume(0));
        $this->assertTrue($limits->consume(0));
        $this->assertTrue($limits->isFull());
        $this->assertFalse($limits->consume(0));
        $this->assertSame(1, $limits->getDroppedCount());
    }

    #[Test]
    public function itIsFullOnceLessThanARecordIsLeft(): void
    {
        $limits = new LogRecordLimits(sizeLimit: LogRecordLimits::RECORD_SIZE + 10);

        $this->assertTrue($limits->consume(10));
        $this->assertFalse($limits->isFull(), 'a record of the smallest size still fits');
        $this->assertTrue($limits->consume(1));
        $this->assertTrue($limits->isFull());
    }

    #[Test]
    public function dropCountsARefusalMadeBeforeAnythingWasBuilt(): void
    {
        $limits = new LogRecordLimits();
        $limits->drop();
        $limits->drop();

        $this->assertSame(2, $limits->getDroppedCount());
        $this->assertTrue($limits->consume(100), 'a drop takes no place');
    }

    #[Test]
    public function theSizeCountsTheBytesOfEachStringAndAFixedCostPerValueItemAndRecord(): void
    {
        $limits = new LogRecordLimits();
        $value = Attributes::VALUE_SIZE;

        $this->assertSame(LogRecordLimits::RECORD_SIZE, $limits->size('', Attributes::create()));
        $this->assertSame(LogRecordLimits::RECORD_SIZE + 4, $limits->size('body', Attributes::create()));
        $this->assertSame(LogRecordLimits::RECORD_SIZE + ($value + 3 + $value + 5) + ($value + 1 + $value) + ($value + 2 + $value), $limits->size('', Attributes::create(['key' => 'value', 'n' => 12345678901, 'on' => true])));
        // A list: the attribute, the list, then each item and its bytes.
        $this->assertSame(LogRecordLimits::RECORD_SIZE + $value + 4 + $value + ($value + 2) + ($value + 3), $limits->size('', Attributes::create(['list' => ['ab', 'cde']])));
        $this->assertSame(LogRecordLimits::RECORD_SIZE + $value + 3 + $value + 3 * $value, $limits->size('', Attributes::create(['ids' => [1, 2, 3]])));
        // An attribute after a list is counted too.
        $this->assertSame(LogRecordLimits::RECORD_SIZE + ($value + 3 + $value + $value) + ($value + 1 + $value + 2), $limits->size('', Attributes::create(['ids' => [1], 'k' => 'ab'])));
    }

    #[Test]
    public function theSizeCountsAnExceptionItsFramesAndItsPreviousOnes(): void
    {
        $limits = new LogRecordLimits();
        $value = Attributes::VALUE_SIZE;
        $previous = new ExceptionData('Inner', 'in', [new Frame(null, 'b.php', 2)]);
        $exception = new ExceptionData('Outer', 'message', [new Frame('run', 'a.php', 1, 'Job', '->'), new Frame('main', '', null)], $previous);

        $this->assertSame(
            LogRecordLimits::RECORD_SIZE
            + ($value + 5 + 7) + ($value + 5 + 3 + 3) + ($value + 4)
            + ($value + 5 + 2) + ($value + 5),
            $limits->size('', Attributes::create(), $exception),
        );
    }

    #[Test]
    public function theSizeCountsTheBytesOfTheScopeName(): void
    {
        $limits = new LogRecordLimits();
        $attributes = Attributes::create(['key' => 'value']);
        $exception = new ExceptionData('Outer', 'message');
        $without = $limits->size('body', $attributes, $exception);

        $this->assertSame($without + \strlen('app.billing'), $limits->size('body', $attributes, $exception, 'app.billing'));
        $this->assertSame($without + 4, $limits->size('body', $attributes, $exception, 'éé'), 'bytes, not characters');
        $this->assertSame($without, $limits->size('body', $attributes, $exception), 'the exporter\'s scope costs nothing of its own');
        $this->assertSame(LogRecordLimits::RECORD_SIZE + 3, $limits->size('', Attributes::create(), null, 'app'));
    }

    #[Test]
    public function aStringIsCutOnACharacterBoundary(): void
    {
        $limits = new LogRecordLimits(attributeValueLengthLimit: 4);

        $this->assertSame('abcd', $limits->cut('abcd'));
        $this->assertSame('abcd', $limits->cut('abcde'));
        $this->assertSame('abé', $limits->cut('abéz'));
        $this->assertSame('abc', $limits->cut('abcé'), 'the cut would split é');
        $this->assertSame('ab', $limits->cut('ab€'), 'the cut would split €');
        $this->assertSame('a', $limits->cut('a😀'), 'three continuation bytes walked back');
        // Three continuation bytes at most are walked back: invalid UTF-8 is cut on bytes.
        $this->assertSame("\x80\x80", (new LogRecordLimits(attributeValueLengthLimit: 5))->cut(\str_repeat("\x80", 8)));
        // Never before the first byte.
        $this->assertSame('', (new LogRecordLimits(attributeValueLengthLimit: 1))->cut("\x80\x80\x80\x80\x80"));
    }

    #[Test]
    public function theAccessorsGiveTheLimitsOfTheInstance(): void
    {
        $default = new LogRecordLimits();
        $given = new LogRecordLimits(512, 1000);

        $this->assertSame([LogRecordLimits::RECORD_COUNT_LIMIT, LogRecordLimits::SIZE_LIMIT], [$default->getRecordCountLimit(), $default->getSizeLimit()]);
        $this->assertSame([512, 1000], [$given->getRecordCountLimit(), $given->getSizeLimit()]);
        $this->assertFalse($default->hasFlushOnOverflow());
        $this->assertTrue((new LogRecordLimits(flushOnOverflow: static function (): void {
        }))->hasFlushOnOverflow());
    }

    #[Test]
    public function resetStartsTheCountAndTheSizeAgainAndKeepsTheDroppedCount(): void
    {
        $limits = new LogRecordLimits(2, 2000);
        $this->assertTrue($limits->consume(1500));
        $this->assertTrue($limits->consume(100));
        $this->assertFalse($limits->consume(1));
        $this->assertTrue($limits->isFull());

        $limits->reset();

        $this->assertFalse($limits->isFull());
        $this->assertTrue($limits->consume(2000), 'the whole size again');
        $this->assertTrue($limits->consume(0), 'a second place again');
        $this->assertFalse($limits->consume(0));
        $this->assertSame(2, $limits->getDroppedCount(), 'a refusal is said at the end, whatever was reset');
    }

    #[Test]
    public function resetReopensABudgetARefusalBySizeSpent(): void
    {
        $limits = new LogRecordLimits(sizeLimit: 2000);
        $this->assertFalse($limits->consume(2001));
        $this->assertTrue($limits->isFull());

        $limits->reset();

        $this->assertFalse($limits->isFull());
        $this->assertTrue($limits->consume(2000));
        $this->assertFalse($limits->consume(1), 'the size starts again at zero, not below');
    }

    /**
     * Limits whose closure counts its calls in $calls and, at its first call only, notes the instance's state seen from
     * inside it: what isFull() answers there, and what a consume() of $inside answers when $inside is given.
     *
     * @param list<array{isFull: bool, consumed: ?bool}> $seen
     */
    private function flushing(int $count, int $size, int &$calls, array &$seen = [], ?int $inside = null): LogRecordLimits
    {
        $limits = null;
        $limits = new LogRecordLimits($count, $size, flushOnOverflow: static function () use (&$limits, &$calls, &$seen, $inside): void {
            if (++$calls > 1) {
                return;
            }
            Assert::assertInstanceOf(LogRecordLimits::class, $limits);
            $seen[] = ['isFull' => $limits->isFull(), 'consumed' => $inside === null ? null : $limits->consume($inside)];
        });

        return $limits;
    }

    #[Test]
    public function theRecordAfterTheCountLimitCallsTheClosureOnceAndIsTaken(): void
    {
        $calls = 0;
        $limits = $this->flushing(3, 2000, $calls);
        foreach ([1, 2, 3] as $record) {
            $this->assertTrue($limits->consume($record));
        }
        $this->assertSame(0, $calls, 'exactly the count limit');

        $this->assertTrue($limits->consume(4));
        $this->assertSame(1, $calls);

        // The count started again at one: two more places before the next send.
        $this->assertTrue($limits->consume(5));
        $this->assertTrue($limits->consume(6));
        $this->assertSame(1, $calls);
        $this->assertTrue($limits->consume(7));
        $this->assertSame(2, $calls);
        $this->assertSame(0, $limits->getDroppedCount());
    }

    #[Test]
    public function aRecordPastWhatIsLeftCallsTheClosureAndIsTakenTheSizeRestartingAtItsOwn(): void
    {
        $calls = 0;
        $limits = $this->flushing(100, 2000, $calls);
        $this->assertTrue($limits->consume(1500));
        $this->assertTrue($limits->consume(500), 'exactly what is left');
        $this->assertSame(0, $calls);

        $this->assertTrue($limits->consume(600));
        $this->assertSame(1, $calls);

        // 600 taken: 1,400 left.
        $this->assertTrue($limits->consume(1400));
        $this->assertSame(1, $calls);
        $this->assertTrue($limits->consume(1));
        $this->assertSame(2, $calls);
        $this->assertSame(0, $limits->getDroppedCount());
    }

    #[Test]
    public function withTheClosureItIsNeverFull(): void
    {
        $calls = 0;
        $seen = [];
        $byCount = $this->flushing(1, 2000, $calls, $seen);
        $byCount->consume(1);
        $this->assertFalse($byCount->isFull(), 'the count reached');

        $bySize = $this->flushing(100, LogRecordLimits::RECORD_SIZE + 10, $calls, $seen);
        $bySize->consume(11);
        $this->assertFalse($bySize->isFull(), 'less than a record left');

        $byCount->consume(1);
        $this->assertSame([['isFull' => false, 'consumed' => null]], $seen, 'while the closure runs');
    }

    /** A record that fits what the send has not freed yet is taken, and waits for the next send: it counts there. */
    #[Test]
    public function aRecordThatFitsWhileTheClosureRunsIsTakenAndCountsForTheNextSend(): void
    {
        $calls = 0;
        $seen = [];
        $limits = $this->flushing(3, 2000, $calls, $seen, 100);
        $this->assertTrue($limits->consume(600));

        $this->assertTrue($limits->consume(1500), 'past what is left: a send');

        $this->assertSame([['isFull' => false, 'consumed' => true]], $seen, '600 + 100 fit the 2,000 of before the send');
        // Waiting now: the 100 taken during the send and the 1,500 that made it, two records of three.
        $this->assertTrue($limits->consume(400), '2,000 exactly');
        $this->assertSame(1, $calls);
        $this->assertTrue($limits->consume(1), 'the count limit');
        $this->assertSame(2, $calls);
        $this->assertSame(0, $limits->getDroppedCount());
    }

    #[Test]
    public function aRecordThatDoesNotFitWhileTheClosureRunsIsRefusedAndCountedWithoutASecondCall(): void
    {
        $calls = 0;
        $seen = [];
        $limits = $this->flushing(2, 2000, $calls, $seen, 1500);
        $this->assertTrue($limits->consume(600));

        $this->assertTrue($limits->consume(1500));

        $this->assertSame([['isFull' => false, 'consumed' => false]], $seen, '600 + 1,500 pass the 2,000 of before the send');
        $this->assertSame(1, $calls);
        $this->assertSame(1, $limits->getDroppedCount());
        // What waits is the one that made the send: the refusal inside took nothing.
        $this->assertTrue($limits->consume(500));
        $this->assertSame(1, $calls);
    }

    #[Test]
    public function aRecordPastTheCountWhileTheClosureRunsIsRefused(): void
    {
        $calls = 0;
        $seen = [];
        $limits = $this->flushing(1, 2000, $calls, $seen, 0);
        $this->assertTrue($limits->consume(10));

        $this->assertTrue($limits->consume(10));

        $this->assertSame([['isFull' => false, 'consumed' => false]], $seen, 'the count of before the send is reached');
        $this->assertSame(1, $limits->getDroppedCount());
    }

    /**
     * When what the send left waiting fills the new budget, the record that made it is refused and counted: no second
     * send for it.
     */
    #[Test]
    public function theRecordThatMadeTheSendIsRefusedWhenWhatWasTakenMeanwhileFillsTheNewBudget(): void
    {
        $calls = 0;
        $seen = [];
        $limits = $this->flushing(2, 2000, $calls, $seen, 1400);
        $this->assertTrue($limits->consume(500));

        $this->assertFalse($limits->consume(1600), '1,400 wait: 1,600 more pass 2,000');

        $this->assertSame([['isFull' => false, 'consumed' => true]], $seen);
        $this->assertSame(1, $calls);
        $this->assertSame(1, $limits->getDroppedCount());
        $this->assertTrue($limits->consume(600), '2,000 with the 1,400 waiting');
        $this->assertSame(1, $calls);
    }

    #[Test]
    public function afterAClosureThatThrowsTheCountAndTheSizeStartedAgainAndTheNextOverflowCallsItAgain(): void
    {
        $calls = 0;
        $limits = new LogRecordLimits(2, 2000, flushOnOverflow: static function () use (&$calls): void {
            if (++$calls === 1) {
                throw new \RuntimeException('send failure');
            }
        });
        $this->assertTrue($limits->consume(1000));
        $this->assertTrue($limits->consume(1000));

        try {
            $limits->consume(1000);
            $this->fail('The failure must reach the caller.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('send failure', $exception->getMessage());
        }

        $this->assertSame(1, $limits->getDroppedCount(), 'the record that made the send is not taken: lost, so counted');
        $this->assertTrue($limits->consume(2000), 'the size started again, and the record was not taken');
        $this->assertTrue($limits->consume(0), 'the count too');
        $this->assertSame(1, $calls);
        $this->assertTrue($limits->consume(0), 'the flag came down: a send again');
        $this->assertSame(2, $calls);
    }

    #[Test]
    public function aClosureThatTakesARecordThenThrowsLeavesThatRecordWaiting(): void
    {
        $limits = null;
        $limits = new LogRecordLimits(3, 2000, flushOnOverflow: static function () use (&$limits): never {
            Assert::assertInstanceOf(LogRecordLimits::class, $limits);
            $limits->consume(100);

            throw new \RuntimeException('send failure');
        });
        $limits->consume(1500);

        try {
            $limits->consume(1000);
        } catch (\RuntimeException) {
        }

        $this->assertTrue($limits->consume(1900), 'the 100 wait');
        $this->assertFalse($limits->isFull());
        $this->assertSame(1, $limits->getDroppedCount(), 'the 1,000 that made the send');
    }

    /** With the closure a refusal by size ends nothing: the budget stays open to the next record. */
    #[Test]
    public function withTheClosureARefusalBySizeDoesNotSpendTheBudget(): void
    {
        $calls = 0;
        $seen = [];
        $limits = $this->flushing(100, 2000, $calls, $seen, 1900);
        $this->assertTrue($limits->consume(1500));

        $this->assertTrue($limits->consume(1000), 'a send; 1,900 refused inside it');

        $this->assertSame(1, $limits->getDroppedCount());
        $this->assertTrue($limits->consume(1000), 'the 2,000 of after the send, not spent by the refusal');
        $this->assertSame(1, $calls);
    }

    /**
     * A record no budget can hold is refused and counted, as on the web, before any send: a send cannot make room for
     * it, and a command logging such records in a loop would send a short batch each time.
     */
    #[Test]
    public function aRecordLargerThanTheWholeSizeLimitIsRefusedWithoutASend(): void
    {
        $calls = 0;
        $limits = $this->flushing(100, 2000, $calls);
        $this->assertTrue($limits->consume(700));

        $this->assertFalse($limits->consume(2001));

        $this->assertSame(0, $calls, 'nothing sent');
        $this->assertSame(1, $limits->getDroppedCount());
        $this->assertFalse($limits->isFull());
        $this->assertTrue($limits->consume(1300), 'the 700 still wait, the budget unspent');
        $this->assertSame(0, $calls);
        $this->assertTrue($limits->consume(1), 'past the 2,000: a send');
        $this->assertSame(1, $calls);
    }

    /** A record of exactly the whole size limit fits an empty budget: it makes the send, then waits. */
    #[Test]
    public function aRecordOfTheWholeSizeLimitMakesASendAndIsTaken(): void
    {
        $calls = 0;
        $limits = $this->flushing(100, 2000, $calls);
        $this->assertTrue($limits->consume(700));

        $this->assertTrue($limits->consume(2000));

        $this->assertSame(1, $calls);
        $this->assertSame(0, $limits->getDroppedCount());
    }

    /** While the closure runs, such a record is refused as any record that does not fit. */
    #[Test]
    public function aRecordLargerThanTheWholeSizeLimitWhileTheClosureRunsIsRefused(): void
    {
        $calls = 0;
        $seen = [];
        $limits = $this->flushing(100, 2000, $calls, $seen, 2001);
        $this->assertTrue($limits->consume(1500));

        $this->assertTrue($limits->consume(1000));

        $this->assertSame([['isFull' => false, 'consumed' => false]], $seen);
        $this->assertSame(1, $calls);
        $this->assertSame(1, $limits->getDroppedCount());
    }

    #[Test]
    public function aCountLimitOfOneSendsBeforeEachRecordButTheFirst(): void
    {
        $calls = 0;
        $limits = $this->flushing(1, 2000, $calls);

        foreach ([10, 20, 30, 40] as $record) {
            $this->assertTrue($limits->consume($record));
        }

        $this->assertSame(3, $calls);
        $this->assertSame(0, $limits->getDroppedCount());
    }

    /** Nothing can wait: each record sends what is there, nothing, and is refused. Bootstrap never builds these. */
    #[Test]
    public function aCountLimitOfZeroSendsAtEachRecordAndTakesNone(): void
    {
        $calls = 0;
        $limits = $this->flushing(0, 2000, $calls);

        $this->assertFalse($limits->consume(0));
        $this->assertFalse($limits->consume(0));

        $this->assertSame(2, $calls);
        $this->assertSame(2, $limits->getDroppedCount());
    }

    /** The records a closure took wait for the next send whatever it reset: they reached the exporter after its buffer was taken. */
    #[Test]
    public function resetFromInsideTheClosureLeavesWhatWasTakenMeanwhileWaiting(): void
    {
        $calls = 0;
        $limits = null;
        $limits = new LogRecordLimits(4, 2000, flushOnOverflow: static function () use (&$limits, &$calls): void {
            if (++$calls > 1) {
                return;
            }
            Assert::assertInstanceOf(LogRecordLimits::class, $limits);
            $limits->consume(300);
            $limits->reset();
            $limits->consume(200);
        });
        $limits->consume(1500);

        $this->assertTrue($limits->consume(1000));

        // Waiting: 300, 200 and 1,000, three records and 1,500 bytes.
        $this->assertTrue($limits->consume(500), 'the fourth record, 2,000 bytes');
        $this->assertSame(1, $calls);
        $this->assertTrue($limits->consume(0));
        $this->assertSame(2, $calls, 'the count limit reached by what waited');
    }

    #[Test]
    public function resetBetweenSendsTakesWhatWaitsOutOfTheCount(): void
    {
        $calls = 0;
        $limits = $this->flushing(2, 2000, $calls);
        $this->assertTrue($limits->consume(1500));
        $this->assertTrue($limits->consume(500));

        $limits->reset();

        $this->assertTrue($limits->consume(1000));
        $this->assertTrue($limits->consume(1000));
        $this->assertSame(0, $calls);
    }
}
