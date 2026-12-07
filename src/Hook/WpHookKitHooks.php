<?php

declare(strict_types=1);

namespace n5s\WpObservability\Hook;

use n5s\WpHookKit\Hook;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Rescue;

/**
 * Hooks through wp-hook-kit, which writes to $wp_filter before WordPress loads. Every callback is
 * wrapped by Rescue so a failure in observability code never reaches WordPress, and every
 * registration runs inside it too: the seam is handed to site code (Observability::getHooks()),
 * where a misuse (a filter side effect accepting no argument) is logged, not thrown, unless
 * withRethrow() asks for it. Named after its backend, like OTel's PsrTransport / GrpcTransport.
 */
final class WpHookKitHooks implements HooksInterface
{
    /** @var list<array{string, int, callable, callable}> hook, priority, each callback given and the one WordPress holds */
    private array $registered = [];

    public function __construct(private readonly Rescue $rescue)
    {
    }

    public function addAction(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): void
    {
        $this->rescue->run(function () use ($hook, $callback, $priority, $acceptedArgs): void {
            $this->add($hook, $callback, $this->rescue->wrap($callback), $priority, $acceptedArgs);
        });
    }

    /** A misuse is reported through Rescue: logged, thrown only under withRethrow(). */
    public function addFilter(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): void
    {
        $this->rescue->run(function () use ($hook, $callback, $priority, $acceptedArgs): void {
            $this->checkAcceptedArgs($hook, $acceptedArgs, 'filter', 'the given value passes through when the callback fails');
            // Rescue::wrap() alone would turn a failure into null, a value the callback may also return: the result is
            // boxed, so that null from the Rescue means a failure and the given value passes through.
            $rescued = $this->rescue->wrap(static fn (mixed ...$args): array => [$callback(...$args)]);
            $this->add($hook, $callback, static function (mixed ...$args) use ($rescued): mixed {
                $result = $rescued(...$args);

                return $result === null ? $args[0] : $result[0];
            }, $priority, $acceptedArgs);
        });
    }

    /** A misuse is reported through Rescue: logged, thrown only under withRethrow(). */
    public function addFilterSideEffect(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): void
    {
        $this->rescue->run(function () use ($hook, $callback, $priority, $acceptedArgs): void {
            $this->checkAcceptedArgs($hook, $acceptedArgs);
            $rescued = $this->rescue->wrap($callback);
            // wp-hook-kit's addFilterSideEffect() wrapper, built here so that removeFilter() knows what WordPress holds.
            $this->add($hook, $callback, static function (mixed ...$args) use ($rescued): mixed {
                $rescued(...$args);

                return $args[0];
            }, $priority, $acceptedArgs);
        });
    }

    public function addActionLast(string $hook, callable $callback, int $acceptedArgs = 1): void
    {
        $this->rescue->run(function () use ($hook, $callback, $acceptedArgs): void {
            $this->armLast($hook, $callback, $acceptedArgs);
        });
    }

    /** A misuse is reported through Rescue: logged, thrown only under withRethrow(). */
    public function addFilterSideEffectLast(string $hook, callable $callback, int $acceptedArgs = 1): void
    {
        $this->rescue->run(function () use ($hook, $callback, $acceptedArgs): void {
            $this->checkAcceptedArgs($hook, $acceptedArgs);
            $this->armFilterLast($hook, $callback, $acceptedArgs);
        });
    }

    public function removeFilter(string $hook, callable $callback, int $priority = 10): void
    {
        $this->rescue->run(function () use ($hook, $callback, $priority): void {
            $this->remove($hook, $callback, $priority);
        });
    }

    private function armLast(string $hook, callable $callback, int $acceptedArgs): void
    {
        $armed = false;
        // Once it has armed, the arming leaves the hook; otherwise the hook would run it on every firing. WP_Hook supports
        // a removal while it runs, and the callback is added first, so the hook never empties. The flag stays: a firing
        // nested in a callback at PHP_INT_MIN arms first, and the outer firing, which runs a copy of that priority, still
        // reaches it. The arming is not in the registered list: its closure never leaves this method, so removeFilter()
        // cannot be asked for it, and it removes its own wrapper. It runs once, so going through Rescue::run() costs
        // nothing worth saving.
        $wrapper = function () use ($hook, $callback, $acceptedArgs, &$armed, &$wrapper): void {
            $this->rescue->run(function () use ($hook, $callback, $acceptedArgs, &$armed, $wrapper): void {
                if ($armed) {
                    return;
                }
                $armed = true;
                $this->addAction($hook, $callback, \PHP_INT_MAX, $acceptedArgs);
                \remove_filter($hook, $wrapper, \PHP_INT_MIN);
            });
        };
        Hook::addFilter($hook, $wrapper, \PHP_INT_MIN, 0);
    }

    private function armFilterLast(string $hook, callable $callback, int $acceptedArgs): void
    {
        $armed = false;
        // addActionLast()'s arming, as a filter side effect: the filtered value comes back unchanged.
        $wrapper = function (mixed ...$args) use ($hook, $callback, $acceptedArgs, &$armed, &$wrapper): mixed {
            $this->rescue->run(function () use ($hook, $callback, $acceptedArgs, &$armed, $wrapper): void {
                if ($armed) {
                    return;
                }
                $armed = true;
                $this->addFilterSideEffect($hook, $callback, \PHP_INT_MAX, $acceptedArgs);
                \remove_filter($hook, $wrapper, \PHP_INT_MIN);
            });

            return $args[0];
        };
        Hook::addFilter($hook, $wrapper, \PHP_INT_MIN, 1);
    }

    private function remove(string $hook, callable $callback, int $priority): void
    {
        // Only the entries of this hook and priority go: the same callback may be on other hooks (CoreCollector's).
        $kept = [];
        foreach ($this->registered as $entry) {
            [$name, $at, $original, $wrapper] = $entry;
            if ($name !== $hook || $at !== $priority || $original !== $callback) {
                $kept[] = $entry;

                continue;
            }
            \remove_filter($hook, $wrapper, $priority);
        }
        $this->registered = $kept;
    }

    private function add(string $hook, callable $callback, callable $wrapper, int $priority, int $acceptedArgs): void
    {
        Hook::addFilter($hook, $wrapper, $priority, $acceptedArgs);
        $this->registered[] = [$hook, $priority, $callback, $wrapper];
    }

    private function checkAcceptedArgs(
        string $hook,
        int $acceptedArgs,
        string $kind = 'filter side effect',
        string $reason = 'wp-hook-kit returns the first argument as the filtered value',
    ): void {

        if ($acceptedArgs < 1) {
            throw new InvalidArgumentException(\sprintf(
                'The "%s" %s accepts %d argument(s); it needs at least 1: %s.',
                $hook,
                $kind,
                $acceptedArgs,
                $reason,
            ));
        }
    }
}
