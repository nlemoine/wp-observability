<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\ServerTiming;

use n5s\WpObservability\ServerTiming\ServerTimingProcessor;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ServerTimingProcessorTest extends TestCase
{
    #[Test]
    public function itBuffersSpansAndRendersTheHeaderOnDemand(): void
    {
        $root = SpanId::generate();
        $processor = new ServerTimingProcessor();
        $processor->onEnd(SpanData::fromTimestamps(TraceId::generate(), SpanId::generate(), $root, 'wp.bootstrap', SpanKind::Internal, 0, 2_000_000, Attributes::create()));

        $this->assertSame('wp.bootstrap;dur=2.00', $processor->render($root));
        $processor->forceFlush(); // no-op, must not throw
    }

    #[Test]
    public function itRendersTheChildrenOfTheActiveParentToo(): void
    {
        $root = SpanId::generate();
        $phase = SpanId::generate();
        $processor = new ServerTimingProcessor();
        $processor->onEnd(SpanData::fromTimestamps(TraceId::generate(), SpanId::generate(), $phase, 'wp.rest.dispatch', SpanKind::Internal, 0, 2_000_000, Attributes::create()));

        $this->assertSame('', $processor->render($root));
        $this->assertSame('wp.rest.dispatch;dur=2.00', $processor->render($root, $phase));
    }
}
