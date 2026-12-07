<?php

/**
 * Fills the heap of a dying request to its last page, and every small bin to its last slot, then sets memory_limit to
 * the heap's size: the next allocation that needs a page fails. Run as a shutdown function after an out-of-memory error,
 * it leaves the next shutdown function nothing but what it frees itself, the worst a real exhaustion can leave. What it
 * allocates is kept until the end of the process.
 */

declare(strict_types=1);

function wpobs_errors_fill_heap(string $name): void
{
    static $kept = [];
    // The cycle collector would take pages of its own while the heap fills.
    \gc_disable();
    $high = '1G';
    // Room for the filling itself, taken back at the end.
    \ini_set('memory_limit', $high);
    // Under 2 MiB of slots: a large run inside a chunk, not a block of its own the limit counts apart.
    $count = 120_000;
    $values = \array_fill(0, $count, null);
    $index = 0;
    \gc_mem_caches();
    $size = \memory_get_usage(true);
    // Converted once: a conversion while the bins are full would take a slot.
    $limit = (string) $size;
    // Pages, until one more would need a new chunk.
    while ($index < $count) {
        $values[$index] = \str_repeat('p', 4000);
        if (\memory_get_usage(true) > $size) {
            break;
        }
        ++$index;
    }
    $values[$index] = null;
    \gc_mem_caches();
    \ini_set('memory_limit', $limit);
    \ini_set('memory_limit', $high);
    // The slot that keeps the values, taken before the bins are full.
    $kept[$name] = null;
    // Then every small bin of the allocator, from 32 bytes, to its last slot.
    foreach ([32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320, 384, 448, 512, 640, 768, 896, 1024, 1280, 1536, 1792, 2048, 2560, 3072] as $bin) {
        while ($index < $count) {
            $values[$index] = \str_repeat('b', $bin - 25);
            if (\memory_get_usage(true) > $size) {
                break;
            }
            ++$index;
        }
        $values[$index] = null;
        \gc_mem_caches();
        \ini_set('memory_limit', $limit);
        \ini_set('memory_limit', $high);
    }
    $kept[$name] = $values;
    \ini_set('memory_limit', $limit);
}
