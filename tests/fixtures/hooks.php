<?php

/**
 * apply_filters() and do_action() for the child processes that fire WordPress hooks without WordPress, over the plain
 * arrays wp-hook-kit writes to $wp_filter: the priorities in order, a callback added at a later priority while the hook
 * runs included (a *Last() arming adds its callback at PHP_INT_MAX), each callback given as many of the hook's
 * arguments as it accepts. A filter hands each callback's return value to the next one; an action gives every callback
 * the same arguments. The arming leaves its hook through the stub's remove_filter().
 */

declare(strict_types=1);

require_once __DIR__ . '/../Support/stubs/plugin.php';

function wpobs_apply_filters(string $hook, mixed $value, mixed ...$arguments): mixed
{
    return wpobs_run_hook($hook, [$value, ...$arguments], true);
}

function wpobs_do_action(string $hook, mixed ...$arguments): void
{
    wpobs_run_hook($hook, $arguments, false);
}

/** @param list<mixed> $arguments */
function wpobs_run_hook(string $hook, array $arguments, bool $isFilter): mixed
{
    $done = [];
    while (true) {
        $priorities = \array_diff(\array_keys($GLOBALS['wp_filter'][$hook] ?? []), $done);
        if ($priorities === []) {
            return $arguments[0] ?? null;
        }
        $priority = \min($priorities);
        $done[] = $priority;
        foreach ($GLOBALS['wp_filter'][$hook][$priority] as $callback) {
            $value = $callback['function'](...\array_slice($arguments, 0, $callback['accepted_args']));
            if ($isFilter) {
                $arguments[0] = $value;
            }
        }
    }
}
