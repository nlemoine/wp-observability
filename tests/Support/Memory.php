<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

/**
 * What a test that bounds memory_get_usage() calls before reading its start. PHP keeps the handle of every live object
 * in one table, 8 bytes a handle, which memory_get_usage() counts: when no freed handle is left the table doubles (32 KiB
 * more at 4,096 objects, 512 KiB at 65,536, 2 MiB at 262,144) and never shrinks. Where that happens depends on the order
 * of the suite and on the cycles the collector has not freed yet, and inside a measure it reads as held memory: SpanTest
 * failed its 16 KiB bound by 32,768 bytes in about one order out of forty (seed 1796977941 of tests/Unit/OpenTelemetry
 * on the lowest OpenTelemetry API).
 */
final class Memory
{
    /**
     * Makes and lets go $objects objects, so the table grows now and the measure reuses their handles, then collects the
     * cycles earlier tests left, so no collection runs inside the measure and lowers it.
     */
    public static function prepareMeasure(int $objects = 10_000): void
    {
        $spare = [];
        for ($index = 0; $index < $objects; ++$index) {
            $spare[] = new \stdClass();
        }
        unset($spare);
        \gc_collect_cycles();
    }
}
