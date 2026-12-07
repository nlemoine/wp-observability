<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Trace;

use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\ExceptionData;
use n5s\WpObservability\Trace\SpanEvent;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SpanEventTest extends TestCase
{
    #[Test]
    public function itHoldsItsNameItsTimestampAndItsAttributes(): void
    {
        $event = new SpanEvent('cache.miss', 1_500, Attributes::create(['cache.key' => 'options']));

        $this->assertSame('cache.miss', $event->name);
        $this->assertSame(1_500, $event->epochNanos);
        $this->assertSame(['cache.key' => 'options'], $event->attributes->toArray());
        $this->assertNull($event->exception);
    }

    #[Test]
    public function anExceptionEventCarriesItsCapturedErrorBesideItsAttributes(): void
    {
        $exception = new ExceptionData('RuntimeException', 'Payment refused');

        $event = new SpanEvent(SpanEvent::EXCEPTION_EVENT_NAME, 1_500, Attributes::create(['retry' => 1]), $exception);

        $this->assertSame('exception', $event->name);
        $this->assertSame($exception, $event->exception);
        $this->assertSame(['retry' => 1], $event->attributes->toArray(), 'the type is no attribute: each consumer renders it');
    }

    #[Test]
    public function theSizeCountsTheNameTheAttributesAndTheException(): void
    {
        $value = Attributes::VALUE_SIZE;
        $attributes = Attributes::create(['retry' => 'yes']);
        $exception = new ExceptionData('RuntimeException', 'boom');

        $this->assertSame($value + 10, (new SpanEvent('cache.miss', 1_500, Attributes::create()))->getSize());
        $this->assertSame($value + 10 + $attributes->getSize(), (new SpanEvent('cache.miss', 1_500, $attributes))->getSize());
        $this->assertSame($value + 9 + $attributes->getSize() + $exception->getSize(), (new SpanEvent(SpanEvent::EXCEPTION_EVENT_NAME, 1_500, $attributes, $exception))->getSize());
    }

    #[Test]
    public function itRejectsAnEmptyName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A span event needs a name.');

        new SpanEvent('', 1_500, Attributes::create());
    }
}
