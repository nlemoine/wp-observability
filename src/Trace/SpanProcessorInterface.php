<?php

declare(strict_types=1);

namespace n5s\WpObservability\Trace;

/**
 * Consumer side of the tracer. onEnd() receives every finished span in order; forceFlush() is called
 * once at the end of the request, after the response was sent.
 */
interface SpanProcessorInterface
{
    /**
     * Must not throw (OTel requires the same). If one does, the tracer still delivers the span to the
     * other processors and rethrows the first failure once every span is closed.
     */
    public function onEnd(SpanData $span): void;

    public function forceFlush(): void;
}
