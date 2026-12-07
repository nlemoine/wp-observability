<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

use n5s\WpObservability\Hook\WpCliHooksInterface;
use n5s\WpObservability\Rescue;

/**
 * Stores WP-CLI hook callbacks and fires them on demand, like WP_CLI::do_hook(). Like the seam, it reports whether a
 * hook already fired and replays it only on request, with the arguments of its last firing; with a Rescue, every
 * callback runs under it, as in the seam.
 */
final class RecordingCliHooks implements WpCliHooksInterface
{
    /** @var array<string, list<callable>> */
    private array $callbacks = [];

    /** @var array<string, array<mixed>> the arguments of each hook's last firing */
    private array $fired = [];

    /** @var list<string> the hooks whose callbacks addHook() replayed, in order */
    public array $replayed = [];

    public function __construct(private readonly ?Rescue $rescue = null)
    {
    }

    public function addHook(string $when, callable $callback, bool $replay = false): bool
    {
        if ($this->rescue instanceof Rescue) {
            $callback = $this->rescue->wrap($callback);
        }
        $fired = \array_key_exists($when, $this->fired);
        // WP_CLI::add_hook() replays before it stores the callback.
        if ($fired && $replay) {
            $this->replayed[] = $when;
            $callback(...$this->fired[$when]);
        }
        $this->callbacks[$when][] = $callback;

        return $fired;
    }

    /**
     * Fires the callbacks of $when in registration order; a callback added meanwhile waits for the next firing. The
     * hook counts as fired before its callbacks run, as in WP_CLI::do_hook().
     */
    public function fire(string $when, mixed ...$args): void
    {
        $this->fired[$when] = $args;
        foreach ($this->callbacks[$when] ?? [] as $callback) {
            $callback(...$args);
        }
    }

    public function has(string $when): bool
    {
        return isset($this->callbacks[$when]);
    }
}
