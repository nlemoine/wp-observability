<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

/**
 * The seam over WordPress's $wp_filter for the entries no hook callback can reach: the PreinitializedHook markers.
 * Collectors touch $wp_filter only through it, so a fake drives them in tests. A marker's listeners are package code
 * WordPress calls directly, outside any hook callback: the implementation contains them, as the hook seam contains
 * its callbacks. Named after core's *_Registry classes.
 */
interface HookRegistryInterface
{
    /** The entry $wp_filter holds for the hook, null when there is none. */
    public function get(string $hook): mixed;

    /**
     * Places a PreinitializedHook under the hook, in place of its entry.
     *
     * @param ?callable(mixed): void $onAdd receives the callback of each add_filter() call on the marker, before the
     *                                      call is forwarded
     * @param ?callable(): void      $onIterate called each time the marker is iterated: WP_Hook::build_preinitialized_hooks()
     */
    public function set(string $hook, ?callable $onAdd = null, ?callable $onIterate = null): void;

    public function remove(string $hook): void;

    /**
     * Puts a real WP_Hook holding these callbacks, in WP_Hook::$callbacks' layout, in place of the hook's entry and
     * returns it: what WP_Hook::build_preinitialized_hooks() does to an entry that is not a WP_Hook.
     *
     * @param array<mixed> $callbacks
     */
    public function swap(string $hook, array $callbacks): \WP_Hook;
}
