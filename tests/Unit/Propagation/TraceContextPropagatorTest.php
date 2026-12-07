<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Propagation;

use n5s\WpObservability\Propagation\TraceContextPropagator;
use n5s\WpObservability\Trace\SpanContext;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\TraceState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TraceContextPropagatorTest extends TestCase
{
    private const string TRACE = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const string SPAN = '00f067aa0ba902b7';
    private const string TRACEPARENT = '00-' . self::TRACE . '-' . self::SPAN . '-01';

    #[Test]
    public function theFieldsAreTheW3cHeaderNamesInLowercase(): void
    {
        $this->assertSame('traceparent', TraceContextPropagator::TRACEPARENT);
        $this->assertSame('tracestate', TraceContextPropagator::TRACESTATE);
        $this->assertSame(['traceparent', 'tracestate'], TraceContextPropagator::FIELDS);
    }

    /** @return iterable<string, array{bool, string}> */
    public static function flags(): iterable
    {
        yield 'sampled' => [true, '01'];
        yield 'not sampled' => [false, '00'];
    }

    #[Test]
    #[DataProvider('flags')]
    public function injectWritesTraceparentWithTheFlagAndNoTracestateWithoutOne(bool $sampled, string $flags): void
    {
        $carrier = ['accept' => 'application/json'];

        (new TraceContextPropagator())->inject($carrier, new SpanContext(TraceId::fromString(self::TRACE), SpanId::fromString(self::SPAN), $sampled));

        $this->assertSame(['accept' => 'application/json', 'traceparent' => '00-' . self::TRACE . '-' . self::SPAN . '-' . $flags], $carrier);
    }

    #[Test]
    public function injectWritesTheTracestateTheContextCarries(): void
    {
        $carrier = [];
        $state = TraceState::fromString('rojo=00f067aa0ba902b7, congo=t61rcWkgMzE');
        $this->assertInstanceOf(TraceState::class, $state);

        (new TraceContextPropagator())->inject($carrier, new SpanContext(TraceId::fromString(self::TRACE), SpanId::fromString(self::SPAN), true, $state));

        $this->assertSame(['traceparent' => self::TRACEPARENT, 'tracestate' => 'rojo=00f067aa0ba902b7,congo=t61rcWkgMzE'], $carrier);
    }

    #[Test]
    public function injectReplacesItsFieldsAndLeavesAStaleTracestateToTheCaller(): void
    {
        $carrier = ['traceparent' => 'old', 'tracestate' => 'old=1'];

        (new TraceContextPropagator())->inject($carrier, new SpanContext(TraceId::fromString(self::TRACE), SpanId::fromString(self::SPAN), true));

        // OTel's inject() writes tracestate only when there is one: a reused carrier is cleared first through FIELDS.
        $this->assertSame(['traceparent' => self::TRACEPARENT, 'tracestate' => 'old=1'], $carrier);
    }

    #[Test]
    public function extractReadsTheContextAndItsTracestate(): void
    {
        $context = (new TraceContextPropagator())->extract(['traceparent' => self::TRACEPARENT, 'tracestate' => ' rojo=1 , congo=2']);

        $this->assertInstanceOf(SpanContext::class, $context);
        $this->assertSame(self::TRACE, $context->traceId->toString());
        $this->assertSame(self::SPAN, $context->spanId->toString());
        $this->assertTrue($context->sampled);
        $this->assertSame('rojo=1,congo=2', $context->traceState?->toString());
    }

    #[Test]
    public function extractFollowsTheVersionRulesOfSpanContext(): void
    {
        $propagator = new TraceContextPropagator();

        $this->assertFalse($propagator->extract(['traceparent' => '00-' . self::TRACE . '-' . self::SPAN . '-00'])?->sampled);
        $this->assertTrue($propagator->extract(['traceparent' => '01-' . self::TRACE . '-' . self::SPAN . '-01-future'])?->sampled, 'a future version and its tail');
        $this->assertNull($propagator->extract(['traceparent' => 'ff-' . self::TRACE . '-' . self::SPAN . '-01']));
        $this->assertNull($propagator->extract(['traceparent' => '00-' . self::TRACE . '-' . self::SPAN . '-01-tail']));
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function noContext(): iterable
    {
        yield 'an empty carrier' => [[]];
        yield 'an invalid traceparent' => [['traceparent' => 'garbage']];
        yield 'a zero trace id' => [['traceparent' => '00-' . \str_repeat('0', 32) . '-' . self::SPAN . '-01']];
        yield 'a tracestate without traceparent' => [['tracestate' => 'rojo=1']];
        yield 'a tracestate beside an invalid traceparent' => [['traceparent' => 'garbage', 'tracestate' => 'rojo=1']];
        yield 'a traceparent that is not a string' => [['traceparent' => [self::TRACEPARENT]]];
        yield 'an uppercase field name' => [['Traceparent' => self::TRACEPARENT]];
    }

    /** @param array<mixed> $carrier */
    #[Test]
    #[DataProvider('noContext')]
    public function extractGivesNoContextWithoutAUsableTraceparent(array $carrier): void
    {
        $this->assertNull((new TraceContextPropagator())->extract($carrier));
    }

    /** @return iterable<string, array{mixed}> */
    public static function unusableTracestates(): iterable
    {
        yield 'malformed' => ['Rojo=1'];
        yield 'a line break' => ["rojo=1\r\nx-injected: 1"];
        yield 'empty' => [''];
        yield 'not a string' => [['rojo=1']];
    }

    #[Test]
    #[DataProvider('unusableTracestates')]
    public function anUnusableTracestateIsDroppedAloneAndNeverCostsTheTraceparent(mixed $tracestate): void
    {
        $context = (new TraceContextPropagator())->extract(['traceparent' => self::TRACEPARENT, 'tracestate' => $tracestate]);

        $this->assertSame(self::TRACEPARENT, $context?->toTraceparent());
        $this->assertNull($context->traceState);
    }

    #[Test]
    public function anInjectedContextExtractsBackToTheSameContext(): void
    {
        $propagator = new TraceContextPropagator();
        $context = new SpanContext(TraceId::generate(), SpanId::generate(), false, TraceState::fromString('rojo=1'));
        $carrier = [];

        $propagator->inject($carrier, $context);

        $this->assertEquals($context, $propagator->extract($carrier));
    }
}
