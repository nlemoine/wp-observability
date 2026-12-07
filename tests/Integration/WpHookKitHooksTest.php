<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use ColinODell\PsrTestLogger\TestLogger;
use Mantle\Testkit\TestCase;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Rescue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/** The *Last() methods against the real WP_Hook: after the callbacks a plugin added at PHP_INT_MAX. */
final class WpHookKitHooksTest extends TestCase
{
    #[Test]
    public function aLastActionRunsAfterAPluginCallbackAtTheLastPriority(): void
    {
        $order = [];
        (new WpHookKitHooks(new Rescue(rethrow: true)))->addActionLast('wpobs_last_action', static function () use (&$order): void {
            $order[] = 'ours';
        }, 0);
        \add_action('wpobs_last_action', static function () use (&$order): void {
            $order[] = 'plugin';
        }, \PHP_INT_MAX);

        \do_action('wpobs_last_action');
        \do_action('wpobs_last_action');

        $this->assertSame(['plugin', 'ours', 'plugin', 'ours'], $order);
    }

    #[Test]
    public function aLastActionIsArmedOnceSoACallbackAddedAtTheLastPriorityAfterTheFirstFiringRunsAfterIt(): void
    {
        $order = [];
        (new WpHookKitHooks(new Rescue(rethrow: true)))->addActionLast('wpobs_last_action_armed', static function () use (&$order): void {
            $order[] = 'ours';
        }, 0);

        \do_action('wpobs_last_action_armed');
        \add_action('wpobs_last_action_armed', static function () use (&$order): void {
            $order[] = 'plugin';
        }, \PHP_INT_MAX);
        \do_action('wpobs_last_action_armed');

        $this->assertSame(['ours', 'ours', 'plugin'], $order);
    }

    #[Test]
    public function aLastFilterSideEffectSeesTheFinalValueAndLeavesIt(): void
    {
        $seen = null;
        (new WpHookKitHooks(new Rescue(rethrow: true)))->addFilterSideEffectLast('wpobs_last_filter', static function (mixed $value) use (&$seen): void {
            $seen = $value;
        }, 1);
        \add_filter('wpobs_last_filter', static fn (string $value): string => $value . '+plugin', \PHP_INT_MAX);

        $this->assertSame('v+plugin', \apply_filters('wpobs_last_filter', 'v'));
        $this->assertSame('v+plugin', $seen);
    }

    #[Test]
    public function theLastVariantsTakeOneArgumentByDefaultAndAreArmedOnce(): void
    {
        $seen = [];
        $hooks = new WpHookKitHooks(new Rescue(rethrow: true));
        $listener = static function (mixed ...$arguments) use (&$seen): void {
            $seen[] = $arguments;
        };
        $hooks->addActionLast('wpobs_last_action_default', $listener);
        $hooks->addFilterSideEffectLast('wpobs_last_filter_default', $listener);

        \do_action('wpobs_last_action_default', 'a', 'extra');
        \do_action('wpobs_last_action_default', 'b', 'extra');
        \apply_filters('wpobs_last_filter_default', 'v', 'extra');
        \apply_filters('wpobs_last_filter_default', 'w', 'extra');

        $this->assertSame([['a'], ['b'], ['v'], ['w']], $seen, 'one argument each, one callback per firing');
    }

    /** @return list<int> the priorities of the hook, as WP_Hook holds them */
    private function priorities(string $hook): array
    {
        $registered = $GLOBALS['wp_filter'][$hook] ?? null;
        $this->assertInstanceOf(\WP_Hook::class, $registered);

        return \array_keys($registered->callbacks);
    }

    #[Test]
    public function theArmingLeavesItsHookAtTheFirstFiring(): void
    {
        $hooks = new WpHookKitHooks(new Rescue(rethrow: true));
        $hooks->addActionLast('wpobs_arming_action', static function (): void {
        }, 0);
        $hooks->addFilterSideEffectLast('wpobs_arming_filter', static function (): void {
        });
        $this->assertSame([\PHP_INT_MIN], $this->priorities('wpobs_arming_action'));
        $this->assertSame([\PHP_INT_MIN], $this->priorities('wpobs_arming_filter'));

        \do_action('wpobs_arming_action');
        $this->assertSame('v', \apply_filters('wpobs_arming_filter', 'v'));

        // WP_Hook leaves no empty priority behind.
        $this->assertSame([\PHP_INT_MAX], $this->priorities('wpobs_arming_action'));
        $this->assertSame([\PHP_INT_MAX], $this->priorities('wpobs_arming_filter'));
        $this->assertSame('w', \apply_filters('wpobs_arming_filter', 'w'));
    }

    #[Test]
    public function twoLastCallbacksRunInRegistrationOrderAfterAPluginCallbackAtTheLastPriority(): void
    {
        $order = [];
        $hooks = new WpHookKitHooks(new Rescue(rethrow: true));
        \add_action('wpobs_last_two', static function () use (&$order): void {
            $order[] = 'plugin';
        }, \PHP_INT_MAX);
        foreach (['first', 'second'] as $name) {
            $hooks->addActionLast('wpobs_last_two', static function () use (&$order, $name): void {
                $order[] = $name;
            }, 0);
        }

        \do_action('wpobs_last_two');
        \do_action('wpobs_last_two');

        $this->assertSame(['plugin', 'first', 'second', 'plugin', 'first', 'second'], $order);
    }

    #[Test]
    public function aPluginCallbackAddedAtTheLastPriorityAfterTheFirstFiringRunsAfterTwoLastCallbacks(): void
    {
        $order = [];
        $hooks = new WpHookKitHooks(new Rescue(rethrow: true));
        foreach (['first', 'second'] as $name) {
            $hooks->addFilterSideEffectLast('wpobs_last_two_late', static function () use (&$order, $name): void {
                $order[] = $name;
            });
        }

        \apply_filters('wpobs_last_two_late', 'v');
        \add_filter('wpobs_last_two_late', static function (string $value) use (&$order): string {
            $order[] = 'plugin';

            return $value;
        }, \PHP_INT_MAX);
        \apply_filters('wpobs_last_two_late', 'v');

        $this->assertSame(['first', 'second', 'first', 'second', 'plugin'], $order);
    }

    #[Test]
    public function aFiringNestedInALaterPriorityRunsTheLastCallbackOnceInEachFiring(): void
    {
        $order = [];
        $depth = 0;
        (new WpHookKitHooks(new Rescue(rethrow: true)))->addFilterSideEffectLast('wpobs_last_nested', static function (mixed $value) use (&$order): void {
            $order[] = 'ours:' . (\is_string($value) ? $value : '');
        });
        // The arming empties PHP_INT_MIN while the outer firing runs it; the nested firing starts at priority 10.
        \add_filter('wpobs_last_nested', static function (string $value) use (&$order, &$depth): string {
            $order[] = 'plugin:' . $value;
            if ($depth === 0) {
                ++$depth;
                \apply_filters('wpobs_last_nested', 'nested');
            }

            return $value . '+plugin';
        });

        $this->assertSame('outer+plugin', \apply_filters('wpobs_last_nested', 'outer'));
        $this->assertSame('again+plugin', \apply_filters('wpobs_last_nested', 'again'));

        $this->assertSame(['plugin:outer', 'plugin:nested', 'ours:nested+plugin', 'ours:outer+plugin', 'plugin:again', 'ours:again+plugin'], $order);
        $this->assertSame([10, \PHP_INT_MAX], $this->priorities('wpobs_last_nested'));
    }

    #[Test]
    public function aFiringNestedInACallbackAtTheFirstPriorityArmsOnce(): void
    {
        $order = [];
        $depth = 0;
        // Before the arming at PHP_INT_MIN: the outer firing runs a copy of that priority, the arming still in it after
        // the nested firing has armed and removed it.
        \add_action('wpobs_last_nested_first', static function () use (&$order, &$depth): void {
            $order[] = 'plugin';
            if ($depth === 0) {
                ++$depth;
                \do_action('wpobs_last_nested_first');
            }
        }, \PHP_INT_MIN);
        (new WpHookKitHooks(new Rescue(rethrow: true)))->addActionLast('wpobs_last_nested_first', static function () use (&$order): void {
            $order[] = 'ours';
        }, 0);

        \do_action('wpobs_last_nested_first');
        \do_action('wpobs_last_nested_first');

        $this->assertSame(['plugin', 'plugin', 'ours', 'ours', 'plugin', 'ours'], $order, 'one last callback, run once per firing');
    }

    #[Test]
    public function aLastCallbackRegisteredWhileItsHookRunsTakesEffectFromItsNextFiring(): void
    {
        $order = [];
        $hooks = new WpHookKitHooks(new Rescue(rethrow: true));
        $isRegistered = false;
        \add_action('wpobs_last_registered_late', static function () use (&$order, &$isRegistered, $hooks): void {
            $order[] = 'plugin';
            if ($isRegistered) {
                return;
            }
            $isRegistered = true;
            $hooks->addActionLast('wpobs_last_registered_late', static function () use (&$order): void {
                $order[] = 'ours';
            }, 0);
        });

        \do_action('wpobs_last_registered_late');
        \do_action('wpobs_last_registered_late');

        $this->assertSame(['plugin', 'plugin', 'ours'], $order);
    }

    #[Test]
    public function aRemovedActionOrSideEffectNoLongerRunsAndTheOthersStay(): void
    {
        $seen = [];
        $hooks = new WpHookKitHooks(new Rescue(rethrow: true));
        $removed = static function (mixed $value = null) use (&$seen): void {
            $seen[] = 'removed';
        };
        $hooks->addAction('wpobs_removed_action', $removed, 5, 0);
        $hooks->addAction('wpobs_removed_action', $removed, 6, 0);
        $hooks->addFilterSideEffect('wpobs_removed_filter', $removed, \PHP_INT_MIN);
        $hooks->addAction('wpobs_removed_action', static function () use (&$seen): void {
            $seen[] = 'kept';
        }, 5, 0);

        $hooks->removeFilter('wpobs_removed_action', $removed, 5);
        $hooks->removeFilter('wpobs_removed_filter', $removed, \PHP_INT_MIN);
        $hooks->removeFilter('wpobs_removed_filter', static function (): void {
        }, \PHP_INT_MIN);
        \do_action('wpobs_removed_action');

        $this->assertSame(['kept', 'removed'], $seen, 'the one at priority 6 stays');
        $this->assertFalse(\has_filter('wpobs_removed_filter'), 'remove_filter() unset the emptied hook');
        $this->assertSame('v', \apply_filters('wpobs_removed_filter', 'v'));
        $this->assertSame(['kept', 'removed'], $seen);
    }

    #[Test]
    public function aRemovalLeavesTheSameCallbackOnAnotherHookAtTheSamePriority(): void
    {
        $seen = [];
        $hooks = new WpHookKitHooks(new Rescue(rethrow: true));
        $callback = static function () use (&$seen): void {
            $seen[] = 'ran';
        };
        $hooks->addAction('wpobs_removal_one', $callback, 7, 0);
        $hooks->addAction('wpobs_removal_two', $callback, 7, 0);

        $hooks->removeFilter('wpobs_removal_one', $callback, 7);
        \do_action('wpobs_removal_one');
        \do_action('wpobs_removal_two');

        $this->assertSame(['ran'], $seen);
    }

    #[Test]
    public function aRemovalDefaultsToPriorityTen(): void
    {
        $hooks = new WpHookKitHooks(new Rescue(rethrow: true));
        $callback = static function (): void {
        };
        $hooks->addAction('wpobs_removal_default', $callback);

        $hooks->removeFilter('wpobs_removal_default', $callback);

        $this->assertFalse(\has_action('wpobs_removal_default'));
    }

    /** @return iterable<string, array{\Closure(WpHookKitHooks, callable): void}> each registration that ends in add_filter() or remove_filter() */
    public static function registrations(): iterable
    {
        yield 'addAction()' => [static function (WpHookKitHooks $hooks, callable $callback): void {
            $hooks->addAction('wpobs_broken', $callback);
        },];
        yield 'addFilter()' => [static function (WpHookKitHooks $hooks, callable $callback): void {
            $hooks->addFilter('wpobs_broken', $callback);
        },];
        yield 'addActionLast()' => [static function (WpHookKitHooks $hooks, callable $callback): void {
            $hooks->addActionLast('wpobs_broken', $callback);
        },];
        yield 'removeFilter()' => [static function (WpHookKitHooks $hooks, callable $callback): void {
            $hooks->removeFilter('wpobs_broken', $callback);
        },];
    }

    /** @param \Closure(WpHookKitHooks, callable): void $register */
    #[Test]
    #[DataProvider('registrations')]
    public function aFailingRegistrationIsLoggedNotThrownIntoTheCaller(\Closure $register): void
    {
        $logger = new TestLogger();
        $hooks = new WpHookKitHooks(new Rescue($logger));
        $callback = static function (): void {
        };
        // Registered before the hook breaks, so that the removal has an entry to remove.
        $hooks->addAction('wpobs_broken', $callback);
        // What a plugin overwriting $wp_filter leaves: WordPress calls a method on it and fails.
        $GLOBALS['wp_filter']['wpobs_broken'] = 'broken';

        try {
            $register($hooks, $callback);
        } finally {
            unset($GLOBALS['wp_filter']['wpobs_broken']);
        }

        $this->assertTrue($logger->hasErrorThatContains('on string'));
    }

    #[Test]
    public function aFilterChangesTheValueBetweenThePluginsCallbacks(): void
    {
        $hooks = new WpHookKitHooks(new Rescue(rethrow: true));
        \add_filter('wpobs_filter_chain', static fn (string $value): string => $value . '+before', 5);
        $hooks->addFilter('wpobs_filter_chain', static fn (string $value, string $extra): string => $value . '+ours(' . $extra . ')', 10, 2);
        \add_filter('wpobs_filter_chain', static fn (string $value): string => $value . '+after', 20);

        $this->assertSame('v+before+ours(x)+after', \apply_filters('wpobs_filter_chain', 'v', 'x'));
    }

    #[Test]
    public function aFailingFilterHandsTheGivenValueToTheNextCallback(): void
    {
        $logger = new TestLogger();
        $hooks = new WpHookKitHooks(new Rescue($logger));
        \add_filter('wpobs_filter_failing', static fn (array $args): array => $args + ['before' => true], 5);
        $hooks->addFilter('wpobs_filter_failing', static function (array $args): never {
            throw new \RuntimeException('filter failure');
        });
        \add_filter('wpobs_filter_failing', static fn (array $args): array => $args + ['after' => true], 20);

        $this->assertSame(['headers' => [], 'before' => true, 'after' => true], \apply_filters('wpobs_filter_failing', ['headers' => []]));
        $this->assertTrue($logger->hasErrorThatContains('filter failure'));
    }

    #[Test]
    public function aRemovedFilterNoLongerChangesTheValue(): void
    {
        $hooks = new WpHookKitHooks(new Rescue(rethrow: true));
        $filter = static fn (string $value): string => $value . '+ours';
        $hooks->addFilter('wpobs_filter_removed', $filter, \PHP_INT_MAX);
        $this->assertSame('v+ours', \apply_filters('wpobs_filter_removed', 'v'));

        $hooks->removeFilter('wpobs_filter_removed', $filter, \PHP_INT_MAX);

        $this->assertFalse(\has_filter('wpobs_filter_removed'));
        $this->assertSame('v', \apply_filters('wpobs_filter_removed', 'v'));
    }

    #[Test]
    public function oneCallbackOnSeveralHooksIsRemovedFromEachInTurn(): void
    {
        $seen = [];
        $hooks = new WpHookKitHooks(new Rescue(rethrow: true));
        $callback = static function () use (&$seen): void {
            $seen[] = 'ran';
        };
        foreach (['wpobs_turn_one', 'wpobs_turn_two', 'wpobs_turn_three'] as $hook) {
            $hooks->addAction($hook, $callback, \PHP_INT_MIN, 0);
        }

        $hooks->removeFilter('wpobs_turn_one', $callback, \PHP_INT_MIN);
        $hooks->removeFilter('wpobs_turn_one', $callback, \PHP_INT_MIN);
        $hooks->removeFilter('wpobs_turn_two', $callback, 10);
        $hooks->removeFilter('wpobs_turn_two', $callback, \PHP_INT_MIN);
        \do_action('wpobs_turn_one');
        \do_action('wpobs_turn_two');
        \do_action('wpobs_turn_three');

        $this->assertSame(['ran'], $seen, 'still on the third hook only');
        $hooks->removeFilter('wpobs_turn_three', $callback, \PHP_INT_MIN);
        $this->assertFalse(\has_action('wpobs_turn_three'));
    }
}
