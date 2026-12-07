<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Support;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingCliHooks;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RecordingCliHooksTest extends TestCase
{
    #[Test]
    public function itFiresInRegistrationOrderWithTheArguments(): void
    {
        $hooks = new RecordingCliHooks();
        $seen = [];
        $hooks->addHook('before_run_command', static function (mixed ...$args) use (&$seen): void {
            $seen[] = ['first', $args];
        });
        $hooks->addHook('before_run_command', static function (mixed ...$args) use (&$seen): void {
            $seen[] = ['second', $args];
        });

        $hooks->fire('before_run_command', ['post', 'list'], [], []);

        $this->assertSame([['first', [['post', 'list'], [], []]], ['second', [['post', 'list'], [], []]]], $seen);
        $this->assertTrue($hooks->has('before_run_command'));
        $this->assertFalse($hooks->has('after_invoke:post list'));
    }

    #[Test]
    public function aCallbackAddedWhileFiringWaitsForTheNextFiring(): void
    {
        $hooks = new RecordingCliHooks();
        $count = 0;
        $fired = [];
        $hooks->addHook('x', static function () use ($hooks, &$count, &$fired): void {
            $fired[] = $hooks->addHook('x', static function () use (&$count): void {
                ++$count;
            });
        });

        $hooks->fire('x');
        $this->assertSame(0, $count);
        $this->assertSame([true], $fired, 'the hook counts as fired before its callbacks run, as in WP_CLI::do_hook()');
        $hooks->fire('x');
        $this->assertSame(1, $count);
    }

    #[Test]
    public function addingReportsWhetherTheHookAlreadyFiredWithoutReplayingIt(): void
    {
        $hooks = new RecordingCliHooks();
        $calls = 0;
        $callback = static function () use (&$calls): void {
            ++$calls;
        };

        $this->assertFalse($hooks->addHook('before_run_command', $callback));
        $hooks->fire('before_invoke:post list', 'post list');
        $this->assertTrue($hooks->addHook('before_invoke:post list', $callback));
        $this->assertFalse($hooks->addHook('after_invoke:post list', $callback), 'another hook has not fired');
        $this->assertSame(0, $calls, 'no replay');
    }

    #[Test]
    public function aRequestedReplayRunsTheCallbackWithTheLastArguments(): void
    {
        $hooks = new RecordingCliHooks();
        $seen = [];
        $callback = static function (mixed ...$args) use (&$seen): void {
            $seen[] = $args;
        };

        $this->assertFalse($hooks->addHook('before_invoke:post list', $callback, true), 'nothing to replay');
        $hooks->fire('before_run_command', ['help'], [], []);
        $hooks->fire('before_run_command', ['post', 'list'], ['format' => 'ids'], []);
        $this->assertTrue($hooks->addHook('before_run_command', $callback, true));
        $this->assertSame([[['post', 'list'], ['format' => 'ids'], []]], $seen);

        $hooks->fire('before_run_command', ['cache', 'flush'], [], []);
        $this->assertSame([['cache', 'flush'], [], []], $seen[1], 'stored for the next firings too');
    }

    #[Test]
    public function withARescueEveryCallbackIsContained(): void
    {
        $logger = new TestLogger();
        $hooks = new RecordingCliHooks(new Rescue($logger));
        $hooks->fire('before_run_command', ['post', 'list'], [], []);
        $failure = static function (): never {
            throw new \RuntimeException('callback failure');
        };

        $this->assertTrue($hooks->addHook('before_run_command', $failure, true));
        $hooks->fire('before_run_command', ['post', 'list'], [], []);

        $this->assertTrue($logger->hasErrorThatContains('callback failure'));
    }
}
