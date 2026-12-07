<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Trace;

use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Trace\TraceId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TraceIdTest extends TestCase
{
    private const string HEX = '4bf92f3577b34da6a3ce929d0e0e4736';

    #[Test]
    public function itRoundTripsHex(): void
    {
        $this->assertSame(self::HEX, TraceId::fromString(self::HEX)->toString());
    }

    #[Test]
    public function itLowercasesHex(): void
    {
        $this->assertSame(self::HEX, TraceId::fromString(\strtoupper(self::HEX))->toString());
    }

    #[Test]
    public function itGeneratesDistinctValidIds(): void
    {
        $a = TraceId::generate();
        $b = TraceId::generate();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $a->toString());
        $this->assertFalse($a->equals($b));
        $this->assertTrue($a->equals(TraceId::fromString($a->toString())));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidHex(): iterable
    {
        yield 'too short' => ['4bf92f3577b34da6'];
        yield 'too long' => [self::HEX . '00'];
        yield 'not hex' => ['zz' . \substr(self::HEX, 2)];
        yield 'all zero' => [\str_repeat('0', 32)];
        yield 'trailing newline' => [self::HEX . "\n"];
    }

    #[Test]
    #[DataProvider('invalidHex')]
    public function itRejectsInvalidHex(string $hex): void
    {
        $this->expectException(InvalidArgumentException::class);

        TraceId::fromString($hex);
    }

    #[Test]
    public function theMessageGivesTheLengthAndTruncatesTheInput(): void
    {
        $this->expectExceptionMessage(\sprintf('A trace id is 32 hex characters, got "%s".', \str_repeat('ab', 32)));

        TraceId::fromString(\str_repeat('ab', 35));
    }
}
