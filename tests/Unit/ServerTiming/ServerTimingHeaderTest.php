<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\ServerTiming;

use n5s\WpObservability\ServerTiming\ServerTimingHeader;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ServerTimingHeaderTest extends TestCase
{
    private TraceId $traceId;

    private SpanId $root;

    protected function setUp(): void
    {
        $this->traceId = TraceId::generate();
        $this->root = SpanId::generate();
    }

    private function span(string $name, int $start, int $end, ?SpanId $parent = null): SpanData
    {
        return SpanData::fromTimestamps($this->traceId, SpanId::generate(), $parent ?? $this->root, $name, SpanKind::Internal, $start, $end, Attributes::create());
    }

    #[Test]
    public function itRendersRootChildrenInStartOrderWithTwoDecimalMilliseconds(): void
    {
        $header = ServerTimingHeader::render([
            $this->span('wp.plugins', 20_000_000, 65_600_000),
            $this->span('wp.bootstrap', 0, 12_345_678),
        ], $this->root);

        $this->assertSame('wp.bootstrap;dur=12.35, wp.plugins;dur=45.60', $header);
    }

    #[Test]
    public function itIgnoresSpansThatAreNotRootChildren(): void
    {
        $child = SpanId::generate();
        $header = ServerTimingHeader::render([
            $this->span('wp.bootstrap', 0, 1_000_000),
            $this->span('nested', 0, 1_000_000, $child),
            SpanData::fromTimestamps($this->traceId, $this->root, null, 'GET', SpanKind::Server, 0, 5_000_000, Attributes::create()),
        ], $this->root);

        $this->assertSame('wp.bootstrap;dur=1.00', $header);
    }

    #[Test]
    public function itRendersTheChildrenOfTheActiveParentAmongTheRootChildrenInStartOrder(): void
    {
        $phase = SpanId::generate();
        $header = ServerTimingHeader::render([
            $this->span('wp.main', 0, 1_000_000),
            $this->span('wp.rest.dispatch', 3_000_000, 5_000_000, $phase),
            $this->span('wp.rest.init', 1_000_000, 2_000_000),
            $this->span('nested', 3_000_000, 4_000_000, SpanId::generate()),
        ], $this->root, $phase);

        $this->assertSame('wp.main;dur=1.00, wp.rest.init;dur=1.00, wp.rest.dispatch;dur=2.00', $header);
    }

    #[Test]
    public function itReducesNamesToVisibleAsciiAndSkipsNonTokens(): void
    {
        $header = ServerTimingHeader::render([
            $this->span("wp.c\u{e9}ore", 0, 1_000_000),
            $this->span('a b', 0, 1_000_000),
            $this->span('ok_name', 0, 1_000_000),
        ], $this->root);

        $this->assertSame('wp.core;dur=1.00, ok_name;dur=1.00', $header);
    }

    #[Test]
    public function itStopsBeforeCrossingTwoThousandBytes(): void
    {
        $spans = [];
        for ($i = 0; $i < 200; ++$i) {
            $spans[] = $this->span(\sprintf('phase%03d', $i), $i, $i + 1_000_000);
        }

        $header = ServerTimingHeader::render($spans, $this->root);

        $this->assertLessThan(2000, \strlen($header));
        $this->assertStringStartsWith('phase000;dur=1.00, phase001;dur=1.00', $header);
        $this->assertStringEndsNotWith(', ', $header);
    }

    #[Test]
    public function durationsKeepADecimalPointUnderADecimalCommaLocale(): void
    {
        $previous = \setlocale(\LC_NUMERIC, '0');
        if (\setlocale(\LC_NUMERIC, 'fr_FR.UTF-8', 'de_DE.UTF-8', 'fr_FR', 'de_DE') === false) {
            $this->markTestSkipped('No decimal-comma locale (fr_FR or de_DE) is installed.');
        }

        try {
            $header = ServerTimingHeader::render([$this->span('wp.bootstrap', 0, 12_345_678)], $this->root);
        } finally {
            \setlocale(\LC_NUMERIC, $previous === false ? 'C' : $previous);
        }

        // A comma would be read as an entry separator by Server-Timing parsers.
        $this->assertSame('wp.bootstrap;dur=12.35', $header);
    }

    /**
     * Each entry is "name;dur=1.00", so its length is the name's plus 9; entries are joined by ", ".
     *
     * @return iterable<string, array{list<string>, int}>
     */
    public static function boundaries(): iterable
    {
        yield 'a single entry of 1999 bytes is kept' => [[\str_repeat('a', 1990)], 1999];
        yield 'a single entry of exactly 2000 bytes is dropped' => [[\str_repeat('a', 1991)], 0];
        yield 'two entries totalling 1999 bytes are kept' => [[\str_repeat('a', 991), \str_repeat('b', 988)], 1999];
        yield 'a second entry reaching exactly 2000 bytes is dropped' => [[\str_repeat('a', 991), \str_repeat('b', 989)], 1000];
        yield 'nothing after the first dropped entry is kept, even when it fits' => [[\str_repeat('a', 1970), \str_repeat('b', 20), 'c'], 1979];
    }

    /** @param list<string> $names */
    #[Test]
    #[DataProvider('boundaries')]
    public function itCutsBelowTwoThousandBytesOnAnEntryBoundary(array $names, int $expectedLength): void
    {
        $spans = [];
        foreach ($names as $i => $name) {
            $spans[] = $this->span($name, $i, $i + 1_000_000);
        }

        $this->assertSame($expectedLength, \strlen(ServerTimingHeader::render($spans, $this->root)));
    }

    #[Test]
    public function itIsEmptyWithoutEligibleSpans(): void
    {
        $this->assertSame('', ServerTimingHeader::render([], $this->root));
    }
}
