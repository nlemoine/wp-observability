<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Propagation;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Propagation\TraceparentPresenter;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TraceparentPresenterTest extends TestCase
{
    private const string TRACE = '4bf92f3577b34da6a3ce929d0e0e4736';

    private const string PARENT = '00f067aa0ba902b7';

    /** @return iterable<string, array{bool, string}> */
    public static function flags(): iterable
    {
        yield 'sampled' => [true, '01'];
        yield 'not sampled' => [false, '00'];
    }

    #[Test]
    #[DataProvider('flags')]
    public function itPresentsTheRootContextWithTheBootDecision(bool $sampled, string $flags): void
    {
        $tracer = new Tracer(new TestClock(1_000), TraceId::fromString(self::TRACE), $sampled, SpanId::fromString(self::PARENT));
        $tracer->startSpan('GET', SpanKind::Server);

        $root = $tracer->getRootSpan()->getSpanId()->toString();
        $this->assertNotSame(self::PARENT, $root, 'the root\'s id, never the incoming parent\'s');
        $this->assertSame(\sprintf('<meta name="traceparent" content="00-%s-%s-%s">', self::TRACE, $root, $flags), (string) new TraceparentPresenter($tracer));
    }
}
