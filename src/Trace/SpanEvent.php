<?php

declare(strict_types=1);

namespace n5s\WpObservability\Trace;

use n5s\WpObservability\Exception\InvalidArgumentException;

/**
 * Something that happened during a span. An exception event carries the captured error as an ExceptionData beside its
 * own attributes: the consumers render exception.type, exception.message and exception.stacktrace from it, an attribute
 * of the event winning on a shared key.
 */
final readonly class SpanEvent
{
    /** The name of the exception event in the semantic conventions; OTel Java's SemanticAttributes::EXCEPTION_EVENT_NAME. */
    public const string EXCEPTION_EVENT_NAME = 'exception';

    public function __construct(
        public string $name,
        public int $epochNanos,
        public Attributes $attributes,
        public ?ExceptionData $exception = null,
    ) {

        if ($name === '') {
            throw new InvalidArgumentException('A span event needs a name.');
        }
    }

    /**
     * The estimated bytes of this event, after Attributes::getSize(): its name plus Attributes::VALUE_SIZE, its
     * attributes and its exception.
     */
    public function getSize(): int
    {
        return Attributes::VALUE_SIZE + \strlen($this->name) + $this->attributes->getSize() + ($this->exception?->getSize() ?? 0);
    }
}
