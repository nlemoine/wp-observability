<?php

declare(strict_types=1);

namespace n5s\WpObservability\Hook;

use n5s\WpObservability\Rescue;

/**
 * WP-CLI hooks through WP_CLI::add_hook(), every callback wrapped by Rescue, a replay included. Named after its
 * backend, like WpHookKitHooks. add_hook() calls the callback at once, inside itself, when the hook already fired
 * (the early help path fires before_run_command and the invoke hooks before the package boots): that replay is
 * skipped unless the caller asks for it, and reported either way.
 */
final readonly class WpCliHooks implements WpCliHooksInterface
{
    public function __construct(private Rescue $rescue)
    {
    }

    public function addHook(string $when, callable $callback, bool $replay = false): bool
    {
        // Local to the call, not to the instance: a replayed callback may add hooks of its own meanwhile.
        $adding = true;
        $replayed = false;
        try {
            \WP_CLI::add_hook($when, $this->wrap($callback, $replay, $adding, $replayed));
        } finally {
            $adding = false;
        }

        return $replayed;
    }

    /**
     * $callback under Rescue, as WP_CLI::add_hook() receives it. While $adding, a call is add_hook()'s replay: it
     * sets $replayed and runs the callback only when $replay asks for it. Both flags are addHook()'s locals, by
     * reference; typed here, where PHPStan would otherwise take $adding for its initial true.
     */
    private function wrap(callable $callback, bool $replay, bool &$adding, bool &$replayed): \Closure
    {
        $wrapped = $this->rescue->wrap($callback);

        return static function (mixed ...$args) use ($wrapped, $replay, &$adding, &$replayed): void {
            if ($adding) {
                $replayed = true;
                if (!$replay) {
                    return;
                }
            }
            $wrapped(...$args);
        };
    }
}
