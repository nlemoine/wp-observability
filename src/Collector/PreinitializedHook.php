<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

/**
 * An entry of $wp_filter that is not a WP_Hook, placed through HookRegistryInterface: WordPress calls it directly, so
 * it sees what no hook callback can, an add_filter() call and the rebuild WP_Hook::build_preinitialized_hooks() runs
 * after loading advanced-cache.php and object-cache.php. Named after that rebuild, which turns it into a WP_Hook.
 *
 * A complete duck type of WP_Hook, so that it never breaks a site: the first method call swaps in a real WP_Hook (while
 * the marker is still the entry) and every call is forwarded to it; $callbacks starts empty, and the ArrayAccess writes
 * go there (a manual $wp_filter[$hook][10][] = … write), which getIterator() yields, so a rebuild or a swap keeps them.
 * A typed WP_Hook parameter still refuses it: a documented limit. The listeners are contained by the registry; the
 * swap, the forwarded call and the iterator always complete.
 *
 * @implements \ArrayAccess<array-key, mixed>
 * @implements \IteratorAggregate<array-key, mixed>
 */
final class PreinitializedHook implements \ArrayAccess, \IteratorAggregate
{
    /** @var array<mixed> WP_Hook::$callbacks' layout: priority => callbacks, each ['function' => …, 'accepted_args' => …] */
    public array $callbacks = [];

    /** The WP_Hook swapped in at the first method call: a caller keeping the marker reaches the same hook again. */
    private ?\WP_Hook $hook = null;

    /** @var ?\Closure(mixed): void */
    private readonly ?\Closure $onAdd;

    /** @var ?\Closure(): void */
    private readonly ?\Closure $onIterate;

    /**
     * @param ?callable(mixed): void $onAdd     receives the callback of each add_filter() call, before it is forwarded
     * @param ?callable(): void      $onIterate called each time the marker is iterated
     */
    public function __construct(
        private readonly string $name,
        private readonly HookRegistryInterface $registry,
        ?callable $onAdd = null,
        ?callable $onIterate = null,
    ) {

        $this->onAdd = $onAdd === null ? null : $onAdd(...);
        $this->onIterate = $onIterate === null ? null : $onIterate(...);
    }

    /**
     * WP_Hook::add_filter(), which add_filter() and add_action() call: the callback is reported, then the call is
     * forwarded untyped, as WP_Hook takes it.
     */
    public function add_filter(mixed ...$arguments): mixed // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WP_Hook's method, called by WordPress.
    {
        if ($this->onAdd instanceof \Closure) {
            ($this->onAdd)($arguments[1] ?? null);
        }

        return $this->__call('add_filter', $arguments);
    }

    /**
     * Every other WP_Hook method: has_filter(), has_filters(), remove_filter(), remove_all_filters(), apply_filters(),
     * do_action(), current_priority(), and any a later WordPress adds.
     *
     * @param array<mixed> $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        // Swapped in only while it is still the entry: a stale reference (the marker rebuilt, removed, or replaced since)
        // gets a WP_Hook of its own and never overwrites the newer one. Its callbacks already went with it.
        $this->hook ??= $this->registry->get($this->name) === $this ? $this->registry->swap($this->name, $this->callbacks) : new \WP_Hook();

        return $this->hook->{$method}(...$arguments);
    }

    /** @return \ArrayIterator<array-key, mixed> */
    public function getIterator(): \ArrayIterator
    {
        if ($this->onIterate instanceof \Closure) {
            ($this->onIterate)();
        }

        return new \ArrayIterator($this->callbacks);
    }

    /** @param array-key $offset */
    public function offsetExists(mixed $offset): bool
    {
        return isset($this->callbacks[$offset]);
    }

    /**
     * By reference, unlike WP_Hook's: a manual $wp_filter[$hook][10][] = … write lands in $callbacks.
     *
     * @param array-key $offset
     */
    public function &offsetGet(mixed $offset): mixed
    {
        // An empty group rather than null: a rebuild iterates every group.
        $this->callbacks[$offset] ??= [];

        return $this->callbacks[$offset];
    }

    /** @param ?array-key $offset */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        if ($offset === null) {
            $this->callbacks[] = $value;

            return;
        }
        $this->callbacks[$offset] = $value;
    }

    /** @param array-key $offset */
    public function offsetUnset(mixed $offset): void
    {
        unset($this->callbacks[$offset]);
    }
}
