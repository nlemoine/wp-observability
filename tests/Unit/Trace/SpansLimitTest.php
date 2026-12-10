<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Trace;

use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Logs\LogRecordLimits;
use n5s\WpObservability\Trace\SpansLimit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SpansLimitTest extends TestCase
{
    #[Test]
    public function itAcceptsSpansUpToTheLimitThenCountsTheRefusalsByType(): void
    {
        $limit = new SpansLimit(2);

        $this->assertTrue($limit->consume('db'));
        $this->assertTrue($limit->consume('http'));
        $this->assertFalse($limit->consume('db'));
        $this->assertFalse($limit->consume('plugin'));
        $this->assertFalse($limit->consume('dropin'));
        $this->assertFalse($limit->consume('db'));

        $this->assertSame(['db' => 2, 'plugin' => 1, 'dropin' => 1], $limit->getDroppedCounts());
    }

    #[Test]
    public function aLimitOfZeroRefusesEverything(): void
    {
        $limit = new SpansLimit(0);

        $this->assertFalse($limit->consume('http'));
        $this->assertSame(['http' => 1], $limit->getDroppedCounts());
    }

    #[Test]
    public function theDefaultIsDatadogsThousand(): void
    {
        $limit = new SpansLimit();
        for ($index = 0; $index < 1000; ++$index) {
            $this->assertTrue($limit->consume('db'));
        }

        $this->assertFalse($limit->consume('db'));
        $this->assertSame(1000, SpansLimit::DEFAULT_LIMIT);
    }

    #[Test]
    public function nothingIsDroppedUnderTheLimit(): void
    {
        $limit = new SpansLimit(5);
        $limit->consume('db');

        $this->assertSame([], $limit->getDroppedCounts());
    }

    #[Test]
    public function aNegativeLimitIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SpansLimit(-1);
    }

    /** @return iterable<string, array{int, bool}> a duration and whether a minimum of 1,000 ns keeps it */
    public static function durations(): iterable
    {
        yield 'below' => [999, false];
        yield 'at' => [1_000, true];
        yield 'above' => [1_001, true];
    }

    #[Test]
    #[DataProvider('durations')]
    public function aSpanStrictlyShorterThanItsTypesMinimumIsRefusedAndCounted(int $duration, bool $isKept): void
    {
        $limit = new SpansLimit(10, ['block' => 1_000]);

        $this->assertSame($isKept, $limit->consume('block', $duration));
        $this->assertSame($isKept ? [] : ['block' => 1], $limit->getDroppedCounts());
    }

    #[Test]
    public function withoutADurationTheMinimumIsSkipped(): void
    {
        $limit = new SpansLimit(10, ['db' => \PHP_INT_MAX]);

        $this->assertTrue($limit->consume('db'));
        $this->assertTrue($limit->consume('db'));
        $this->assertSame([], $limit->getDroppedCounts());
    }

    #[Test]
    public function aSpanUnderTheMinimumTakesNoPlace(): void
    {
        $limit = new SpansLimit(1, ['theme' => 1_000]);

        $this->assertFalse($limit->consume('theme', 10));
        $this->assertFalse($limit->consume('theme', 999));

        $this->assertTrue($limit->consume('theme', 1_000), 'the only place is still free');
        $this->assertFalse($limit->consume('theme', 5_000), 'now the limit refuses');
    }

    #[Test]
    public function bothReasonsAreCountedTogetherByType(): void
    {
        $limit = new SpansLimit(1, ['db' => 1_000, 'plugin' => 1_000]);

        $this->assertFalse($limit->consume('db', 1));
        $this->assertTrue($limit->consume('db', 2_000));
        $this->assertFalse($limit->consume('db', 2_000));
        $this->assertFalse($limit->consume('plugin', 2_000));
        $this->assertFalse($limit->consume('plugin', 1), 'under the minimum and past the limit: counted once');

        $this->assertSame(['db' => 2, 'plugin' => 2], $limit->getDroppedCounts());
    }

    #[Test]
    public function theDurationsOfRefusedSpansAreSummedByType(): void
    {
        $limit = new SpansLimit(1, ['db' => 1_000, 'plugin' => 1_000]);

        $this->assertFalse($limit->consume('db', 400), 'under the minimum');
        $this->assertTrue($limit->consume('db', 2_000), 'admitted: not in the sum');
        $this->assertFalse($limit->consume('db', 3_000), 'past the limit');
        $this->assertFalse($limit->consume('plugin', 999));

        $this->assertSame(['db' => 3_400, 'plugin' => 999], $limit->getDroppedDurations());
    }

    #[Test]
    public function aRefusalWithoutADurationIsCountedAndNotTimed(): void
    {
        $limit = new SpansLimit(0, [], 5);

        $this->assertFalse($limit->consume('http'));
        $this->assertFalse($limit->consume('db'));
        $this->assertFalse($limit->consume('db', 0), 'a duration of 0 is one');
        $limit->drop('custom');
        $this->assertFalse($limit->consumeSize('otel', 6));

        $this->assertSame(['http' => 1, 'db' => 2, 'custom' => 1, 'otel' => 1], $limit->getDroppedCounts());
        $this->assertSame(['db' => 0], $limit->getDroppedDurations());
    }

    #[Test]
    public function aNegativeDurationAddsNothingToTheSum(): void
    {
        $limit = new SpansLimit(0);

        $this->assertFalse($limit->consume('custom', 500));
        // An end before the start, which a caller may give: refused by the limit, never taken off the sum.
        $this->assertFalse($limit->consume('custom', -200));

        $this->assertSame(['custom' => 500], $limit->getDroppedDurations());
    }

    #[Test]
    public function theSumStopsAtTheLargestInteger(): void
    {
        $limit = new SpansLimit(0);

        $this->assertFalse($limit->consume('db', \PHP_INT_MAX - 10));
        $this->assertFalse($limit->consume('db', 4));
        $this->assertSame(['db' => \PHP_INT_MAX - 6], $limit->getDroppedDurations(), 'added in full while it fits');
        $this->assertFalse($limit->consume('db', \PHP_INT_MAX));
        $this->assertFalse($limit->consume('db', 1));

        $this->assertSame(['db' => \PHP_INT_MAX], $limit->getDroppedDurations(), 'an int, never the float a sum past the range becomes');
    }

    #[Test]
    public function nothingAdmittedIsTimed(): void
    {
        $limit = new SpansLimit(10, ['db' => 1_000]);

        $this->assertTrue($limit->consume('db', 5_000));
        $this->assertTrue($limit->consume('plugin', 5_000));

        $this->assertSame([], $limit->getDroppedDurations());
    }

    #[Test]
    public function aTypeWithoutAMinimumKeepsAnyDuration(): void
    {
        $limit = new SpansLimit(10, ['block' => 1_000_000]);

        $this->assertTrue($limit->consume('db', 0));
        $this->assertTrue($limit->consume('db', -1), 'no minimum at all, not a minimum of 0');
        // A wall-clock step backwards: far below 0, still no minimum to fall under.
        $this->assertTrue($limit->consume('db', -1_000_000));
        $this->assertTrue($limit->consume('theme', 1));
        $this->assertSame([], $limit->getDroppedCounts());
    }

    #[Test]
    public function aMinimumOfZeroKeepsAnyDurationAsNoMinimumDoes(): void
    {
        $limit = new SpansLimit(10, ['db' => 0]);

        $this->assertTrue($limit->consume('db', 0));
        $this->assertTrue($limit->consume('db', -1), 'a minimum of 0 given behaves as no minimum');
        $this->assertSame([], $limit->getDroppedCounts());
    }

    #[Test]
    public function aMinimumOfOneNanosecondRefusesZeroAndNegativeDurations(): void
    {
        $limit = new SpansLimit(10, ['db' => 1]);

        $this->assertTrue($limit->consume('db', 1));
        $this->assertFalse($limit->consume('db', 0));
        $this->assertFalse($limit->consume('db', -1));
        $this->assertSame(['db' => 2], $limit->getDroppedCounts());
    }

    #[Test]
    public function theSizeLimitIsTheLogRecordsBudget(): void
    {
        $this->assertSame(4_194_304, SpansLimit::SIZE_LIMIT, '4 MiB');
        $this->assertSame(LogRecordLimits::SIZE_LIMIT, SpansLimit::SIZE_LIMIT);

        $limit = new SpansLimit();
        $this->assertTrue($limit->consumeSize('custom', SpansLimit::SIZE_LIMIT));
        $this->assertFalse($limit->consumeSize('custom', 1));
    }

    #[Test]
    public function aSizePastTheBudgetIsRefusedAndCountedUnderItsType(): void
    {
        $limit = new SpansLimit(10, [], 1_000);

        $this->assertTrue($limit->consumeSize('custom', 600));
        $this->assertFalse($limit->consumeSize('custom', 401));
        $this->assertFalse($limit->consumeSize('otel', 500));
        $this->assertSame(['custom' => 1, 'otel' => 1], $limit->getDroppedCounts());
    }

    #[Test]
    public function aLaterSmallerSpanStillFitsAndExactlyTheBudgetDoes(): void
    {
        $limit = new SpansLimit(10, [], 1_000);

        $this->assertFalse($limit->consumeSize('otel', 1_001), 'a refusal takes nothing');
        $this->assertTrue($limit->consumeSize('otel', 400));
        $this->assertTrue($limit->consumeSize('otel', 600), 'exactly what is left');
        $this->assertFalse($limit->consumeSize('otel', 1));
        $this->assertSame(['otel' => 2], $limit->getDroppedCounts());
    }

    #[Test]
    public function aSizeOfZeroAlwaysFits(): void
    {
        $spent = new SpansLimit(10, [], 100);
        $spent->consumeSize('custom', 100);

        $this->assertTrue($spent->consumeSize('custom', 0));
        $this->assertTrue((new SpansLimit(10, [], 0))->consumeSize('custom', 0));
        $this->assertSame([], $spent->getDroppedCounts());
    }

    /** The size limit takes no place: consume() does, and a span it admitted stays counted there when its size is refused. */
    #[Test]
    public function theSizeLimitAndThePlacesAreCountedApart(): void
    {
        $limit = new SpansLimit(2, [], 100);

        $this->assertTrue($limit->consume('custom'));
        $this->assertFalse($limit->consumeSize('custom', 101));
        $this->assertTrue($limit->consume('custom'));
        $this->assertTrue($limit->consumeSize('custom', 100));
        $this->assertFalse($limit->consume('custom'), 'the refused span kept its place');
    }

    #[Test]
    public function theThreeReasonsAreCountedTogetherByType(): void
    {
        $limit = new SpansLimit(1, ['custom' => 1_000], 100);

        $this->assertFalse($limit->consume('custom', 1), 'under the minimum');
        $this->assertTrue($limit->consume('custom', 2_000));
        $this->assertFalse($limit->consumeSize('custom', 101), 'past the size limit');
        $this->assertFalse($limit->consume('custom', 2_000), 'past the limit');

        $this->assertSame(['custom' => 3], $limit->getDroppedCounts());
    }

    #[Test]
    public function itIsFullForASizeLargerThanWhatIsLeft(): void
    {
        $limit = new SpansLimit(10, [], 1_000);
        $limit->consumeSize('custom', 600);

        $this->assertFalse($limit->isFull(400), 'exactly what is left');
        $this->assertTrue($limit->isFull(401));
        $this->assertFalse($limit->isFull(0));
        $this->assertSame([], $limit->getDroppedCounts(), 'asking counts nothing');
    }

    #[Test]
    public function dropCountsARefusalMadeBeforeTheSizeWasTaken(): void
    {
        $limit = new SpansLimit(1, [], 100);
        $limit->drop('otel');
        $limit->drop('otel');

        $this->assertSame(['otel' => 2], $limit->getDroppedCounts());
        $this->assertTrue($limit->consume('otel'), 'a drop takes no place');
        $this->assertTrue($limit->consumeSize('otel', 100), 'and no size');
    }

    #[Test]
    public function aNegativeSizeLimitIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The spans size limit must be 0 or more, -1 given.');

        new SpansLimit(10, [], -1);
    }

    #[Test]
    public function aSizeLimitOfZeroIsAccepted(): void
    {
        $limit = new SpansLimit(10, [], 0);

        $this->assertFalse($limit->consumeSize('otel', 1));
        $this->assertSame(['otel' => 1], $limit->getDroppedCounts());
    }

    #[Test]
    public function aNegativeMinimumIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The minimum duration of theme spans must be 0 or more, -1 given.');

        new SpansLimit(10, ['db' => 0, 'theme' => -1]);
    }
}
