<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Collector\PreinitializedHook;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingHookRegistry;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** The marker's duck type through the fake registry; the same against the real plugin.php in the integration suite. */
final class PreinitializedHookTest extends TestCase
{
    private RecordingHookRegistry $registry;

    /** @var list<mixed> the callbacks the add listener received */
    private array $added = [];

    private int $iterations = 0;

    public static function setUpBeforeClass(): void
    {
        // Without WordPress (composer test:unit) WP_Hook is this stub; under Mantle the real class.
        require_once __DIR__ . '/../../Support/stubs/wordpress.php';
    }

    protected function setUp(): void
    {
        $this->registry = new RecordingHookRegistry();
    }

    private function marker(string $hook = 'wpobs_marker'): PreinitializedHook
    {
        $this->registry->set(
            $hook,
            function (mixed $callback): void {
                $this->added[] = $callback;
            },
            function (): void {
                ++$this->iterations;
            },
        );
        $marker = $this->registry->get($hook);
        $this->assertInstanceOf(PreinitializedHook::class, $marker);

        return $marker;
    }

    private function hook(string $hook = 'wpobs_marker'): \WP_Hook
    {
        $entry = $this->registry->get($hook);
        $this->assertInstanceOf(\WP_Hook::class, $entry);

        return $entry;
    }

    #[Test]
    public function aMarkerStartsEmptyAndSwapsNothingUntilCalled(): void
    {
        $marker = $this->marker();

        $this->assertSame([], $marker->callbacks);
        $this->assertSame([], $this->registry->swaps);
        $this->assertSame([], $this->added);
        $this->assertSame(0, $this->iterations);
    }

    #[Test]
    public function anAddIsReportedThenForwardedToTheWpHookSwappedIn(): void
    {
        $marker = $this->marker();
        $callback = static fn (): null => null;

        $marker->add_filter('wpobs_marker', $callback, 10, 2);

        $this->assertSame([$callback], $this->added);
        $this->assertSame([['wpobs_marker', []]], $this->registry->swaps);
        $this->assertSame([10 => [['function' => $callback, 'accepted_args' => 2]]], \array_map(array_values(...), $this->hook()->callbacks));
    }

    #[Test]
    public function anAddWithoutAnAddListenerIsForwarded(): void
    {
        $this->registry->set('wpobs_marker');
        $marker = $this->registry->get('wpobs_marker');
        $this->assertInstanceOf(PreinitializedHook::class, $marker);
        $callback = static fn (): null => null;

        $marker->add_filter('wpobs_marker', $callback, 5, 1);

        $this->assertSame(5, $this->hook()->has_filter('wpobs_marker', $callback));
    }

    #[Test]
    public function anAddMissingItsArgumentsReportsNoCallbackAndIsStillForwarded(): void
    {
        $marker = $this->marker();

        try {
            $marker->add_filter();
        } catch (\ArgumentCountError) {
            // WP_Hook::add_filter() refuses the call, as it would without the marker.
        }

        $this->assertSame([null], $this->added);
        $this->assertCount(1, $this->registry->swaps);
    }

    #[Test]
    public function anyOtherMethodSwapsInAWpHookAndIsForwarded(): void
    {
        $marker = $this->marker();

        $this->assertFalse($marker->has_filters());

        $this->assertSame([['wpobs_marker', []]], $this->registry->swaps);
        $this->assertSame([], $this->hook()->callbacks);
        $this->assertSame([], $this->added, 'only an add is reported');
    }

    #[Test]
    public function aCallerKeepingTheMarkerReachesTheSameWpHookAgain(): void
    {
        $marker = $this->marker();
        $first = static fn (): null => null;
        $second = static fn (): null => null;

        $marker->add_filter('wpobs_marker', $first, 10, 1);
        $marker->add_filter('wpobs_marker', $second, 20, 1);

        $this->assertCount(1, $this->registry->swaps, 'swapped once');
        $this->assertSame(10, $this->hook()->has_filter('wpobs_marker', $first));
        $this->assertSame(20, $this->hook()->has_filter('wpobs_marker', $second));
        $this->assertSame([$first, $second], $this->added);
    }

    #[Test]
    public function aManualWriteLandsInTheCallbacksAndTheSwapCarriesIt(): void
    {
        $marker = $this->marker();
        $manual = static fn (): null => null;
        $added = static fn (): null => null;

        // What a drop-in does with $wp_filter before WordPress normalises it, twice to the same group.
        $marker[10][] = ['function' => $manual, 'accepted_args' => 1];
        $marker[10][] = ['function' => 'strlen', 'accepted_args' => 1];
        $this->assertSame([10 => [['function' => $manual, 'accepted_args' => 1], ['function' => 'strlen', 'accepted_args' => 1]]], $marker->callbacks);
        unset($marker[10][1]);
        $marker->add_filter('wpobs_marker', $added, 20, 1);

        $this->assertSame([['wpobs_marker', [10 => [['function' => $manual, 'accepted_args' => 1]]]]], $this->registry->swaps);
        $this->assertSame(10, $this->hook()->has_filter('wpobs_marker', $manual));
        $this->assertSame(20, $this->hook()->has_filter('wpobs_marker', $added));
    }

    #[Test]
    public function theArrayAccessOfAMarkerIsTheArrayAccessOfItsCallbacks(): void
    {
        $marker = $this->marker();

        $this->assertFalse(isset($marker[10]));
        $this->assertSame([], $marker[10], 'a missing group reads as an empty one, never null');
        $marker[20] = ['id' => ['function' => 'strlen', 'accepted_args' => 1]];
        $marker[] = ['tail' => ['function' => 'trim', 'accepted_args' => 1]];
        $this->assertTrue(isset($marker[20]));
        unset($marker[10]);

        $this->assertSame([
            20 => ['id' => ['function' => 'strlen', 'accepted_args' => 1]],
            21 => ['tail' => ['function' => 'trim', 'accepted_args' => 1]],
        ], $marker->callbacks);
        $this->assertSame([], $this->registry->swaps, 'array access swaps nothing');
    }

    #[Test]
    public function aMarkerIteratesItsCallbacksAndReportsEachIteration(): void
    {
        $marker = $this->marker();
        $marker[10]['id'] = ['function' => 'strlen', 'accepted_args' => 1];

        $this->assertSame([10 => ['id' => ['function' => 'strlen', 'accepted_args' => 1]]], \iterator_to_array($marker));
        \iterator_to_array($marker);

        $this->assertSame(2, $this->iterations);
        $this->assertSame([], $this->registry->swaps);
    }

    #[Test]
    public function aMarkerWithoutAnIterateListenerIterates(): void
    {
        $this->registry->set('wpobs_marker');
        $marker = $this->registry->get('wpobs_marker');
        $this->assertInstanceOf(PreinitializedHook::class, $marker);

        $this->assertSame([], \iterator_to_array($marker));
    }

    #[Test]
    public function aRebuildTurnsTheMarkerIntoAWpHookHoldingItsWritesOrAnEmptyOne(): void
    {
        $this->marker('wpobs_written')[10][] = ['function' => 'strlen', 'accepted_args' => 1];
        $this->marker('wpobs_untouched');

        $this->registry->rebuild();

        $this->assertSame(10, $this->hook('wpobs_written')->has_filter('wpobs_written', 'strlen'));
        $this->assertFalse($this->hook('wpobs_untouched')->has_filters());
        $this->assertSame(2, $this->iterations);
    }

    #[Test]
    public function aThrowingListenerIsContainedAndTheAddStillForwarded(): void
    {
        $logger = new TestLogger();
        $this->registry = new RecordingHookRegistry(new Rescue($logger));
        $this->registry->set('wpobs_marker', static function (): never {
            throw new \RuntimeException('listener failure');
        }, static function (): never {
            throw new \RuntimeException('iterate failure');
        });
        $marker = $this->registry->get('wpobs_marker');
        $this->assertInstanceOf(PreinitializedHook::class, $marker);
        $callback = static fn (): null => null;

        $this->assertSame([], \iterator_to_array($marker));
        $marker->add_filter('wpobs_marker', $callback, 10, 1);

        $this->assertSame(10, $this->hook()->has_filter('wpobs_marker', $callback));
        $this->assertCount(1, $logger->records, 'the first failure logged, the second counted');
        $this->assertStringContainsString('iterate failure', (string) $logger->records[0]['message']);
    }

    #[Test]
    public function aStaleMarkerNeverOverwritesTheHookThatReplacedIt(): void
    {
        $marker = $this->marker();
        // A rebuild replaced it, then a plugin added to the real hook; a caller still holds the marker.
        $this->registry->rebuild();
        $real = $this->hook();
        $real->add_filter('wpobs_marker', 'strlen', 10, 1);

        $this->assertFalse($marker->has_filter('wpobs_marker', 'strlen'), 'forwarded to a detached WP_Hook');
        $marker->add_filter('wpobs_marker', 'trim', 10, 1);

        $this->assertSame($real, $this->registry->get('wpobs_marker'));
        $this->assertFalse($real->has_filter('wpobs_marker', 'trim'));
        $this->assertSame([], $this->registry->swaps);
    }

    #[Test]
    public function aRemovedMarkerIsNotPutBack(): void
    {
        $marker = $this->marker();
        $this->registry->remove('wpobs_marker');

        $this->assertFalse($marker->has_filters());

        $this->assertNull($this->registry->get('wpobs_marker'));
        $this->assertSame([], $this->registry->swaps);
    }
}
