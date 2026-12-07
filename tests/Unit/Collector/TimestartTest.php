<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use n5s\WpObservability\Collector\Timestart;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TimestartTest extends TestCase
{
    /** WordPress's $timestart, live under the Mantle bootstrap: put back by tearDown(). */
    private mixed $global = null;

    private bool $isSet = false;

    protected function setUp(): void
    {
        $this->isSet = \array_key_exists('timestart', $GLOBALS);
        $this->global = $GLOBALS['timestart'] ?? null;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['timestart']);
        if ($this->isSet) {
            $GLOBALS['timestart'] = $this->global;
        }
    }

    /** @return iterable<string, array{mixed, ?int}> */
    public static function values(): iterable
    {
        yield 'float seconds, as timer_start() sets them' => [1_794_000_000.5, 1_794_000_000_500_000_000];
        yield 'integer seconds' => [9, 9_000_000_000];
        yield 'rounded to the nanosecond' => [9.0000000006, 9_000_000_001];
        yield 'unset' => [null, null];
        yield 'zero' => [0.0, null];
        yield 'negative' => [-1, null];
        yield 'a numeric string' => ['9.5', null];
    }

    #[Test]
    #[DataProvider('values')]
    public function onlyAPositiveNumberIsSetInUnixNanoseconds(mixed $value, ?int $expected): void
    {
        $this->assertSame($expected, (new Timestart(static fn (): mixed => $value))->get());
    }

    #[Test]
    public function theDefaultReaderIsTheGlobalReadAtEachCall(): void
    {
        $timestart = new Timestart();
        unset($GLOBALS['timestart']);
        $this->assertNull($timestart->get());

        $GLOBALS['timestart'] = 9.5;

        $this->assertSame(9_500_000_000, $timestart->get());
    }
}
