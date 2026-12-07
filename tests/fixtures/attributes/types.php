<?php

/**
 * Types AttributesFactoryTest gives the context rule that cannot be anonymous: enums, and a class made lazy on PHP 8.4
 * and later. Required by the test, never autoloaded.
 */

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Fixtures\Attributes;

/** json_encode() writes its value. */
enum Priority: string
{
    case High = 'H';
}

/** json_encode() has no value to write: 0 with partial output. */
enum Status
{
    case Pending;
}

/** A public property, so that json_encode() reads the object, made lazy by the test. */
class Order
{
    public int $total = 7;
}
