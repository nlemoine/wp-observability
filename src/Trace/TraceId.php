<?php

declare(strict_types=1);

namespace n5s\WpObservability\Trace;

use n5s\WpObservability\Exception\InvalidArgumentException;

/**
 * 16-byte trace identifier, kept as 32 lowercase hex characters (the OTLP/JSON form).
 * API shaped like ramsey/uuid and symfony/uid: fromString(), toString(), equals().
 */
final readonly class TraceId
{
    private const int BYTES = 16;

    private function __construct(private string $hex)
    {
    }

    public static function fromString(string $value): self
    {
        $hex = \strtolower($value);
        if (\preg_match('/^[0-9a-f]{' . (self::BYTES * 2) . '}\z/', $hex) !== 1) {
            throw new InvalidArgumentException(\sprintf('A trace id is %d hex characters, got "%s".', self::BYTES * 2, \substr($value, 0, 64)));
        }
        if (\trim($hex, '0') === '') {
            throw new InvalidArgumentException('An all-zero trace id is invalid.');
        }

        return new self($hex);
    }

    public static function generate(): self
    {
        do {
            $hex = \bin2hex(\random_bytes(self::BYTES));
        } while (\trim($hex, '0') === '');

        return new self($hex);
    }

    public function toString(): string
    {
        return $this->hex;
    }

    public function equals(self $other): bool
    {
        return $this->hex === $other->hex;
    }
}
