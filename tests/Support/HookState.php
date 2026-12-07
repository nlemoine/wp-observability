<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

/**
 * The hook callbacks of $wp_filter, process-wide like ErrorHandlerState's stacks: plain arrays where wp-hook-kit wrote
 * them before WordPress loaded, WP_Hook objects under the Mantle bootstrap. A WP_Hook changes in place when a callback is
 * added to it, so a copy of the array compares equal to itself after an add: what a test compares is the callbacks,
 * read here as plain values in both forms.
 */
final class HookState
{
    /** @return array<string, array<int, list<mixed>>> the callbacks by hook and priority, in their order */
    public static function getCallbacks(): array
    {
        $filters = $GLOBALS['wp_filter'] ?? [];
        $callbacks = [];
        foreach (\is_array($filters) ? $filters : [] as $hook => $registered) {
            $byPriority = \is_object($registered) && \property_exists($registered, 'callbacks') ? $registered->callbacks : $registered;
            foreach (\is_array($byPriority) ? $byPriority : [] as $priority => $entries) {
                if (!\is_array($entries) || $entries === []) {
                    continue;
                }
                $callbacks[(string) $hook][(int) $priority] = \array_values(\array_column($entries, 'function'));
            }
        }

        return $callbacks;
    }
}
