<?php

declare(strict_types=1);

namespace n5s\WpObservability;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The boundary between WordPress and package code: the model throws on misuse by design, and
 * nothing may escape into the site. Named after Laravel's rescue() helper. One instance per
 * request; it carries the "first failure logged, the rest counted" state.
 */
final class Rescue
{
    private bool $reported = false;

    private int $dropped = 0;

    public function __construct(
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly bool $rethrow = false,
    ) {
    }

    /**
     * Runs the callback now; null when it failed (unless rethrow is on). It catches the failure itself, as wrap()'s
     * closure does: the boot and the final step run through it many times, so no closure is built per call.
     *
     * @template T
     * @param callable(): T $callback
     * @return T|null
     */
    public function run(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (\Throwable $throwable) {
            return $this->fail($throwable);
        }
    }

    /**
     * Returns a callback that behaves like run() when invoked, forwarding its arguments. Named
     * arguments are forwarded; by-reference ones are not (no hook callback needs them). One closure
     * that catches the failure itself: hook callbacks run on every firing, so no closure is built
     * per call.
     *
     * @template T
     * @param callable(mixed...): T $callback
     * @return \Closure(mixed...): (T|null)
     */
    public function wrap(callable $callback): \Closure
    {
        return function (mixed ...$args) use ($callback): mixed {
            try {
                return $callback(...$args);
            } catch (\Throwable $throwable) {
                return $this->fail($throwable);
            }
        };
    }

    /**
     * What run() and a wrapped callback do with a failure: reported, then thrown again under rethrow, else null.
     *
     * @throws \Throwable the failure itself, under rethrow
     */
    private function fail(\Throwable $throwable): null
    {
        $this->report($throwable);
        if ($this->rethrow) {
            throw $throwable;
        }

        return null;
    }

    /** One summary line for the failures that were counted but not logged. Call last. */
    public function reportDropped(): void
    {
        if ($this->dropped === 0) {
            return;
        }
        $dropped = $this->dropped;
        $this->dropped = 0;
        $this->warning(\sprintf('[wp-observability] %d further failure(s) dropped in this request.', $dropped), ['count' => $dropped]);
    }

    /**
     * A PSR-3 warning that a failing logger cannot turn into a failure: the boot logs its configuration
     * warnings through here, before WordPress loads, where an escaping exception would reach wp-config.php.
     * Never rethrown, whatever the rethrow option says.
     *
     * @param array<mixed> $context
     */
    public function warning(string $message, array $context = []): void
    {
        try {
            $this->logger->warning($message, $context);
        } catch (\Throwable) {
            // A failing logger has nowhere to be reported (Monolog rethrows handler failures): dropped on purpose.
        }
    }

    /**
     * A PSR-3 error the package tells by itself, outside the first-failure rule: an export that did not go through
     * is the state of the site's surroundings, not a failure of package code. Logged every time it is called, never
     * counted, never rethrown; a failing logger cannot turn it into a failure.
     *
     * @param array<mixed> $context
     */
    public function error(string $message, array $context = []): void
    {
        try {
            $this->logger->error($message, $context);
        } catch (\Throwable) {
            // A failing logger has nowhere to be reported (Monolog rethrows handler failures): dropped on purpose.
        }
    }

    private function report(\Throwable $throwable): void
    {
        if ($this->reported) {
            ++$this->dropped;

            return;
        }
        $this->reported = true;
        try {
            // The message is built here, not through PSR-3 placeholders: interpolation is optional in
            // PSR-3 and several loggers (and the test logger) store the raw template.
            $this->logger->error(
                \sprintf('[wp-observability] %s: %s in %s:%d', $throwable::class, $throwable->getMessage(), $throwable->getFile(), $throwable->getLine()),
                ['exception' => $throwable],
            );
        } catch (\Throwable) {
            // A failing logger has nowhere to be reported (Monolog rethrows handler failures): dropped on purpose.
        }
    }
}
