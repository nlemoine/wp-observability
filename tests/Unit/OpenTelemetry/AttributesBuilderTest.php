<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\OpenTelemetry;

use n5s\WpObservability\OpenTelemetry\AttributesBuilder;
use n5s\WpObservability\Tests\Support\SensitiveAttributes;
use n5s\WpObservability\Trace\AttributesFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AttributesBuilderTest extends TestCase
{
    private function builder(): AttributesBuilder
    {
        $builder = new AttributesBuilder();
        $builder['db.system'] = 'redis';
        $builder['server.port'] = 6379;

        return $builder;
    }

    #[Test]
    public function aValueIsSetAndReadUnderItsKey(): void
    {
        $builder = $this->builder();

        $this->assertSame(['db.system' => 'redis', 'server.port' => 6379], $builder->build());
        $this->assertTrue(isset($builder['db.system']));
        $this->assertFalse(isset($builder['missing']));
        $this->assertSame('redis', $builder['db.system']);
        $this->assertNull($builder['missing']);
    }

    #[Test]
    public function aNullValueRemovesItsKey(): void
    {
        $builder = $this->builder();
        $builder['server.port'] = null;
        $builder['missing'] = null;

        $this->assertSame(['db.system' => 'redis'], $builder->build());
    }

    #[Test]
    public function aKeyThatIsNoStringIsIgnored(): void
    {
        $builder = $this->builder();
        $builder[7] = 'seven';
        $builder[null] = 'none';
        unset($builder[7]);

        $this->assertSame(['db.system' => 'redis', 'server.port' => 6379], $builder->build());
        $this->assertFalse(isset($builder[7]));
        $this->assertNull($builder[7]);
    }

    #[Test]
    public function unsetRemovesAKey(): void
    {
        $builder = $this->builder();
        unset($builder['server.port']);

        $this->assertSame(['db.system' => 'redis'], $builder->build());
    }

    #[Test]
    public function theDeprecatedCodeKeysOfTheApisWithSpanHandlerNeverGetIn(): void
    {
        $builder = $this->builder();
        $builder['code.filepath'] = '/srv/www/wp-content/plugins/shop/src/Billing.php';
        $builder->merge(['code.lineno' => 73, 'code.function' => 'charge', 'code.namespace' => 'Shop\Billing', 'code.function.name' => 'mine']);

        $this->assertSame(['db.system' => 'redis', 'server.port' => 6379, 'code.function.name' => 'mine'], $builder->build());
    }

    #[Test]
    public function buildReturnsWhatWasStoredRedactingNothing(): void
    {
        // A span the limit refuses must cost no redaction: CustomCollector::createAttributes() does it once the span has
        // its place.
        $builder = new AttributesBuilder();
        $builder->merge(SensitiveAttributes::GIVEN);

        $this->assertSame(SensitiveAttributes::GIVEN, $builder->build());
    }

    #[Test]
    public function mergeSetsEachEntryOfAnIterable(): void
    {
        $builder = $this->builder();
        $builder->merge(new \ArrayIterator(['server.port' => null, 'db.namespace' => '0', 8 => 'eight']));

        $this->assertSame(['db.system' => 'redis', 'db.namespace' => '0'], $builder->build());
    }

    #[Test]
    public function mergeIgnoresWhatIsNoIterable(): void
    {
        $builder = $this->builder();
        $builder->merge('no iterable');

        $this->assertSame(['db.system' => 'redis', 'server.port' => 6379], $builder->build());
    }

    #[Test]
    public function anIterableThatThrowsMidwayGivesNothing(): void
    {
        $failing = static function (): \Generator {
            yield 'db.namespace' => '0';

            throw new \RuntimeException('iterator down');
        };
        $builder = $this->builder();
        $builder->merge($failing());

        $this->assertSame(['db.system' => 'redis', 'server.port' => 6379], $builder->build());
    }

    #[Test]
    public function anIterableThatThrowsMidwayLeavesTheKeysItOverwroteOrRemovedAsTheyWere(): void
    {
        $failing = static function (): \Generator {
            yield 'db.system' => 'mysql';
            yield 'server.port' => null;

            throw new \RuntimeException('iterator down');
        };
        $builder = $this->builder();
        $builder->merge($failing());

        $this->assertSame(['db.system' => 'redis', 'server.port' => 6379], $builder->build());
    }

    /**
     * Past 128 keys a new key is ignored, as the OTel SDK's builder ignores it past attributeCountLimit; a key held can
     * still be overwritten or removed, and a removal makes room again.
     */
    #[Test]
    public function aNewKeyPastTheCountLimitIsIgnored(): void
    {
        $builder = new AttributesBuilder();
        for ($index = 0; $index < 200; ++$index) {
            $builder['item.' . $index] = $index;
        }

        $this->assertSame(128, AttributesFactory::ATTRIBUTE_COUNT_LIMIT);
        $this->assertCount(128, $builder->build());
        $this->assertSame('item.127', \array_key_last($builder->build()));
        $builder['item.0'] = 'overwritten';
        $builder['item.1'] = null;
        $builder['after.removal'] = 1;
        $builder['past.the.limit'] = 1;

        $attributes = $builder->build();
        $this->assertCount(128, $attributes);
        $this->assertSame(['overwritten', false, 1, false], [$attributes['item.0'], isset($attributes['item.1']), $attributes['after.removal'], isset($attributes['past.the.limit'])]);
    }

    /** A value the model refuses later still takes its place: the cap counts what is set. */
    #[Test]
    public function aMergedIterableIsCappedAsItIsRead(): void
    {
        $rows = static function (): \Generator {
            for ($index = 0; $index < 1_000_000; ++$index) {
                yield 'item.' . $index => $index === 0 ? new \stdClass() : $index;
            }
        };
        $builder = new AttributesBuilder();
        $before = \memory_get_usage();

        $builder->merge($rows());

        $this->assertLessThan(256 * 1024, \memory_get_usage() - $before, 'never a list of every entry');
        $attributes = $builder->build();
        $this->assertCount(128, $attributes);
        $this->assertInstanceOf(\stdClass::class, $attributes['item.0']);
        $this->assertSame(127, $attributes['item.127']);
    }
}
