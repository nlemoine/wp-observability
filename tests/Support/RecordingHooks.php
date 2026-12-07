<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Hook\HooksInterface;

/**
 * Stores callbacks and fires them on demand, in priority order, like WordPress would: a callback
 * receives at most its accepted arguments, as WP_Hook passes them, and a callback added by addFilter()
 * replaces the first argument with its return value for the callbacks after it.
 */
final class RecordingHooks implements HooksInterface
{
    /** @var array<string, array<int, list<array{callable, int, bool}>>> callback, accepted arguments, whether its return value is the filtered value */
    private array $callbacks = [];

    public function addAction(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): void
    {
        $this->callbacks[$hook][$priority][] = [$callback, $acceptedArgs, false];
    }

    /** No Rescue here: a failing callback throws out of fire(), where the seam would pass the given value on. */
    public function addFilter(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): void
    {
        $this->checkAcceptedArgs($hook, $acceptedArgs, 'filter');
        $this->callbacks[$hook][$priority][] = [$callback, $acceptedArgs, true];
    }

    public function addFilterSideEffect(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): void
    {
        $this->checkAcceptedArgs($hook, $acceptedArgs);
        $this->callbacks[$hook][$priority][] = [$callback, $acceptedArgs, false];
    }

    /** As the seam: the arming adds the callback at PHP_INT_MAX when the hook starts, then leaves the hook. */
    public function addActionLast(string $hook, callable $callback, int $acceptedArgs = 1): void
    {
        $armed = false;
        $arming = function () use ($hook, $callback, $acceptedArgs, &$armed, &$arming): void {
            if ($armed) {
                return;
            }
            $armed = true;
            $this->addAction($hook, $callback, \PHP_INT_MAX, $acceptedArgs);
            $this->removeFilter($hook, $arming, \PHP_INT_MIN);
        };
        $this->addAction($hook, $arming, \PHP_INT_MIN, 0);
    }

    public function addFilterSideEffectLast(string $hook, callable $callback, int $acceptedArgs = 1): void
    {
        // Up front, as the seam checks: otherwise a wrong count would only throw when the hook fires.
        $this->checkAcceptedArgs($hook, $acceptedArgs);
        $armed = false;
        $arming = function () use ($hook, $callback, $acceptedArgs, &$armed, &$arming): void {
            if ($armed) {
                return;
            }
            $armed = true;
            $this->addFilterSideEffect($hook, $callback, \PHP_INT_MAX, $acceptedArgs);
            $this->removeFilter($hook, $arming, \PHP_INT_MIN);
        };
        $this->addFilterSideEffect($hook, $arming, \PHP_INT_MIN, 1);
    }

    public function removeFilter(string $hook, callable $callback, int $priority = 10): void
    {
        $kept = \array_values(\array_filter(
            $this->callbacks[$hook][$priority] ?? [],
            static fn (array $registered): bool => $registered[0] !== $callback,
        ));
        $this->callbacks[$hook][$priority] = $kept;
        // remove_filter() leaves no empty priority behind, and plugin.php no emptied hook.
        if ($kept === []) {
            unset($this->callbacks[$hook][$priority]);
        }
        if (($this->callbacks[$hook] ?? null) === []) {
            unset($this->callbacks[$hook]);
        }
    }

    private function checkAcceptedArgs(string $hook, int $acceptedArgs, string $kind = 'filter side effect'): void
    {
        if ($acceptedArgs < 1) {
            throw new InvalidArgumentException(\sprintf('The "%s" %s accepts %d argument(s); it needs at least 1.', $hook, $kind, $acceptedArgs));
        }
    }

    /**
     * Fires every callback of the hook in priority order, or only those at $priority when given. Like
     * WP_Hook::apply_filters(), a priority runs a copy of its callbacks: one added to the running priority
     * waits for the next firing, one added at a priority above it runs in this firing, one below never.
     *
     * @return mixed the filtered value: the first argument as the addFilter() callbacks left it, null without one
     */
    public function fire(string $hook, ?int $priority = null, mixed ...$args): mixed
    {
        if ($priority !== null) {
            return $this->run($this->callbacks[$hook][$priority] ?? [], $args)[0] ?? null;
        }
        $current = $this->nextPriority($hook, null);
        while ($current !== null) {
            $args = $this->run($this->callbacks[$hook][$current], $args);
            $current = $this->nextPriority($hook, $current);
        }

        return $args[0] ?? null;
    }

    /**
     * @param list<array{callable, int, bool}> $callbacks a copy, as WP_Hook iterates one
     * @param array<mixed> $args
     * @return array<mixed> the arguments, the first replaced by each filter's return value
     */
    private function run(array $callbacks, array $args): array
    {
        foreach ($callbacks as [$callback, $acceptedArgs, $isFilter]) {
            $value = $callback(...\array_slice($args, 0, $acceptedArgs));
            if ($isFilter) {
                $args[0] = $value;
            }
        }

        return $args;
    }

    private function nextPriority(string $hook, ?int $after): ?int
    {
        $later = \array_filter(
            \array_keys($this->callbacks[$hook] ?? []),
            static fn (int $priority): bool => $after === null || $priority > $after,
        );

        return $later === [] ? null : \min($later);
    }

    public function has(string $hook): bool
    {
        return isset($this->callbacks[$hook]);
    }

    /** @return list<int> */
    public function priorities(string $hook): array
    {
        $priorities = \array_keys($this->callbacks[$hook] ?? []);
        \sort($priorities);

        return $priorities;
    }

    /** @return list<int> the accepted argument count of each callback of the hook, in priority order */
    public function acceptedArgs(string $hook): array
    {
        $byPriority = $this->callbacks[$hook] ?? [];
        \ksort($byPriority);
        $acceptedArgs = [];
        foreach ($byPriority as $callbacks) {
            foreach ($callbacks as [, $count]) {
                $acceptedArgs[] = $count;
            }
        }

        return $acceptedArgs;
    }
}
