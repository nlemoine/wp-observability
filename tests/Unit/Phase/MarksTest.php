<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Phase;

use n5s\WpObservability\Phase\Mark;
use n5s\WpObservability\Phase\Marks;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MarksTest extends TestCase
{
    #[Test]
    public function marksNameTheirHookAndBoundary(): void
    {
        $this->assertSame('init:start', Mark::start('init')->name);
        $this->assertSame(\PHP_INT_MIN, Mark::start('init')->priority);
        $this->assertSame('init:end', Mark::end('init')->name);
        $this->assertSame(\PHP_INT_MAX, Mark::end('init')->priority);
        $this->assertSame('init', Mark::end('init')->hook);
        $this->assertSame('timer_start', Mark::TIMER_START);
    }

    #[Test]
    public function aFilterStartMarkNamesItsHookAndBoundary(): void
    {
        $mark = Mark::startFilter('do_parse_request');

        $this->assertSame('do_parse_request:start', $mark->name);
        $this->assertSame('do_parse_request', $mark->hook);
        $this->assertSame(\PHP_INT_MIN, $mark->priority);
        $this->assertTrue($mark->filter);
    }

    #[Test]
    public function onlyAFilterStartMarkIsAFilterMark(): void
    {
        $this->assertFalse(Mark::start('init')->filter);
        $this->assertFalse(Mark::end('init')->filter);
    }

    #[Test]
    public function theFirstValueWinsAndListenersFireOnce(): void
    {
        $marks = new Marks();
        $seen = [];
        $marks->addListener('init:start', static function (int $epochNanos) use (&$seen): void {
            $seen[] = $epochNanos;
        });

        $this->assertTrue($marks->record('init:start', 100));
        $this->assertFalse($marks->record('init:start', 200));

        $this->assertSame(100, $marks->get('init:start'));
        $this->assertNull($marks->get('init:end'));
        $this->assertSame([100], $seen);
    }

    #[Test]
    public function aThrowingListenerDoesNotCancelTheNextOnesAndIsRethrownAfterThem(): void
    {
        $marks = new Marks();
        $seen = [];
        $marks->addListener('init:start', static function (): never {
            throw new \RuntimeException('first');
        });
        $marks->addListener('init:start', static function (int $epochNanos) use (&$seen): void {
            $seen[] = $epochNanos;
        });

        try {
            $marks->record('init:start', 100);
            self::fail('expected the listener failure to propagate');
        } catch (\RuntimeException $exception) {
            $this->assertSame('first', $exception->getMessage());
        }

        $this->assertSame([100], $seen);
        $this->assertSame(100, $marks->get('init:start'));
        $this->assertFalse($marks->record('init:start', 200));
    }

    #[Test]
    public function theFirstOfSeveralFailuresIsRethrown(): void
    {
        $marks = new Marks();
        $marks->addListener('init:start', static function (): never {
            throw new \RuntimeException('first');
        });
        $marks->addListener('init:start', static function (): never {
            throw new \RuntimeException('second');
        });

        $this->expectExceptionMessage('first');

        $marks->record('init:start', 100);
    }

    #[Test]
    public function aListenerAddedAfterTheMarkWasRecordedNeverFires(): void
    {
        $marks = new Marks();
        $seen = [];
        $marks->record('init:start', 100);

        $marks->addListener('init:start', static function (int $epochNanos) use (&$seen): void {
            $seen[] = $epochNanos;
        });
        $marks->record('init:start', 200);

        $this->assertSame([], $seen);
    }
}
