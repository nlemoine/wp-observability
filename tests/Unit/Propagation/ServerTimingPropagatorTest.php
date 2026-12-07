<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Propagation;

use n5s\WpObservability\Propagation\ServerTimingPropagator;
use n5s\WpObservability\Trace\SpanContext;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\TraceId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ServerTimingPropagatorTest extends TestCase
{
    /** @return iterable<string, array{bool, string}> */
    public static function flags(): iterable
    {
        yield 'sampled' => [true, 'traceparent;desc="00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01"'];
        yield 'not sampled' => [false, 'traceparent;desc="00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-00"'];
    }

    #[Test]
    #[DataProvider('flags')]
    public function theValueIsTheQuotedTraceparentOfTheContext(bool $sampled, string $expected): void
    {
        $context = new SpanContext(TraceId::fromString('4bf92f3577b34da6a3ce929d0e0e4736'), SpanId::fromString('00f067aa0ba902b7'), $sampled);

        $this->assertSame($expected, ServerTimingPropagator::render($context));
    }

    #[Test]
    public function uppercaseIdsAreWrittenInLowercase(): void
    {
        $context = new SpanContext(TraceId::fromString('4BF92F3577B34DA6A3CE929D0E0E4736'), SpanId::fromString('00F067AA0BA902B7'), true);

        $this->assertSame('traceparent;desc="00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01"', ServerTimingPropagator::render($context));
    }

    #[Test]
    public function generatedIdsArePassedThrough(): void
    {
        $traceId = TraceId::generate();
        $spanId = SpanId::generate();

        $value = ServerTimingPropagator::render(new SpanContext($traceId, $spanId, true));

        $this->assertSame(\sprintf('traceparent;desc="00-%s-%s-01"', $traceId->toString(), $spanId->toString()), $value);
        // What Splunk's parser of the raw header requires, and what a browser reads back as the description.
        $this->assertMatchesRegularExpression('/^traceparent;desc="00-[0-9a-f]{32}-[0-9a-f]{16}-0[01]"\z/', $value);
    }
}
