<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use Composer\Autoload\ClassLoader;
use Mantle\Testkit\TestCase;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\CustomCollector;
use n5s\WpObservability\Collector\StopwatchCollector;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The actions fired by the real do_action() on the real WP_Hook, through the seam the package registers with: the
 * priorities the start and the stop are read at, the actions fired again from their own callbacks, and the caller of a
 * timer fired from a plugin file. The package booted by tests/bootstrap.php listens to the same actions, on its own
 * tracer and clock: it changes nothing here.
 */
final class StopwatchCollectorTest extends TestCase
{
    private const int T0 = 10_000_000_000;

    private const int MS = 1_000_000;

    private const string START = 'wp_observability/start';

    private const string STOP = 'wp_observability/stop';

    /** Starts the timer on line 3 and stops it on line 4, at file scope. */
    private const string PLUGIN = "<?php\n\n\\do_action('wp_observability/start', 'probe', ['step' => 'start', 'order.id' => 7]);\n\\do_action('wp_observability/stop', 'probe', ['step' => 'stop']);\n";

    private TestClock $clock;

    private RecordingProcessor $processor;

    private Tracer $tracer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new TestClock(self::T0);
        $this->processor = new RecordingProcessor();
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET', SpanKind::Server, self::T0);
        $custom = new CustomCollector(new Marks(), $this->clock, new SpansLimit(), new BacktraceFactory(\array_keys(ClassLoader::getRegisteredLoaders())));
        $custom->register($this->tracer);
        (new StopwatchCollector(new WpHookKitHooks(new Rescue(rethrow: true)), $this->clock, $custom))->register($this->tracer);
    }

    /** @return array{int, int} the window of the span of that name in milliseconds after T0, once the tracer has ended */
    private function window(string $name): array
    {
        $span = $this->span($name);

        return [\intdiv($span->startEpochNanos - self::T0, self::MS), \intdiv($span->endEpochNanos - self::T0, self::MS)];
    }

    private function span(string $name): SpanData
    {
        $this->tracer->end();
        $span = $this->processor->get($name);
        $this->assertInstanceOf(SpanData::class, $span, $name);

        return $span;
    }

    #[Test]
    public function theSpanHoldsTheCallersCodeAndNotTheOtherListeners(): void
    {
        // A plugin loaded after the boot, hooking both actions, at the last priority on the start and at the first on
        // the stop too.
        foreach ([10, \PHP_INT_MAX] as $priority) {
            \add_action(self::START, fn () => $this->clock->advance(10 * self::MS), $priority);
        }
        foreach ([\PHP_INT_MIN, 10] as $priority) {
            \add_action(self::STOP, fn () => $this->clock->advance(10 * self::MS), $priority);
        }

        foreach (['first', 'second'] as $name) {
            \do_action(self::START, $name);
            $this->clock->advance(self::MS);
            \do_action(self::STOP, $name);
        }

        // Each start's listeners take 20 ms before it, each stop's 20 ms after it.
        $this->assertSame([20, 21], $this->window('first'));
        $this->assertSame([61, 62], $this->window('second'), 'armed once: the start stays last');
    }

    /** @return iterable<string, array{bool}> */
    public static function firings(): iterable
    {
        yield 'at the first start, while the start is armed' => [false];
        yield 'once the start is armed' => [true];
    }

    #[Test]
    #[DataProvider('firings')]
    public function aStartFiredFromAStartsCallbackStartsItsOwnTimer(bool $isArmed): void
    {
        if ($isArmed) {
            \do_action(self::START, 'warm-up');
        }
        \add_action(self::START, function (mixed $name): void {
            if ($name !== 'outer') {
                return;
            }
            $this->clock->advance(self::MS);
            \do_action(self::START, 'inner');
            $this->clock->advance(self::MS);
        });

        \do_action(self::START, 'outer');
        $this->clock->advance(3 * self::MS);
        \do_action(self::STOP, 'outer');
        $this->clock->advance(self::MS);
        \do_action(self::STOP, 'inner');

        $this->assertSame([1, 6], $this->window('inner'));
        $this->assertSame([2, 5], $this->window('outer'));
    }

    #[Test]
    public function aStopFiredFromAStopsCallbackStopsItsOwnTimer(): void
    {
        \add_action(self::STOP, function (mixed $name): void {
            if ($name !== 'outer') {
                return;
            }
            $this->clock->advance(self::MS);
            \do_action(self::STOP, 'inner');
        });

        \do_action(self::START, 'inner');
        $this->clock->advance(self::MS);
        \do_action(self::START, 'outer');
        $this->clock->advance(self::MS);
        \do_action(self::STOP, 'outer');

        $this->assertSame([1, 2], $this->window('outer'));
        $this->assertSame([0, 3], $this->window('inner'));
    }

    #[Test]
    public function aTimerAPluginFileStartsAndStopsIsAttributedToItsStop(): void
    {
        $name = 'wpobs-stopwatch-' . \bin2hex(\random_bytes(4));
        $dir = \WP_PLUGIN_DIR . '/' . $name;
        try {
            \mkdir($dir); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- a test's temporary directory, not a WordPress file.
            \file_put_contents($dir . '/plugin.php', self::PLUGIN); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test's temporary directory, not a WordPress file.
            include $dir . '/plugin.php';
        } finally {
            if (\is_file($dir . '/plugin.php')) {
                \unlink($dir . '/plugin.php'); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a test's temporary directory, not a WordPress file.
            }
            if (\is_dir($dir)) {
                \rmdir($dir); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- a test's temporary directory, not a WordPress file.
            }
        }

        // File-scope code has no function name; the caller's own attributes come after the attribution.
        $this->assertSame([
            'wp.component.type' => 'plugin',
            'wp.component.name' => $name,
            'code.file.path' => 'wp-content/plugins/' . $name . '/plugin.php',
            'code.line.number' => 4,
            'step' => 'stop',
            'order.id' => 7,
        ], $this->span('probe')->attributes->toArray());
    }
}
