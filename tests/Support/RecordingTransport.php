<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

use n5s\WpObservability\Export\Otlp\TransportInterface;

/**
 * Keeps every payload sent with its content type and answers from a queue, as php-http's mock client does: a response
 * body, null for none, a throwable thrown once the payload is recorded, or a closure called with the payload and its
 * content type once it is recorded, whose result answers (Guzzle's MockHandler takes callables the same way). Null once
 * the queue is empty.
 */
final class RecordingTransport implements TransportInterface
{
    /** @var list<array{string, string}> */
    public array $sent = [];

    /** @var list<string|\Throwable|\Closure(string, string): ?string|null> */
    private array $responses = [];

    /** @param string|\Throwable|\Closure(string, string): ?string|null $response */
    public function addResponse(string|\Throwable|\Closure|null $response): void
    {
        $this->responses[] = $response;
    }

    public function send(string $payload, string $contentType): ?string
    {
        $this->sent[] = [$payload, $contentType];
        $response = \array_shift($this->responses);
        if ($response instanceof \Throwable) {
            throw $response;
        }
        if ($response instanceof \Closure) {
            return $response($payload, $contentType);
        }

        return $response;
    }
}
