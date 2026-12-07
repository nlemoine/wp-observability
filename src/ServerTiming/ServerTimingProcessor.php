<?php

declare(strict_types=1);

namespace n5s\WpObservability\ServerTiming;

use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanProcessorInterface;

/** Buffers finished spans so the WordPress emitter can render the header before output starts. */
final class ServerTimingProcessor implements SpanProcessorInterface
{
    /** @var list<SpanData> */
    private array $spans = [];

    public function onEnd(SpanData $span): void
    {
        $this->spans[] = $span;
    }

    public function forceFlush(): void
    {
    }

    /** @param ?SpanId $active the tracer's active parent, whose finished children are rendered with the root's */
    public function render(SpanId $root, ?SpanId $active = null): string
    {
        return ServerTimingHeader::render($this->spans, $root, $active);
    }
}
