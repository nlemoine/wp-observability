<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Trace;

use n5s\WpObservability\Component\Frame;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\ExceptionData;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ExceptionDataTest extends TestCase
{
    #[Test]
    public function itHoldsTheTypeTheMessageTheFramesAndThePreviousOne(): void
    {
        $previous = new ExceptionData('PDOException');
        $frames = [new Frame('pay', 'wp-content/plugins/shop/shop.php', 12, 'Shop\Cart', '->')];

        $data = new ExceptionData('RuntimeException', 'boom', $frames, $previous);

        $this->assertSame(['RuntimeException', 'boom', $frames, $previous], [$data->type, $data->message, $data->frames, $data->previous]);
        $this->assertSame(['', [], null], [$previous->message, $previous->frames, $previous->previous], 'no message, no frame, no previous one by default');
    }

    #[Test]
    public function theSizeCountsTheExceptionItsFramesAndItsPreviousOnes(): void
    {
        $value = Attributes::VALUE_SIZE;
        $previous = new ExceptionData('Inner', 'in', [new Frame(null, 'b.php', 2)]);
        $exception = new ExceptionData('Outer', 'message', [new Frame('run', 'a.php', 1, 'Job', '->'), new Frame('main', '', null)], $previous);

        $this->assertSame($value + 5, (new ExceptionData('Inner'))->getSize(), 'a type alone');
        $this->assertSame(($value + 5 + 2) + ($value + 5), $previous->getSize(), 'a frame without a function or a class');
        $this->assertSame(
            ($value + 5 + 7) + ($value + 5 + 3 + 3) + ($value + 4)
            + ($value + 5 + 2) + ($value + 5),
            $exception->getSize(),
        );
    }

    #[Test]
    public function anEmptyTypeIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An exception needs a type.');

        new ExceptionData('');
    }
}
