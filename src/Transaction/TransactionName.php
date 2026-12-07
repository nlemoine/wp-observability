<?php

declare(strict_types=1);

namespace n5s\WpObservability\Transaction;

use n5s\WpObservability\Exception\InvalidArgumentException;

/**
 * Low-cardinality transaction name: "{METHOD} {type}[.{object}]". The type is a template-type term
 * (`single`, `page`), a context word (`rest`, `ajax`, `admin`, `admin-post`, `cron`, `login`, `xmlrpc`)
 * or a REST route template (`/wp/v2/posts/{id}`); the object is a value WordPress itself bounded (a
 * registered post type, taxonomy, feed type, hook suffix, screen id, XML-RPC method). $method is the
 * http.request.method attribute, so the semconv placeholder _OTHER renders as HTTP, the way semconv
 * names a span for an unknown method; without a method (CLI) the name has no verb.
 * format() because it returns a string, like DateTime::format() and Monolog's formatters.
 */
final class TransactionName
{
    public static function format(?string $method, string $type, ?string $object = null): string
    {
        if ($type === '') {
            throw new InvalidArgumentException('A transaction name needs a type.');
        }
        $name = match ($method) {
            null => $type,
            '_OTHER' => 'HTTP ' . $type,
            default => \strtoupper($method) . ' ' . $type,
        };

        return $object === null || $object === '' ? $name : $name . '.' . $object;
    }
}
