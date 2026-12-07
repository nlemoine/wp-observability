<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Rescue;

/**
 * HookRegistryInterface on WordPress's own $wp_filter global, whether it holds WP_Hook objects or, before plugin.php
 * loads, the plain arrays wp-hook-kit writes. In Collector, not Hook, with the interface and PreinitializedHook: they
 * build WP_Hook objects (and CoreCollector's listener reads WP_Textdomain_Registry), and phpat lets Hook depend on
 * Rescue, wp-hook-kit and WP-CLI only, Collector on WordPress. The listeners of the markers it places run outside any
 * hook callback, so inside the Rescue it is given.
 */
final readonly class HookRegistry implements HookRegistryInterface
{
    /** @param Rescue $rescue contains a listener */
    public function __construct(private Rescue $rescue)
    {
    }

    public function get(string $hook): mixed
    {
        $filters = $GLOBALS['wp_filter'] ?? null;

        return \is_array($filters) ? $filters[$hook] ?? null : null;
    }

    public function set(string $hook, ?callable $onAdd = null, ?callable $onIterate = null): void
    {
        $this->put($hook, new PreinitializedHook(
            $hook,
            $this,
            // @phpstan-ignore argument.type (Rescue::wrap() forwards every argument the wrapped callback is called with; its callable(mixed ...) reads as one that may be called without them)
            $onAdd === null ? null : $this->rescue->wrap($onAdd),
            $onIterate === null ? null : $this->rescue->wrap($onIterate),
        ));
    }

    public function remove(string $hook): void
    {
        if (\is_array($GLOBALS['wp_filter'] ?? null)) {
            unset($GLOBALS['wp_filter'][$hook]);
        }
    }

    /**
     * The loop of WP_Hook::build_preinitialized_hooks(), skipping what it would choke on: the swap must complete.
     *
     * @param array<mixed> $callbacks
     */
    public function swap(string $hook, array $callbacks): \WP_Hook
    {
        $wpHook = new \WP_Hook();
        foreach ($callbacks as $priority => $group) {
            foreach (\is_array($group) ? $group : [] as $callback) {
                if (!\is_array($callback) || !\array_key_exists('function', $callback)) {
                    continue;
                }
                $acceptedArgs = $callback['accepted_args'] ?? 1;
                // @phpstan-ignore argument.type (unchecked, as in the rebuild: a function a later file declares is no callable yet)
                $wpHook->add_filter($hook, $callback['function'], (int) $priority, \is_numeric($acceptedArgs) ? (int) $acceptedArgs : 1);
            }
        }
        $this->put($hook, $wpHook);

        return $wpHook;
    }

    private function put(string $hook, object $entry): void
    {
        if (!\is_array($GLOBALS['wp_filter'] ?? null)) {
            $GLOBALS['wp_filter'] = [];
        }
        $GLOBALS['wp_filter'][$hook] = $entry;
    }
}
