<?php

declare(strict_types=1);

namespace n5s\WpObservability\Hook;

/**
 * The seam between collectors and WP-CLI's own hooks (WP_CLI::add_hook()), another API than WordPress's.
 * By default a callback runs for the firings that follow its registration only: WP_CLI::add_hook() replays a hook
 * that already fired; the seam does not replay, as add_action() does not. A callback's return value is ignored:
 * WP_CLI::do_hook() would take a non-null return as a replacement for its first argument.
 */
interface WpCliHooksInterface
{
    /**
     * @param bool $replay when the hook already fired, runs the callback at once, inside the add, with the arguments of
     *                     its last firing, as WP-CLI does; for a caller that boots after the hook
     * @return bool whether $when had already fired when the callback was added: WordPress's did_action() question,
     *              asked at registration
     */
    public function addHook(string $when, callable $callback, bool $replay = false): bool;
}
