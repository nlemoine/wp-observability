<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Trace;

use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Trace\SpanId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SpanIdTest extends TestCase
{
    private const string HEX = '00f067aa0ba902b7';

    #[Test]
    public function itRoundTripsHex(): void
    {
        $this->assertSame(self::HEX, SpanId::fromString(self::HEX)->toString());
    }

    #[Test]
    public function itLowercasesHex(): void
    {
        $this->assertSame(self::HEX, SpanId::fromString(\strtoupper(self::HEX))->toString());
    }

    #[Test]
    public function itGeneratesDistinctValidIds(): void
    {
        $a = SpanId::generate();
        $b = SpanId::generate();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $a->toString());
        $this->assertFalse($a->equals($b));
        $this->assertTrue($a->equals(SpanId::fromString($a->toString())));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidHex(): iterable
    {
        yield 'too short' => ['00f067aa'];
        yield 'too long' => [self::HEX . '00'];
        yield 'not hex' => ['zz' . \substr(self::HEX, 2)];
        yield 'all zero' => [\str_repeat('0', 16)];
        yield 'trailing newline' => [self::HEX . "\n"];
    }

    #[Test]
    #[DataProvider('invalidHex')]
    public function itRejectsInvalidHex(string $hex): void
    {
        $this->expectException(InvalidArgumentException::class);

        SpanId::fromString($hex);
    }

    #[Test]
    public function theMessageGivesTheLengthAndTruncatesTheInput(): void
    {
        $this->expectExceptionMessage(\sprintf('A span id is 16 hex characters, got "%s".', \str_repeat('ab', 32)));

        SpanId::fromString(\str_repeat('ab', 35));
    }
}
