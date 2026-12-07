<?php

declare(strict_types=1);

namespace n5s\WpObservability\Trace;

use n5s\WpObservability\Exception\InvalidArgumentException;

/**
 * Immutable attribute map. Values are OTLP attribute values: a scalar, or a list of
 * scalars of one type. Cardinality is the collectors' responsibility, not enforced here.
 *
 * @phpstan-type AttributeValue string|int|float|bool|list<string>|list<int>|list<float>|list<bool>
 * @implements \IteratorAggregate<string, AttributeValue>
 */
final readonly class Attributes implements \Countable, \IteratorAggregate
{
    /**
     * What a value, a list item, an attribute, an event or a frame costs before its strings, in the estimates of
     * getSize(), ExceptionData::getSize() and SpanEvent::getSize().
     */
    public const int VALUE_SIZE = 32;

    /** What get_debug_type() calls the items a list may hold. */
    private const array SCALARS = ['string', 'int', 'float', 'bool'];

    /** @param array<string, AttributeValue> $values */
    private function __construct(private array $values)
    {
    }

    /** @param array<mixed> $values */
    public static function create(array $values = []): self
    {
        return new self(self::check($values));
    }

    public function with(string $key, mixed $value): self
    {
        // The literal lets PHP cast an integer-like key ("42") to an int, so check() rejects it as create() does.
        return new self([...$this->values, ...self::check([$key => $value])]);
    }

    public function merge(Attributes $other): self
    {
        // Both maps are already checked and their keys are non-integer strings: the spread is safe and $other wins.
        return new self([...$this->values, ...$other->values]);
    }

    /** @return AttributeValue|null */
    public function get(string $key): string|int|float|bool|array|null
    {
        return $this->values[$key] ?? null;
    }

    public function has(string $key): bool
    {
        return \array_key_exists($key, $this->values);
    }

    /** @return array<string, AttributeValue> */
    public function toArray(): array
    {
        return $this->values;
    }

    public function count(): int
    {
        return \count($this->values);
    }

    /** @return \ArrayIterator<string, AttributeValue> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->values);
    }

    /**
     * The estimated bytes of these attributes: the bytes of each key and each string, a list's included, plus VALUE_SIZE
     * for each attribute, each value and each list item. Each occurrence of a string counts, even when PHP shares one
     * copy: an exporter writes each. A budget's unit, not a measure: the OTLP converter holds a few hundred bytes per
     * value while it writes a span, and JSON escaping writes a control character as six bytes.
     */
    public function getSize(): int
    {
        $size = 0;
        foreach ($this->values as $key => $value) {
            $size += self::VALUE_SIZE + \strlen($key);
            if (\is_array($value)) {
                $size += self::VALUE_SIZE;
                foreach ($value as $item) {
                    $size += self::VALUE_SIZE + (\is_string($item) ? \strlen($item) : 0);
                }

                continue;
            }
            $size += self::VALUE_SIZE + (\is_string($value) ? \strlen($value) : 0);
        }

        return $size;
    }

    /**
     * Whether the model accepts this key with this value: the one test create() and with() apply, so a filter built on
     * it cannot drift from them. A key is a non-empty string PHP keeps as a string once it is an array key: "42" is the
     * integer 42 there, and is refused in either form. A value is a string, an int, a float, a bool, or a list of one
     * of them. After Symfony's supports() predicates.
     *
     * @phpstan-assert-if-true non-empty-string $key
     * @phpstan-assert-if-true AttributeValue $value
     */
    public static function supports(int|string $key, mixed $value): bool
    {
        // The cast gives the key back only for the strings PHP makes integer keys of.
        if (!\is_string($key) || $key === '' || (string) (int) $key === $key) {
            return false;
        }
        if (\is_string($value) || \is_int($value) || \is_float($value) || \is_bool($value)) {
            return true;
        }
        if (!\is_array($value) || !\array_is_list($value)) {
            return false;
        }
        $type = null;
        foreach ($value as $item) {
            $itemType = \get_debug_type($item);
            $type ??= $itemType;
            if ($itemType !== $type || !\in_array($itemType, self::SCALARS, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<mixed> $values
     * @return array<string, AttributeValue>
     */
    private static function check(array $values): array
    {
        $checked = [];
        foreach ($values as $key => $value) {
            if (!self::supports($key, $value)) {
                throw new InvalidArgumentException(self::message($key, $value));
            }
            $checked[$key] = $value;
        }

        return $checked;
    }

    /** What supports() refused: the key, else the first item of a list that differs in type, else the value. */
    private static function message(int|string $key, mixed $value): string
    {
        // A string value is accepted under any key the model accepts: refused here, the key is.
        if (!self::supports($key, '')) {
            return 'Attribute keys are non-empty, non-integer-like strings.';
        }
        $type = null;
        foreach (\is_array($value) && \array_is_list($value) ? $value : [] as $item) {
            $itemType = \get_debug_type($item);
            if (!\in_array($itemType, self::SCALARS, true)) {
                break;
            }
            $type ??= $itemType;
            if ($itemType !== $type) {
                return \sprintf('Attribute "%s" mixes %s and %s in one list.', $key, $type, $itemType);
            }
        }

        return \sprintf('Attribute "%s" must be a scalar or a list of scalars.', $key);
    }
}
