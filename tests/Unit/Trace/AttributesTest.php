<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Trace;

use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Trace\Attributes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AttributesTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, int}> attributes and their size past the fixed costs, VALUE_SIZE counted as v */
    public static function sizes(): iterable
    {
        // The attribute and its value: two fixed costs, then the key's bytes and the string's.
        yield 'none' => [[], 0];
        yield 'a string' => [['key' => 'value'], 2 * 32 + 3 + 5];
        yield 'an empty string' => [['key' => ''], 2 * 32 + 3];
        yield 'an integer' => [['n' => 12345678901], 2 * 32 + 1];
        yield 'a float' => [['ratio' => 0.5], 2 * 32 + 5];
        yield 'a boolean' => [['on' => true], 2 * 32 + 2];
        // A list: the attribute, the list, then each item and its bytes.
        yield 'a list of strings' => [['list' => ['ab', 'cde']], 2 * 32 + 4 + (32 + 2) + (32 + 3)];
        yield 'a list of integers' => [['ids' => [1, 2, 3]], 2 * 32 + 3 + 3 * 32];
        yield 'an empty list' => [['ids' => []], 2 * 32 + 3];
        yield 'an attribute after a list' => [['ids' => [1], 'k' => 'ab'], (2 * 32 + 3 + 32) + (2 * 32 + 1 + 2)];
        yield 'multi-byte strings, counted in bytes' => [['é' => '€'], 2 * 32 + 2 + 3];
    }

    /** @param array<string, mixed> $values */
    #[Test]
    #[DataProvider('sizes')]
    public function theSizeCountsTheBytesOfEachKeyAndStringAndAFixedCostPerAttributeValueAndItem(array $values, int $size): void
    {
        $this->assertSame(32, Attributes::VALUE_SIZE);
        $this->assertSame($size, Attributes::create($values)->getSize());
    }

    #[Test]
    public function aStringSharedByEveryItemOfAListIsCountedForEachItem(): void
    {
        $text = \str_repeat('x', 1_000);

        $this->assertSame(2 * 32 + 4 + 3 * (32 + 1_000), Attributes::create(['list' => [$text, $text, $text]])->getSize(), 'an exporter writes each copy');
    }

    #[Test]
    public function itHoldsScalarsAndHomogeneousLists(): void
    {
        $attributes = Attributes::create([
            'http.request.method' => 'GET',
            'http.response.status_code' => 200,
            'ratio' => 0.5,
            'cached' => true,
            'tags' => ['a', 'b'],
            'ports' => [80, 443],
            'empty' => [],
        ]);

        $this->assertCount(7, $attributes);
        $this->assertSame('GET', $attributes->get('http.request.method'));
        $this->assertSame(['a', 'b'], $attributes->get('tags'));
        $this->assertTrue($attributes->has('cached'));
        $this->assertFalse($attributes->has('missing'));
        $this->assertNull($attributes->get('missing'));
        $this->assertSame(['a', 'b'], \iterator_to_array($attributes)['tags']);
    }

    #[Test]
    public function withReturnsANewInstanceAndOverrides(): void
    {
        $first = Attributes::create(['a' => 1]);
        $second = $first->with('a', 2)->with('b', 'x');

        $this->assertSame(['a' => 1], $first->toArray());
        $this->assertSame(['a' => 2, 'b' => 'x'], $second->toArray());
    }

    #[Test]
    public function mergeLetsTheOtherMapWinAndLeavesBothUntouched(): void
    {
        $first = Attributes::create(['a' => 1, 'b' => 'x']);
        $second = Attributes::create(['b' => 'y', 'c' => true]);

        $merged = $first->merge($second);

        $this->assertSame(['a' => 1, 'b' => 'y', 'c' => true], $merged->toArray());
        $this->assertSame(['a' => 1, 'b' => 'x'], $first->toArray());
        $this->assertSame(['b' => 'y', 'c' => true], $second->toArray());
    }

    #[Test]
    public function emptyAttributesAreEmpty(): void
    {
        $this->assertCount(0, Attributes::create());
        $this->assertSame([], Attributes::create()->toArray());
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function invalid(): iterable
    {
        yield 'null value' => [['a' => null]];
        yield 'object value' => [['a' => new \stdClass()]];
        yield 'nested list' => [['a' => [[1]]]];
        yield 'mixed list' => [['a' => [1, 'x']]];
        yield 'associative list' => [['a' => ['k' => 'v']]];
        yield 'empty key' => [['' => 1]];
        yield 'integer key' => [[0 => 1]];
    }

    #[Test]
    #[DataProvider('invalid')]
    public function itRejectsInvalidValues(array $values): void
    {
        $this->expectException(InvalidArgumentException::class);

        Attributes::create($values);
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function invalidWith(): iterable
    {
        yield 'empty key' => ['', 1];
        yield 'null value' => ['a', null];
        yield 'integer-like key' => ['42', 'x'];
    }

    #[Test]
    #[DataProvider('invalidWith')]
    public function withRejectsWhatCreateRejects(string $key, mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);

        Attributes::create()->with($key, $value);
    }

    #[Test]
    public function keysThatStayStringsInPhpAreAccepted(): void
    {
        $this->assertSame(['042' => 1, ' 42' => 1, '-0' => 1], Attributes::create(['042' => 1, ' 42' => 1, '-0' => 1])->toArray());
    }

    /** @return iterable<string, array{int|string, mixed, bool}> a key, a value, and whether the model accepts them */
    public static function entries(): iterable
    {
        yield 'a string' => ['a', 'x', true];
        yield 'an empty string' => ['a', '', true];
        yield 'an int' => ['a', 0, true];
        yield 'a float' => ['a', 0.5, true];
        // Representability is the converter's job.
        yield 'NAN' => ['a', \NAN, true];
        yield 'a bool' => ['a', false, true];
        yield 'an empty list' => ['a', [], true];
        yield 'a list of strings' => ['a', ['x', 'y'], true];
        yield 'a list of ints' => ['a', [80, 443], true];
        yield 'a list of floats' => ['a', [0.5, 1.5], true];
        yield 'a list of bools' => ['a', [true, false], true];
        yield 'a key with a leading zero' => ['042', 1, true];
        yield 'a key with a dot' => ['4.2', 1, true];
        yield 'null' => ['a', null, false];
        yield 'an object' => ['a', new \stdClass(), false];
        yield 'an object that casts to a string' => ['a', new \Exception('x'), false];
        yield 'a nested list' => ['a', [[1]], false];
        yield 'a list holding null' => ['a', ['x', null], false];
        yield 'a list holding null first' => ['a', [null, 'x'], false];
        yield 'a list of ints and strings' => ['a', [1, 'x'], false];
        yield 'a list of ints and floats' => ['a', [1, 1.5], false];
        yield 'a list whose last item differs' => ['a', ['x', 'y', true], false];
        yield 'an associative array' => ['a', ['k' => 'v'], false];
        yield 'an array that does not start at 0' => ['a', [1 => 'x'], false];
        yield 'an empty key' => ['', 1, false];
        yield 'an integer key' => [0, 1, false];
        yield 'a negative integer key' => [-1, 'x', false];
    }

    #[Test]
    #[DataProvider('entries')]
    public function supportsSaysWhatCreateAndWithAccept(int|string $key, mixed $value, bool $isSupported): void
    {
        $this->assertSame($isSupported, Attributes::supports($key, $value));
        $this->assertSame($isSupported, $this->isAccepted(static fn (): Attributes => Attributes::create([$key => $value])), 'create()');
        $this->assertSame($isSupported, $this->isAccepted(static fn (): Attributes => Attributes::create()->with((string) $key, $value)), 'with()');
    }

    /** @return iterable<string, array{string}> */
    public static function stringKeys(): iterable
    {
        foreach (['42', '0', '-5', '042', '-0', ' 42', '42 ', '+5', '4.2', '1e3', '9223372036854775807', '9223372036854775808', '-9223372036854775808', '-9223372036854775809', 'a'] as $key) {
            yield '"' . $key . '"' => [$key];
        }
    }

    #[Test]
    #[DataProvider('stringKeys')]
    public function aStringKeyIsSupportedWhenPhpKeepsItAStringAsAnArrayKey(string $key): void
    {
        // The engine's own rule: "42" is the integer 42 once it is an array key, "042" stays a string.
        $isString = \is_string(\array_key_first([$key => true]));

        $this->assertSame($isString, Attributes::supports($key, 'x'));
        $this->assertSame($isString, $this->isAccepted(static fn (): Attributes => Attributes::create()->with($key, 'x')));
    }

    /** @return iterable<string, array{array<mixed>, string}> */
    public static function messages(): iterable
    {
        $key = 'Attribute keys are non-empty, non-integer-like strings.';
        $scalar = 'Attribute "a" must be a scalar or a list of scalars.';
        yield 'an empty key' => [['' => 1], $key];
        yield 'an integer key' => [[7 => 1], $key];
        yield 'an integer-like key' => [['42' => 1], $key];
        yield 'an invalid key before an invalid value' => [['' => null], $key];
        yield 'null' => [['a' => null], $scalar];
        yield 'an object' => [['a' => new \stdClass()], $scalar];
        yield 'an associative array' => [['a' => ['k' => 'v']], $scalar];
        yield 'a nested list' => [['a' => [[1]]], $scalar];
        yield 'a list holding null before a second type' => [['a' => [1, null, 'x']], $scalar];
        yield 'a mixed list' => [['a' => [1, 'x']], 'Attribute "a" mixes int and string in one list.'];
        yield 'a second type before null' => [['a' => [1.5, true, null]], 'Attribute "a" mixes float and bool in one list.'];
        yield 'the first two types that differ' => [['a' => ['x', 'y', 1, true]], 'Attribute "a" mixes string and int in one list.'];
        yield 'the first invalid entry' => [['a' => 1, 'b' => [true, 1], 'c' => null], 'Attribute "b" mixes bool and int in one list.'];
    }

    /** @param array<mixed> $values */
    #[Test]
    #[DataProvider('messages')]
    public function aRefusedEntryIsNamedInTheMessage(array $values, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        Attributes::create($values);
    }

    /** @param \Closure(): Attributes $create */
    private function isAccepted(\Closure $create): bool
    {
        try {
            $create();
        } catch (InvalidArgumentException) {
            return false;
        }

        return true;
    }
}
