<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanProcessorInterface;

final class RecordingProcessor implements SpanProcessorInterface
{
    /** @var list<SpanData> */
    public array $spans = [];

    public int $flushes = 0;

    public function onEnd(SpanData $span): void
    {
        $this->spans[] = $span;
    }

    public function forceFlush(): void
    {
        ++$this->flushes;
    }

    public function get(string $name): ?SpanData
    {
        foreach ($this->spans as $span) {
            if ($span->name === $name) {
                return $span;
            }
        }

        return null;
    }
}
