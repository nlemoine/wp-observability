<?php

declare(strict_types=1);

namespace n5s\WpObservability\Export\Otlp;

use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\ExceptionData;

/**
 * Attributes as OTLP/JSON KeyValue lists, shared by both converters. A captured error renders exception.type,
 * exception.message (when there is one) and exception.stacktrace (when the data has frames) under the attributes it
 * comes with: an attribute given beside the data wins on a shared key. Invalid UTF-8 is left to json_encode()'s
 * substitution; non-finite doubles become the proto3 JSON strings. After the OTel PHP exporter's AttributesConverter.
 *
 * @phpstan-import-type AttributeValue from Attributes
 */
final class AttributesConverter
{
    /** @return list<array{key: string, value: array<string, mixed>}> */
    public static function convert(Attributes $attributes, ?ExceptionData $exception = null): array
    {
        $values = $exception instanceof ExceptionData ? \array_replace(self::exception($exception), $attributes->toArray()) : $attributes->toArray();
        $encoded = [];
        foreach ($values as $key => $value) {
            $encoded[] = ['key' => $key, 'value' => self::value($value)];
        }

        return $encoded;
    }

    /** @return array<string, string> */
    private static function exception(ExceptionData $exception): array
    {
        $attributes = ['exception.type' => $exception->type];
        if ($exception->message !== '') {
            $attributes['exception.message'] = $exception->message;
        }
        if ($exception->frames !== []) {
            $attributes['exception.stacktrace'] = StackTraceFormatter::format($exception);
        }

        return $attributes;
    }

    /**
     * @param AttributeValue $value
     * @return array<string, mixed>
     */
    private static function value(string|int|float|bool|array $value): array
    {
        return match (true) {
            \is_string($value) => ['stringValue' => $value],
            \is_int($value) => ['intValue' => (string) $value],
            \is_float($value) => ['doubleValue' => self::double($value)],
            \is_bool($value) => ['boolValue' => $value],
            default => ['arrayValue' => ['values' => \array_map(self::value(...), $value)]],
        };
    }

    /**
     * A number as a double field carries it, by the proto3 JSON mapping: an integer or a finite float as given, a
     * non-finite float as the strings "NaN", "Infinity", "-Infinity", which json_encode() would refuse as numbers. Also
     * the metrics converter's rule.
     */
    public static function double(int|float $value): int|float|string
    {
        return match (true) {
            \is_nan($value) => 'NaN',
            $value === \INF => 'Infinity',
            $value === -\INF => '-Infinity',
            default => $value,
        };
    }
}
