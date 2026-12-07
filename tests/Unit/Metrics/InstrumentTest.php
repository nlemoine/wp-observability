<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Metrics;

use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Metrics\Instrument;
use n5s\WpObservability\Metrics\InstrumentType;
use n5s\WpObservability\Metrics\MetricLimits;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\InstrumentationScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class InstrumentTest extends TestCase
{
    #[Test]
    public function aCounterKeepsWhatItWasGiven(): void
    {
        $instrument = new Instrument(InstrumentType::Counter, 'wp.db.queries', '{query}', 'Queries.');

        $this->assertSame(InstrumentType::Counter, $instrument->type);
        $this->assertSame('wp.db.queries', $instrument->name);
        $this->assertSame('{query}', $instrument->unit);
        $this->assertSame('Queries.', $instrument->description);
        $this->assertNull($instrument->explicitBucketBoundaries);
    }

    #[Test]
    public function theUnitAndTheDescriptionAreOptional(): void
    {
        $instrument = new Instrument(InstrumentType::Counter, 'c');

        $this->assertNull($instrument->unit);
        $this->assertNull($instrument->description);
    }

    #[Test]
    public function aHistogramKeepsItsBoundariesAsGiven(): void
    {
        $instrument = new Instrument(InstrumentType::Histogram, 'h', 's', null, [-1, 0, 0.5, 1, 2.5]);

        $this->assertSame([-1, 0, 0.5, 1, 2.5], $instrument->explicitBucketBoundaries);
    }

    /** @return iterable<string, array{list<int|float>}> */
    public static function acceptedBoundaries(): iterable
    {
        yield 'an empty list: one bucket, as the proto reads it' => [[]];
        yield 'a single boundary' => [[0.1]];
        yield 'an integer then a float above it' => [[1, 1.5]];
        yield 'negative boundaries' => [[-10, -0.5]];
        yield 'the largest finite floats' => [[-\PHP_FLOAT_MAX, \PHP_FLOAT_MAX]];
    }

    /** @param list<int|float> $boundaries */
    #[Test]
    #[DataProvider('acceptedBoundaries')]
    public function aHistogramAcceptsBoundaries(array $boundaries): void
    {
        $this->assertSame($boundaries, (new Instrument(InstrumentType::Histogram, 'h', null, null, $boundaries))->explicitBucketBoundaries);
    }

    /** @return iterable<string, array{string}> */
    public static function acceptedNames(): iterable
    {
        yield 'one letter' => ['c'];
        yield 'one upper-case letter' => ['C'];
        yield 'dots' => ['wp.db.queries'];
        yield 'the other characters' => ['a_b-c/d.e9'];
        yield 'a letter then digits' => ['a0123456789'];
        yield '255 characters' => [\str_repeat('a', 255)];
        yield 'a letter then the separators alone' => ['a_-./'];
    }

    #[Test]
    #[DataProvider('acceptedNames')]
    public function aNameFollowsTheSpecificationsSyntax(string $name): void
    {
        $this->assertSame($name, (new Instrument(InstrumentType::Counter, $name))->name);
    }

    /** @return iterable<string, array{string}> */
    public static function refusedNames(): iterable
    {
        yield 'empty' => [''];
        yield '256 characters' => [\str_repeat('a', 256)];
        yield 'a leading digit' => ['0abc'];
        yield 'an integer-like name' => ['42'];
        yield 'a leading dot' => ['.a'];
        yield 'a leading underscore' => ['_a'];
        yield 'a space inside' => ['a b'];
        yield 'a trailing space' => ['a '];
        yield 'a blank' => [' '];
        yield 'a non-ASCII letter' => ['caf\u{e9}'];
        yield 'a trailing line feed' => ["a\n"];
        yield 'a colon' => ['a:b'];
        yield 'a byte that is not UTF-8' => ["a\xff"];
    }

    #[Test]
    #[DataProvider('refusedNames')]
    public function aNameOutsideTheSyntaxIsRefused(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An instrument name starts with a letter, then letters, digits, "_", ".", "-" or "/", 255 characters at most: "');

        new Instrument(InstrumentType::Counter, $name);
    }

    #[Test]
    public function theRefusalOfANameQuotesItCut(): void
    {
        try {
            new Instrument(InstrumentType::Counter, '0' . \str_repeat('a', 1000));
            $this->fail('the name was taken');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringEndsWith(': "0' . \str_repeat('a', 255) . '" given.', $exception->getMessage(), 'cut at 256 bytes, one past the longest name');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function acceptedUnits(): iterable
    {
        yield 'seconds' => ['s'];
        yield 'an annotation' => ['{query}'];
        yield 'a ratio' => ['By/s'];
        yield '63 characters' => [\str_repeat('u', 63)];
        yield 'ASCII control and punctuation' => ["\t~ !"];
    }

    #[Test]
    #[DataProvider('acceptedUnits')]
    public function aUnitIsAsciiOf63CharactersAtMost(string $unit): void
    {
        $this->assertSame($unit, (new Instrument(InstrumentType::Counter, 'c', $unit))->unit);
    }

    /** @return iterable<string, array{string}> */
    public static function refusedUnits(): iterable
    {
        yield '64 characters' => [\str_repeat('u', 64)];
        yield 'a non-ASCII character' => ["\u{b5}s"];
        yield 'a byte that is not UTF-8' => ["\xff"];
    }

    #[Test]
    #[DataProvider('refusedUnits')]
    public function aUnitOutsideTheRuleIsRefused(string $unit): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The unit of "c" is ASCII, 63 characters at most.');

        new Instrument(InstrumentType::Counter, 'c', $unit);
    }

    #[Test]
    public function anEmptyUnitOrDescriptionCountsAsNone(): void
    {
        $instrument = new Instrument(InstrumentType::Counter, 'c', '', '');

        $this->assertNull($instrument->unit);
        $this->assertNull($instrument->description);
    }

    #[Test]
    public function aDescriptionIsCutAt1023BytesOutsideAUtf8Sequence(): void
    {
        $this->assertSame(\str_repeat('d', 1023), (new Instrument(InstrumentType::Counter, 'c', null, \str_repeat('d', 1023)))->description, 'kept whole at the limit');
        $this->assertSame(\str_repeat('d', 1023), (new Instrument(InstrumentType::Counter, 'c', null, \str_repeat('d', 2000)))->description);
        // 1,022 bytes then a two-byte character: the cut would fall inside it, so it goes whole.
        $this->assertSame(\str_repeat('d', 1022), (new Instrument(InstrumentType::Counter, 'c', null, \str_repeat('d', 1022) . "\u{e9}x"))->description);
    }

    #[Test]
    public function theSizeCountsTheStringsAndTheBoundaries(): void
    {
        $this->assertSame(MetricLimits::INSTRUMENT_SIZE + 1, (new Instrument(InstrumentType::Counter, 'c'))->getSize());
        $this->assertSame(MetricLimits::INSTRUMENT_SIZE + 2 + 1 + 4, (new Instrument(InstrumentType::Counter, 'cc', 's', 'Hits'))->getSize());
        $this->assertSame(MetricLimits::INSTRUMENT_SIZE + 1 + 3 * Attributes::VALUE_SIZE, (new Instrument(InstrumentType::Histogram, 'h', null, null, [1, 2, 3]))->getSize());
        $this->assertSame(MetricLimits::INSTRUMENT_SIZE + 1, (new Instrument(InstrumentType::Histogram, 'h', null, null, []))->getSize(), 'no boundary');
        $this->assertSame(MetricLimits::INSTRUMENT_SIZE + 1 + 1023, (new Instrument(InstrumentType::Counter, 'c', null, \str_repeat('d', 5000)))->getSize(), 'the description as kept');
    }

    #[Test]
    public function theSizeCountsTheScopesNameAndVersionWhole(): void
    {
        // As they are held: the name and the version, and the key the scope and the meter's index share.
        $redis = new InstrumentationScope('Redis', '6.3.0');
        $unversioned = new InstrumentationScope('Redis');
        $long = new InstrumentationScope('', \str_repeat('v', 5000));
        $this->assertSame(38, \strlen($redis->getKey()));
        $this->assertSame(MetricLimits::INSTRUMENT_SIZE + 1 + 5 + 5 + 38, (new Instrument(InstrumentType::Counter, 'c', instrumentationScope: $redis))->getSize());
        $this->assertSame(MetricLimits::INSTRUMENT_SIZE + 1 + 5 + \strlen($unversioned->getKey()), (new Instrument(InstrumentType::Counter, 'c', instrumentationScope: $unversioned))->getSize(), 'no version');
        $this->assertSame(MetricLimits::INSTRUMENT_SIZE + 1 + 5000 + \strlen($long->getKey()), (new Instrument(InstrumentType::Counter, 'c', instrumentationScope: $long))->getSize(), 'never cut');
        $this->assertGreaterThan(5000, \strlen($long->getKey()), 'the key holds the version again');
    }

    #[Test]
    public function anInstrumentKeepsItsScope(): void
    {
        $scope = new InstrumentationScope('Redis');

        $this->assertSame($scope, (new Instrument(InstrumentType::Counter, 'c', instrumentationScope: $scope))->instrumentationScope);
        $this->assertNull((new Instrument(InstrumentType::Counter, 'c'))->instrumentationScope, 'the package\'s scope');
    }

    /** @return iterable<string, array{array<mixed>, string}> */
    public static function refusedBoundaries(): iterable
    {
        $list = 'The bucket boundaries of "h" must be a list.';
        $number = 'The bucket boundaries of "h" must be finite numbers.';
        $increase = 'The bucket boundaries of "h" must increase strictly.';

        yield 'string keys' => [['a' => 1], $list];
        yield 'a list with a hole' => [[0 => 1, 2 => 2], $list];
        yield 'keys out of order' => [[1 => 2, 0 => 1], $list];
        yield 'a NAN' => [[1, \NAN], $number];
        yield 'an INF' => [[1, \INF], $number];
        yield 'a -INF first' => [[-\INF, 1], $number];
        yield 'a numeric string' => [[1, '2'], $number];
        yield 'a boolean' => [[true], $number];
        yield 'a null' => [[null], $number];
        yield 'a nested list' => [[[1]], $number];
        yield 'a repeated value' => [[1, 2, 2], $increase];
        yield 'an integer repeated as a float' => [[1, 1.0], $increase];
        yield 'a value going down' => [[1, 3, 2], $increase];
        yield 'a value going down at the start' => [[2, 1, 3], $increase];
        yield 'zero after negative zero' => [[-0.0, 0], $increase];
    }

    /** @param array<mixed> $boundaries */
    #[Test]
    #[DataProvider('refusedBoundaries')]
    public function aHistogramRefusesBoundaries(array $boundaries, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new Instrument(InstrumentType::Histogram, 'h', null, null, $boundaries);
    }

    #[Test]
    public function aHistogramWithoutBoundariesIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Histogram "h" needs its bucket boundaries.');

        new Instrument(InstrumentType::Histogram, 'h');
    }

    #[Test]
    public function aCounterWithBoundariesIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Counter "c" takes no bucket boundaries.');

        new Instrument(InstrumentType::Counter, 'c', null, null, []);
    }

    #[Test]
    public function theNameIsCheckedFirst(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An instrument name starts with a letter');

        new Instrument(InstrumentType::Histogram, '', 'x' . \str_repeat('u', 64), null, [\NAN]);
    }
}
