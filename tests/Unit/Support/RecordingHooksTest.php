<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Support;

use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RecordingHooksTest extends TestCase
{
    #[Test]
    public function itFiresCallbacksByPriorityAndPassesArguments(): void
    {
        $hooks = new RecordingHooks();
        $order = [];
        $hooks->addAction('init', static function () use (&$order): void {
            $order[] = 'late';
        }, \PHP_INT_MAX);
        $hooks->addAction('init', static function () use (&$order): void {
            $order[] = 'early';
        }, \PHP_INT_MIN);
        $hooks->addFilterSideEffect('the_title', static function (string $title) use (&$order): void {
            $order[] = $title;
        });

        $hooks->fire('init');
        $hooks->fire('the_title', null, 'Hello');

        $this->assertSame(['early', 'late', 'Hello'], $order);
    }

    /** The WP_Hook behaviour PhaseCollector relies on to arm end marks, checked on WordPress 7.1.4. */
    #[Test]
    public function aCallbackAddedWhileFiringRunsOnlyAboveTheRunningPriority(): void
    {
        $hooks = new RecordingHooks();
        $order = [];
        $hooks->addAction('init', static function () use ($hooks, &$order): void {
            $order[] = 'at 10';
            $hooks->addAction('init', static function () use (&$order): void {
                $order[] = 'added at 10';
            }, 10);
            $hooks->addAction('init', static function () use (&$order): void {
                $order[] = 'added at 5';
            }, 5);
            $hooks->addAction('init', static function () use (&$order): void {
                $order[] = 'added at 20';
            }, 20);
        }, 10);
        $hooks->addAction('init', static function () use (&$order): void {
            $order[] = 'at 20';
        }, 20);

        $hooks->fire('init');

        $this->assertSame(['at 10', 'at 20', 'added at 20'], $order, 'same priority waits, below never, above in insertion order');
    }

    #[Test]
    public function itCanFireASinglePriority(): void
    {
        $hooks = new RecordingHooks();
        $order = [];
        $hooks->addAction('init', static function () use (&$order): void {
            $order[] = 'late';
        }, \PHP_INT_MAX);
        $hooks->addAction('init', static function () use (&$order): void {
            $order[] = 'early';
        }, \PHP_INT_MIN);

        $hooks->fire('init', \PHP_INT_MIN);

        $this->assertSame(['early'], $order);
        $this->assertTrue($hooks->has('init'));
        $this->assertFalse($hooks->has('wp'));
        $this->assertSame([\PHP_INT_MIN, \PHP_INT_MAX], $hooks->priorities('init'));
    }

    #[Test]
    public function itPassesAtMostTheAcceptedArguments(): void
    {
        $hooks = new RecordingHooks();
        $seen = [];
        $hooks->addAction('save_post', static function (mixed ...$args) use (&$seen): void {
            $seen[] = $args;
        }, 10, 2);
        $hooks->addAction('save_post', static function (mixed ...$args) use (&$seen): void {
            $seen[] = $args;
        }, 10, 0);

        $hooks->fire('save_post', null, 1, 'post', true);

        $this->assertSame([[1, 'post'], []], $seen);
    }

    #[Test]
    public function aFilterSideEffectNeedsAtLeastOneArgument(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new RecordingHooks())->addFilterSideEffect('the_title', static fn (): null => null, 10, 0);
    }

    #[Test]
    public function aLastActionRunsAfterACallbackAddedAtTheLastPriorityBeforeTheFiring(): void
    {
        $hooks = new RecordingHooks();
        $order = [];
        $hooks->addActionLast('shutdown', static function () use (&$order): void {
            $order[] = 'ours';
        }, 0);
        $hooks->addAction('shutdown', static function () use (&$order): void {
            $order[] = 'plugin';
        }, \PHP_INT_MAX, 0);

        $hooks->fire('shutdown');
        $hooks->fire('shutdown');

        $this->assertSame(['plugin', 'ours', 'plugin', 'ours'], $order);
        $this->assertSame([\PHP_INT_MAX], $hooks->priorities('shutdown'), 'the arming left once it had armed, as the seam\'s does');
        $this->assertSame([0, 0], $hooks->acceptedArgs('shutdown'), 'armed once: the plugin, ours');
    }

    #[Test]
    public function aLastActionIsArmedOnceSoACallbackAddedAtTheLastPriorityAfterTheFirstFiringRunsAfterIt(): void
    {
        $hooks = new RecordingHooks();
        $order = [];
        $hooks->addActionLast('shutdown', static function () use (&$order): void {
            $order[] = 'ours';
        }, 0);

        $hooks->fire('shutdown');
        $hooks->addAction('shutdown', static function () use (&$order): void {
            $order[] = 'plugin';
        }, \PHP_INT_MAX, 0);
        $hooks->fire('shutdown');

        $this->assertSame(['ours', 'ours', 'plugin'], $order);
    }

    #[Test]
    public function aLastFilterSideEffectRunsLastWithItsArguments(): void
    {
        $hooks = new RecordingHooks();
        $seen = [];
        $hooks->addFilterSideEffectLast('pre_http_request', static function (mixed ...$arguments) use (&$seen): void {
            $seen[] = $arguments;
        }, 3);
        $hooks->addFilterSideEffect('pre_http_request', static function () use (&$seen): void {
            $seen[] = 'plugin';
        }, \PHP_INT_MAX, 1);

        $hooks->fire('pre_http_request', null, false, ['method' => 'GET'], 'https://example.org/');

        $this->assertSame(['plugin', [false, ['method' => 'GET'], 'https://example.org/']], $seen);
    }

    #[Test]
    public function aLastFilterSideEffectNeedsAtLeastOneArgument(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new RecordingHooks())->addFilterSideEffectLast('x', static function (): void {
        }, 0);
    }

    /**
     * No addAction() callback here: on the real WP_Hook its return becomes the value of a filter hook and is ignored on an
     * action hook, and the fake cannot tell one hook from the other.
     */
    #[Test]
    public function fireReturnsTheValueTheFiltersLeftAndSideEffectsDoNotChangeIt(): void
    {
        $hooks = new RecordingHooks();
        $seen = [];
        $hooks->addFilter('http_request_args', static fn (array $args, string $url): array => $args + ['url' => $url], 20, 2);
        $hooks->addFilterSideEffect('http_request_args', static function (array $args) use (&$seen): string {
            $seen[] = $args;

            return 'ignored';
        }, 30);
        $hooks->addFilter('http_request_args', static fn (array $args): array => $args + ['first' => true], 10);

        $value = $hooks->fire('http_request_args', null, ['method' => 'GET'], 'https://example.org/');

        $this->assertSame(['method' => 'GET', 'first' => true, 'url' => 'https://example.org/'], $value);
        $this->assertSame([$value], $seen, 'a later callback sees the filtered value');
        $this->assertSame(['method' => 'GET', 'first' => true], $hooks->fire('http_request_args', 10, ['method' => 'GET']), 'one priority alone');
    }

    #[Test]
    public function fireReturnsTheFirstArgumentWithoutAFilterAndNullWithoutArguments(): void
    {
        $hooks = new RecordingHooks();
        $hooks->addFilterSideEffect('the_title', static fn (string $title): string => $title . '+ignored');
        $hooks->addAction('init', static function (): void {
        });

        $this->assertSame('Hello', $hooks->fire('the_title', null, 'Hello'));
        $this->assertSame('Hello', $hooks->fire('the_title', 10, 'Hello'));
        $this->assertNull($hooks->fire('init'));
        $this->assertSame('v', $hooks->fire('unknown', null, 'v'));
        $this->assertNull($hooks->fire('unknown', 10));
    }

    #[Test]
    public function aFilterNeedsAtLeastOneArgument(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "the_title" filter accepts 0 argument(s); it needs at least 1.');

        (new RecordingHooks())->addFilter('the_title', static fn (): null => null, 10, 0);
    }

    #[Test]
    public function aRemovedFilterNoLongerChangesTheValue(): void
    {
        $hooks = new RecordingHooks();
        $filter = static fn (string $value): string => $value . '+ours';
        $hooks->addFilter('the_title', $filter, \PHP_INT_MAX);
        $this->assertSame('v+ours', $hooks->fire('the_title', null, 'v'));

        $hooks->removeFilter('the_title', $filter, \PHP_INT_MAX);

        $this->assertFalse($hooks->has('the_title'));
        $this->assertSame('v', $hooks->fire('the_title', null, 'v'));
    }

    #[Test]
    public function aRemovedCallbackNoLongerFiresAndAnEmptiedHookIsGone(): void
    {
        $hooks = new RecordingHooks();
        $order = [];
        $removed = static function () use (&$order): void {
            $order[] = 'removed';
        };
        $hooks->addAction('init', $removed, 5);
        $hooks->addAction('init', static function () use (&$order): void {
            $order[] = 'kept';
        }, 5);
        $hooks->addAction('init', $removed, 20);
        $hooks->addFilterSideEffect('wp_doing_ajax', $removed, 1, 1);

        $hooks->removeFilter('init', $removed, 5);
        $hooks->removeFilter('init', static function (): void {
        }, 20);
        $hooks->removeFilter('unknown', $removed);
        $hooks->removeFilter('wp_doing_ajax', $removed, 1);
        $hooks->fire('init');

        $this->assertSame(['kept', 'removed'], $order, 'only that callback at that priority');
        $this->assertSame([5, 20], $hooks->priorities('init'));
        $this->assertFalse($hooks->has('wp_doing_ajax'));
        $this->assertFalse($hooks->has('unknown'));
        $hooks->removeFilter('init', $removed, 20);
        $this->assertSame([5], $hooks->priorities('init'), 'no empty priority left');
    }
}
