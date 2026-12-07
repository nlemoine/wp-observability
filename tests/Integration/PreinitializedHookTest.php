<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Collector\HookRegistry;
use n5s\WpObservability\Collector\PreinitializedHook;
use n5s\WpObservability\Rescue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The marker in the live $wp_filter, through the real registry, against WordPress's own plugin.php and
 * WP_Hook::build_preinitialized_hooks(). A plain TestCase: $wp_filter is backed up with clones of its WP_Hook objects
 * and restored, since add_filter() mutates them in place.
 */
final class PreinitializedHookTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $filters = [];

    private string $hook;

    /** @var list<mixed> */
    private array $added = [];

    private int $iterations = 0;

    protected function setUp(): void
    {
        $filters = $GLOBALS['wp_filter'];
        $this->assertIsArray($filters);
        $this->filters = \array_map(static fn (mixed $hook): mixed => \is_object($hook) ? clone $hook : $hook, $filters);
        // A fresh name each time: did_action() counts live in $wp_actions, which nothing restores.
        $this->hook = 'wpobs_marker_' . \bin2hex(\random_bytes(4));
    }

    protected function tearDown(): void
    {
        $GLOBALS['wp_filter'] = $this->filters;
    }

    private function registry(?Rescue $rescue = null): HookRegistry
    {
        return new HookRegistry($rescue ?? new Rescue(rethrow: true));
    }

    private function place(?HookRegistry $registry = null): void
    {
        ($registry ?? $this->registry())->set(
            $this->hook,
            function (mixed $callback): void {
                $this->added[] = $callback;
            },
            function (): void {
                ++$this->iterations;
            },
        );
        $this->assertInstanceOf(PreinitializedHook::class, $this->entry());
    }

    private function entry(): mixed
    {
        $filters = $GLOBALS['wp_filter'];
        $this->assertIsArray($filters);

        return $filters[$this->hook] ?? null;
    }

    /** @return iterable<string, array{\Closure(string, callable): mixed, mixed, ?int}> the call, its result, the callbacks left (null: entry removed) */
    public static function entryPoints(): iterable
    {
        yield 'add_filter' => [static fn (string $hook, callable $callback): mixed => \add_filter($hook, $callback), true, 1];
        yield 'add_action' => [static fn (string $hook, callable $callback): mixed => \add_action($hook, $callback, 5, 2), true, 1];
        yield 'has_filter' => [static fn (string $hook): mixed => \has_filter($hook), false, 0];
        yield 'has_filter with a callback' => [static fn (string $hook, callable $callback): mixed => \has_filter($hook, $callback), false, 0];
        yield 'has_action' => [static fn (string $hook): mixed => \has_action($hook), false, 0];
        yield 'remove_filter' => [static fn (string $hook, callable $callback): mixed => \remove_filter($hook, $callback), false, null];
        yield 'remove_action' => [static fn (string $hook, callable $callback): mixed => \remove_action($hook, $callback), false, null];
        yield 'remove_all_filters' => [static fn (string $hook): mixed => \remove_all_filters($hook), true, null];
        yield 'remove_all_actions at a priority' => [static fn (string $hook): mixed => \remove_all_actions($hook, 10), true, null];
        yield 'apply_filters' => [static fn (string $hook): mixed => \apply_filters($hook, 'value'), 'value', 0];
        yield 'apply_filters_ref_array' => [static fn (string $hook): mixed => \apply_filters_ref_array($hook, ['value']), 'value', 0];
        yield 'do_action' => [static fn (string $hook): mixed => \do_action($hook), null, 0];
        yield 'do_action_ref_array' => [static fn (string $hook): mixed => \do_action_ref_array($hook, [1]), null, 0];
    }

    /** @param \Closure(string, callable): mixed $call */
    #[Test]
    #[DataProvider('entryPoints')]
    public function everyPluginApiEntryPointSwapsInARealWpHookAndIsForwarded(\Closure $call, mixed $result, ?int $callbacks): void
    {
        $this->place();
        $callback = static fn (): null => null;

        $this->assertSame($result, $call($this->hook, $callback));

        $entry = $this->entry();
        if ($callbacks === null) {
            $this->assertNull($entry, 'plugin.php unsets the hook its removal emptied');

            return;
        }
        $this->assertInstanceOf(\WP_Hook::class, $entry);
        $this->assertCount($callbacks, \array_merge(...\array_values($entry->callbacks)));
    }

    #[Test]
    public function theFirstAddIsReportedAndForwardedThenTheWpHookTakesTheNextOnes(): void
    {
        $this->place();
        $registry = new \WP_Textdomain_Registry();

        // A drop-in's own add first: the marker reports it and is gone, so core's add goes to the WP_Hook.
        \add_action($this->hook, 'strlen');
        \add_action($this->hook, [$registry, 'invalidate_mo_files_cache'], 10, 2);

        $this->assertSame(['strlen'], $this->added);
        $this->assertSame(10, \has_action($this->hook, 'strlen'));
        $this->assertSame(10, \has_action($this->hook, [$registry, 'invalidate_mo_files_cache']));
    }

    #[Test]
    public function readingTheActionCountsLeavesTheMarkerInPlace(): void
    {
        $this->place();

        $this->assertSame(0, \did_action($this->hook));
        $this->assertFalse(\doing_filter($this->hook));

        $this->assertInstanceOf(PreinitializedHook::class, $this->entry());
    }

    #[Test]
    public function aManualWriteSurvivesTheRebuild(): void
    {
        $this->place();
        $manual = static fn (): null => null;
        $filters = $GLOBALS['wp_filter'];
        $this->assertIsArray($filters);

        // What a drop-in writes before WordPress normalises $wp_filter, then the rebuild wp-settings.php runs.
        $filters[$this->hook][10][] = ['function' => $manual, 'accepted_args' => 1];
        $filters = \WP_Hook::build_preinitialized_hooks($filters);
        $GLOBALS['wp_filter'] = $filters;

        $this->assertSame(10, \has_filter($this->hook, $manual));
        $this->assertSame(1, $this->iterations);
        $this->assertSame([], $this->added, 'a manual write is no add');
    }

    #[Test]
    public function aManualWriteIsCarriedByTheSwapOfALaterAdd(): void
    {
        $this->place();
        $manual = static fn (): null => null;
        $filters = &$GLOBALS['wp_filter'];
        $this->assertIsArray($filters);
        $filters[$this->hook][10]['manual'] = ['function' => $manual, 'accepted_args' => 1];
        unset($filters);

        \add_filter($this->hook, 'strlen', 20);

        $this->assertSame(10, \has_filter($this->hook, $manual));
        $this->assertSame(20, \has_filter($this->hook, 'strlen'));
    }

    #[Test]
    public function anUntouchedMarkerRebuildsIntoAnEmptyWpHook(): void
    {
        $this->place();
        $filters = $GLOBALS['wp_filter'];
        $this->assertIsArray($filters);

        $GLOBALS['wp_filter'] = \WP_Hook::build_preinitialized_hooks($filters);

        $entry = $this->entry();
        $this->assertInstanceOf(\WP_Hook::class, $entry);
        $this->assertFalse($entry->has_filters());
        $this->assertSame(1, $this->iterations);
    }

    #[Test]
    public function queryMonitorStyleWalksReadAnEmptyMarker(): void
    {
        $this->place();
        $marker = $this->entry();
        $this->assertInstanceOf(PreinitializedHook::class, $marker);

        $walked = [];
        foreach ($marker as $priority => $callbacks) {
            $walked[] = [$priority, $callbacks];
        }

        $this->assertSame([], $walked);
        $this->assertSame([], $marker->callbacks);
        $this->assertFalse(isset($marker[10]));
    }

    #[Test]
    public function theRealRegistryContainsAThrowingListener(): void
    {
        $logger = new TestLogger();
        $this->registry(new Rescue($logger))->set($this->hook, static function (): never {
            throw new \RuntimeException('listener failure');
        });

        \add_filter($this->hook, 'strlen');

        $this->assertSame(10, \has_filter($this->hook, 'strlen'), 'the add is forwarded');
        $this->assertCount(1, $logger->records);
        $this->assertStringContainsString('listener failure', (string) $logger->records[0]['message']);
    }

    #[Test]
    public function theRealRegistryContainsAThrowingIterationListener(): void
    {
        $logger = new TestLogger();
        $this->registry(new Rescue($logger))->set($this->hook, null, static function (): never {
            throw new \RuntimeException('iteration failure');
        });
        $marker = $this->entry();
        $this->assertInstanceOf(PreinitializedHook::class, $marker);

        // What WP_Hook::build_preinitialized_hooks() does to the entry.
        foreach ($marker as $callbacks) {
            $this->fail('the marker holds no callback');
        }

        $this->assertCount(1, $logger->records);
        $this->assertStringContainsString('iteration failure', (string) $logger->records[0]['message']);
    }

    #[Test]
    public function theRealRegistryRemovesAnEntryAndPutsAWpHookCarryingTheCallbacks(): void
    {
        $registry = $this->registry();
        $this->place($registry);
        $this->assertSame($this->entry(), $registry->get($this->hook));

        $swapped = $registry->swap($this->hook, [
            10 => ['malformed', ['accepted_args' => 1], ['function' => 'strlen', 'accepted_args' => '2']],
            20 => 'malformed',
            30 => [['function' => 'trim']],
            40 => [['function' => 'ucfirst', 'accepted_args' => 'many']],
        ]);

        $this->assertSame($swapped, $this->entry());
        $this->assertSame(10, \has_filter($this->hook, 'strlen'));
        $this->assertSame(30, \has_filter($this->hook, 'trim'));
        $this->assertSame([2, 1, 1], \array_column([...\array_values($swapped->callbacks[10]), ...\array_values($swapped->callbacks[30]), ...\array_values($swapped->callbacks[40])], 'accepted_args'));
        $this->assertCount(3, $swapped->callbacks);
        $registry->remove($this->hook);
        $this->assertNull($registry->get($this->hook));
        $registry->remove($this->hook);
    }

    #[Test]
    public function theRealRegistryStartsAFilterArrayWhenThereIsNone(): void
    {
        $registry = $this->registry();
        unset($GLOBALS['wp_filter']); // tearDown() puts it back

        $this->assertNull($registry->get($this->hook));
        $registry->remove($this->hook);
        $this->assertArrayNotHasKey('wp_filter', $GLOBALS, 'a removal starts nothing');
        $registry->set($this->hook);

        $this->assertInstanceOf(PreinitializedHook::class, $this->entry());
        $GLOBALS['wp_filter'] = 'not an array';
        $this->assertNull($registry->get($this->hook));
        $registry->remove($this->hook);
        $this->assertSame('not an array', $GLOBALS['wp_filter']);
        $registry->swap($this->hook, []);
        $this->assertInstanceOf(\WP_Hook::class, $this->entry());
    }
}
