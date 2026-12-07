<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use Mantle\Testkit\TestCase;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\CoreCollector;
use n5s\WpObservability\Collector\CronCollector;
use n5s\WpObservability\Collector\PhaseCollector;
use n5s\WpObservability\Collector\WpCliCollector;
use n5s\WpObservability\Hook\HooksInterface;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Phase\Mark;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Request\Constants;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingCliHooks;
use n5s\WpObservability\Tests\Support\RecordingHookRegistry;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Tests\Support\TestBoundary;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpanProcessorInterface;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\Test;

/**
 * Mantle has no wp-cron.php simulation and its dispatch_cron() defines DOING_CRON for the whole process:
 * the events are scheduled for real, the collector reads them through wp_get_ready_cron_jobs() (every
 * scheduled hook through _get_cron_array() under `wp cron event run`), and the hooks are fired by hand
 * through the recording fake with injected constants (one test goes through the real hooks instead).
 */
final class CronRequestTest extends TestCase
{
    private const string HOOK = 'wpo_test_event';

    /** PHP turns this array key into an int: wp_get_ready_cron_jobs() returns it as one. */
    private const string NUMERIC_HOOK = '1234';

    private RecordingHooks $hooks;

    private RecordingProcessor $processor;

    private Marks $marks;

    private TestClock $clock;

    private Tracer $tracer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->hooks = new RecordingHooks();
        $this->processor = new RecordingProcessor();
        $this->marks = new Marks();
        $this->clock = new TestClock(10_000_000_000);
    }

    protected function tearDown(): void
    {
        \wp_unschedule_hook(self::HOOK);
        \wp_unschedule_hook(self::NUMERIC_HOOK);
        \remove_all_actions(self::HOOK);
        parent::tearDown();
    }

    /**
     * @param Constants|\Closure(): Constants $constants a fixed value, or a reader for constants that change during the request
     * @param bool $phases with the trunk's phase chain, from the test boundary's state, and the core collector, in Bootstrap's order
     */
    private function wire(Constants|\Closure $constants, RequestContext $context = RequestContext::Cron, string $method = 'POST', ?HooksInterface $hooks = null, bool $phases = false): CronCollector
    {
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan($method, SpanKind::Server, null, Attributes::create([
            'http.request.method' => $method,
            RequestContext::ATTRIBUTE => $context->value,
        ]));
        $core = new CoreCollector($this->marks, $hooks ?? $this->hooks, $this->clock, new RecordingHookRegistry());
        if ($phases) {
            TestBoundary::collector($core->boundaries(), $this->marks, $this->clock, $hooks ?? $this->hooks)->register($this->tracer);
        }
        $reader = $constants instanceof Constants ? static fn (): Constants => $constants : $constants;
        $cron = new CronCollector($this->marks, $hooks ?? $this->hooks, $reader);
        $cron->register($this->tracer);
        if ($phases) {
            $core->register($this->tracer);
        }

        return $cron;
    }

    private function schedule(string ...$args): void
    {
        // Due a minute ago; distinct args, because WordPress refuses an identical event within ten minutes.
        $this->assertTrue(\wp_schedule_single_event(\time() - 60, self::HOOK, $args));
    }

    /** One event run the way wp-cron.php does it: our start mark, the handler, our end mark. */
    private function runEvent(string $hook = self::HOOK): void
    {
        $this->hooks->fire($hook, \PHP_INT_MIN);
        $this->clock->advance(5_000_000);
        $this->hooks->fire($hook, \PHP_INT_MAX);
    }

    /** @return list<string> */
    private function spanNames(): array
    {
        return \array_map(static fn (SpanData $span): string => $span->name, $this->processor->spans);
    }

    #[Test]
    public function everyRunOfADueEventIsASpan(): void
    {
        $this->schedule('a');
        $this->schedule('b');
        $cron = $this->wire(new Constants(doingCron: true));

        $this->hooks->fire('wp_loaded', \PHP_INT_MIN);
        $this->assertSame([\PHP_INT_MIN, \PHP_INT_MAX], $this->hooks->priorities(self::HOOK));
        $this->runEvent();
        $this->runEvent();
        $cron->nameTransaction();

        $this->assertSame(['cron.wpo_test_event', 'cron.wpo_test_event'], $this->spanNames());
        foreach ($this->processor->spans as $span) {
            $this->assertSame('wpo_test_event', $span->attributes->get('wp.cron.hook'));
            $this->assertSame(5_000_000, $span->endEpochNanos - $span->startEpochNanos);
            $this->assertTrue($span->parentSpanId?->equals($this->tracer->getRootSpan()->getSpanId()) ?? false);
        }
        $this->assertSame('POST cron', $this->tracer->getRootSpan()->getName());
        $this->assertSame('cron', $this->tracer->getRootSpan()->getAttributes()->get(RequestContext::ATTRIBUTE));
    }

    #[Test]
    public function wpCronPhpRunsItsEventsInWpCron(): void
    {
        $this->schedule('a');
        $this->wire(new Constants(doingCron: true), phases: true);

        $this->clock->advance(1_000_000);
        $this->hooks->fire('wp_loaded'); // the snapshot, then the end of wp.loaded
        $this->runEvent();
        $this->clock->advance(1_000_000);
        $this->hooks->fire('shutdown', \PHP_INT_MIN);

        $this->assertSame(['wp.loaded', 'cron.wpo_test_event', 'wp.cron'], $this->spanNames());
        [$loaded, $event, $phase] = $this->processor->spans;
        $this->assertSame([$loaded->endEpochNanos, $this->marks->get('shutdown:start')], [$phase->startEpochNanos, $phase->endEpochNanos]);
        $this->assertTrue($event->parentSpanId?->equals($phase->spanId) ?? false, 'a work span inside the phase, named at its opening: the cron context cannot change');
        $this->assertTrue($phase->parentSpanId?->equals($this->tracer->getRootSpan()->getSpanId()) ?? false);
    }

    /**
     * wp-cron.php returns instead of dying when the cron lock is not its own: under ALTERNATE_WP_CRON, spawn_cron()
     * then returns and the front request goes on. DOING_CRON is defined, but no event ran, so the root is still front.
     */
    #[Test]
    public function theAlternateCronReturnPathIsNotNamedWpCron(): void
    {
        $this->schedule('a');
        $this->wire(new Constants(doingCron: true, alternateCron: true), RequestContext::Front, 'GET', phases: true);

        $this->hooks->fire('wp_loaded'); // the snapshot, wp-cron.php returning at priority 20, then the end of wp.loaded
        $this->assertNull($this->tracer->getActiveSpanId(), 'the neutral stretch of a front request reserves nothing');
        $this->clock->advance(1_000_000);
        $this->hooks->fire('shutdown', \PHP_INT_MIN);

        $this->assertSame(['wp.loaded'], $this->spanNames());
        $this->assertSame('front', $this->tracer->getRootSpan()->getAttributes()->get(RequestContext::ATTRIBUTE));
    }

    #[Test]
    public function aRecursiveEventNestsItsSpans(): void
    {
        $this->schedule('a');
        $this->wire(new Constants(doingCron: true));
        $this->hooks->fire('wp_loaded', \PHP_INT_MIN);

        $this->hooks->fire(self::HOOK, \PHP_INT_MIN);
        $outer = $this->tracer->getCurrentSpan();
        $this->clock->advance(1_000_000);
        $this->hooks->fire(self::HOOK, \PHP_INT_MIN); // the handler fires its own hook
        $inner = $this->tracer->getCurrentSpan();
        $this->hooks->fire(self::HOOK, \PHP_INT_MAX);
        $this->assertCount(1, $this->processor->spans);
        $this->assertTrue($this->processor->spans[0]->spanId->equals($inner->getSpanId()), 'the inner run ended first');
        $this->assertSame(10_001_000_000, $this->processor->spans[0]->startEpochNanos);
        $this->hooks->fire(self::HOOK, \PHP_INT_MAX);

        $this->assertTrue($inner->getParentSpanId()?->equals($outer->getSpanId()) ?? false);
        $this->assertCount(2, $this->processor->spans);
    }

    #[Test]
    public function aNumericHookNameIsWatchedToo(): void
    {
        $this->assertTrue(\wp_schedule_single_event(\time() - 60, self::NUMERIC_HOOK));
        $this->wire(new Constants(doingCron: true));

        $this->hooks->fire('wp_loaded', \PHP_INT_MIN); // no TypeError from an int hook name
        $this->runEvent(self::NUMERIC_HOOK);

        $this->assertSame(['cron.1234'], $this->spanNames());
        $this->assertSame('1234', $this->processor->spans[0]->attributes->get('wp.cron.hook'));
    }

    #[Test]
    public function aSecondWpLoadedRegistersNoSecondBrackets(): void
    {
        $this->schedule('a');
        $this->wire(new Constants(doingCron: true));

        $this->hooks->fire('wp_loaded', \PHP_INT_MIN);
        $this->hooks->fire('wp_loaded', \PHP_INT_MIN); // a plugin calling do_action('wp_loaded')
        $this->runEvent();

        $this->assertSame([\PHP_INT_MIN, \PHP_INT_MAX], $this->hooks->priorities(self::HOOK));
        $this->assertCount(2, $this->hooks->acceptedArgs(self::HOOK), 'one start and one end bracket');
        $this->assertSame(['cron.wpo_test_event'], $this->spanNames());
    }

    #[Test]
    public function aHookDueAtTwoTimestampsIsBracketedOnce(): void
    {
        // The cron array lists the hook under each timestamp: bracketed twice, every run would open two spans.
        $this->assertTrue(\wp_schedule_single_event(\time() - 120, self::HOOK, ['a']));
        $this->assertTrue(\wp_schedule_single_event(\time() - 60, self::HOOK, ['b']));
        $this->wire(new Constants(doingCron: true));

        $this->hooks->fire('wp_loaded', \PHP_INT_MIN);
        $this->runEvent();
        $this->runEvent();

        $this->assertSame([\PHP_INT_MIN, \PHP_INT_MAX], $this->hooks->priorities(self::HOOK));
        $this->assertSame([0, 0], $this->hooks->acceptedArgs(self::HOOK), 'one start and one end bracket, neither taking the event arguments');
        $this->assertSame(['cron.wpo_test_event', 'cron.wpo_test_event'], $this->spanNames());
    }

    #[Test]
    public function theRealHooksBracketARecursiveEvent(): void
    {
        $this->schedule('a');
        // The collector's wp_loaded callback alone: _wp_cron() at priority 20 would spawn cron. Mantle
        // restores every hook after the test.
        \remove_all_actions('wp_loaded');
        $this->wire(new Constants(doingCron: true), hooks: new WpHookKitHooks(new Rescue(rethrow: true)));
        \do_action('wp_loaded');
        $recursed = false;
        \add_action(self::HOOK, static function () use (&$recursed): void {
            if ($recursed) {
                return;
            }
            $recursed = true;
            \do_action_ref_array(self::HOOK, ['inner']);
        });

        \do_action_ref_array(self::HOOK, ['a']);

        $this->assertSame(['cron.wpo_test_event', 'cron.wpo_test_event'], $this->spanNames());
        [$inner, $outer] = $this->processor->spans;
        $this->assertTrue($inner->parentSpanId?->equals($outer->spanId) ?? false, 'the inner run is a child of the outer one');
        $this->assertTrue($outer->parentSpanId?->equals($this->tracer->getRootSpan()->getSpanId()) ?? false);
    }

    #[Test]
    public function anEventRunByWpCronCorrectsAFrontRequestUnderAlternateCron(): void
    {
        $this->schedule('a');
        $constants = new Constants(alternateCron: true);
        $cron = $this->wire(static function () use (&$constants): Constants {
            return $constants;
        }, RequestContext::Front, 'GET');

        $this->hooks->fire('wp_loaded', \PHP_INT_MIN);
        $this->assertSame('front', $this->tracer->getRootSpan()->getAttributes()->get(RequestContext::ATTRIBUTE), 'a template request until wp-cron.php runs');
        // spawn_cron() requires wp-cron.php at wp_loaded priority 20, which defines DOING_CRON before its loop.
        $constants = new Constants(doingCron: true, alternateCron: true);
        $this->runEvent();
        $cron->nameTransaction();

        $this->assertSame('cron', $this->tracer->getRootSpan()->getAttributes()->get(RequestContext::ATTRIBUTE));
        $this->assertSame('GET cron', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function underAlternateCronWpLoadedHoldsTheEventsUpToTheShutdown(): void
    {
        $this->schedule('a');
        $constants = new Constants(alternateCron: true);
        $this->wire(static function () use (&$constants): Constants {
            return $constants;
        }, RequestContext::Front, 'GET', phases: true);

        // The state standing for the trunk is wp.loaded; spawn_cron() runs wp-cron.php inside wp_loaded, which dies.
        $this->hooks->fire('wp_loaded', \PHP_INT_MIN);
        $constants = new Constants(doingCron: true, alternateCron: true);
        $this->runEvent();
        $this->clock->advance(1_000_000);
        $this->hooks->fire('shutdown', \PHP_INT_MIN);

        $this->assertSame('cron', $this->tracer->getRootSpan()->getAttributes()->get(RequestContext::ATTRIBUTE));
        $this->assertSame(['cron.wpo_test_event', 'wp.loaded'], $this->spanNames(), 'no wp.cron although the context is cron');
        $this->assertSame($this->marks->get('shutdown:start'), $this->processor->spans[1]->endEpochNanos);
    }

    /**
     * The handler ran too long and another process stole the cron lock: wp-cron.php returns (wp-cron.php:194-195), so
     * spawn_cron() returns and the front request goes on, its root corrected to cron by the event.
     */
    #[Test]
    public function underAlternateCronALockStolenByAnotherProcessLeavesTheFrontWorkUnderTheRoot(): void
    {
        $this->schedule('a');
        $constants = new Constants(alternateCron: true);
        $this->wire(static function () use (&$constants): Constants {
            return $constants;
        }, RequestContext::Front, 'GET', phases: true);

        $this->hooks->fire('wp_loaded', \PHP_INT_MIN); // the snapshot, and the end of wp.loaded armed
        $constants = new Constants(doingCron: true, alternateCron: true);
        $this->runEvent();
        $this->clock->advance(1_000_000);
        $this->hooks->fire('wp_loaded', \PHP_INT_MAX); // wp-cron.php returned: wp_loaded ends
        $this->assertNull($this->tracer->getActiveSpanId(), 'no reservation: the boot context, front, is correctable');
        $this->tracer->startSpan('wp.rest.dispatch')->end(); // a rest_do_request() from the page
        $this->clock->advance(1_000_000);
        $this->hooks->fire('shutdown', \PHP_INT_MIN);

        $this->assertSame(['cron.wpo_test_event', 'wp.loaded', 'wp.rest.dispatch', 'wp.cron'], $this->spanNames(), 'wp.cron named at the shutdown, after the corrected context');
        $work = $this->processor->spans[2];
        $this->assertTrue($work->parentSpanId?->equals($this->tracer->getRootSpan()->getSpanId()) ?? false, 'the page\'s work is not under wp.cron');
    }

    /** The trunk seen from wp.init, so that wp.loaded opens through its boundary and reserves its id. */
    #[Test]
    public function underAlternateCronTheEventSpansAreChildrenOfWpLoaded(): void
    {
        $this->schedule('a');
        $constants = new Constants(alternateCron: true);
        $cron = $this->wire(static function () use (&$constants): Constants {
            return $constants;
        }, RequestContext::Front, 'GET');
        $reads = 0;
        $core = new CoreCollector($this->marks, $this->hooks, $this->clock, new RecordingHookRegistry());
        // register() reads $timestart unset, as before wp-settings.php; set ever after.
        (new PhaseCollector($core->boundaries(), [], $this->marks, $this->clock, $this->hooks, 'wp.init', static function () use (&$reads): ?float {
            return $reads++ === 0 ? null : 1.0;
        }))->register($this->tracer);
        $core->register($this->tracer);

        $this->clock->advance(1_000_000);
        $this->hooks->fire('init');
        $this->hooks->fire('wp_loaded', \PHP_INT_MIN);
        $constants = new Constants(doingCron: true, alternateCron: true);
        $this->runEvent();
        $this->clock->advance(1_000_000);
        $this->hooks->fire('shutdown', \PHP_INT_MIN);
        $cron->nameTransaction();

        $this->assertSame(['wp.init', 'cron.wpo_test_event', 'wp.loaded'], $this->spanNames());
        [, $event, $loaded] = $this->processor->spans;
        $this->assertTrue($event->parentSpanId?->equals($loaded->spanId) ?? false, 'wp-cron.php runs inside wp_loaded');
        $this->assertSame($this->marks->get('shutdown:start'), $loaded->endEpochNanos);
    }

    #[Test]
    public function aDueHookFiredByHandLeavesTheContextAlone(): void
    {
        $this->schedule('a');
        $cron = $this->wire(new Constants(alternateCron: true), RequestContext::Admin);
        $this->hooks->fire('wp_loaded', \PHP_INT_MIN);

        $this->runEvent(); // a plugin's "run now" button: no wp-cron.php, no DOING_CRON
        $cron->nameTransaction();

        $this->assertSame('admin', $this->tracer->getRootSpan()->getAttributes()->get(RequestContext::ATTRIBUTE));
        $this->assertSame('POST', $this->tracer->getRootSpan()->getName(), 'not named cron');
        $this->assertSame(['cron.wpo_test_event'], $this->spanNames(), 'the run is still a span');
    }

    #[Test]
    public function aRootEndedByTheIntegratorIsNotCorrected(): void
    {
        $this->schedule('a');
        $this->wire(new Constants(doingCron: true, alternateCron: true), RequestContext::Front, 'GET');
        $this->hooks->fire('wp_loaded', \PHP_INT_MIN);
        $this->tracer->getRootSpan()->end();

        $this->runEvent(); // no LogicException from setAttribute()

        $this->assertSame(['GET', 'cron.wpo_test_event'], $this->spanNames());
        $this->assertSame('front', $this->processor->spans[0]->attributes->get(RequestContext::ATTRIBUTE));
    }

    #[Test]
    public function withoutEitherFlagNothingIsWatched(): void
    {
        $this->schedule('a');
        $this->wire(new Constants(), RequestContext::Front, 'GET');

        $this->hooks->fire('wp_loaded', \PHP_INT_MIN);

        $this->assertFalse($this->hooks->has(self::HOOK));
    }

    #[Test]
    public function anEventLeftOpenEndsAtTheShutdownMark(): void
    {
        $this->schedule('a');
        $this->wire(new Constants(doingCron: true));
        $this->hooks->fire('wp_loaded', \PHP_INT_MIN);

        $this->hooks->fire(self::HOOK, \PHP_INT_MIN); // the handler calls exit: no end mark
        $this->clock->advance(7_000_000);
        $this->marks->record(Mark::start('shutdown')->name, $this->clock->now());

        $this->assertSame(['cron.wpo_test_event'], $this->spanNames());
        $this->assertSame($this->clock->now(), $this->processor->spans[0]->endEpochNanos);
    }

    #[Test]
    public function aFailingProcessorAtShutdownStillEndsEveryOpenEvent(): void
    {
        $this->schedule('a');
        $this->wire(new Constants(doingCron: true));
        $this->tracer->addSpanProcessor(new class implements SpanProcessorInterface {
            public function onEnd(SpanData $span): void
            {
                throw new \RuntimeException('The collector is down: ' . $span->startEpochNanos);
            }

            public function forceFlush(): void
            {
            }
        });
        $this->hooks->fire('wp_loaded', \PHP_INT_MIN);
        $this->hooks->fire(self::HOOK, \PHP_INT_MIN);
        $this->clock->advance(1_000_000);
        $this->hooks->fire(self::HOOK, \PHP_INT_MIN); // the handler fires its own hook, then exits

        try {
            $this->marks->record(Mark::start('shutdown')->name, $this->clock->now());
            $this->fail('the first failure is rethrown after the loop');
        } catch (\RuntimeException $exception) {
            $this->assertSame('The collector is down: 10001000000', $exception->getMessage(), 'the first failure: the inner run ends first');
        }

        $this->assertSame(['cron.wpo_test_event', 'cron.wpo_test_event'], $this->spanNames(), 'both runs ended');
        $this->assertSame(10_001_000_000, $this->processor->spans[0]->startEpochNanos, 'innermost first');
    }

    #[Test]
    public function anEndedTracerStartsNoEventSpan(): void
    {
        $this->schedule('a');
        $this->wire(new Constants(doingCron: true));
        $this->hooks->fire('wp_loaded', \PHP_INT_MIN);
        $this->tracer->end();

        $this->hooks->fire(self::HOOK, \PHP_INT_MIN); // no LogicException from startSpan()
        $this->hooks->fire(self::HOOK, \PHP_INT_MAX); // nothing to end

        $this->assertSame(['POST'], $this->spanNames(), 'the root alone, ended with the tracer');
    }

    #[Test]
    public function runsEndedWithTheTracerAreNotEndedAgain(): void
    {
        $this->schedule('a');
        $this->wire(new Constants(doingCron: true));
        $this->hooks->fire('wp_loaded', \PHP_INT_MIN);
        $this->hooks->fire(self::HOOK, \PHP_INT_MIN);
        $this->hooks->fire(self::HOOK, \PHP_INT_MIN); // the handler fires its own hook
        $this->tracer->end(); // the integrator ends the trace inside the inner run: both runs end with it

        $this->hooks->fire(self::HOOK, \PHP_INT_MAX); // the inner run's end mark: no LogicException from Span::end()
        $this->marks->record(Mark::start('shutdown')->name, $this->clock->now()); // the outer run's: none either

        $this->assertSame(['cron.wpo_test_event', 'cron.wpo_test_event', 'POST'], $this->spanNames());
    }

    #[Test]
    public function underWpCliEveryScheduledHookIsBracketed(): void
    {
        // Not due for an hour: `wp cron event run wpo_test_event` would still run it.
        $this->assertTrue(\wp_schedule_single_event(\time() + 3600, self::HOOK, ['later']));
        $this->wire(new Constants(doingCron: true, cli: true), RequestContext::WpCli);

        $this->hooks->fire('wp_loaded', \PHP_INT_MIN);

        $this->assertSame([\PHP_INT_MIN, \PHP_INT_MAX], $this->hooks->priorities(self::HOOK));
    }

    /** `wp cron event run`: the events run inside the command callback, while wp.cli is the current span. */
    #[Test]
    public function underWpCliTheEventSpansAreChildrenOfWpCli(): void
    {
        $this->schedule('a');
        $this->wire(new Constants(doingCron: true, cli: true), RequestContext::WpCli);
        $cliHooks = new RecordingCliHooks();
        // The environment writer is a no-op: the test process's environment stays untouched.
        (new WpCliCollector($this->marks, $cliHooks, static fn (array $args): string => 'cron event run', static fn (string $assignment): bool => true))
            ->register($this->tracer);

        // WordPress loads (the snapshot at wp_loaded), then WP-CLI runs the command.
        $this->hooks->fire('wp_loaded', \PHP_INT_MIN);
        $cliHooks->fire('before_run_command', ['cron', 'event', 'run', self::HOOK], [], []);
        $cliHooks->fire('before_invoke:cron event run', 'cron event run');
        $this->runEvent();
        $cliHooks->fire('after_invoke:cron event run', 'cron event run');

        $this->assertSame(['cron.wpo_test_event', 'wp.cli'], $this->spanNames());
        [$event, $command] = $this->processor->spans;
        $this->assertTrue($event->parentSpanId?->equals($command->spanId) ?? false, 'the event span is a child of wp.cli');
        $this->assertTrue($command->parentSpanId?->equals($this->tracer->getRootSpan()->getSpanId()) ?? false);
    }

    #[Test]
    public function underWpCliWithoutDoingCronNothingIsWatched(): void
    {
        // Any other command on a site with ALTERNATE_WP_CRON: WP-CLI removes wp_cron from init, so no event runs in
        // process, not even a due one; a command that fires a cron hook by hand gets no cron span.
        $this->schedule('a');
        $this->wire(new Constants(cli: true, alternateCron: true), RequestContext::WpCli);

        $this->hooks->fire('wp_loaded', \PHP_INT_MIN);

        $this->assertFalse($this->hooks->has(self::HOOK), 'only wp cron event run runs events under WP-CLI');
    }

    #[Test]
    public function outsideWpCliAnEventNotYetDueIsNotBracketed(): void
    {
        $this->assertTrue(\wp_schedule_single_event(\time() + 3600, self::HOOK, ['later']));
        $this->wire(new Constants(doingCron: true));

        $this->hooks->fire('wp_loaded', \PHP_INT_MIN);

        $this->assertFalse($this->hooks->has(self::HOOK), 'wp-cron.php runs the due events only');
    }
}
