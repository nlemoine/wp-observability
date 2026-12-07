<?php

declare(strict_types=1);

namespace n5s\WpObservability\Hook;

use n5s\WpObservability\Exception\InvalidArgumentException;

/**
 * The one seam between the adapter layer and WordPress hooks. Collectors register through it and
 * never call wp-hook-kit or add_action() themselves, so they can be driven by a fake in tests.
 */
interface HooksInterface
{
    public function addAction(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): void;

    /**
     * A filter that changes the value: the callback's return value is the filtered value (add_filter()). When the
     * callback fails, the value the filter was given passes through unchanged; WpHookKitHooks reports the failure
     * through Rescue (rethrown only under withRethrow()). $acceptedArgs must be at least 1, so that the given value
     * is there to pass through. Removable by removeFilter().
     *
     * @throws InvalidArgumentException when $acceptedArgs is lower than 1, from an implementation that does not
     *                                  contain it
     */
    public function addFilter(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): void;

    /**
     * The callback's return value is ignored and the filtered value passes through unchanged.
     * $acceptedArgs must be at least 1: the side-effect wrapper returns its first argument, and WP_Hook
     * passes none to an accepted_args = 0 callback, which would push null into the filter chain.
     * WpHookKitHooks reports that misuse through Rescue instead of throwing it into the caller.
     *
     * @throws InvalidArgumentException when $acceptedArgs is lower than 1, from an implementation that does not
     *                                  contain it
     */
    public function addFilterSideEffect(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): void;

    /**
     * Runs the callback after the callbacks the hook holds when it first fires, those at PHP_INT_MAX included: a
     * callback at PHP_INT_MIN, registered now, adds it at PHP_INT_MAX when the hook starts, and WP_Hook runs a callback
     * added to a later priority while it runs after the callbacks already there. Armed once: a callback added at
     * PHP_INT_MAX after that runs after it. Two *Last() callbacks run in registration order; registered while the hook
     * runs, it takes effect from its next firing. After wp-hook-kit's *Once() modifiers.
     */
    public function addActionLast(string $hook, callable $callback, int $acceptedArgs = 1): void;

    /**
     * addActionLast() for a filter observed as a side effect: the filtered value passes through unchanged.
     *
     * @throws InvalidArgumentException when $acceptedArgs is lower than 1, from an implementation that does not
     *                                  contain it
     */
    public function addFilterSideEffectLast(string $hook, callable $callback, int $acceptedArgs = 1): void;

    /**
     * Removes a callback addAction(), addFilter() or addFilterSideEffect() added to the hook at this priority, the
     * callback itself (not a copy) given: remove_filter(), which removes actions too. Unknown callbacks are ignored.
     * Call it from a hook callback, once WordPress has loaded plugin.php.
     */
    public function removeFilter(string $hook, callable $callback, int $priority = 10): void;
}
