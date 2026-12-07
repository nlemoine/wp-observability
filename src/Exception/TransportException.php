<?php

declare(strict_types=1);

namespace n5s\WpObservability\Exception;

/**
 * An export request that did not go through. No code and no previous: the cause's raw message may quote the endpoint
 * with its credentials, and loggers serialise the whole chain, so its redacted text goes into the message instead.
 */
final class TransportException extends RuntimeException
{
    public function __construct(
        string $message = '',
        private readonly bool $retryable = false,
    ) {

        parent::__construct($message);
    }

    /** Whether the batch was given up for a reason that may pass by itself (a transient answer, the time budget). */
    public function isRetryable(): bool
    {
        return $this->retryable;
    }
}
