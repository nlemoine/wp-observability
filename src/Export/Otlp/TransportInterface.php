<?php

declare(strict_types=1);

namespace n5s\WpObservability\Export\Otlp;

/**
 * Delivers one serialized export request. A transport wraps the failures it can foresee in
 * TransportException; callers run send() inside the rescue boundary anyway.
 */
interface TransportInterface
{
    /** @return ?string the body of the receiver's answer to a success, null when it has none */
    public function send(string $payload, string $contentType): ?string;
}
