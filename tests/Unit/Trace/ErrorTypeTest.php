<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Trace;

use n5s\WpObservability\Trace\ErrorType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ErrorTypeTest extends TestCase
{
    /** @return iterable<string, array{mixed}> codes found in WordPress 7.1.4 and its bundled plugins, and the bounds */
    public static function keptCodes(): iterable
    {
        yield 'core, snake case' => ['http_request_failed'];
        yield 'core, with hyphens' => ['invalid-comment-id'];
        yield 'akismet, with hyphens' => ['akismet-not-configured'];
        yield 'mixed case' => ['WooCommerce_Rest_Cannot_View'];
        yield 'a namespaced code' => ['acme.sync_failed'];
        yield 'the conventions fallback itself' => ['_OTHER'];
        yield 'digits as a string' => ['404'];
        yield 'one character' => ['x'];
        yield 'the longest kept' => [\str_repeat('a', ErrorType::MAX_LENGTH)];
    }

    #[Test]
    #[DataProvider('keptCodes')]
    public function aCodeThatHasTheShapeOfAnIdentifierIsKept(string $code): void
    {
        $this->assertSame($code, ErrorType::fromCode($code));
    }

    /** @return iterable<string, array{int, string}> */
    public static function integerCodes(): iterable
    {
        yield 'a status' => [503, '503'];
        yield 'negative' => [-5, '-5'];
        yield 'zero' => [0, '0'];
        yield 'the largest' => [\PHP_INT_MAX, (string) \PHP_INT_MAX];
    }

    #[Test]
    #[DataProvider('integerCodes')]
    public function anIntegerCodeKeepsItsDigits(int $code, string $expected): void
    {
        $this->assertSame($expected, ErrorType::fromCode($code));
    }

    /** @return iterable<string, array{mixed}> */
    public static function otherCodes(): iterable
    {
        yield 'empty' => [''];
        yield 'a sentence with credentials and a token' => ['Sync failed for bob@example.com: https://user:s3cret@crm.example.com/api?token=planted-token'];
        yield 'a URL' => ['https://crm.example.com/api'];
        yield 'a path' => ['wp-content/plugins/acme/acme.php'];
        yield 'a space' => ['sync failed'];
        yield 'a colon' => ['acme:failed'];
        yield 'an at sign' => ['bob@example'];
        yield 'a control byte' => ["acme\x00failed"];
        yield 'a trailing line feed' => ["acme_failed\n"];
        yield 'a tab' => ["acme\tfailed"];
        yield 'non-ASCII' => ['échec'];
        yield 'one character too long' => [\str_repeat('a', ErrorType::MAX_LENGTH + 1)];
        yield 'a float' => [1.5];
        yield 'a bool' => [true];
        yield 'null' => [null];
        yield 'an array' => [['acme_failed']];
        yield 'a Stringable' => [new class () {
            public function __toString(): string
            {
                return 'acme_failed';
            }
        },];
    }

    #[Test]
    #[DataProvider('otherCodes')]
    public function anythingElseIsOther(mixed $code): void
    {
        $this->assertSame('_OTHER', ErrorType::fromCode($code));
    }
}
