<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Trace;

use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\InstrumentationScope;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanEvent;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\StatusCode;
use n5s\WpObservability\Trace\StatusData;
use n5s\WpObservability\Trace\TraceId;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SpanDataTest extends TestCase
{
    #[Test]
    public function fromTimestampsBuildsAnUnsetInternalSpan(): void
    {
        $traceId = TraceId::generate();
        $spanId = SpanId::generate();
        $parent = SpanId::generate();

        $span = SpanData::fromTimestamps($traceId, $spanId, $parent, 'wp.bootstrap', SpanKind::Internal, 1_000, 2_500_000_000, Attributes::create(['a' => 1]));

        $this->assertTrue($span->traceId->equals($traceId));
        $this->assertTrue($span->spanId->equals($spanId));
        $this->assertTrue($span->parentSpanId?->equals($parent) ?? false);
        $this->assertSame('wp.bootstrap', $span->name);
        $this->assertSame(SpanKind::Internal, $span->kind);
        $this->assertSame(1_000, $span->startEpochNanos);
        $this->assertSame(2_500_000_000, $span->endEpochNanos);
        $this->assertSame(['a' => 1], $span->attributes->toArray());
        $this->assertSame([], $span->events);
        $this->assertSame(StatusCode::Unset, $span->status->code);
        $this->assertNull($span->instrumentationScope, 'the package\'s own span has no scope of its own');
    }

    #[Test]
    public function theGivenInstrumentationScopeIsKept(): void
    {
        $scope = new InstrumentationScope('Redis', '6.3.0');

        $span = SpanData::fromTimestamps(TraceId::generate(), SpanId::generate(), null, 'x', SpanKind::Client, 1, 2, Attributes::create(), instrumentationScope: $scope);

        $this->assertSame($scope, $span->instrumentationScope);
    }

    #[Test]
    public function durationIsATimeDuration(): void
    {
        $span = SpanData::fromTimestamps(TraceId::generate(), SpanId::generate(), null, 'x', SpanKind::Internal, 500_000_000, 2_000_000_000, Attributes::create());

        $duration = $span->duration();

        $this->assertSame(1, $duration->seconds);
        $this->assertSame(500_000_000, $duration->nanoseconds);
    }

    #[Test]
    public function anExplicitStatusIsKept(): void
    {
        $span = SpanData::fromTimestamps(TraceId::generate(), SpanId::generate(), null, 'x', SpanKind::Server, 1, 2, Attributes::create(), StatusData::error('boom'));

        $this->assertSame('boom', $span->status->description);
    }

    #[Test]
    public function theGivenEventsAreKeptInOrder(): void
    {
        $events = [
            new SpanEvent('exception', 1_500, Attributes::create(['exception.type' => 'RuntimeException'])),
            new SpanEvent('retry', 1_200, Attributes::create()),
        ];

        $span = SpanData::fromTimestamps(TraceId::generate(), SpanId::generate(), null, 'x', SpanKind::Internal, 1_000, 2_000, Attributes::create(), events: $events);

        $this->assertSame($events, $span->events);
        $this->assertSame(StatusCode::Unset, $span->status->code, 'events are named: the status keeps its default');
    }

    #[Test]
    public function itRejectsAnEndBeforeTheStart(): void
    {
        $this->expectException(InvalidArgumentException::class);

        SpanData::fromTimestamps(TraceId::generate(), SpanId::generate(), null, 'x', SpanKind::Internal, 10, 9, Attributes::create());
    }

    #[Test]
    public function itRejectsAnEmptyName(): void
    {
        $this->expectException(InvalidArgumentException::class);

        SpanData::fromTimestamps(TraceId::generate(), SpanId::generate(), null, '', SpanKind::Internal, 1, 2, Attributes::create());
    }
}
