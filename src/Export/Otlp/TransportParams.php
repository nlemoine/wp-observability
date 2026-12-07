<?php

declare(strict_types=1);

namespace n5s\WpObservability\Export\Otlp;

/**
 * The settings one signal's transport is built with, handed to a TransportFactoryInterface: where it sends, its headers,
 * whether its bodies leave gzipped, and its timeout. After the FriendsOfOpenTelemetry bundle's TransportParams, the value
 * its transport factory is handed. That one leaves the endpoint to a value of its own, this one holds it; that one also
 * carries the retries, this one does not: they are the sender's, the request's or the drain's, as the time budget is,
 * and a sending factory holds them beside its Deadline.
 */
final readonly class TransportParams
{
    /**
     * @param array<string, string> $headers
     * @param bool                  $compression whether the bodies leave gzipped
     * @param int                   $timeout     milliseconds
     */
    public function __construct(
        public string $endpoint,
        public array $headers,
        public bool $compression,
        public int $timeout,
    ) {
    }
}
