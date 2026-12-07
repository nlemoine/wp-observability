<?php

declare(strict_types=1);

namespace n5s\WpObservability\Phase;

/**
 * A named instant to record at a hook edge: the very start (PHP_INT_MIN) or very end (PHP_INT_MAX, a callback
 * PhaseCollector adds when the hook starts) of a hook. A filter mark ($filter) is recorded through a filter side
 * effect, never an action callback, whose null return would become the filtered value. TIMER_START names the instant
 * PhaseCollector reads from WordPress's $timestart global: no hook marks it. BOOTSTRAP_END names the end of
 * wp.bootstrap, whichever boundary fixed it: CoreCollector records it.
 */
final readonly class Mark
{
    public const string TIMER_START = 'timer_start';

    public const string BOOTSTRAP_END = 'wp.bootstrap:end';

    private function __construct(
        public string $name,
        public string $hook,
        public int $priority,
        public bool $filter,
    ) {
    }

    public static function start(string $hook): self
    {
        return new self($hook . ':start', $hook, \PHP_INT_MIN, false);
    }

    /** The start of a filter, recorded as soon as WordPress applies it, through a filter side effect. */
    public static function startFilter(string $hook): self
    {
        return new self($hook . ':start', $hook, \PHP_INT_MIN, true);
    }

    public static function end(string $hook): self
    {
        return new self($hook . ':end', $hook, \PHP_INT_MAX, false);
    }

    /** The end of a filter, after the callbacks it holds when it first applies, through a filter side effect. */
    public static function endFilter(string $hook): self
    {
        return new self($hook . ':end', $hook, \PHP_INT_MAX, true);
    }
}
