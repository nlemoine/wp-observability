<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Trace;

use n5s\WpObservability\Trace\TraceState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** The OTel API's TraceState rules (vendor/open-telemetry/api/Trace/TraceState.php), member by member. */
final class TraceStateTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function kept(): iterable
    {
        yield 'one member' => ['rojo=00f067aa0ba902b7', 'rojo=00f067aa0ba902b7'];
        yield 'two members in order' => ['rojo=00f067aa0ba902b7,congo=t61rcWkgMzE', 'rojo=00f067aa0ba902b7,congo=t61rcWkgMzE'];
        yield 'spaces and tabs around members' => [" rojo=1 ,\tcongo=2\t", 'rojo=1,congo=2'];
        yield 'blank members skipped' => [',rojo=1,, ,congo=2,', 'rojo=1,congo=2'];
        yield 'the first of a duplicated key kept' => ['rojo=1,congo=2,rojo=3', 'rojo=1,congo=2'];
        yield 'the members after a duplicate kept' => ['rojo=1,rojo=2,congo=3', 'rojo=1,congo=3'];
        yield 'a multi-tenant key' => ['tenant1@vendor=v', 'tenant1@vendor=v'];
        yield 'a tenant starting with a digit' => ['1tenant@vendor=v', '1tenant@vendor=v'];
        yield 'every key character' => ['a_0-*/z=v', 'a_0-*/z=v'];
        yield 'a key of 256 characters' => [\str_repeat('a', 256) . '=v', \str_repeat('a', 256) . '=v'];
        yield 'a tenant of 241 and a system of 14 characters' => [\str_repeat('t', 241) . '@' . \str_repeat('s', 14) . '=v', \str_repeat('t', 241) . '@' . \str_repeat('s', 14) . '=v'];
        yield 'a value of 256 characters' => ['k=' . \str_repeat('v', 256), 'k=' . \str_repeat('v', 256)];
        yield 'inner spaces and every printable character but comma and equals' => ['k=a b!"#$%&\'()*+-./09:;<>?@AZ[\]^_`az{|}~', 'k=a b!"#$%&\'()*+-./09:;<>?@AZ[\]^_`az{|}~'];
        yield 'spaces and a tab trimmed from a member\'s end' => ["k=v \t,x=1", 'k=v,x=1'];
    }

    #[Test]
    #[DataProvider('kept')]
    public function itKeepsAValidValue(string $value, string $expected): void
    {
        $this->assertSame($expected, TraceState::fromString($value)?->toString());
    }

    /** @return iterable<string, array{string}> */
    public static function dropped(): iterable
    {
        yield 'empty' => [''];
        yield 'blank members only' => [' , ,'];
        yield 'a member without equals' => ['rojo=1,congo'];
        yield 'an empty key' => ['=v'];
        yield 'an empty value' => ['k='];
        yield 'a value of spaces only' => ['k=   '];
        yield 'an uppercase key' => ['Rojo=1'];
        yield 'a key starting with a digit' => ['1rojo=1'];
        yield 'a key with a space before equals' => ['rojo =1'];
        yield 'a key of 257 characters' => [\str_repeat('a', 257) . '=v'];
        yield 'a tenant of 242 characters' => [\str_repeat('t', 242) . '@s=v'];
        yield 'a system of 15 characters' => ['t@' . \str_repeat('s', 15) . '=v'];
        yield 'a system starting with a digit' => ['t@1s=v'];
        yield 'two at signs' => ['a@b@c=v'];
        yield 'a value of 257 characters' => ['k=' . \str_repeat('v', 257)];
        yield 'an equals sign in the value' => ['k=a=b'];
        yield 'a line break inside the value' => ["k=a\nb"];
        yield 'a line break ending the value' => ["k=v\n"];
        yield 'a carriage return and line feed ending the value' => ["k=v\r\nInjected: header"];
        yield 'a line break ending the key' => ["k\n=v"];
        yield 'a null byte' => ["k=v\0"];
        yield 'a tab inside the value' => ["k=a\tb"];
        yield 'a non-ASCII byte' => ['k=caf' . "\xC3\xA9"];
        yield 'a delete character' => ["k=v\x7F"];
        yield 'one malformed member drops the valid ones' => ['rojo=1,BAD=2,congo=3'];
        yield 'a malformed duplicate drops the value' => ['rojo=1,rojo=a=b'];
    }

    #[Test]
    #[DataProvider('dropped')]
    public function itDropsTheWholeValueForAMalformedMember(string $value): void
    {
        $this->assertNull(TraceState::fromString($value));
    }

    #[Test]
    public function itKeepsThirtyTwoMembersAndDropsAValueWithMore(): void
    {
        $members = \array_map(static fn (int $i): string => 'k' . $i . '=v', \range(1, 32));

        $this->assertSame(\implode(',', $members), TraceState::fromString(\implode(',', $members))?->toString());
        $this->assertNull(TraceState::fromString(\implode(',', $members) . ',k33=v'));
        $this->assertSame(\implode(',', $members), TraceState::fromString(\implode(',', $members) . ',k1=again')?->toString(), 'a duplicate is not a 33rd member');
        $this->assertSame(32, TraceState::MAX_LIST_MEMBERS);
    }

    /**
     * W3C Trace Context §3.3.1.5 as the OTel API's toString($limit) applies it: whole members removed, those over 128
     * characters first, then from the end, until the joined value holds 512 characters.
     *
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function cut(): iterable
    {
        $fits = [self::member('k1', 128), self::member('k2', 127), self::member('k3', 127), self::member('k4', 127)];
        yield '512 characters kept whole, a member of 128 included' => [$fits, $fits];

        $over = [self::member('k1', 128), self::member('k2', 128), self::member('k3', 127), self::member('k4', 127)];
        yield '513 characters lose the last member' => [$over, \array_slice($over, 0, 3)];
        yield 'a removal leaving exactly 512 characters stops there' => [[...$fits, self::member('k5', 100)], $fits];
        yield 'removals leaving 513 characters go on' => [[...$over, self::member('k5', 50), self::member('k6', 50)], \array_slice($over, 0, 3)];

        $first = [self::member('k1', 200), self::member('k2', 100), self::member('k3', 100), self::member('k4', 100), self::member('k5', 100)];
        yield 'a member over 128 removed first, wherever it is' => [$first, \array_slice($first, 1)];

        $two = [self::member('k1', 129), self::member('k2', 100), self::member('k3', 129), self::member('k4', 100), self::member('k5', 100)];
        yield 'members over 128 removed from the end, until the value fits' => [$two, [$two[0], $two[1], $two[3], $two[4]]];

        $both = [self::member('k1', 200), ...\array_map(static fn (int $i): string => self::member('m' . $i, 100), \range(1, 6)), self::member('k8', 200)];
        yield 'members over 128 first, then from the end' => [$both, \array_slice($both, 1, 5)];

        $huge = \str_repeat('a', 256) . '=' . \str_repeat('v', 256);
        yield 'a member of 513 characters among short ones' => [['k1=v', $huge, 'k2=v'], ['k1=v', 'k2=v']];

        $duplicated = [self::member('k1', 100), self::member('k2', 100), self::member('k3', 100), self::member('k4', 100), self::member('k5', 100)];
        yield 'a duplicate dropped before the length is counted' => [[...$duplicated, self::member('k1', 200)], $duplicated];
    }

    /**
     * @param list<string> $members
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('cut')]
    public function itCutsTheValueToFiveHundredTwelveCharacters(array $members, array $expected): void
    {
        $kept = TraceState::fromString(\implode(',', $members))?->toString();

        $this->assertSame(\implode(',', $expected), $kept);
        $this->assertLessThanOrEqual(TraceState::MAX_COMBINED_LENGTH, \strlen($kept));
        $this->assertSame(512, TraceState::MAX_COMBINED_LENGTH);
    }

    #[Test]
    public function aSingleMemberOverFiveHundredTwelveCharactersIsNoState(): void
    {
        $this->assertNull(TraceState::fromString(\str_repeat('a', 256) . '=' . \str_repeat('v', 256)));
        $this->assertNull(TraceState::fromString(' , ' . \str_repeat('a', 256) . '=' . \str_repeat('v', 256) . ' ,'));
    }

    /** The members are validated before the cut: a value the rules drop is not cut into one they keep. */
    #[Test]
    public function theValueIsValidatedBeforeItIsCut(): void
    {
        $members = \array_map(static fn (int $i): string => self::member('k' . $i, 20), \range(1, 33));
        $this->assertNull(TraceState::fromString(\implode(',', $members)), 'a 33rd member drops the value before any cut');

        $this->assertNull(TraceState::fromString(self::member('k1', 250) . ',' . self::member('k2', 250) . ',' . self::member('k3', 250) . ',BAD=1'), 'a malformed member drops the value before any cut');
    }

    #[Test]
    public function noControlCharacterComesOut(): void
    {
        for ($byte = 0; $byte < 256; ++$byte) {
            $character = \chr($byte);
            foreach (['k=a' . $character . 'b', 'k=' . $character, 'k=v' . $character, 'k' . $character . '=v'] as $value) {
                $kept = TraceState::fromString($value)?->toString();
                if ($kept === null) {
                    continue;
                }
                $this->assertMatchesRegularExpression('/^[ -~]+\z/', $kept, \sprintf('byte 0x%02X', $byte));
            }
        }
    }

    /** A member of exactly $length characters, key, equals sign and value. */
    private static function member(string $key, int $length): string
    {
        return $key . '=' . \str_repeat('v', $length - \strlen($key) - 1);
    }
}
