<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\CustomCollector;
use n5s\WpObservability\Collector\StopwatchCollector;
use n5s\WpObservability\Phase\Mark;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Tests\Support\SensitiveAttributes;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\StatusCode;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The actions are fired through RecordingHooks, which runs the callbacks by priority as WP_Hook does and arms the start
 * the way the seam does. The clock advances a millisecond between two calls of a test unless the test says otherwise:
 * windows are read in milliseconds after T0. Fired from a test, a stop is attributed to PHPUnit, which calls the test
 * method (a test is package infrastructure): the assertions on a span's attributes leave code.* and wp.component.* out,
 * except where a theme file fires the actions.
 */
final class StopwatchCollectorTest extends TestCase
{
    private const int T0 = 10_000_000_000;

    private const int MS = 1_000_000;

    private const string START = 'wp_observability/start';

    private const string STOP = 'wp_observability/stop';

    /** A theme file firing the stop on line 7, inside a method of an anonymous class. */
    private const string CALL_SITE = <<<'PHP'
        <?php

        return new class () {
            public function stop(\n5s\WpObservability\Tests\Support\RecordingHooks $hooks, string $name): void
            {
                // The stop.
                $hooks->fire('wp_observability/stop', null, $name);
            }
        };

        PHP;

    private RecordingHooks $hooks;

    private TestClock $clock;

    private RecordingProcessor $processor;

    private Tracer $tracer;

    private Marks $marks;

    private ?string $dir = null;

    /** WordPress's theme roots as they were, set or not, put back by tearDown(). */
    private mixed $themeDirectories = null;

    private bool $hasThemeDirectories = false;

    protected function setUp(): void
    {
        $this->hooks = new RecordingHooks();
        $this->clock = new TestClock(self::T0);
        $this->processor = new RecordingProcessor();
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET', SpanKind::Server, 9_000_000_000);
        $this->marks = new Marks();
        $this->hasThemeDirectories = \array_key_exists('wp_theme_directories', $GLOBALS);
        $this->themeDirectories = $GLOBALS['wp_theme_directories'] ?? null;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wp_theme_directories']);
        if ($this->hasThemeDirectories) {
            $GLOBALS['wp_theme_directories'] = $this->themeDirectories;
        }
        if ($this->dir === null) {
            return;
        }
        foreach (\glob($this->dir . '/themes/my-theme/*') ?: [] as $file) {
            \unlink($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a test's temporary directory, not a WordPress file.
        }
        foreach (['/themes/my-theme', '/themes', ''] as $dir) {
            \rmdir($this->dir . $dir); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- a test's temporary directory, not a WordPress file.
        }
    }

    private function collector(?SpansLimit $limit = null): void
    {
        $limit ??= new SpansLimit();
        $custom = new CustomCollector($this->marks, $this->clock, $limit, new BacktraceFactory());
        $custom->register($this->tracer);
        (new StopwatchCollector($this->hooks, $this->clock, $custom))->register($this->tracer);
    }

    /** Fires the start a millisecond after the previous call. */
    private function start(mixed ...$arguments): void
    {
        $this->clock->advance(self::MS);
        $this->hooks->fire(self::START, null, ...$arguments);
    }

    /** Fires the stop a millisecond after the previous call. */
    private function stop(mixed ...$arguments): void
    {
        $this->clock->advance(self::MS);
        $this->hooks->fire(self::STOP, null, ...$arguments);
    }

    /**
     * Every span but the root, once the tracer has ended: its name, its start and its end in milliseconds after T0, by
     * start. The tracer emits a waiting span when the span holding it ends, not in record order.
     *
     * @return list<array{string, int, int}>
     */
    private function spans(): array
    {
        $this->tracer->end();
        $spans = [];
        foreach ($this->processor->spans as $span) {
            if (!$span->parentSpanId instanceof SpanId) {
                continue;
            }
            $spans[] = [$span->name, \intdiv($span->startEpochNanos - self::T0, self::MS), \intdiv($span->endEpochNanos - self::T0, self::MS)];
        }
        \usort($spans, static fn (array $a, array $b): int => [$a[1], $a[2]] <=> [$b[1], $b[2]]);

        return $spans;
    }

    /** The span of that name, once the tracer has ended. */
    private function span(string $name): SpanData
    {
        $this->tracer->end();
        $span = $this->processor->get($name);
        $this->assertInstanceOf(SpanData::class, $span, $name);

        return $span;
    }

    /** @return array<string, mixed> the attributes of the span of that name the caller gave, without the attribution */
    private function attributes(string $name): array
    {
        return \array_filter(
            $this->span($name)->attributes->toArray(),
            static fn (string $key): bool => !\str_starts_with($key, 'code.') && !\str_starts_with($key, 'wp.component.'),
            \ARRAY_FILTER_USE_KEY,
        );
    }

    #[Test]
    public function aTimerGivesACustomSpanFromItsStartToItsStop(): void
    {
        $limit = new SpansLimit(1);
        $this->collector($limit);

        $this->start('checkout');
        $this->stop('checkout');
        $this->start('refund');
        $this->stop('refund');

        $this->assertSame([['checkout', 1, 2]], $this->spans());
        $span = $this->span('checkout');
        $this->assertSame(SpanKind::Internal, $span->kind);
        $this->assertSame(StatusCode::Unset, $span->status->code);
        $this->assertSame([], $span->events);
        $this->assertSame([], $this->attributes('checkout'));
        $this->assertSame(['custom' => 1], $limit->getDroppedCounts(), 'a custom span');
    }

    #[Test]
    public function whatThirdPartyCodeMayNotExportIsDroppedOrRedactedOnEitherAction(): void
    {
        $this->collector();

        $this->start('import', SensitiveAttributes::GIVEN);
        $this->stop('import');
        $this->start('export');
        $this->stop('export', SensitiveAttributes::GIVEN);

        $this->assertSame(SensitiveAttributes::EXPORTED, $this->attributes('import'));
        $this->assertSame(SensitiveAttributes::EXPORTED, $this->attributes('export'));
        $this->assertStringNotContainsString(SensitiveAttributes::SECRET, \serialize($this->processor->spans));
    }

    #[Test]
    public function theStartIsReadLastAndTheStopFirstWithTwoArgumentsEach(): void
    {
        $this->collector();

        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities(self::START), 'armed when the action starts');
        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities(self::STOP));
        $this->assertSame([2], $this->hooks->acceptedArgs(self::STOP));
        $this->start('checkout');
        $this->assertSame([\PHP_INT_MAX], $this->hooks->priorities(self::START));
        $this->assertSame([2], $this->hooks->acceptedArgs(self::START));
    }

    #[Test]
    public function theSpanLeavesOutTheOtherListenersOfEitherAction(): void
    {
        // Listeners a plugin added before the first start, at the last priority too, and after the collector at the first.
        foreach ([10, \PHP_INT_MAX] as $priority) {
            $this->hooks->addAction(self::START, fn () => $this->clock->advance(10 * self::MS), $priority);
        }
        $this->collector();
        foreach ([\PHP_INT_MIN, 10] as $priority) {
            $this->hooks->addAction(self::STOP, fn () => $this->clock->advance(10 * self::MS), $priority);
        }

        $this->start('checkout');
        $this->stop('checkout');

        // The start fired at 1 ms, its listeners took 20 ms; the caller's code took 1 ms; the stop's listeners came after.
        $this->assertSame([['checkout', 21, 22]], $this->spans());
    }

    #[Test]
    public function timersOfDifferentNamesOverlap(): void
    {
        $this->collector();

        $this->start('checkout');
        $this->start('payment');
        $this->stop('checkout');
        $this->start('mail');
        $this->stop('payment');
        $this->stop('mail');

        $this->assertSame([['checkout', 1, 3], ['payment', 2, 5], ['mail', 4, 6]], $this->spans());
    }

    #[Test]
    public function aSecondStartReplacesTheOpenTimer(): void
    {
        $this->collector();

        $this->start('checkout', ['step' => 'first']);
        $this->start('checkout');
        $this->stop('checkout');
        $this->stop('checkout');

        $this->assertSame([['checkout', 2, 3]], $this->spans(), 'the second stop has no start');
        $this->assertSame([], $this->attributes('checkout'), 'the first start is forgotten, its attributes with it');
    }

    #[Test]
    public function aStopWithoutAStartAndAStartNeverStoppedRecordNothing(): void
    {
        $limit = new SpansLimit(0);
        $this->collector($limit);

        $this->stop('checkout');
        $this->start('refund');

        $this->assertSame([], $this->spans());
        $this->assertSame([], $limit->getDroppedCounts(), 'no place was asked for');
    }

    #[Test]
    public function theOldestOpenTimerIsDroppedPastTheLimit(): void
    {
        $this->collector();

        for ($index = 0; $index <= StopwatchCollector::TIMER_COUNT_LIMIT; ++$index) {
            $this->start('timer ' . $index);
        }
        for ($index = 0; $index <= StopwatchCollector::TIMER_COUNT_LIMIT; ++$index) {
            $this->stop('timer ' . $index);
        }

        $spans = $this->spans();
        $this->assertCount(StopwatchCollector::TIMER_COUNT_LIMIT, $spans);
        $this->assertSame('timer 1', $spans[0][0], 'timer 0 was dropped');
        $this->assertSame('timer 64', $spans[63][0]);
    }

    #[Test]
    public function aRestartedTimerBecomesTheNewest(): void
    {
        $this->collector();

        for ($index = 0; $index < StopwatchCollector::TIMER_COUNT_LIMIT; ++$index) {
            $this->start('timer ' . $index);
        }
        $this->start('timer 0');
        $this->start('timer 64');
        $this->stop('timer 0');
        $this->stop('timer 1');

        $this->assertSame([['timer 0', 65, 67]], $this->spans(), 'timer 1 was the oldest');
    }

    #[Test]
    public function aTimerRestartedManyTimesTakesOnePlace(): void
    {
        $this->collector();
        for ($index = 1; $index < StopwatchCollector::TIMER_COUNT_LIMIT; ++$index) {
            $this->start('timer ' . $index);
        }

        for ($run = 0; $run < 1000; ++$run) {
            $this->start('import');
        }
        $this->stop('import');
        $this->stop('timer 1');

        $this->assertSame([['timer 1', 1, 1065], ['import', 1063, 1064]], $this->spans());
    }

    #[Test]
    public function numericNamesKeepTheirTimersPastTheLimit(): void
    {
        // PHP turns '0' and '123' into integer keys: renumbering them would hand a timer to another name.
        $this->collector();

        $this->start('0');
        for ($index = 1; $index <= StopwatchCollector::TIMER_COUNT_LIMIT; ++$index) {
            $this->start((string) ($index + 100));
        }
        $this->start('101');
        $this->stop('0');
        $this->stop('102');
        $this->stop('101');
        $this->stop('164');
        $this->stop('1');

        // 0 was dropped by the 64th numeric start; 101 restarted at 66 ms.
        $this->assertSame([['102', 3, 68], ['164', 65, 70], ['101', 66, 69]], $this->spans());
    }

    #[Test]
    public function aNumericNameRestartedBecomesTheNewest(): void
    {
        $this->collector();

        $this->start('123');
        for ($index = 1; $index < StopwatchCollector::TIMER_COUNT_LIMIT; ++$index) {
            $this->start('timer ' . $index);
        }
        $this->start('123');
        $this->start('timer 64');
        $this->stop('123');
        $this->stop('timer 1');

        $this->assertSame([['123', 65, 67]], $this->spans());
    }

    /** @return iterable<string, array{string}> */
    public static function names(): iterable
    {
        yield 'zero' => ['0'];
        yield 'digits' => ['123'];
        yield 'a negative integer' => ['-7'];
        yield 'a float' => ['1.5'];
        yield 'a space' => [' '];
        yield 'very long' => [\str_repeat('a', 100_000)];
        yield 'not UTF-8' => ["caf\xE9"];
    }

    #[Test]
    #[DataProvider('names')]
    public function anyNonEmptyStringNamesATimer(string $name): void
    {
        $this->collector();

        $this->start($name);
        $this->stop($name);

        $this->assertSame([[$name, 1, 2]], $this->spans());
    }

    #[Test]
    public function theAttributesOfTheStartComeFirstAndTheStopsWin(): void
    {
        $this->collector();

        $this->start('checkout', ['order.id' => 7, 'step' => 'cart', 'gateway' => 'stripe']);
        $this->stop('checkout', ['step' => 'paid', 'order.total' => 12.5]);

        $this->assertSame(['order.id' => 7, 'step' => 'paid', 'gateway' => 'stripe', 'order.total' => 12.5], $this->attributes('checkout'));
    }

    #[Test]
    public function aValueTheModelRefusesIsDroppedAlone(): void
    {
        $this->collector();

        $this->start('checkout', ['order.id' => 7, 'customer' => new \stdClass(), 3 => 'list']);
        $this->stop('checkout', ['note' => null, 'step' => 'paid']);

        $this->assertSame(['order.id' => 7, 'step' => 'paid'], $this->attributes('checkout'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidNames(): iterable
    {
        yield 'empty' => [''];
        yield 'an integer' => [123];
        yield 'null' => [null];
        yield 'an array' => [['checkout']];
        $stringable = new class () implements \Stringable {
            public function __toString(): string
            {
                return 'checkout';
            }
        };
        yield 'a Stringable' => [$stringable];
    }

    #[Test]
    #[DataProvider('invalidNames')]
    public function aStartOrAStopWithAnInvalidNameIsIgnored(mixed $name): void
    {
        $limit = new SpansLimit(0);
        $this->collector($limit);

        $this->start($name);
        $this->stop($name);

        $this->assertSame([], $this->spans());
        $this->assertSame([], $limit->getDroppedCounts());
    }

    #[Test]
    public function anActionFiredWithoutArgumentsIsIgnored(): void
    {
        $this->collector();

        // do_action() passes an empty string when it is given no argument; a fake passes none at all.
        $this->start();
        $this->stop();
        $this->start('');
        $this->stop('');

        $this->assertSame([], $this->spans());
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidAttributes(): iterable
    {
        yield 'a string' => ['order=7'];
        yield 'null' => [null];
        yield 'an integer' => [7];
        yield 'an object' => [new \ArrayObject(['order.id' => 7])];
    }

    #[Test]
    #[DataProvider('invalidAttributes')]
    public function aStartWithInvalidAttributesStartsATimerWithout(mixed $attributes): void
    {
        $this->collector();

        $this->start('checkout', ['step' => 'cart']);
        $this->start('checkout', $attributes);
        $this->start('refund', $attributes);
        $this->stop('checkout');
        $this->stop('refund');

        $this->assertSame([['checkout', 2, 4], ['refund', 3, 5]], $this->spans(), 'the open timer was replaced; a timer was started');
        $this->assertSame([], $this->attributes('checkout'), 'the replaced start took its attributes with it');
        $this->assertSame([], $this->attributes('refund'));
    }

    #[Test]
    #[DataProvider('invalidAttributes')]
    public function aStopWithInvalidAttributesStopsTheTimerWithTheStartsAttributes(mixed $attributes): void
    {
        $this->collector();

        $this->start('checkout', ['step' => 'cart']);
        $this->stop('checkout', $attributes);
        $this->stop('checkout', ['step' => 'paid']);

        $this->assertSame([['checkout', 1, 2]], $this->spans(), 'the second stop has no start');
        $this->assertSame(['step' => 'cart'], $this->attributes('checkout'));
    }

    #[Test]
    public function attributesGivenOnOneSideOnlyAreKept(): void
    {
        $this->collector();

        $this->start('checkout', ['step' => 'cart', 'order.id' => 7]);
        $this->stop('checkout');
        $this->start('refund');
        $this->stop('refund', ['step' => 'refunded', 'order.id' => 8]);

        $this->assertSame(['step' => 'cart', 'order.id' => 7], $this->attributes('checkout'));
        $this->assertSame(['step' => 'refunded', 'order.id' => 8], $this->attributes('refund'));
    }

    #[Test]
    public function aStartWithAnEmptyNameTakesNoPlaceAmongTheOpenTimers(): void
    {
        $this->collector();
        for ($index = 0; $index < StopwatchCollector::TIMER_COUNT_LIMIT; ++$index) {
            $this->start('timer ' . $index);
        }

        // What do_action('wp_observability/start') passes: WordPress gives an action called without argument ''.
        $this->start('');
        $this->stop('timer 0');

        $this->assertSame([['timer 0', 1, 66]], $this->spans(), 'the oldest timer is still open');
    }

    #[Test]
    public function nothingIsRecordedOnceTheTracerHasEnded(): void
    {
        $limit = new SpansLimit(0);
        $this->collector($limit);

        $this->start('checkout');
        $this->tracer->end();
        $this->stop('checkout');
        $this->start('refund');
        $this->stop('refund');

        $this->assertSame([], $this->spans());
        $this->assertSame([], $limit->getDroppedCounts(), 'no place was asked for');
    }

    /**
     * The stop leaves the frames to record(), which reads them where the stop fires once the span has its place: a
     * refused stop leaves no answer for its call site, and a later stop there is classified with the directories of
     * its own time.
     */
    #[Test]
    public function aStopUnderTheMinimumLeavesItsCallSiteWithoutAnAnswer(): void
    {
        $limit = new SpansLimit(10, ['custom' => 2 * self::MS]);
        $this->collector($limit);
        $this->dir = \realpath(\sys_get_temp_dir()) . '/wpobs-stopwatch-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir . '/themes/my-theme', 0777, true); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- a test's temporary directory, not a WordPress file.
        $file = $this->dir . '/themes/my-theme/functions.php';
        \file_put_contents($file, self::CALL_SITE); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test's temporary directory, not a WordPress file.
        $site = include $file;
        $this->assertIsObject($site);
        // From now on a call site keeps the attributes it was given the first time they were worked out.
        $this->marks->record(Mark::end('plugins_loaded')->name, self::T0);

        // 1 ms, refused: had its caller been worked out, the call site would keep that answer, without the theme.
        $this->start('refused');
        $this->clock->advance(self::MS);
        $site->stop($this->hooks, 'refused');
        $GLOBALS['wp_theme_directories'] = [$this->dir . '/themes'];
        $this->start('checkout');
        $this->clock->advance(2 * self::MS);
        $site->stop($this->hooks, 'checkout');

        $this->assertSame(['custom' => 1], $limit->getDroppedCounts());
        $this->assertSame([['checkout', 3, 5]], $this->spans());
        $this->assertSame([
            'wp.component.type' => 'theme',
            'wp.component.name' => 'my-theme',
            'code.function.name' => 'class@anonymous->stop',
            'code.file.path' => $file,
            'code.line.number' => 7,
        ], $this->span('checkout')->attributes->toArray());
    }
}
