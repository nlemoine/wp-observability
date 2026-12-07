<?php

declare(strict_types=1);

namespace n5s\WpObservability\Trace;

use n5s\WpObservability\Component\Frame;
use n5s\WpObservability\Exception\InvalidArgumentException;

/**
 * A captured error, shared by span events and log records: the throwable's class or the PHP error's level, the message
 * as it may leave the host (empty when messages are off), the frames, innermost first, the first one where the error
 * was raised, and the previous throwable. Never an argument of a frame. Built by Collector\ExceptionDataFactory, the one
 * way to build it; each consumer renders its own form. After SpanData and StatusData; OTel Java's ExceptionEventData.
 */
final readonly class ExceptionData
{
    /** @param list<Frame> $frames */
    public function __construct(
        public string $type,
        public string $message = '',
        public array $frames = [],
        public ?self $previous = null,
    ) {

        if ($type === '') {
            throw new InvalidArgumentException('An exception needs a type.');
        }
    }

    /**
     * The estimated bytes of this exception and its previous ones, after Attributes::getSize(): for each, its type and
     * its message, plus Attributes::VALUE_SIZE, and for each frame its file, function and class, plus
     * Attributes::VALUE_SIZE.
     */
    public function getSize(): int
    {
        $size = 0;
        for ($exception = $this; $exception instanceof self; $exception = $exception->previous) {
            $size += Attributes::VALUE_SIZE + \strlen($exception->type) + \strlen($exception->message);
            foreach ($exception->frames as $frame) {
                $size += Attributes::VALUE_SIZE + \strlen($frame->file) + \strlen($frame->function ?? '') + \strlen($frame->class ?? '');
            }
        }

        return $size;
    }
}
