<?php

declare(strict_types=1);

namespace n5s\WpObservability\ServerTiming;

use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanId;

/**
 * Renders the value of a Server-Timing header from the direct children of the root span, and of the tracer's active
 * parent when there is one (the phase open when the header leaves, whose work spans started under it).
 * Milliseconds with two decimals, visible ASCII only, cut below 2000 bytes on an entry boundary
 * (4 KB breaks nginx, 8 KB breaks proxies; Laps settled on half of the lower limit).
 */
final class ServerTimingHeader
{
    public const int MAX_BYTES = 2000;

    private const string TOKEN = '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+\z/';

    private function __construct()
    {
    }

    /** @param iterable<SpanData> $spans */
    public static function render(iterable $spans, SpanId $root, ?SpanId $active = null): string
    {
        $children = [];
        foreach ($spans as $span) {
            if ($span->parentSpanId instanceof SpanId && ($span->parentSpanId->equals($root) || ($active instanceof SpanId && $span->parentSpanId->equals($active)))) {
                $children[] = $span;
            }
        }
        \usort($children, static fn (SpanData $a, SpanData $b): int => $a->startEpochNanos <=> $b->startEpochNanos);

        $entries = [];
        $length = 0;
        foreach ($children as $span) {
            $name = \preg_replace('/[^\x20-\x7E]/', '', $span->name) ?? '';
            if ($name === '' || \preg_match(self::TOKEN, $name) !== 1) {
                continue;
            }
            // %F, not %f: %f follows LC_NUMERIC, and a decimal comma would read as an entry separator.
            $entry = \sprintf('%s;dur=%.2F', $name, ($span->endEpochNanos - $span->startEpochNanos) / 1e6);
            $next = $length + \strlen($entry) + ($entries === [] ? 0 : 2);
            if ($next >= self::MAX_BYTES) {
                break;
            }
            $entries[] = $entry;
            $length = $next;
        }

        return \implode(', ', $entries);
    }
}
