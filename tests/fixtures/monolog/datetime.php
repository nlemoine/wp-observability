<?php

/**
 * A date HandlerTest gives the Monolog handler that cannot be anonymous there: its two methods drop the tentative
 * return types of \DateTimeInterface, which the coding standard and Rector would put back. Required by the test, never
 * autoloaded.
 */

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Fixtures\Monolog;

/** Returns what it is given, whatever its type, from getTimestamp() and from format('u'). */
final class UntypedDatetime extends \DateTimeImmutable
{
    public mixed $seconds = null;

    public mixed $microseconds = null;

    #[\ReturnTypeWillChange]
    public function getTimestamp()
    {
        return $this->seconds;
    }

    #[\ReturnTypeWillChange]
    public function format(string $format)
    {
        return $format === 'u' ? $this->microseconds : parent::format($format);
    }
}
