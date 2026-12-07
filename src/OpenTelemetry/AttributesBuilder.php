<?php

declare(strict_types=1);

namespace n5s\WpObservability\OpenTelemetry;

use n5s\WpObservability\Trace\AttributesFactory;

/**
 * The attributes a caller gives a bridge span, a span builder or an event, as the API's rules want them: a null value
 * removes its key and a key that is not a string is ignored. Up to AttributesFactory::ATTRIBUTE_COUNT_LIMIT keys, as the
 * OTel SDK's AttributesBuilder caps them at attributeCountLimit: past it a new key is ignored, a key already held can
 * still be overwritten or removed. The cap counts what is set, so a value the model refuses later still takes a place
 * here. Values are kept as given: what the model refuses, and what
 * third-party code may not export, is dropped or redacted when the span has its place, by
 * AttributesFactory::create(), so a span the limit refuses costs nothing more. The four code.* keys the API's
 * WithSpanHandler writes, names the conventions deprecated, never get in: the package writes code.file.path,
 * code.line.number and code.function.name itself, the path relative to the install where a component owns the file,
 * where code.filepath carries the absolute path. Written in place, so a caller setting many attributes costs one write
 * each. Extends nothing of the API, unlike the bridge's span. After the OTel SDK's AttributesBuilder (ArrayAccess,
 * build()).
 *
 * @internal the bridge is reached through open-telemetry/api, never by name
 * @implements \ArrayAccess<mixed, mixed>
 */
final class AttributesBuilder implements \ArrayAccess
{
    /** Written by WithSpanHandler::pre() (open-telemetry/api 1.1), named before the code.* conventions settled. */
    private const array DROPPED_KEYS = ['code.filepath' => true, 'code.lineno' => true, 'code.function' => true, 'code.namespace' => true];

    /** @var array<string, mixed> */
    private array $attributes = [];

    /**
     * Each entry of a caller's iterable, as offsetSet() takes it, in order. One that throws midway, a caller's mistake
     * rather than the package's, gives nothing and is not reported: the attributes held before it are put back, so what
     * the iterable wrote is held, at most up to the cap, never a list of all its entries. Anything else than an iterable
     * gives nothing. After Attributes::merge().
     */
    public function merge(mixed $values): void
    {
        if (!\is_iterable($values)) {
            return;
        }
        $attributes = $this->attributes;
        try {
            foreach ($values as $key => $value) {
                $this->offsetSet($key, $value);
            }
        } catch (\Throwable) {
            $this->attributes = $attributes;
        }
    }

    /** @return array<string, mixed> */
    public function build(): array
    {
        return $this->attributes;
    }

    public function offsetExists(mixed $offset): bool
    {
        return \is_string($offset) && isset($this->attributes[$offset]);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return \is_string($offset) ? $this->attributes[$offset] ?? null : null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        if (!\is_string($offset) || isset(self::DROPPED_KEYS[$offset])) {
            return;
        }
        if ($value === null) {
            unset($this->attributes[$offset]);

            return;
        }
        if (\count($this->attributes) >= AttributesFactory::ATTRIBUTE_COUNT_LIMIT && !\array_key_exists($offset, $this->attributes)) {
            return;
        }
        $this->attributes[$offset] = $value;
    }

    public function offsetUnset(mixed $offset): void
    {
        if (\is_string($offset)) {
            unset($this->attributes[$offset]);
        }
    }
}
