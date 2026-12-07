<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

use n5s\WpObservability\Collector\HookRegistryInterface;
use n5s\WpObservability\Collector\PreinitializedHook;
use n5s\WpObservability\Rescue;

/**
 * A $wp_filter of its own: the entries a test reads and writes, and the swaps the markers asked for. rebuild() runs
 * WP_Hook::build_preinitialized_hooks() on them, as wp-settings.php does after a drop-in. With a Rescue, every listener
 * runs under it, as in the real registry. Its WP_Hook objects are the stub of tests/Support/stubs/wordpress.php in the
 * unit suite, the real class under the Mantle bootstrap: a test using it requires the stubs.
 */
final class RecordingHookRegistry implements HookRegistryInterface
{
    /** @var array<string, mixed> the entries, by hook, as $wp_filter holds them */
    public array $entries = [];

    /** @var list<array{string, array<mixed>}> the hook and the callbacks of each swap, in order */
    public array $swaps = [];

    public function __construct(private readonly ?Rescue $rescue = null)
    {
    }

    public function get(string $hook): mixed
    {
        return $this->entries[$hook] ?? null;
    }

    public function set(string $hook, ?callable $onAdd = null, ?callable $onIterate = null): void
    {
        $this->entries[$hook] = new PreinitializedHook($hook, $this, $this->wrap($onAdd), $this->wrap($onIterate));
    }

    public function remove(string $hook): void
    {
        unset($this->entries[$hook]);
    }

    /** @param array<mixed> $callbacks */
    public function swap(string $hook, array $callbacks): \WP_Hook
    {
        $this->swaps[] = [$hook, $callbacks];

        return $this->entries[$hook] = $this->build($hook, $callbacks);
    }

    /** WP_Hook::build_preinitialized_hooks(): every entry that is not a WP_Hook becomes one holding what it yields. */
    public function rebuild(): void
    {
        foreach ($this->entries as $hook => $entry) {
            if ($entry instanceof \WP_Hook || !\is_iterable($entry)) {
                continue;
            }
            $callbacks = [];
            foreach ($entry as $priority => $group) {
                $callbacks[$priority] = $group;
            }
            $this->entries[$hook] = $this->build($hook, $callbacks);
        }
    }

    /** @param array<mixed> $callbacks */
    private function build(string $hook, array $callbacks): \WP_Hook
    {
        $wpHook = new \WP_Hook();
        foreach ($callbacks as $priority => $group) {
            foreach (\is_array($group) ? $group : [] as $callback) {
                if (\is_array($callback) && \is_callable($callback['function'] ?? null) && \is_int($callback['accepted_args'] ?? null)) {
                    $wpHook->add_filter($hook, $callback['function'], (int) $priority, $callback['accepted_args']);
                }
            }
        }

        return $wpHook;
    }

    private function wrap(?callable $listener): ?callable
    {
        return $listener === null || !$this->rescue instanceof Rescue ? $listener : $this->rescue->wrap($listener);
    }
}
