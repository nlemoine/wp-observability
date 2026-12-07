<?php

/**
 * WordPress's wp_schedule_single_event() and wp_clear_scheduled_hook() as no-ops, for the unit suite's tests that fire
 * the drain's cron event without WordPress: its callback schedules the next run before it drains. Under the Mantle
 * bootstrap cron.php is loaded before any test and the guard keeps this out. Required by the tests that need it, never
 * autoloaded.
 */

declare(strict_types=1);

if (!\function_exists('wp_schedule_single_event')) {
    /** @param array<mixed> $args */
    function wp_schedule_single_event(int $timestamp, string $hook, array $args = [], bool $wp_error = false): bool
    {
        return true;
    }
}

if (!\function_exists('wp_clear_scheduled_hook')) {
    /** @param array<mixed> $args */
    function wp_clear_scheduled_hook(string $hook, array $args = [], bool $wp_error = false): int
    {
        return 0;
    }
}
