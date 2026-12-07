<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Hook;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Rescue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class WpHookKitHooksTest extends TestCase
{
    /** wp-hook-kit writes $wp_filter even without WordPress; under the Mantle bootstrap it is live for the whole process. */
    private mixed $filters = null;

    public static function setUpBeforeClass(): void
    {
        // Without WordPress, the armings fired by hand remove themselves through this remove_filter().
        require_once __DIR__ . '/../../Support/stubs/plugin.php';
    }

    protected function setUp(): void
    {
        $this->filters = $GLOBALS['wp_filter'] ?? null;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wp_filter']);
        if ($this->filters !== null) {
            $GLOBALS['wp_filter'] = $this->filters;
        }
    }

    #[Test]
    public function aFilterSideEffectNeedsAtLeastOneArgument(): void
    {
        $this->expectException(InvalidArgumentException::class);

        // The check runs before any wp-hook-kit call, so no WordPress is needed. Under rethrow the misuse comes out.
        (new WpHookKitHooks(new Rescue(rethrow: true)))->addFilterSideEffect('x', static fn (): null => null, 10, 0);
    }

    #[Test]
    public function aMisuseOfTheSeamIsLoggedNotThrownIntoTheCaller(): void
    {
        $logger = new TestLogger();
        $hooks = new WpHookKitHooks(new Rescue($logger));

        $hooks->addFilterSideEffect('wpobs_misuse_filter', static fn (): null => null, 10, 0);
        $hooks->addFilterSideEffectLast('wpobs_misuse_last', static fn (): null => null, 0);

        $this->assertTrue($logger->hasErrorThatContains('needs at least 1'));
        $this->assertSame([], $this->callbacks('wpobs_misuse_filter', 10), 'nothing registered');
        $this->assertSame([], $this->callbacks('wpobs_misuse_last', \PHP_INT_MIN));
    }

    #[Test]
    public function aFilterSideEffectWithTheDefaultOrOneArgumentIsRegistered(): void
    {
        $seen = [];
        $hooks = new WpHookKitHooks(new Rescue());
        $listener = static function (mixed $value) use (&$seen): void {
            $seen[] = $value;
        };

        $hooks->addFilterSideEffect('wp_observability_test_default', $listener);
        $hooks->addFilterSideEffect('wp_observability_test_one', $listener, 10, 1);

        foreach (['wp_observability_test_default', 'wp_observability_test_one'] as $hook) {
            $registered = $this->registered($hook);
            $this->assertSame(1, $registered['accepted_args']);
            $this->assertSame('value', $registered['function']('value'), 'the filtered value passes through');
        }
        $this->assertSame(['value', 'value'], $seen);
    }

    #[Test]
    public function anActionWithTheDefaultsIsRegisteredLikeAddAction(): void
    {
        // add_action()'s defaults: priority 10, one argument.
        (new WpHookKitHooks(new Rescue()))->addAction('wp_observability_test_action_default', static function (): void {
        });

        $this->assertSame(1, $this->registered('wp_observability_test_action_default')['accepted_args']);
    }

    #[Test]
    public function aFailingCallbackIsContainedByTheRescue(): void
    {
        $logger = new TestLogger();
        $rescue = new Rescue($logger);
        $hooks = new WpHookKitHooks($rescue);
        $failing = static function (): never {
            throw new \RuntimeException('hook failure');
        };
        $hooks->addAction('wp_observability_test_action', $failing, 10, 0);
        $hooks->addFilterSideEffect('wp_observability_test_filter', $failing);

        $this->assertNull($this->registered('wp_observability_test_action')['function']());
        // wp-hook-kit's side-effect wrapper around the rescued callback: the filtered value comes back unchanged.
        $this->assertSame('value', $this->registered('wp_observability_test_filter')['function']('value'));

        $this->assertCount(1, $logger->records, 'the first failure is logged, the second one counted');
        $this->assertTrue($logger->hasErrorThatContains('hook failure'));
        $rescue->reportDropped();
        $this->assertTrue($logger->hasWarning('[wp-observability] 1 further failure(s) dropped in this request.'));
    }

    #[Test]
    public function aFailingLastCallbackIsContainedByTheRescue(): void
    {
        $logger = new TestLogger();
        $rescue = new Rescue($logger);
        $hooks = new WpHookKitHooks($rescue);
        $failing = static function (): never {
            throw new \RuntimeException('last hook failure');
        };
        $hooks->addActionLast('wp_observability_test_last_failing_action', $failing, 0);
        $hooks->addFilterSideEffectLast('wp_observability_test_last_failing_filter', $failing);
        // The armings run when the hooks start: each adds its callback at PHP_INT_MAX.
        $this->registered('wp_observability_test_last_failing_action', \PHP_INT_MIN)['function']();
        $this->registered('wp_observability_test_last_failing_filter', \PHP_INT_MIN)['function']('value');

        $this->assertNull($this->registered('wp_observability_test_last_failing_action', \PHP_INT_MAX)['function']());
        $this->assertSame('value', $this->registered('wp_observability_test_last_failing_filter', \PHP_INT_MAX)['function']('value'), 'the filtered value comes back unchanged');

        $this->assertCount(1, $logger->records, 'the first failure is logged, the second one counted');
        $this->assertTrue($logger->hasErrorThatContains('last hook failure'));
        $rescue->reportDropped();
        $this->assertTrue($logger->hasWarning('[wp-observability] 1 further failure(s) dropped in this request.'));
    }

    #[Test]
    public function theLastVariantsRegisterTheirArmingFirstAndItLeavesOnceItHasArmed(): void
    {
        $hooks = new WpHookKitHooks(new Rescue());
        $hooks->addActionLast('wp_observability_test_last_action', static function (): void {
        }, 0);
        $hooks->addFilterSideEffectLast('wp_observability_test_last_filter', static function (): void {
        }, 3);

        $this->assertSame(0, $this->registered('wp_observability_test_last_action', \PHP_INT_MIN)['accepted_args']);
        $this->assertSame(1, $this->registered('wp_observability_test_last_filter', \PHP_INT_MIN)['accepted_args']);
        $action = $this->registered('wp_observability_test_last_action', \PHP_INT_MIN)['function'];
        $filter = $this->registered('wp_observability_test_last_filter', \PHP_INT_MIN)['function'];

        // Each arming called twice, as an outer firing still holding it after a nested one would: one callback at
        // PHP_INT_MAX, with the caller's accepted arguments, and the arming gone from PHP_INT_MIN.
        $action();
        $action();
        $this->assertSame('value', $filter('value'), 'the arming leaves the filtered value alone');
        $this->assertSame('value', $filter('value'));
        foreach (['wp_observability_test_last_action', 'wp_observability_test_last_filter'] as $hook) {
            $this->assertSame([], $this->callbacks($hook, \PHP_INT_MIN), $hook);
        }
        $this->assertSame(0, $this->registered('wp_observability_test_last_action', \PHP_INT_MAX)['accepted_args']);
        $this->assertSame(3, $this->registered('wp_observability_test_last_filter', \PHP_INT_MAX)['accepted_args']);
        $this->assertSame('value', $this->registered('wp_observability_test_last_filter', \PHP_INT_MAX)['function']('value', 'b', 'c'), 'the armed side effect leaves the filtered value alone');
    }

    #[Test]
    public function anArmingLeavesTheOtherCallbacksOfItsPriority(): void
    {
        $hooks = new WpHookKitHooks(new Rescue());
        $other = static function (): void {
        };
        $hooks->addAction('wp_observability_test_last_shared', $other, \PHP_INT_MIN, 0);
        $hooks->addActionLast('wp_observability_test_last_shared', static function (): void {
        }, 0);
        $hooks->addAction('wp_observability_test_last_shared', $other, \PHP_INT_MIN, 0);

        $this->callbacks('wp_observability_test_last_shared', \PHP_INT_MIN)[1]['function']();

        $this->assertCount(2, $this->callbacks('wp_observability_test_last_shared', \PHP_INT_MIN), 'the arming went, the two other callbacks stay');
        $this->assertCount(1, $this->callbacks('wp_observability_test_last_shared', \PHP_INT_MAX));
    }

    #[Test]
    public function aLastFilterSideEffectNeedsAtLeastOneArgument(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new WpHookKitHooks(new Rescue(rethrow: true)))->addFilterSideEffectLast('x', static fn (): null => null, 0);
    }

    #[Test]
    public function aFilterReturnsTheCallbacksValueWithItsArguments(): void
    {
        $hooks = new WpHookKitHooks(new Rescue(rethrow: true));
        $hooks->addFilter('wpobs_filter_default', static fn (string $value): string => $value . '+ours');
        $hooks->addFilter('wpobs_filter_three', static fn (string $value, string $b, string $c): string => $value . $b . $c, 5, 3);

        $default = $this->registered('wpobs_filter_default');
        $three = $this->registered('wpobs_filter_three', 5);

        $this->assertSame(1, $default['accepted_args'], 'add_filter()\'s defaults: priority 10, one argument');
        $this->assertSame('v+ours', $default['function']('v'));
        $this->assertSame(3, $three['accepted_args']);
        $this->assertSame('abc', $three['function']('a', 'b', 'c'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function returnedValues(): iterable
    {
        yield 'null' => [null];
        yield 'false' => [false];
        yield 'an empty array' => [[]];
        yield 'a list holding null' => [[null]];
    }

    #[Test]
    #[DataProvider('returnedValues')]
    public function aFilterReturningAFalsyValueIsNotTakenForAFailure(mixed $returned): void
    {
        $logger = new TestLogger();
        (new WpHookKitHooks(new Rescue($logger)))->addFilter('wpobs_filter_falsy', static fn (): mixed => $returned);

        $this->assertSame($returned, $this->registered('wpobs_filter_falsy')['function']('given'));
        $this->assertSame([], $logger->records);
    }

    #[Test]
    public function aFailingFilterPassesTheGivenValueThroughAndIsContainedByTheRescue(): void
    {
        $logger = new TestLogger();
        $rescue = new Rescue($logger);
        $hooks = new WpHookKitHooks($rescue);
        $failing = static function (): never {
            throw new \RuntimeException('filter failure');
        };
        $hooks->addFilter('wpobs_filter_failing', $failing, 10, 2);

        $filter = $this->registered('wpobs_filter_failing')['function'];

        $this->assertSame(['headers' => []], $filter(['headers' => []], 'https://example.org/'));
        $this->assertNull($filter(null, 'x'), 'a given null passes through as null');
        $this->assertCount(1, $logger->records, 'the first failure is logged, the second one counted');
        $this->assertTrue($logger->hasErrorThatContains('filter failure'));
        $rescue->reportDropped();
        $this->assertTrue($logger->hasWarning('[wp-observability] 1 further failure(s) dropped in this request.'));
    }

    #[Test]
    public function aFailingFilterIsRethrownUnderRethrow(): void
    {
        (new WpHookKitHooks(new Rescue(rethrow: true)))->addFilter('wpobs_filter_rethrown', static function (): never {
            throw new \RuntimeException('rethrown filter failure');
        });

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('rethrown filter failure');

        $this->registered('wpobs_filter_rethrown')['function']('v');
    }

    #[Test]
    public function aFilterNeedsAtLeastOneArgument(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "wpobs_filter_none" filter accepts 0 argument(s); it needs at least 1: the given value passes through when the callback fails.');

        (new WpHookKitHooks(new Rescue(rethrow: true)))->addFilter('wpobs_filter_none', static fn (): null => null, 10, 0);
    }

    #[Test]
    public function aFilterMisuseIsLoggedAndRegistersNothing(): void
    {
        $logger = new TestLogger();

        (new WpHookKitHooks(new Rescue($logger)))->addFilter('wpobs_filter_misuse', static fn (): null => null, 10, -1);

        $this->assertTrue($logger->hasErrorThatContains('The "wpobs_filter_misuse" filter accepts -1 argument(s); it needs at least 1'));
        $this->assertSame([], $this->callbacks('wpobs_filter_misuse', 10));
    }

    #[Test]
    public function aFilterSideEffectMisuseKeepsItsOwnMessage(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "wpobs_side_effect_none" filter side effect accepts 0 argument(s); it needs at least 1: wp-hook-kit returns the first argument as the filtered value.');

        (new WpHookKitHooks(new Rescue(rethrow: true)))->addFilterSideEffect('wpobs_side_effect_none', static fn (): null => null, 10, 0);
    }

    #[Test]
    public function aRemovedFilterLeavesTheHook(): void
    {
        $hooks = new WpHookKitHooks(new Rescue(rethrow: true));
        $filter = static fn (mixed $value): mixed => $value;
        $hooks->addFilter('wpobs_filter_removed', $filter, \PHP_INT_MAX);

        $hooks->removeFilter('wpobs_filter_removed', $filter, \PHP_INT_MAX);

        $this->assertSame([], $this->callbacks('wpobs_filter_removed', \PHP_INT_MAX));
    }

    /** @return array{function: callable, accepted_args: int} the single callback of the hook at $priority */
    private function registered(string $hook, int $priority = 10): array
    {
        $callbacks = $this->callbacks($hook, $priority);
        $this->assertCount(1, $callbacks);

        return $callbacks[0];
    }

    /** @return list<array{function: callable, accepted_args: int}> the callbacks of the hook at $priority, none when it has none */
    private function callbacks(string $hook, int $priority): array
    {
        $registered = $GLOBALS['wp_filter'][$hook] ?? [];
        // Under the Mantle bootstrap add_filter() builds a WP_Hook; without WordPress wp-hook-kit writes the array.
        $byPriority = $registered instanceof \WP_Hook ? $registered->callbacks : $registered;
        $this->assertIsArray($byPriority);
        $callbacks = $byPriority[$priority] ?? [];
        $this->assertIsArray($callbacks);

        /** @var list<array{function: callable, accepted_args: int}> */
        return \array_values($callbacks);
    }
}
