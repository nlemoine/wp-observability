<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Trace;

use n5s\WpObservability\Trace\SpanContext;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\TraceState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SpanContextTest extends TestCase
{
    private const string TRACE = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const string SPAN = '00f067aa0ba902b7';

    #[Test]
    public function itParsesASampledVersion00Header(): void
    {
        $context = SpanContext::fromTraceparent('00-' . self::TRACE . '-' . self::SPAN . '-01');

        $this->assertInstanceOf(SpanContext::class, $context);
        $this->assertSame(self::TRACE, $context->traceId->toString());
        $this->assertSame(self::SPAN, $context->spanId->toString());
        $this->assertTrue($context->sampled);
    }

    #[Test]
    public function itReadsTheSampledFlagBit(): void
    {
        $this->assertFalse(SpanContext::fromTraceparent('00-' . self::TRACE . '-' . self::SPAN . '-00')?->sampled);
        $this->assertTrue(SpanContext::fromTraceparent('00-' . self::TRACE . '-' . self::SPAN . '-03')?->sampled);
        $this->assertFalse(SpanContext::fromTraceparent('00-' . self::TRACE . '-' . self::SPAN . '-02')?->sampled);
    }

    #[Test]
    public function surroundingWhitespaceIsIgnored(): void
    {
        $context = SpanContext::fromTraceparent(" \t00-" . self::TRACE . '-' . self::SPAN . "-01 \n");

        $this->assertSame(self::TRACE, $context?->traceId->toString());
    }

    #[Test]
    public function aFutureVersionIsParsedAndItsTailIgnored(): void
    {
        $context = SpanContext::fromTraceparent('01-' . self::TRACE . '-' . self::SPAN . '-01-extra-data');

        $this->assertInstanceOf(SpanContext::class, $context);
        $this->assertTrue($context->sampled);
    }

    #[Test]
    public function uppercaseHexIsAcceptedAndLowercased(): void
    {
        $context = SpanContext::fromTraceparent('00-' . \strtoupper(self::TRACE) . '-' . \strtoupper(self::SPAN) . '-01');

        $this->assertSame(self::TRACE, $context?->traceId->toString());
    }

    /** @return iterable<string, array{string}> */
    public static function unusable(): iterable
    {
        yield 'empty' => [''];
        yield 'garbage' => ['not-a-header'];
        yield 'version ff' => ['ff-' . self::TRACE . '-' . self::SPAN . '-01'];
        yield 'uppercase version ff' => ['FF-' . self::TRACE . '-' . self::SPAN . '-01'];
        yield 'version 00 with a tail' => ['00-' . self::TRACE . '-' . self::SPAN . '-01-tail'];
        yield 'truncated' => ['00-' . self::TRACE . '-' . self::SPAN];
        yield 'zero trace id' => ['00-' . \str_repeat('0', 32) . '-' . self::SPAN . '-01'];
        yield 'zero span id' => ['00-' . self::TRACE . '-' . \str_repeat('0', 16) . '-01'];
    }

    #[Test]
    #[DataProvider('unusable')]
    public function itReturnsNullForAnythingItCannotUse(string $header): void
    {
        $this->assertNull(SpanContext::fromTraceparent($header));
    }

    #[Test]
    public function itRendersAVersion00Value(): void
    {
        $sampled = new SpanContext(TraceId::fromString(self::TRACE), SpanId::fromString(self::SPAN), true);
        $unsampled = new SpanContext(TraceId::fromString(self::TRACE), SpanId::fromString(self::SPAN), false);

        $this->assertSame('00-' . self::TRACE . '-' . self::SPAN . '-01', $sampled->toTraceparent());
        $this->assertSame('00-' . self::TRACE . '-' . self::SPAN . '-00', $unsampled->toTraceparent());
    }

    #[Test]
    public function itCarriesATraceStateAndNoneByDefault(): void
    {
        $state = TraceState::fromString('rojo=00f067aa0ba902b7');
        $context = new SpanContext(TraceId::fromString(self::TRACE), SpanId::fromString(self::SPAN), true, $state);

        $this->assertSame($state, $context->traceState);
        $this->assertNull((new SpanContext(TraceId::fromString(self::TRACE), SpanId::fromString(self::SPAN), true))->traceState);
        $this->assertSame('00-' . self::TRACE . '-' . self::SPAN . '-01', $context->toTraceparent(), 'traceparent carries no state');
        $this->assertNull(SpanContext::fromTraceparent($context->toTraceparent())?->traceState, 'traceparent alone gives none');
    }

    #[Test]
    public function aRenderedValueParsesBackToTheSameContext(): void
    {
        $context = new SpanContext(TraceId::generate(), SpanId::generate(), true);

        $this->assertEquals($context, SpanContext::fromTraceparent($context->toTraceparent()));
    }
}
