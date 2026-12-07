<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Trace;

use n5s\WpObservability\Trace\InstrumentationScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class InstrumentationScopeTest extends TestCase
{
    #[Test]
    public function equalPairsFromTwoObjectsGiveEqualKeys(): void
    {
        $this->assertSame((new InstrumentationScope('Redis', '6.3.0'))->getKey(), (new InstrumentationScope('Redis', '6.3.0'))->getKey());
    }

    #[Test]
    public function aNullAndAnEmptyVersionGiveOneKey(): void
    {
        $this->assertSame((new InstrumentationScope('acme'))->getKey(), (new InstrumentationScope('acme', ''))->getKey());
    }

    /** @return iterable<string, array{InstrumentationScope, InstrumentationScope}> two scopes that are not the same */
    public static function differentPairs(): iterable
    {
        yield 'one name with two versions' => [new InstrumentationScope('Redis', '6.3.0'), new InstrumentationScope('Redis', '6.4.0')];
        yield 'a version against none' => [new InstrumentationScope('Redis', '6.3.0'), new InstrumentationScope('Redis')];
        yield 'versions equal as numbers only' => [new InstrumentationScope('Redis', '6.3'), new InstrumentationScope('Redis', '6.30')];
        yield 'names that differ by case' => [new InstrumentationScope('Redis'), new InstrumentationScope('redis')];
        yield 'a NUL moved across the fields' => [new InstrumentationScope('a', "b\0c"), new InstrumentationScope("a\0b", 'c')];
        yield 'an @ moved across the fields' => [new InstrumentationScope('a@b', 'c'), new InstrumentationScope('a', 'b@c')];
        yield 'a quote moved across the fields' => [new InstrumentationScope('a";', 'b'), new InstrumentationScope('a', '";b')];
        yield 'the name as the version' => [new InstrumentationScope('', 'acme'), new InstrumentationScope('acme')];
        yield 'an empty name and a space' => [new InstrumentationScope(''), new InstrumentationScope(' ')];
        yield 'a version of 0 and none' => [new InstrumentationScope('x', '0'), new InstrumentationScope('x')];
        yield 'a version of 0 and an empty one' => [new InstrumentationScope('x', '0'), new InstrumentationScope('x', '')];
        yield 'a name of 0 and an empty one' => [new InstrumentationScope('0', '0'), new InstrumentationScope('', '0')];
    }

    #[Test]
    #[DataProvider('differentPairs')]
    public function differentPairsGiveDifferentKeys(InstrumentationScope $first, InstrumentationScope $second): void
    {
        $this->assertNotSame($first->getKey(), $second->getKey());
    }

    /** @return iterable<string, array{InstrumentationScope}> */
    public static function scopes(): iterable
    {
        yield 'a name PHP reads as an integer' => [new InstrumentationScope('0')];
        yield 'another one' => [new InstrumentationScope('123', '4')];
        yield 'an empty name' => [new InstrumentationScope('')];
        yield 'an empty name and version' => [new InstrumentationScope('', '')];
        yield 'a name and a version of 0' => [new InstrumentationScope('0', '0')];
    }

    /**
     * A key files a group apart from the empty key, which stands for the package's scope: never empty, never an integer
     * key of an array.
     */
    #[Test]
    #[DataProvider('scopes')]
    public function aKeyIsNeverEmptyNorAnIntegerKey(InstrumentationScope $scope): void
    {
        $groups = [$scope->getKey() => true];

        $this->assertNotSame('', $scope->getKey());
        $this->assertIsString(\array_key_first($groups));
    }

    #[Test]
    public function aScopeWithoutAVersionHasANullVersion(): void
    {
        $scope = new InstrumentationScope('acme');

        $this->assertSame(['acme', null], [$scope->name, $scope->version]);
    }
}
