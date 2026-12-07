<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use Mantle\Testkit\TestCase;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\PhaseCollector;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Phase\Boundary;
use n5s\WpObservability\Phase\Mark;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Phase\SubPhase;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\Test;

/**
 * End marks against the real WP_Hook: a plugin callback at PHP_INT_MAX stays inside its phase, and an end boundary
 * re-fired from its own hook's callback is accepted at the inner firing. A filter end mark ends a sub-phase after the
 * plugin filters at PHP_INT_MAX, those added before the filter first applies.
 */
final class PhaseCollectorTest extends TestCase
{
    private const string HOOK = 'wpobs_phase_test';

    private const string FILTER = 'wpobs_phase_test_filter';

    #[Test]
    public function aPluginCallbackAtTheLastPriorityIsInsideThePhase(): void
    {
        $clock = new TestClock(1_000_000_000);
        $processor = new RecordingProcessor();
        $tracer = new Tracer($clock, TraceId::generate(), true);
        $tracer->addSpanProcessor($processor);
        $tracer->startSpan('GET', SpanKind::Server);
        $timestart = null;
        (new PhaseCollector([Boundary::end(self::HOOK)->withFrom('wp.test')->withTo(null)], [], new Marks(), $clock, new WpHookKitHooks(new Rescue(rethrow: true)), 'wp.test', static function () use (&$timestart): mixed {
            return $timestart;
        }))->register($tracer);
        $timestart = 0.5;
        // A plugin, loaded after the boot, hooks the last priority to run last.
        \add_action(self::HOOK, static fn () => $clock->advance(5_000_000), \PHP_INT_MAX);

        \do_action(self::HOOK);
        \do_action(self::HOOK); // armed once: a second firing adds no second end callback

        $phase = $processor->get('wp.test');
        $this->assertInstanceOf(SpanData::class, $phase);
        $this->assertSame(5_000_000, $phase->endEpochNanos - $phase->startEpochNanos);
        $this->assertCount(2, $GLOBALS['wp_filter'][self::HOOK]->callbacks[\PHP_INT_MAX], 'the plugin callback, then the end boundary');
    }

    #[Test]
    public function anEndBoundaryReFiredFromItsOwnHookIsAcceptedAtTheInnerFiring(): void
    {
        $clock = new TestClock(1_000_000_000);
        $processor = new RecordingProcessor();
        $tracer = new Tracer($clock, TraceId::generate(), true);
        $tracer->addSpanProcessor($processor);
        $tracer->startSpan('GET', SpanKind::Server, 1_000_000_000);
        $marks = new Marks();
        $boundaries = [Boundary::end(self::HOOK)->withFrom('first')->withTo('second')];
        // No late boot: $timestart unset at register(), set once WordPress "ran" timer_start().
        $timestart = null;
        $collector = new PhaseCollector($boundaries, [], $marks, $clock, new WpHookKitHooks(new Rescue(rethrow: true)), 'first', static function () use (&$timestart): mixed {
            return $timestart;
        });
        $collector->register($tracer);
        $timestart = 0.5;
        $fired = false;
        // A plugin firing the hook again from one of its callbacks.
        \add_action(self::HOOK, static function () use ($clock, &$fired): void {
            if ($fired) {
                return;
            }
            $fired = true;
            $clock->advance(2_000_000);
            \do_action(self::HOOK);
            $clock->advance(3_000_000);
        });

        \do_action(self::HOOK);
        $clock->advance(1_000_000);
        $collector->end();

        $this->assertSame(['first', 'second'], \array_map(static fn (SpanData $span): string => $span->name, $processor->spans), 'the outer end callback found the state moved');
        $first = $processor->get('first');
        $second = $processor->get('second');
        $this->assertInstanceOf(SpanData::class, $first);
        $this->assertInstanceOf(SpanData::class, $second);
        $this->assertSame([1_000_000_000, 1_002_000_000], [$first->startEpochNanos, $first->endEpochNanos], 'accepted at the inner firing');
        $this->assertSame([1_002_000_000, 1_006_000_000], [$second->startEpochNanos, $second->endEpochNanos]);
        $this->assertSame(1_002_000_000, $marks->get(self::HOOK . ':end'));
    }

    /** @return array{TestClock, RecordingProcessor} a chain whose phase wp.test holds a sub-phase ending with the filter */
    private function subPhase(): array
    {
        $clock = new TestClock(1_000_000_000);
        $processor = new RecordingProcessor();
        $tracer = new Tracer($clock, TraceId::generate(), true);
        $tracer->addSpanProcessor($processor);
        $tracer->startSpan('GET', SpanKind::Server, 1_000_000_000);
        $timestart = null;
        $collector = new PhaseCollector(
            [Boundary::end(self::HOOK)->withFrom('wp.test')->withTo(null)],
            [new SubPhase('wp.sub', Mark::start(self::HOOK), Mark::endFilter(self::FILTER), 'wp.test')],
            new Marks(),
            $clock,
            new WpHookKitHooks(new Rescue(rethrow: true)),
            'wp.test',
            static function () use (&$timestart): mixed {
                return $timestart;
            },
        );
        $collector->register($tracer);
        $timestart = 0.5;
        // The phase ends with the action, after the filter its callback applies.
        \add_action(self::HOOK, static fn (): string => \apply_filters(self::FILTER, 'template.php'), 10);

        return [$clock, $processor];
    }

    #[Test]
    public function aFilterEndRunsAfterThePluginFiltersAtTheLastPriorityAndPassesTheValueThrough(): void
    {
        [$clock, $processor] = $this->subPhase();
        $value = null;
        // A theme rendering at PHP_INT_MAX, as Sage 9 does, added before the filter first applies.
        \add_filter(self::FILTER, static function (string $template) use ($clock): string {
            $clock->advance(5_000_000);

            return $template . '?';
        }, \PHP_INT_MAX);
        \add_filter(self::FILTER, static function (string $template) use (&$value): string {
            $value = $template;

            return $template;
        }, \PHP_INT_MAX);

        \do_action(self::HOOK);

        $sub = $processor->get('wp.sub');
        $this->assertInstanceOf(SpanData::class, $sub);
        $this->assertSame(5_000_000, $sub->endEpochNanos - $sub->startEpochNanos, 'the theme is inside');
        $this->assertSame('template.php?', $value, 'the side effect passes the filtered value through');
        $this->assertCount(3, $GLOBALS['wp_filter'][self::FILTER]->callbacks[\PHP_INT_MAX], 'the plugin filters, then the end');
    }

    #[Test]
    public function aFilterAppliedByHandBeforeItsRealFiringArmsTheEndEarly(): void
    {
        [$clock, $processor] = $this->subPhase();
        \apply_filters(self::FILTER, 'early.php'); // a plugin applying the filter by hand, outside the sub-phase
        // A theme adding its PHP_INT_MAX filter after that: it now runs after the end.
        \add_filter(self::FILTER, static function (string $template) use ($clock): string {
            $clock->advance(5_000_000);

            return $template;
        }, \PHP_INT_MAX);

        \do_action(self::HOOK);

        $sub = $processor->get('wp.sub');
        $this->assertInstanceOf(SpanData::class, $sub);
        $this->assertSame(0, $sub->endEpochNanos - $sub->startEpochNanos, 'the theme is outside: a documented limit');
    }
}
