<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

use n5s\WpObservability\Tests\Fixtures\Attributes\Priority;
use n5s\WpObservability\Tests\Fixtures\Attributes\Status;

/**
 * The context of a site's log record and the attributes it exports through AttributesFactory::createFromContext(), the
 * rule the boot gives the PSR-3 logger: one data provider, read by the tests of each place (the PSR-3 logger, the
 * wp_observability/log action, the Monolog handler) so that the three export the same attributes. Each case is a
 * context and the attributes the record then holds, in order; the last case is every other one at once. The objects
 * are new for each call. After SensitiveAttributes.
 */
final class ContextAttributes
{
    public const string SECRET = 'hunter2';

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function contexts(): iterable
    {
        require_once __DIR__ . '/../fixtures/attributes/types.php';
        $cases = [
            'scalars' => [
                ['order.id' => 12, 'total' => 9.5, 'paid' => true, 'currency' => 'EUR', 'rounded' => 1.0],
                ['order.id' => 12, 'total' => 9.5, 'paid' => true, 'currency' => 'EUR', 'rounded' => 1.0],
            ],
            'a list of scalars' => [['ids' => [1, 2, 3]], ['ids' => [1, 2, 3]]],
            'a map' => [
                ['order' => ['id' => 12, 'total' => 1.0, 'items' => ['a', 'b'], 'note' => 'é/ü']],
                ['order' => '{"id":12,"total":1.0,"items":["a","b"],"note":"é/ü"}'],
            ],
            'a list holding a null' => [['tags' => ['a', null]], ['tags' => '["a",null]']],
            'an object' => [['customer' => self::customer()], ['customer' => '{"id":7,"email":"ann@example.com"}']],
            'a JsonSerializable' => [['line' => self::line()], ['line' => '{"sku":"A-1","quantity":2}']],
            'a JsonSerializable that throws' => [['broken' => self::thrower()], ['broken' => 'JsonSerializable@anonymous']],
            'enums' => [['priority' => Priority::High, 'status' => Status::Pending], ['priority' => '"H"', 'status' => '0']],
            'null' => [['coupon' => null], []],
            'dropped keys' => [
                ['db.query.text' => ['statement' => 'SELECT 1'], 'exception.stacktrace' => '#0 check(\'' . self::SECRET . '\')', 'db.query.parameter.0' => self::SECRET],
                [],
            ],
            'URL keys' => [
                ['url.full' => 'https://user:' . self::SECRET . '@api.example.com/v1/charge?token=' . self::SECRET, 'http.url' => ['host' => 'api.example.com']],
                ['url.full' => 'https://REDACTED:REDACTED@api.example.com/v1/charge?token=REDACTED', 'http.url' => 'REDACTED'],
            ],
            'a URL inside a map' => [
                ['request' => ['url.full' => 'https://api.example.com/v1/charge?token=' . self::SECRET]],
                ['request' => '{"url.full":"https://api.example.com/v1/charge?token=' . self::SECRET . '"}'],
            ],
        ];
        yield from $cases;
        $context = [];
        $exported = [];
        foreach ($cases as [$given, $kept]) {
            $context += $given;
            $exported += $kept;
        }

        yield 'together' => [$context, $exported];
    }

    /** Public properties leave, a private one never. */
    private static function customer(): object
    {
        return new class {
            public int $id = 7;

            public string $email = 'ann@example.com';

            private string $password = ContextAttributes::SECRET;

            public function getPassword(): string
            {
                return $this->password;
            }
        };
    }

    private static function line(): \JsonSerializable
    {
        return new class implements \JsonSerializable {
            /** @return array{sku: string, quantity: int} */
            public function jsonSerialize(): array
            {
                return ['sku' => 'A-1', 'quantity' => 2];
            }
        };
    }

    private static function thrower(): \JsonSerializable
    {
        return new class implements \JsonSerializable {
            public function jsonSerialize(): never
            {
                throw new \RuntimeException(ContextAttributes::SECRET);
            }
        };
    }
}
