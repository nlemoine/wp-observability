<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Trace;

use n5s\WpObservability\Http\UrlRedactor;
use n5s\WpObservability\Tests\Fixtures\Attributes\Order;
use n5s\WpObservability\Tests\Fixtures\Attributes\Priority;
use n5s\WpObservability\Tests\Fixtures\Attributes\Status;
use n5s\WpObservability\Tests\Support\SensitiveAttributes;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\AttributesFactory;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The rule of what third-party code may export, whoever gives the attributes; and the context rule of a site's log
 * record, createFromContext(), which writes what the model refuses as JSON text.
 */
final class AttributesFactoryTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../fixtures/attributes/types.php';
    }

    private function factory(bool $messages = true): AttributesFactory
    {
        return new AttributesFactory(new ExceptionMessageSanitizer($messages));
    }

    /**
     * Both rules, for the bounds they share: create(), and createFromContext(), which keeps a value the model supports
     * as create() does, through its own loop.
     *
     * @return array<string, \Closure(array<mixed>): Attributes>
     */
    private function rules(bool $messages = true): array
    {
        $factory = $this->factory($messages);

        return ['create()' => $factory->create(...), 'createFromContext()' => $factory->createFromContext(...)];
    }

    #[Test]
    public function aCallersArrayBecomesAttributesWithoutTheEntriesTheModelRefuses(): void
    {
        $attributes = $this->factory()->create([
            'order.id' => 7,
            '' => 'an empty key',
            0 => 'an integer key',
            '42' => 'a key PHP makes an integer',
            'order.total' => 12.5,
            'order.coupon' => null,
            'order.customer' => new \stdClass(),
            'order.items' => ['a', 'b'],
            'order.matrix' => [[1]],
            'order.mixed' => [1, 'x'],
            'order.map' => ['k' => 'v'],
            'order.paid' => true,
            'order.note' => '',
        ]);

        $this->assertSame(['order.id' => 7, 'order.total' => 12.5, 'order.items' => ['a', 'b'], 'order.paid' => true, 'order.note' => ''], $attributes->toArray());
        $this->assertSame([], $this->factory()->create([])->toArray());
    }

    /** @return iterable<string, array{string, mixed, mixed}> a key, the value given, the value exported or null when dropped */
    public static function sensitiveAttributes(): iterable
    {
        foreach (SensitiveAttributes::GIVEN as $key => $value) {
            yield $key => [$key, $value, SensitiveAttributes::EXPORTED[$key] ?? null];
        }
        yield 'another statement parameter' => ['db.query.parameter.user_email', 'bob@example.com', null];
        yield 'a URL that does not parse' => ['url.full', 'http:///?token=hunter2', 'REDACTED'];
        yield 'a URL without a query string' => ['http.url', 'https://api.example.com/v1/charge', 'https://api.example.com/v1/charge'];
        yield 'a parameter-like key that is no parameter' => ['db.query.parameters', 'kept', 'kept'];
    }

    #[Test]
    #[DataProvider('sensitiveAttributes')]
    public function whatThirdPartyCodeMayNotExportIsDroppedOrRedacted(string $key, mixed $value, mixed $exported): void
    {
        foreach ($this->rules() as $rule => $create) {
            $this->assertSame($exported === null ? [] : [$key => $exported], $create([$key => $value])->toArray(), $rule);
        }
    }

    #[Test]
    public function aDroppedKeyTakesNoPlaceAndARedactedOneStaysWhereItWasGiven(): void
    {
        $values = ['first' => 1, ...SensitiveAttributes::GIVEN];
        for ($index = 1; $index <= AttributesFactory::ATTRIBUTE_COUNT_LIMIT; ++$index) {
            $values['key.' . $index] = $index;
        }

        foreach ($this->rules() as $rule => $create) {
            $attributes = $create($values)->toArray();

            $this->assertCount(AttributesFactory::ATTRIBUTE_COUNT_LIMIT, $attributes, $rule);
            $this->assertSame(['first' => 1, ...SensitiveAttributes::EXPORTED], \array_slice($attributes, 0, 1 + \count(SensitiveAttributes::EXPORTED)), $rule);
            $this->assertStringNotContainsString(SensitiveAttributes::SECRET, \serialize($attributes), $rule);
        }
    }

    /** @return iterable<string, array{int, int}> the supported entries given, and those kept */
    public static function attributeCounts(): iterable
    {
        yield 'under the limit' => [127, 127];
        yield 'at the limit' => [128, 128];
        yield 'one more' => [129, 128];
        yield 'many more' => [300, 128];
    }

    #[Test]
    #[DataProvider('attributeCounts')]
    public function theFirstHundredAndTwentyEightSupportedEntriesAreKept(int $given, int $kept): void
    {
        $values = [];
        for ($index = 0; $index < $given; ++$index) {
            // An entry the model refuses before each one: it takes no place among those kept.
            $values['refused.' . $index] = null;
            $values['key.' . $index] = $index;
        }

        $this->assertSame(128, AttributesFactory::ATTRIBUTE_COUNT_LIMIT);
        foreach ($this->rules() as $rule => $create) {
            $attributes = $create($values)->toArray();

            $this->assertCount($kept, $attributes, $rule);
            $this->assertSame(['key.0', 'key.' . ($kept - 1)], [\array_key_first($attributes), \array_key_last($attributes)], $rule);
        }
    }

    #[Test]
    public function anExceptionMessageGoesThroughTheMessageRule(): void
    {
        foreach ($this->rules() as $rule => $create) {
            $this->assertSame(['exception.message' => SensitiveAttributes::MESSAGE], $create(['exception.message' => SensitiveAttributes::GIVEN['exception.message']])->toArray(), $rule);
            $this->assertSame(['exception.message' => 'Call to undefined function shop_pay()'], $create(['exception.message' => "Call to <b>undefined</b> function shop_pay()\nStack trace:\n#0 shop.php(3): shop_login('hunter2')"])->toArray(), $rule);
            $this->assertSame(['exception.message' => \str_repeat('a', 2000)], $create(['exception.message' => \str_repeat('a', 2001)])->toArray(), $rule . ', cut');
        }
    }

    /** @return iterable<string, array{mixed}> */
    public static function messagesLeavingNothing(): iterable
    {
        yield 'an empty message' => [''];
        yield 'a trace alone' => ["Stack trace:\n#0 shop.php(3): shop_login('hunter2')"];
        yield 'markup alone' => ['<br/>'];
        yield 'not a string' => [42];
        yield 'a list' => [['Login failed']];
        yield 'a boolean' => [true];
    }

    #[Test]
    #[DataProvider('messagesLeavingNothing')]
    public function anExceptionMessageTheRuleLeavesNothingOfIsDropped(mixed $message): void
    {
        foreach ($this->rules() as $rule => $create) {
            $this->assertSame(['retry' => 1], $create(['exception.message' => $message, 'retry' => 1])->toArray(), $rule);
        }
    }

    #[Test]
    public function withMessagesOffAnExceptionMessageIsDroppedAndTakesNoPlace(): void
    {
        $values = ['first' => 1, ...SensitiveAttributes::GIVEN];
        for ($index = 1; $index <= AttributesFactory::ATTRIBUTE_COUNT_LIMIT; ++$index) {
            $values['key.' . $index] = $index;
        }

        foreach ($this->rules(false) as $rule => $create) {
            $attributes = $create($values)->toArray();

            $this->assertArrayNotHasKey('exception.message', $attributes, $rule);
            $this->assertCount(AttributesFactory::ATTRIBUTE_COUNT_LIMIT, $attributes, $rule);
            $this->assertSame(['first' => 1, ...\array_diff_key(SensitiveAttributes::EXPORTED, ['exception.message' => true])], \array_slice($attributes, 0, \count(SensitiveAttributes::EXPORTED)), $rule);
            $this->assertStringNotContainsString('Login failed', \serialize($attributes), $rule);
        }
    }

    #[Test]
    public function theLimitsAreTheOtelNamesWithThePackagesTextLengthAndTheAttributeCount(): void
    {
        $this->assertSame(2000, AttributesFactory::ATTRIBUTE_VALUE_LENGTH_LIMIT);
        $this->assertSame(ExceptionMessageSanitizer::MAX_TEXT_LENGTH, AttributesFactory::ATTRIBUTE_VALUE_LENGTH_LIMIT);
        $this->assertSame(128, AttributesFactory::ATTRIBUTE_LIST_LENGTH_LIMIT);
    }

    /** @return iterable<string, array{int, int}> the bytes of a string value given, and those kept */
    public static function stringLengths(): iterable
    {
        yield 'empty' => [0, 0];
        yield 'one byte under the limit' => [1999, 1999];
        yield 'at the limit' => [2000, 2000];
        yield 'one byte over' => [2001, 2000];
        yield 'a mebibyte' => [1 << 20, 2000];
    }

    #[Test]
    #[DataProvider('stringLengths')]
    public function aStringValueIsCutAtTheLimit(int $given, int $kept): void
    {
        foreach ($this->rules() as $rule => $create) {
            $attributes = $create(['payload' => \str_repeat('p', $given), 'name' => \str_repeat('n', $given)]);

            $this->assertSame(['payload' => \str_repeat('p', $kept), 'name' => \str_repeat('n', $kept)], $attributes->toArray(), $rule);
        }
    }

    /** @return iterable<string, array{string, int}> a character and the number of its bytes past the limit */
    public static function sequencesAtTheLimit(): iterable
    {
        yield 'two bytes, the second past it' => ['é', 1];
        yield 'three bytes, the third past it' => ['€', 1];
        yield 'three bytes, two past it' => ['€', 2];
        yield 'four bytes, the fourth past it' => ['🙂', 1];
        yield 'four bytes, three past it' => ['🙂', 2];
        yield 'four bytes, all but the first past it' => ['🙂', 3];
    }

    /** A cut falling on any byte of a sequence but its first moves back to that first byte, in a value and in a list. */
    #[Test]
    #[DataProvider('sequencesAtTheLimit')]
    public function aCutInsideAUtf8SequenceMovesBackToItsFirstByte(string $character, int $past): void
    {
        $offset = AttributesFactory::ATTRIBUTE_VALUE_LENGTH_LIMIT - \strlen($character) + $past;
        $value = \str_repeat('a', $offset) . $character . 'b';

        foreach ($this->rules() as $rule => $create) {
            $this->assertSame(['value' => \str_repeat('a', $offset), 'list' => [\str_repeat('a', $offset)]], $create(['value' => $value, 'list' => [$value]])->toArray(), $rule);
        }
    }

    #[Test]
    public function aCharacterEndingAtTheLimitIsKeptWhole(): void
    {
        $value = \str_repeat('a', AttributesFactory::ATTRIBUTE_VALUE_LENGTH_LIMIT - 4) . '🙂' . 'b';

        $this->assertSame(\substr($value, 0, -1), $this->factory()->create(['value' => $value])->get('value'));
    }

    #[Test]
    public function invalidUtf8IsCutOnBytes(): void
    {
        $value = $this->factory()->create(['value' => \str_repeat("\x80", 3000)])->get('value');

        $this->assertIsString($value);
        $this->assertSame(AttributesFactory::ATTRIBUTE_VALUE_LENGTH_LIMIT - 3, \strlen($value), 'three continuation bytes walked back at most');
    }

    /** @return iterable<string, array{int, int}> the items of a list given, and those kept */
    public static function listLengths(): iterable
    {
        yield 'empty' => [0, 0];
        yield 'one under the limit' => [127, 127];
        yield 'at the limit' => [128, 128];
        yield 'one more' => [129, 128];
        yield 'five thousand' => [5000, 128];
    }

    #[Test]
    #[DataProvider('listLengths')]
    public function aListIsCutToItsFirstItems(int $given, int $kept): void
    {
        $ids = $given === 0 ? [] : \range(1, $given);
        $names = \array_map(\strval(...), $ids);

        foreach ($this->rules() as $rule => $create) {
            $this->assertSame(['ids' => \array_slice($ids, 0, $kept), 'names' => \array_slice($names, 0, $kept)], $create(['ids' => $ids, 'names' => $names])->toArray(), $rule);
        }
    }

    #[Test]
    public function theStringsOfAListAreCutAsAValueIs(): void
    {
        $long = \str_repeat('a', 5000);

        foreach ($this->rules() as $rule => $create) {
            $attributes = $create(['names' => [$long, 'short', \str_repeat('b', 2001), \str_repeat('c', 2000)]]);

            $this->assertSame([\str_repeat('a', 2000), 'short', \str_repeat('b', 2000), \str_repeat('c', 2000)], $attributes->get('names'), $rule);
        }
    }

    /** The values the model supports that are not strings are kept as given; only their lists are cut to their first items. */
    #[Test]
    public function integersFloatsAndBooleansAreUntouched(): void
    {
        $values = ['n' => \PHP_INT_MAX, 'ratio' => 1.5e300, 'on' => false, 'ids' => \range(1, 128), 'ratios' => \array_fill(0, 128, 0.5), 'flags' => \array_fill(0, 128, true)];

        $this->assertSame($values, $this->factory()->create($values)->toArray());
        $this->assertSame(\array_fill(0, 128, true), $this->factory()->create(['flags' => \array_fill(0, 129, true)])->get('flags'));
    }

    /** Moved from the PSR-3 logger's limits: each value cut alone, lists to their first items. */
    #[Test]
    public function theAttributesAreCutValueByValue(): void
    {
        $long = \str_repeat('x', 2001);

        foreach ($this->rules() as $rule => $create) {
            $attributes = $create(['short' => 'abc', 'long' => $long, 'names' => [$long, ...\array_fill(0, 200, 'y')], 'ids' => \range(1, 200), 'n' => 123456]);

            $this->assertSame(['short' => 'abc', 'long' => \str_repeat('x', 2000), 'names' => [\str_repeat('x', 2000), ...\array_fill(0, 127, 'y')], 'ids' => \range(1, 128), 'n' => 123456], $attributes->toArray(), $rule);
        }
    }

    #[Test]
    public function aUrlIsRedactedThenCut(): void
    {
        $url = 'https://user:hunter2@api.example.com/' . \str_repeat('p', 3000) . '?token=hunter2';

        foreach ($this->rules() as $rule => $create) {
            // https://REDACTED:REDACTED@api.example.com/ is 42 bytes.
            $this->assertSame('https://REDACTED:REDACTED@api.example.com/' . \str_repeat('p', 1958), $create(['url.full' => $url])->get('url.full'), $rule);
        }
    }

    /** @return iterable<string, array{string, mixed}> a URL key and a value that is no URL text */
    public static function urlKeysWithoutAText(): iterable
    {
        yield 'a list of URLs' => ['url.full', ['https://u:hunter2@api.test/?token=hunter2']];
        yield 'a number' => ['http.url', 42];
        yield 'a boolean' => ['url.original', true];
    }

    /** Under a URL key, a value the model supports that is no string is left out, not redacted. */
    #[Test]
    #[DataProvider('urlKeysWithoutAText')]
    public function aUrlKeyWithoutATextIsDropped(string $key, mixed $value): void
    {
        foreach ($this->rules() as $rule => $create) {
            $this->assertSame(['kept' => 1], $create([$key => $value, 'kept' => 1])->toArray(), $rule);
        }
    }

    #[Test]
    public function anExceptionMessageIsSanitizedThenWithinTheLimit(): void
    {
        $message = '<b>Refused</b> ' . \str_repeat('é', 1500);

        $value = $this->factory()->create(['exception.message' => $message])->get('exception.message');

        $this->assertIsString($value);
        $this->assertStringStartsWith('Refused é', $value);
        $this->assertLessThanOrEqual(AttributesFactory::ATTRIBUTE_VALUE_LENGTH_LIMIT, \strlen($value));
        $this->assertMatchesRegularExpression('//u', $value);
    }

    /** A key is never cut: the budget of what keeps it counts its bytes. */
    #[Test]
    public function aKeyIsNeverCut(): void
    {
        $key = \str_repeat('k', 5000);

        foreach ($this->rules() as $rule => $create) {
            $this->assertSame([$key => 'v'], $create([$key => 'v'])->toArray(), $rule);
        }
    }

    /**
     * What needs no cut is kept as given, at the limits too: neither the caller's strings nor its lists are copied. A
     * list of exactly 128 items is not sliced, and its strings of exactly 2,000 bytes leave it untouched.
     */
    #[Test]
    public function aValueThatNeedsNoCutCostsNoCopy(): void
    {
        $values = [];
        for ($index = 0; $index < 64; ++$index) {
            $values['key.' . $index] = \str_repeat(\chr(65 + $index % 26), 1999) . $index % 10;
            $values['list.' . $index] = \array_fill(0, 128, \str_repeat('l', 1999) . $index % 10);
        }
        $before = \memory_get_usage();

        $attributes = $this->factory()->create($values);

        // 128 kB of strings in the values, 64 lists of 2 kB of slots: a copy of either would show.
        $this->assertLessThan(32 * 1024, \memory_get_usage() - $before);
        $this->assertSame($values, $attributes->toArray());
    }

    /** One long string under every key is cut once per call: its cuts share one copy, not one per key. */
    #[Test]
    public function aStringGivenUnderManyKeysIsCutOnce(): void
    {
        $long = \str_repeat('k', 1 << 20);
        $values = [];
        for ($index = 0; $index < 128; ++$index) {
            $values['key.' . $index] = $long;
        }
        $before = \memory_get_usage();

        $attributes = $this->factory()->create($values);

        // One cut of 2,000 bytes: a cut per key would be 256 kB.
        $this->assertLessThan(64 * 1024, \memory_get_usage() - $before);
        $this->assertSame(\array_fill_keys(\array_keys($values), \str_repeat('k', 2000)), $attributes->toArray());
    }

    /**
     * One long string under many keys and in every item of the lists is cut once per call: its cuts share one copy, as
     * the caller's array shared one string. 128 lists of 128 cuts would otherwise be 32 MiB.
     */
    #[Test]
    public function aStringGivenManyTimesIsCutOnce(): void
    {
        $long = \str_repeat('l', 1 << 20);
        $values = ['value' => $long];
        for ($index = 0; $index < 127; ++$index) {
            $values['list.' . $index] = \array_fill(0, 128, $long);
        }
        $before = \memory_get_usage();

        $attributes = $this->factory()->create($values);

        // One cut of 2,000 bytes, and 127 lists of 128 slots: a cut per item would be 32 MiB.
        $this->assertLessThan(1 << 20, \memory_get_usage() - $before);
        $this->assertSame(\str_repeat('l', 2000), $attributes->get('value'));
        $this->assertSame(\array_fill(0, 128, \str_repeat('l', 2000)), $attributes->get('list.126'));
    }

    #[Test]
    public function aStackTraceTheCallerRenderedIsDroppedInBothModes(): void
    {
        $trace = ['exception.stacktrace' => SensitiveAttributes::GIVEN['exception.stacktrace']];

        $this->assertSame([], $this->factory()->create($trace)->toArray());
        $this->assertSame([], $this->factory(false)->create($trace)->toArray());
    }

    /**
     * A JsonSerializable that counts the calls of its jsonSerialize(), which json_encode() makes once per encoding: the
     * proof that a value was encoded, and how many times.
     */
    private static function counted(mixed $serialized = 'counted'): \JsonSerializable
    {
        return new class ($serialized) implements \JsonSerializable {
            public int $calls = 0;

            public function __construct(private readonly mixed $serialized)
            {
            }

            public function jsonSerialize(): mixed
            {
                ++$this->calls;

                return $this->serialized;
            }
        };
    }

    /** The calls a counted value received. */
    private function calls(\JsonSerializable $counted): int
    {
        $calls = (array) $counted;

        return \is_int($calls['calls'] ?? null) ? $calls['calls'] : -1;
    }

    /** @return iterable<string, array{mixed, string}> a context value the model refuses, and its JSON text */
    public static function contextValues(): iterable
    {
        // Data providers run before setUpBeforeClass().
        require_once __DIR__ . '/../../fixtures/attributes/types.php';
        yield 'a map, its nulls kept' => [['a' => 1, 'b' => null, 'c' => ['x' => 1.0]], '{"a":1,"b":null,"c":{"x":1.0}}'];
        yield 'a mixed list' => [[1, 'x', true], '[1,"x",true]'];
        yield 'a list holding a null' => [[1, null], '[1,null]'];
        yield 'a nested list' => [[[1], [2]], '[[1],[2]]'];
        yield 'an object, its public properties only' => [new class {
            public int $id = 7;

            /** @var list<string> */
            public array $tags = ['a', 'b'];

            public ?object $child = null;

            protected string $secret = 'protected';

            private string $hidden = 'private';

            public function hidden(): string
            {
                return $this->hidden . $this->secret;
            }
        }, '{"id":7,"tags":["a","b"],"child":null}',];
        yield 'a plain object' => [(object) ['order' => 7, 'note' => 'é/ü'], '{"order":7,"note":"é/ü"}'];
        yield 'an object without public properties' => [new class {
            private string $secret = 'hunter2';

            public function secret(): string
            {
                return $this->secret;
            }
        }, '{}',];
        yield 'a Stringable: __toString() is not called' => [new class implements \Stringable {
            public function __toString(): string
            {
                return 'hunter2';
            }
        }, '{}',];
        yield 'a JsonSerializable returning a date' => [self::counted(new \DateTimeImmutable('2026-11-17 10:00:00.123456+01:00')), '{"date":"2026-11-17 10:00:00.123456","timezone_type":1,"timezone":"+01:00"}'];
        yield 'a DateTimeImmutable' => [new \DateTimeImmutable('2026-11-17 10:00:00.123456+01:00'), '{"date":"2026-11-17 10:00:00.123456","timezone_type":1,"timezone":"+01:00"}'];
        yield 'a DateTime' => [new \DateTime('2026-11-17 10:00:00', new \DateTimeZone('Europe/Paris')), '{"date":"2026-11-17 10:00:00.000000","timezone_type":3,"timezone":"Europe/Paris"}'];
        yield 'a DateTimeZone' => [new \DateTimeZone('Europe/Paris'), '{"timezone_type":3,"timezone":"Europe/Paris"}'];
        yield 'a backed enum' => [Priority::High, '"H"'];
        yield 'a unit enum' => [Status::Pending, '0'];
        yield 'a closure' => [static fn (): string => 'hunter2', '{}'];
        yield 'a generator, never iterated' => [(static function (): \Generator {
            yield 'hunter2';
        })(), '{}',];
        yield 'a throwable without public properties' => [new \RuntimeException('hunter2', 42), '{}'];
        yield 'a throwable with public properties' => [new class ('hunter2') extends \RuntimeException {
            public string $orderId = 'o-7';
        }, '{"orderId":"o-7"}',];
        yield 'an ArrayObject, its storage' => [new \ArrayObject(['a' => 1]), '{"a":1}'];
        yield 'an SplObjectStorage' => [(static function (): \SplObjectStorage {
            $storage = new \SplObjectStorage();
            $storage[new \stdClass()] = 'hunter2';

            return $storage;
        })(), '{}',];
        yield 'a WeakMap' => [(static function (): \WeakMap {
            $map = new \WeakMap();
            $map[new \stdClass()] = 'hunter2';

            return $map;
        })(), '{}',];
        yield 'a SimpleXMLElement' => [new \SimpleXMLElement('<order><id>7</id><note lang="fr">payée</note></order>'), '{"id":"7","note":"payée"}'];
        yield 'a jsonSerialize() returning its object: its public properties, no second call' => [new class implements \JsonSerializable {
            public string $note = 'kept';

            public function jsonSerialize(): mixed
            {
                return $this;
            }
        }, '{"note":"kept"}',];
    }

    /** What json_encode() writes, under Monolog's flags, for each value the model refuses. */
    #[Test]
    #[DataProvider('contextValues')]
    public function aValueTheModelRefusesIsItsJsonText(mixed $value, string $json): void
    {
        $this->assertSame(['order.id' => 7, 'value' => $json, 'retry' => true], $this->factory()->createFromContext(['order.id' => 7, 'value' => $value, 'retry' => true])->toArray());
    }

    #[Test]
    public function aResourceOpenOrClosedIsNull(): void
    {
        $open = \stream_context_create();
        $closed = \fopen('php://memory', 'r'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a memory stream, not a WordPress file.
        $this->assertIsResource($closed);
        \fclose($closed); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the memory stream above.

        $this->assertSame(['open' => 'null', 'closed' => 'null', 'in.map' => '{"handle":null,"after":1}'], $this->factory()->createFromContext(['open' => $open, 'closed' => $closed, 'in.map' => ['handle' => $open, 'after' => 1]])->toArray());
    }

    #[Test]
    public function anArrayAndAnObjectThatContainThemselvesWriteNullForTheReference(): void
    {
        $array = ['x' => 1];
        $array['self'] = &$array;
        $object = new \stdClass();
        $object->self = $object;
        $object->z = 1;

        $this->assertSame(['array' => '{"x":1,"self":null}', 'object' => '{"self":null,"z":1}'], $this->factory()->createFromContext(['array' => $array, 'object' => $object])->toArray());
    }

    /**
     * Past the encoder's depth of 512, partial output still writes the value: the depth is an error it reports, not a
     * stop. Six hundred levels are written whole, within the cut.
     */
    #[Test]
    public function aValueDeeperThanTheEncodersDepthIsWrittenWhole(): void
    {
        $deep = 'leaf';
        for ($level = 0; $level < 600; ++$level) {
            $deep = [$deep];
        }

        $attributes = $this->factory()->createFromContext(['deep' => $deep, 'after' => ['k' => 'v']])->toArray();

        $this->assertSame(['deep' => \str_repeat('[', 600) . '"leaf"' . \str_repeat(']', 600), 'after' => '{"k":"v"}'], $attributes);
    }

    /**
     * A hundred thousand levels: the encoder stops on its own, tens of thousands of levels down, and returns what it
     * wrote; the entry is its first 2,000 bytes and the request goes on.
     */
    #[Test]
    public function aValueTooDeepForTheEncoderIsCut(): void
    {
        $deep = 'leaf';
        for ($level = 0; $level < 100_000; ++$level) {
            $deep = [$deep];
        }

        $attributes = $this->factory()->createFromContext(['deep' => $deep, 'after' => ['k' => 'v']])->toArray();

        $this->assertSame(['deep' => \str_repeat('[', 2000), 'after' => '{"k":"v"}'], $attributes);
    }

    /** A real WP_Error under the Mantle bootstrap, the stub of its public properties without WordPress. */
    #[Test]
    public function aWpErrorIsItsCodesMessagesAndData(): void
    {
        require_once __DIR__ . '/../../Support/stubs/wordpress.php';
        $error = new \WP_Error('http_request_failed', 'cURL error 28: https://u:p@api.test/?key=abc timed out', ['status' => 500]);

        $this->assertSame('{"errors":{"http_request_failed":["cURL error 28: https://u:p@api.test/?key=abc timed out"]},"error_data":{"http_request_failed":{"status":500}}}', $this->factory()->createFromContext(['error' => $error])->get('error'));
    }

    #[Test]
    public function theFlagsAreMonologsZeroFractionsUnicodeSlashesAndInvalidUtf8Substituted(): void
    {
        $attributes = $this->factory()->createFromContext([
            'float' => ['f' => 1.0, 'g' => 0.5],
            'text' => ['note' => 'payée', 'path' => 'https://shop.test/a/b'],
            'invalid' => ["\x80key" => "va\xFFlue"],
        ])->toArray();

        $this->assertSame([
            'float' => '{"f":1.0,"g":0.5}',
            'text' => '{"note":"payée","path":"https://shop.test/a/b"}',
            'invalid' => "{\"\u{FFFD}key\":\"va\u{FFFD}lue\"}",
        ], $attributes);
    }

    /** A context key that is not UTF-8 is a key like another: kept as given, the converter substitutes it at the export. */
    #[Test]
    public function aKeyThatIsNotUtf8IsKeptAsGiven(): void
    {
        $this->assertSame(["order.\xFF" => '{"id":7}'], $this->factory()->createFromContext(["order.\xFF" => ['id' => 7]])->toArray());
    }

    /** What the encoder cannot write leaves its own place written, and the rest of the value as it is. */
    #[Test]
    public function partialOutputKeepsTheRestOfAMap(): void
    {
        $self = ['before' => 1];
        $self['self'] = &$self;

        $value = $this->factory()->createFromContext(['map' => ['a' => 1, 'enum' => Status::Pending, 'resource' => \stream_context_create(), 'nan' => \NAN, 'inf' => \INF, 'self' => $self, 'z' => 2]])->get('map');

        $this->assertSame('{"a":1,"enum":0,"resource":null,"nan":0,"inf":0,"self":{"before":1,"self":null},"z":2}', $value);
    }

    /** @return iterable<string, array{\Closure(): mixed, string}> a value whose own code throws inside the encoding, and what the entry becomes */
    public static function throwingValues(): iterable
    {
        yield 'an exception' => [static fn (): \JsonSerializable => new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                throw new \RuntimeException('hunter2');
            }
        }, 'JsonSerializable@anonymous',];
        yield 'an error' => [static fn (): \JsonSerializable => new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return \intdiv(1, 0);
            }
        }, 'JsonSerializable@anonymous',];
        yield 'a thrower inside an array' => [static fn (): array => ['ok' => 1, 'bad' => new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                throw new \LogicException('hunter2');
            }
        },], 'array',];
        yield 'an anonymous class with a parent' => [static fn (): \JsonSerializable => new class extends \ArrayObject implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                throw new \TypeError('hunter2');
            }
        }, 'ArrayObject@anonymous',];
    }

    /**
     * Code of the site that throws inside the encoding costs its entry its content: the type name of what was given, no
     * path, no message. The other entries are kept, nothing is thrown, and the next value encodes.
     *
     * @param \Closure(): mixed $value
     */
    #[Test]
    #[DataProvider('throwingValues')]
    public function aValueWhoseCodeThrowsInsideTheEncodingIsItsTypeName(\Closure $value, string $type): void
    {
        $attributes = $this->factory()->createFromContext(['before' => ['a' => 1], 'value' => $value(), 'after' => ['b' => 2]])->toArray();

        $this->assertSame(['before' => '{"a":1}', 'value' => $type, 'after' => '{"b":2}'], $attributes);
        $this->assertSame('{"c":3}', $this->factory()->createFromContext(['next' => ['c' => 3]])->get('next'));
    }

    #[Test]
    #[RequiresPhp('>= 8.4.0')]
    public function aPropertyHookThatThrowsInsideTheEncodingIsItsTypeName(): void
    {
        // The syntax of PHP 8.4, which PHP 8.3 cannot parse in this file.
        $hooked = eval('return new class { public string $total { get { throw new \RuntimeException("hunter2"); } } };'); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- a property hook, a parse error below PHP 8.4.

        $this->assertSame(['value' => 'class@anonymous', 'after' => '{"b":2}'], $this->factory()->createFromContext(['value' => $hooked, 'after' => ['b' => 2]])->toArray());
    }

    #[Test]
    #[RequiresPhp('>= 8.4.0')]
    public function aLazyObjectWhoseInitializerThrowsInsideTheEncodingIsItsTypeName(): void
    {
        $class = new \ReflectionClass(Order::class);
        $ghost = $class->newLazyGhost(static function (): never {
            throw new \RuntimeException('hunter2');
        });
        $proxy = $class->newLazyProxy(static function (): never {
            throw new \RuntimeException('hunter2');
        });

        $attributes = $this->factory()->createFromContext(['ghost' => $ghost, 'proxy' => ['p' => $proxy], 'after' => ['b' => 2]])->toArray();

        $this->assertSame(['ghost' => Order::class, 'proxy' => 'array', 'after' => '{"b":2}'], $attributes);
    }

    /** json_encode() runs none of these: the object writes its public properties. */
    #[Test]
    public function anObjectWhoseMagicMethodsThrowIsItsPublicProperties(): void
    {
        $object = new class implements \Stringable, \IteratorAggregate, \Countable, \ArrayAccess {
            public int $id = 7;

            public function __toString(): string
            {
                throw new \RuntimeException('__toString');
            }

            public function __get(string $name): mixed
            {
                throw new \RuntimeException('__get');
            }

            public function getIterator(): \Iterator
            {
                throw new \RuntimeException('getIterator');
            }

            public function count(): int
            {
                throw new \RuntimeException('count');
            }

            public function offsetExists(mixed $offset): bool
            {
                throw new \RuntimeException('offsetExists');
            }

            public function offsetGet(mixed $offset): mixed
            {
                throw new \RuntimeException('offsetGet');
            }

            public function offsetSet(mixed $offset, mixed $value): void
            {
                throw new \RuntimeException('offsetSet');
            }

            public function offsetUnset(mixed $offset): void
            {
                throw new \RuntimeException('offsetUnset');
            }

            /** @return array<string, mixed> */
            public function __debugInfo(): array
            {
                throw new \RuntimeException('__debugInfo');
            }

            /** @return array<string, mixed> */
            public function __serialize(): array
            {
                throw new \RuntimeException('__serialize');
            }
        };

        $this->assertSame('{"id":7}', $this->factory()->createFromContext(['object' => $object])->get('object'));
    }

    /** @return iterable<string, array{int|string}> the keys under which a value is never encoded */
    public static function keysNeverEncoded(): iterable
    {
        $dropped = ['exception.stacktrace', 'db.query.text', 'db.statement', 'db.redis.args', 'db.connection_string', 'url.query', 'http.target', 'http.request.header.authorization', 'http.request.header.proxy-authorization', 'http.request.header.cookie', 'http.response.header.set-cookie', 'db.query.parameter.0', 'db.operation.parameter.key'];
        foreach ($dropped as $key) {
            yield $key => [$key];
        }
        yield 'an empty key' => [''];
        yield 'an integer key' => [0];
        yield 'a key PHP makes an integer' => ['42'];
        yield 'a negative one' => ['-1'];
    }

    /** A dropped or refused key is decided before the value is looked at: nothing of the site runs for it. */
    #[Test]
    #[DataProvider('keysNeverEncoded')]
    public function aValueUnderADroppedOrRefusedKeyIsNeverEncoded(int|string $key): void
    {
        $counted = self::counted();

        $this->assertSame(['kept' => 1], $this->factory()->createFromContext([$key => $counted, 'kept' => 1])->toArray());
        $this->assertSame(0, $this->calls($counted));
    }

    #[Test]
    public function nothingIsEncodedPastTheHundredAndTwentyEighthEntry(): void
    {
        $context = [];
        for ($index = 0; $index < 127; ++$index) {
            $context['key.' . $index] = ['n' => $index];
        }
        $last = self::counted();
        $past = self::counted();
        $context['last'] = $last;
        $context['past'] = $past;

        $attributes = $this->factory()->createFromContext($context)->toArray();

        $this->assertCount(128, $attributes);
        $this->assertSame('"counted"', $attributes['last']);
        $this->assertSame([1, 0], [$this->calls($last), $this->calls($past)]);
    }

    #[Test]
    public function aValueIsEncodedOnceAndAnEntryItRefusesTakesNoPlace(): void
    {
        $counted = self::counted();
        $context = ['value' => $counted, 'null' => null, '' => self::counted()];
        for ($index = 0; $index < 200; ++$index) {
            $context['key.' . $index] = $index;
        }

        $attributes = $this->factory()->createFromContext($context)->toArray();

        $this->assertSame(1, $this->calls($counted));
        $this->assertCount(128, $attributes);
        $this->assertSame(['value', 'key.0'], \array_slice(\array_keys($attributes), 0, 2));
        $this->assertSame('key.126', \array_key_last($attributes));
    }

    /** What the model supports is kept as create() keeps it: null skipped, a list of scalars a list, scalars as given. */
    #[Test]
    public function whatTheModelSupportsIsKeptAsCreateKeepsIt(): void
    {
        $context = ['null' => null, 'ids' => [1, 2, 3], 'names' => ['a', 'b'], 'empty' => [], 'n' => \PHP_INT_MAX, 'ratio' => 1.0, 'on' => false, 'text' => 'é/ü', 'long' => \str_repeat('l', 2001)];

        $attributes = $this->factory()->createFromContext($context)->toArray();

        $this->assertSame($this->factory()->create($context)->toArray(), $attributes);
        $this->assertSame(['ids' => [1, 2, 3], 'names' => ['a', 'b'], 'empty' => [], 'n' => \PHP_INT_MAX, 'ratio' => 1.0, 'on' => false, 'text' => 'é/ü', 'long' => \str_repeat('l', 2000)], $attributes);
    }

    /** The scalars and lists that need no cut are not copied, as with create(). */
    #[Test]
    public function aSupportedValueThatNeedsNoCutCostsNoCopy(): void
    {
        $values = [];
        for ($index = 0; $index < 64; ++$index) {
            $values['key.' . $index] = \str_repeat(\chr(65 + $index % 26), 1999) . $index % 10;
            $values['list.' . $index] = \array_fill(0, 128, \str_repeat('l', 1999) . $index % 10);
        }
        $before = \memory_get_usage();

        $attributes = $this->factory()->createFromContext($values);

        $this->assertLessThan(32 * 1024, \memory_get_usage() - $before);
        $this->assertSame($values, $attributes->toArray());
    }

    /** @return iterable<string, array{string}> */
    public static function urlKeys(): iterable
    {
        yield 'url.full' => ['url.full'];
        yield 'url.original' => ['url.original'];
        yield 'http.url' => ['http.url'];
    }

    /** A JSON text is no URL: under a URL key the redactor leaves nothing of it. */
    #[Test]
    #[DataProvider('urlKeys')]
    public function aNestedValueUnderAUrlKeyIsRedacted(string $key): void
    {
        $counted = self::counted(['href' => 'https://u:hunter2@api.test/?token=hunter2']);

        $this->assertSame([$key => 'REDACTED'], $this->factory()->createFromContext([$key => $counted])->toArray());
        $this->assertSame(1, $this->calls($counted));
    }

    #[Test]
    public function aNestedValueUnderTheExceptionMessageGoesThroughTheMessageRule(): void
    {
        $value = ['reason' => '<b>Refused</b> for https://u:hunter2@api.test/v1?token=hunter2'];
        $json = (string) \json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);

        $message = $this->factory()->createFromContext(['exception.message' => $value])->get('exception.message');

        $this->assertSame((new ExceptionMessageSanitizer())->sanitize($json), $message);
        $this->assertIsString($message);
        $this->assertStringStartsWith('{"reason":"Refused for https://api.test/v1', $message);
        $this->assertStringNotContainsString('hunter2', $message);
        $this->assertSame([], $this->factory(false)->createFromContext(['exception.message' => $value])->toArray(), 'messages off');
    }

    /** @return iterable<string, array{string, int}> a character and the number of its bytes past the limit */
    public static function encodedSequencesAtTheLimit(): iterable
    {
        yield 'two bytes, the second past it' => ['é', 1];
        yield 'four bytes, three past it' => ['🙂', 2];
    }

    /** A JSON text is cut like any text, at 2,000 bytes on a UTF-8 boundary, after its key rules. */
    #[Test]
    #[DataProvider('encodedSequencesAtTheLimit')]
    public function aLongEncodingIsCutOnAUtf8Boundary(string $character, int $past): void
    {
        // {"t":"…: six bytes before the text.
        $offset = AttributesFactory::ATTRIBUTE_VALUE_LENGTH_LIMIT - 6 - \strlen($character) + $past;
        $value = ['t' => \str_repeat('a', $offset) . $character . \str_repeat('b', 5000)];

        $this->assertSame('{"t":"' . \str_repeat('a', $offset), $this->factory()->createFromContext(['value' => $value])->get('value'));
    }

    #[Test]
    public function aHugeJsonSerializeResultIsCut(): void
    {
        $huge = self::counted(['text' => \str_repeat('h', 1 << 20)]);

        $this->assertSame('{"text":"' . \str_repeat('h', 1991), $this->factory()->createFromContext(['huge' => $huge])->get('huge'));
    }

    /** The same long value under many keys is cut once per call: its cuts share one copy, not one per key. */
    #[Test]
    public function aLongValueGivenUnderManyKeysIsCutOnce(): void
    {
        $value = ['text' => \str_repeat('k', 1 << 20)];
        $context = [];
        for ($index = 0; $index < 128; ++$index) {
            $context['key.' . $index] = $value;
        }
        $before = \memory_get_usage();

        $attributes = $this->factory()->createFromContext($context);

        // One cut of 2,000 bytes: a cut per key would be 256 kB.
        $this->assertLessThan(64 * 1024, \memory_get_usage() - $before);
        $this->assertSame(\array_fill_keys(\array_keys($context), '{"text":"' . \str_repeat('k', 1991)), $attributes->toArray());
    }

    /**
     * Nothing is redacted inside a nested value (Nicolas, 2026-11-17): the rules by key read the keys of the context
     * itself, and an entry under one of them inside a value leaves as written.
     */
    #[Test]
    public function theKeyRulesDoNotReachInsideANestedValue(): void
    {
        $request = ['url.full' => 'https://u:p@h.test/?token=x', 'http.request.header.authorization' => 'Bearer abc', 'db.query.text' => 'SELECT 1'];

        $this->assertSame(['request' => '{"url.full":"https://u:p@h.test/?token=x","http.request.header.authorization":"Bearer abc","db.query.text":"SELECT 1"}'], $this->factory()->createFromContext(['request' => $request])->toArray());
    }

    /** The attributes of a span, an event, the bridge and recordException() still drop what the model refuses. */
    #[Test]
    public function createStillDropsEveryNestedValueAndEveryObject(): void
    {
        $counted = self::counted();
        $context = ['map' => ['a' => 1], 'mixed' => [1, 'x'], 'object' => new \stdClass(), 'counted' => $counted, 'kept' => 1];

        $this->assertSame(['kept' => 1], $this->factory()->create($context)->toArray());
        $this->assertSame(0, $this->calls($counted));
    }

    #[Test]
    public function aHeaderBecomesItsConventionKeyWithAListOfOneValue(): void
    {
        $attributes = $this->factory()->createFromHeaders(['x-forwarded-for' => '203.0.113.7, 10.0.0.1', 'Accept' => 'text/html', 'user-agent' => 'curl/8.0']);

        $this->assertSame([
            'http.request.header.x-forwarded-for' => ['203.0.113.7, 10.0.0.1'],
            'http.request.header.accept' => ['text/html'],
            'http.request.header.user-agent' => ['curl/8.0'],
        ], $attributes->toArray());
    }

    /** The design's decision 9, written out: Sentry PHP's 19 terms, cookie and nonce. */
    private const array SENSITIVE_TERMS = [
        'auth', 'token', 'secret', 'password', 'passwd', 'pwd', 'key', 'jwt', 'bearer', 'sso', 'saml', 'csrf', 'xsrf',
        'credentials', 'session', 'sid', 'identity', 'remember', 'signature', 'cookie', 'nonce',
    ];

    #[Test]
    public function theSensitiveTermsAreTheDesignsList(): void
    {
        $this->assertSame(self::SENSITIVE_TERMS, AttributesFactory::SENSITIVE_HEADERS);
    }

    /** @return iterable<string, array{string}> */
    public static function sensitiveTerms(): iterable
    {
        // Each term alone in its name: no other term is a substring of it ("auth" is no part of "x-secret-value").
        foreach (self::SENSITIVE_TERMS as $term) {
            yield $term => ['x-' . $term . '-value'];
        }
    }

    #[Test]
    #[DataProvider('sensitiveTerms')]
    public function eachSensitiveTermRedactsAHeaderOnItsOwn(string $name): void
    {
        $attributes = $this->factory()->createFromHeaders([$name => 'planted-secret-4f7a']);

        $this->assertSame(['http.request.header.' . $name => ['REDACTED']], $attributes->toArray());
    }

    /** @return iterable<string, array{string}> */
    public static function sensitiveHeaders(): iterable
    {
        foreach (['Authorization', 'Proxy-Authorization', 'Cookie', 'X-Api-Key', 'X-WP-Nonce', 'PHP-Auth-Pw', 'X-CSRF-Token', 'X-Session-Id'] as $name) {
            yield $name => [$name];
        }
    }

    #[Test]
    #[DataProvider('sensitiveHeaders')]
    public function aSensitiveHeaderSaysItWasThereAndNothingElse(string $name): void
    {
        $attributes = $this->factory()->createFromHeaders([$name => 'Bearer planted-secret-4f7a', 'accept' => 'text/html']);

        $this->assertSame([
            'http.request.header.' . \strtolower($name) => ['REDACTED'],
            'http.request.header.accept' => ['text/html'],
        ], $attributes->toArray());
        $this->assertStringNotContainsString('planted-secret-4f7a', \serialize($attributes));
    }

    /** @return iterable<string, array{string, string}> */
    public static function referers(): iterable
    {
        yield 'a plain URL' => ['https://shop.test/product/shoe/', 'https://shop.test/product/shoe/'];
        yield 'credentials' => ['https://alice:planted-secret@shop.test/a', 'https://REDACTED:REDACTED@shop.test/a'];
        yield 'a query' => ['https://shop.test/?token=planted-secret&q=shoe', 'https://shop.test/?token=REDACTED&q=REDACTED'];
        yield 'unparsable' => ['http://:planted-secret@/', 'REDACTED'];
        yield 'relative' => ['/cart?coupon=planted-secret', 'REDACTED'];
        yield 'a fragment' => ['https://shop.test/cb#access_token=planted-secret', 'https://shop.test/cb'];
        yield 'a query and a fragment' => ['https://shop.test/?a=1#id_token=planted-secret', 'https://shop.test/?a=REDACTED'];
        yield 'a # alone' => ['https://shop.test/a#', 'https://shop.test/a'];
        yield 'only a fragment' => ['#planted-secret', 'REDACTED'];
        yield 'a fragment holding credentials' => ['https://shop.test/#https://u:planted-secret@x.test/', 'https://shop.test/'];
        yield 'at the bound' => [self::referer(ExceptionMessageSanitizer::MAX_INPUT_LENGTH), 'https://shop.test/?q=REDACTED'];
        yield 'one byte over the bound' => [self::referer(ExceptionMessageSanitizer::MAX_INPUT_LENGTH + 1), 'REDACTED'];
        // Redacted, then cut: cut first, "https://u:" and 1,990 bytes would parse as a host with no port and be REDACTED.
        yield 'credentials past the cut' => ['https://u:' . \str_repeat('p', 3000) . '@shop.test/', 'https://REDACTED:REDACTED@shop.test/'];
    }

    /** A Referer of exactly $length bytes whose query value holds the planted secret. */
    private static function referer(int $length): string
    {
        $start = 'https://shop.test/?q=planted-secret';

        return $start . \str_repeat('a', $length - \strlen($start));
    }

    #[Test]
    #[DataProvider('referers')]
    public function theRefererIsRedactedAsAUrl(string $referer, string $expected): void
    {
        $attributes = $this->factory()->createFromHeaders(['Referer' => $referer]);

        $this->assertSame(['http.request.header.referer' => [$expected]], $attributes->toArray());
        $this->assertStringNotContainsString('planted-secret', \serialize($attributes));
    }

    #[Test]
    public function aRefererOfAMegabyteIsNeverParsed(): void
    {
        $referer = 'https://shop.test/?' . \str_repeat('a=1&', 262_144);
        $redactor = new UrlRedactor();
        // The control: parsing it holds megabytes of pairs.
        \memory_reset_peak_usage();
        $base = \memory_get_usage();
        $redactor->redact($referer);
        $this->assertGreaterThan(10_000_000, \memory_get_peak_usage() - $base, 'the measure sees a parse');

        \memory_reset_peak_usage();
        $base = \memory_get_usage();
        $attributes = $this->factory()->createFromHeaders(['referer' => $referer]);

        $this->assertLessThan(100_000, \memory_get_peak_usage() - $base);
        $this->assertSame(['http.request.header.referer' => ['REDACTED']], $attributes->toArray());
    }

    #[Test]
    public function anotherHeaderCarryingAUrlKeepsItsQuery(): void
    {
        $this->assertSame(['http.request.header.x-original-url' => ['/a?token=t']], $this->factory()->createFromHeaders(['x-original-url' => '/a?token=t'])->toArray());
    }

    #[Test]
    public function aLongValueIsCutOnACharacterBoundary(): void
    {
        // 1,999 bytes, then a three-byte character across the limit.
        $value = \str_repeat('a', 1999) . "\u{20AC}" . \str_repeat('b', 5000);

        $attributes = $this->factory()->createFromHeaders(['x-long' => $value, 'referer' => 'https://shop.test/' . \str_repeat('c', 5000)]);

        $this->assertSame([\str_repeat('a', 1999)], $attributes->get('http.request.header.x-long'));
        $referer = $attributes->get('http.request.header.referer');
        $this->assertIsArray($referer);
        $this->assertIsString($referer[0]);
        $this->assertSame(AttributesFactory::ATTRIBUTE_VALUE_LENGTH_LIMIT, \strlen($referer[0]));
    }

    #[Test]
    public function invalidUtf8IsLeftToTheConverters(): void
    {
        $this->assertSame(['http.request.header.x-bytes' => ["a\xFFb"]], $this->factory()->createFromHeaders(['x-bytes' => "a\xFFb"])->toArray());
    }

    #[Test]
    public function anEmptyOrNonStringValueOrAnEmptyNameWritesNothing(): void
    {
        $attributes = $this->factory()->createFromHeaders(['x-empty' => '', 'x-list' => ['a'], 'x-int' => 1, 'x-null' => null, '' => 'a', 'accept' => 'x']);

        $this->assertSame(['http.request.header.accept' => ['x']], $attributes->toArray());
    }

    #[Test]
    public function anAllDigitNameIsAName(): void
    {
        $this->assertSame(['http.request.header.123' => ['x']], $this->factory()->createFromHeaders(['123' => 'x'])->toArray());
    }

    #[Test]
    public function theFirstHundredAndTwentyEightHeadersWrittenAreKept(): void
    {
        $headers = ['x-empty' => ''];
        for ($i = 0; $i < 200; ++$i) {
            $headers['x-h' . $i] = 'v' . $i;
        }

        $attributes = $this->factory()->createFromHeaders($headers)->toArray();

        $this->assertCount(AttributesFactory::ATTRIBUTE_COUNT_LIMIT, $attributes);
        $this->assertSame(['v127'], $attributes['http.request.header.x-h127']);
        $this->assertArrayNotHasKey('http.request.header.x-h128', $attributes);
    }

    #[Test]
    public function noHeaderGivesNoAttribute(): void
    {
        $this->assertSame([], $this->factory()->createFromHeaders([])->toArray());
    }
}
