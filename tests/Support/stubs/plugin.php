<?php

/**
 * WordPress's remove_filter() over the plain arrays wp-hook-kit writes to $wp_filter before WordPress loads (a list of
 * callbacks per priority), for the unit suite and the child processes that fire hooks without WordPress: a *Last()
 * arming leaves its hook through it once it has armed. Like plugin.php, it leaves no empty priority behind and unsets an
 * emptied hook. Under the Mantle bootstrap plugin.php is loaded before any test and the guard keeps this out. Required
 * by the tests that need it, never autoloaded.
 */

declare(strict_types=1);

if (!\function_exists('remove_filter')) {
    function remove_filter(string $hook_name, mixed $callback, int $priority = 10): bool
    {
        $callbacks = $GLOBALS['wp_filter'][$hook_name][$priority] ?? null;
        if (!\is_array($callbacks)) {
            return false;
        }
        $kept = \array_values(\array_filter($callbacks, static fn (mixed $registered): bool => !\is_array($registered) || ($registered['function'] ?? null) !== $callback));
        if (\count($kept) === \count($callbacks)) {
            return false;
        }
        $GLOBALS['wp_filter'][$hook_name][$priority] = $kept;
        if ($kept === []) {
            unset($GLOBALS['wp_filter'][$hook_name][$priority]);
        }
        if ($GLOBALS['wp_filter'][$hook_name] === []) {
            unset($GLOBALS['wp_filter'][$hook_name]);
        }

        return true;
    }
}
