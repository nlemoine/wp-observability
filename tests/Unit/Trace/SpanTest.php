<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Trace;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\ExceptionData;
use n5s\WpObservability\Trace\Span;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanEvent;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\StatusCode;
use n5s\WpObservability\Trace\StatusData;
use n5s\WpObservability\Trace\TraceId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SpanTest extends TestCase
{
    private TestClock $clock;

    /** @var list<SpanData> */
    private array $ended = [];

    protected function setUp(): void
    {
        $this->clock = new TestClock(1_000);
        $this->ended = [];
    }

    private function span(string $name = 'GET', ?SpanId $parent = null): Span
    {
        return new Span(
            $this->clock,
            TraceId::generate(),
            SpanId::generate(),
            $parent,
            $name,
            SpanKind::Server,
            $this->clock->now(),
            Attributes::create(['a' => 1]),
            function (Span $span, SpanData $data): void {
                $this->ended[] = $data;
            },
        );
    }

    #[Test]
    public function endProducesSpanDataAndNotifiesOnce(): void
    {
        $span = $this->span();
        $span->updateName('GET single.post');
        $span->setAttribute('b', 'x');
        $span->setAttributes(Attributes::create(['c' => true]));
        $span->setStatus(StatusData::ok());
        $this->clock->advance(500);
        $span->addEvent('cache.miss', Attributes::create(['key' => 'k']));
        $this->clock->advance(500);

        $data = $span->end();

        $this->assertSame([$data], $this->ended);
        $this->assertSame('GET single.post', $data->name);
        $this->assertSame(SpanKind::Server, $data->kind);
        $this->assertSame(1_000, $data->startEpochNanos);
        $this->assertSame(2_000, $data->endEpochNanos);
        $this->assertSame(['a' => 1, 'b' => 'x', 'c' => true], $data->attributes->toArray());
        $this->assertCount(1, $data->events);
        $this->assertSame('cache.miss', $data->events[0]->name);
        $this->assertSame(1_500, $data->events[0]->epochNanos);
        $this->assertSame(StatusCode::Ok, $data->status->code);
        $this->assertFalse($span->isRecording());
    }

    #[Test]
    public function endAcceptsAnExplicitTimestamp(): void
    {
        $this->assertSame(42_000, $this->span()->end(42_000)->endEpochNanos);
    }

    #[Test]
    public function endingTwiceThrows(): void
    {
        $span = $this->span();
        $span->end();

        $this->expectException(LogicException::class);
        $span->end();
    }

    #[Test]
    public function endingFromTheEndCallbackThrows(): void
    {
        $span = new Span(
            $this->clock,
            TraceId::generate(),
            SpanId::generate(),
            null,
            'GET',
            SpanKind::Server,
            $this->clock->now(),
            Attributes::create(),
            static function (Span $span): void {
                $span->end();
            },
        );

        $this->expectException(LogicException::class);
        $span->end();
    }

    #[Test]
    public function aFailedEndLeavesTheSpanRecordingAndUndispatched(): void
    {
        $span = $this->span();
        $thrown = null;

        try {
            $span->end(999);
        } catch (InvalidArgumentException $exception) {
            $thrown = $exception;
        }

        $this->assertInstanceOf(InvalidArgumentException::class, $thrown);
        $this->assertTrue($span->isRecording());
        $this->assertSame([], $this->ended);
    }

    /** @return iterable<string, array{\Closure(Span): void}> */
    public static function mutators(): iterable
    {
        yield 'updateName' => [
            static function (Span $span): void {
                $span->updateName('late');
            },
        ];
        yield 'setAttribute' => [
            static function (Span $span): void {
                $span->setAttribute('k', 'v');
            },
        ];
        yield 'setAttributes' => [
            static function (Span $span): void {
                $span->setAttributes(Attributes::create(['k' => 'v']));
            },
        ];
        yield 'addEvent' => [
            static function (Span $span): void {
                $span->addEvent('late');
            },
        ];
        yield 'recordException' => [
            static function (Span $span): void {
                $span->recordException(new ExceptionData('RuntimeException'));
            },
        ];
        yield 'setStatus' => [
            static function (Span $span): void {
                $span->setStatus(StatusData::ok());
            },
        ];
    }

    /** @param \Closure(Span): void $mutate */
    #[Test]
    #[DataProvider('mutators')]
    public function mutatingAnEndedSpanThrows(\Closure $mutate): void
    {
        $span = $this->span();
        $span->end();

        $this->expectException(LogicException::class);
        $mutate($span);
    }

    #[Test]
    public function anEmptyNameIsRejectedAtConstruction(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->span('');
    }

    #[Test]
    public function anEmptyNameIsRejectedOnUpdate(): void
    {
        $span = $this->span();

        $this->expectException(InvalidArgumentException::class);
        $span->updateName('');
    }

    #[Test]
    public function addEventTakesAttributesAndAnExplicitTimestamp(): void
    {
        $span = $this->span();
        $span->addEvent('x', Attributes::create(['k' => 'v']), 42);

        $event = $span->end()->events[0];

        $this->assertSame('x', $event->name);
        $this->assertSame(42, $event->epochNanos);
        $this->assertSame(['k' => 'v'], $event->attributes->toArray());
    }

    #[Test]
    public function recordExceptionAddsAnExceptionEventCarryingTheCapturedErrorAndNoStatus(): void
    {
        $span = $this->span();
        $exception = new ExceptionData('E_WARNING', 'Undefined array key "x"');
        $span->recordException($exception, 42);
        $this->clock->advance(500);
        $span->recordException($exception);

        $data = $span->end();

        $this->assertSame([['exception', 42, $exception, []], ['exception', 1_500, $exception, []]], \array_map(
            static fn (SpanEvent $event): array => [$event->name, $event->epochNanos, $event->exception, $event->attributes->toArray()],
            $data->events,
        ));
        $this->assertSame(StatusCode::Unset, $data->status->code);
    }

    #[Test]
    public function itExposesItsIdentity(): void
    {
        $parent = SpanId::generate();
        $span = $this->span('x', $parent);

        $this->assertSame('x', $span->getName());
        $this->assertTrue($span->getParentSpanId()?->equals($parent) ?? false);
        $this->assertSame(1_000, $span->getStartEpochNanos());
        $this->assertTrue($span->isRecording());
        $this->assertSame(['a' => 1], $span->getAttributes()->toArray());
        $this->assertSame(SpanKind::Server, $span->getKind());
        $this->assertSame(StatusCode::Unset, $span->getStatus()->code);
        $span->setStatus(StatusData::error('boom'));
        $this->assertSame(StatusCode::Error, $span->getStatus()->code);
    }

    #[Test]
    public function anEventNeedsAName(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->span()->addEvent('');
    }
}
