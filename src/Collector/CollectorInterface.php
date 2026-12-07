<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Trace\Tracer;

/**
 * Something that observes the request and records what it sees: spans through the tracer, its root's attributes and
 * events, or log records. What only prints output (a header, a meta tag) is no collector. Implementations register
 * hooks; the interface itself knows no WordPress.
 */
interface CollectorInterface
{
    public function register(Tracer $tracer): void;
}
