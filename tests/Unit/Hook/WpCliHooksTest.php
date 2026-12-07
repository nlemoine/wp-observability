<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Hook;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Hook\WpCliHooks;
use n5s\WpObservability\Rescue;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Against WP-CLI's real WP_CLI class, autoloaded from the dev dependency: only the real add_hook() replays a
 * hook that already fired, which the seam must not do. No runner is needed: debug() buffers without a logger.
 */
final class WpCliHooksTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // add_hook() and do_hook() describe callbacks with WP_CLI\Utils\describe_callable(), declared in this file,
        // which WP-CLI loads at boot and Composer does not autoload; it only declares functions and constants.
        require_once \dirname(__DIR__, 3) . '/vendor/wp-cli/wp-cli/php/utils.php';
    }

    /** WP_CLI's hooks are static and survive between tests: one name per test. */
    private function hook(string $name): string
    {
        return 'wpobs_test_' . $name . '_' . \bin2hex(\random_bytes(4));
    }

    #[Test]
    public function aCallbackReceivesTheHookArgumentsAndAltersNone(): void
    {
        $hook = $this->hook('arguments');
        $seen = [];
        $fired = (new WpCliHooks(new Rescue()))->addHook($hook, static function (mixed ...$args) use (&$seen): string {
            $seen[] = $args;

            return 'ignored'; // do_hook() would take a non-null return as its new first argument
        });

        $this->assertFalse($fired, 'a hook that never fired');
        $this->assertSame('first', \WP_CLI::do_hook($hook, 'first', 'second'));
        $this->assertSame([['first', 'second']], $seen);
    }

    #[Test]
    public function aHookThatAlreadyFiredIsNotReplayedWhenTheCallbackIsAdded(): void
    {
        $hook = $this->hook('replay');
        \WP_CLI::do_hook($hook, 'before');
        $seen = [];

        $fired = (new WpCliHooks(new Rescue()))->addHook($hook, static function (mixed ...$args) use (&$seen): void {
            $seen[] = $args;
        });
        $this->assertTrue($fired, 'the add reports the hook that already fired');
        $this->assertSame([], $seen, 'WP_CLI::add_hook() replays a hook that fired; the seam does not');

        \WP_CLI::do_hook($hook, 'after');
        $this->assertSame([['after']], $seen, 'the next firing reaches the callback');
    }

    #[Test]
    public function aRequestedReplayRunsTheCallbackWithTheStoredArguments(): void
    {
        $hook = $this->hook('requested');
        $fresh = $this->hook('requested_fresh');
        \WP_CLI::do_hook($hook, 'first', 'second');
        $hooks = new WpCliHooks(new Rescue());
        $seen = [];
        $callback = static function (mixed ...$args) use (&$seen): string {
            $seen[] = $args;

            return 'ignored';
        };

        $this->assertFalse($hooks->addHook($fresh, $callback, true), 'nothing to replay');
        $this->assertSame([], $seen);
        $this->assertTrue($hooks->addHook($hook, $callback, true));
        $this->assertSame([['first', 'second']], $seen, 'the arguments WP-CLI stored');

        $this->assertSame('next', \WP_CLI::do_hook($hook, 'next'));
        $this->assertSame([['first', 'second'], ['next']], $seen, 'the next firing reaches the callback too');
    }

    #[Test]
    public function aThrowingReplayedCallbackIsContained(): void
    {
        $hook = $this->hook('replay_failure');
        \WP_CLI::do_hook($hook, 'value');
        $logger = new TestLogger();

        $fired = (new WpCliHooks(new Rescue($logger)))->addHook($hook, static function (): never {
            throw new \RuntimeException('replay failure');
        }, true);

        $this->assertTrue($fired);
        $this->assertTrue($logger->hasErrorThatContains('replay failure'));
    }

    /** The collector's late boot: its replayed before_run_command callback adds the invoke hooks. */
    #[Test]
    public function aHookAddedFromAReplayedCallbackReportsItsOwnHook(): void
    {
        $outer = $this->hook('outer');
        $inner = $this->hook('inner');
        $fresh = $this->hook('inner_fresh');
        \WP_CLI::do_hook($outer);
        \WP_CLI::do_hook($inner);
        $hooks = new WpCliHooks(new Rescue());
        $reports = [];
        $calls = 0;
        $count = static function () use (&$calls): void {
            ++$calls;
        };

        $fired = $hooks->addHook($outer, static function () use ($hooks, $inner, $fresh, $count, &$reports): void {
            $reports[] = $hooks->addHook($inner, $count);
            $reports[] = $hooks->addHook($fresh, $count);
        }, true);

        $this->assertSame([true, false], $reports);
        $this->assertTrue($fired, 'the inner adds leave the outer one\'s report alone');
        $this->assertSame(0, $calls, 'the inner adds do not replay');
        \WP_CLI::do_hook($inner);
        $this->assertSame(1, $calls, 'the inner add left no add in progress');
    }

    #[Test]
    public function eachAddReportsItsOwnHook(): void
    {
        $fired = $this->hook('fired');
        $fresh = $this->hook('fresh');
        \WP_CLI::do_hook($fired);
        $hooks = new WpCliHooks(new Rescue());
        $callback = static function (): void {
        };

        $this->assertTrue($hooks->addHook($fired, $callback));
        $this->assertFalse($hooks->addHook($fresh, $callback), 'the previous add does not leak into this one');
    }

    #[Test]
    public function aThrowingCallbackIsContained(): void
    {
        $hook = $this->hook('failure');
        $logger = new TestLogger();
        (new WpCliHooks(new Rescue($logger)))->addHook($hook, static function (): never {
            throw new \RuntimeException('callback failure');
        });

        $this->assertSame('value', \WP_CLI::do_hook($hook, 'value'));
        $this->assertTrue($logger->hasErrorThatContains('callback failure'));
    }

    #[Test]
    public function aCallbackAddedWhileTheHookFiresWaitsForTheNextFiring(): void
    {
        $hook = $this->hook('nested');
        $hooks = new WpCliHooks(new Rescue());
        $seen = [];
        $added = false;
        $fired = null;
        $hooks->addHook($hook, static function () use ($hooks, $hook, &$seen, &$added, &$fired): void {
            if ($added) {
                return;
            }
            $added = true;
            $fired = $hooks->addHook($hook, static function (mixed ...$args) use (&$seen): void {
                $seen[] = $args;
            });
        });

        \WP_CLI::do_hook($hook, 'first');
        $this->assertSame([], $seen, 'do_hook() marked the hook as fired: the add replays it, the seam skips the replay');
        $this->assertTrue($fired);
        \WP_CLI::do_hook($hook, 'second');
        $this->assertSame([['second']], $seen);
    }
}
