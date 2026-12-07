<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\CoreCollector;
use n5s\WpObservability\Collector\PhaseCollector;
use n5s\WpObservability\Collector\WpCliCollector;
use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Propagation\TraceContextPropagator;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingCliHooks;
use n5s\WpObservability\Tests\Support\RecordingHookRegistry;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\Span;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpanProcessorInterface;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use n5s\WpObservability\Trace\TraceState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class WpCliCollectorTest extends TestCase
{
    private RecordingCliHooks $cliHooks;

    private Marks $marks;

    private TestClock $clock;

    private RecordingProcessor $processor;

    private Tracer $tracer;

    /** @var list<list<string>> the positional arguments the resolver received */
    private array $resolved = [];

    /** @var list<string> what the collector wrote to TRACEPARENT */
    private array $environment = [];

    /** @var list<string> everything the collector gave putenv(), in order */
    private array $writes = [];

    protected function setUp(): void
    {
        $this->cliHooks = new RecordingCliHooks();
        $this->marks = new Marks();
        $this->clock = new TestClock(10_000_000_000);
        $this->processor = new RecordingProcessor();
        $this->startTracer(true);
    }

    private function startTracer(bool $sampled, RequestContext $context = RequestContext::WpCli, ?TraceState $traceState = null): void
    {
        $this->tracer = new Tracer($this->clock, TraceId::generate(), $sampled, traceState: $traceState);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('wp', SpanKind::Internal, 9_000_000_000, Attributes::create([
            RequestContext::ATTRIBUTE => $context->value,
        ]));
    }

    /**
     * A registered collector whose resolver records its arguments and returns $command, unless $resolve replaces it,
     * and whose writes to the environment are recorded: those to TRACEPARENT in $environment, all in $writes.
     *
     * @param ?\Closure(list<string>): ?string $resolve
     */
    private function collector(?string $command = 'post list', ?\Closure $resolve = null, ?TraceContextPropagator $propagator = new TraceContextPropagator()): WpCliCollector
    {
        $collector = new WpCliCollector(
            $this->marks,
            $this->cliHooks,
            $resolve ?? function (array $args) use ($command): ?string {
                $this->resolved[] = $args;

                return $command;
            },
            function (string $assignment): bool {
                $this->writes[] = $assignment;
                if (\str_starts_with($assignment, 'TRACEPARENT=')) {
                    $this->environment[] = $assignment;
                }

                return true;
            },
            $propagator,
        );
        $collector->register($this->tracer);

        return $collector;
    }

    /**
     * WP-CLI's sequence for `wp post list secret-value --format=secret-option`: run_command(), then
     * Subcommand::invoke(), which fires the parent command's invoke hooks before the command's own.
     */
    private function runCommand(int $nanoseconds = 5_000_000): void
    {
        $this->cliHooks->fire('before_run_command', ['post', 'list', 'secret-value'], ['format' => 'secret-option'], []);
        $this->cliHooks->fire('before_invoke:post', 'post');
        $this->cliHooks->fire('before_invoke:post list', 'post list');
        $this->clock->advance($nanoseconds);
        $this->cliHooks->fire('after_invoke:post', 'post');
        $this->cliHooks->fire('after_invoke:post list', 'post list');
    }

    private function traceparent(Span $span, string $flags = '01'): string
    {
        return 'TRACEPARENT=00-' . $this->tracer->getTraceId()->toString() . '-' . $span->getSpanId()->toString() . '-' . $flags;
    }

    /** @return list<SpanData> */
    private function wpCliSpans(): array
    {
        return \array_values(\array_filter($this->processor->spans, static fn (SpanData $span): bool => $span->name === 'wp.cli'));
    }

    #[Test]
    public function itAddsTheInvokeHooksOnlyOnceTheCommandIsKnown(): void
    {
        $this->collector();

        $this->assertTrue($this->cliHooks->has('before_run_command'));
        $this->assertFalse($this->cliHooks->has('before_invoke:post list'));
        $this->assertFalse($this->cliHooks->has('after_invoke:post list'));

        $this->cliHooks->fire('before_run_command', ['post', 'list'], [], []);

        $this->assertTrue($this->cliHooks->has('before_invoke:post list'));
        $this->assertTrue($this->cliHooks->has('after_invoke:post list'));
    }

    #[Test]
    public function theCommandCallbackIsTheWpCliSpan(): void
    {
        $this->collector();

        $this->runCommand();

        $this->assertSame([['post', 'list', 'secret-value']], $this->resolved);
        $span = $this->processor->get('wp.cli');
        $this->assertInstanceOf(SpanData::class, $span);
        $this->assertSame(SpanKind::Internal, $span->kind);
        $this->assertTrue($span->parentSpanId?->equals($this->tracer->getRootSpan()->getSpanId()) ?? false);
        $this->assertSame(5_000_000, $span->endEpochNanos - $span->startEpochNanos);
    }

    #[Test]
    public function aNestedRunCommandIsNotResolvedAgain(): void
    {
        $this->collector();

        $this->cliHooks->fire('before_run_command', ['post', 'list'], [], []);
        $this->cliHooks->fire('before_run_command', ['cache', 'flush'], [], []);

        $this->assertSame([['post', 'list']], $this->resolved);
        $this->assertSame('wp post list', $this->tracer->getRootSpan()->getName(), 'a nested command does not name the run');
    }

    /**
     * `wp eval-file` loads WordPress from its own callback: the package boots inside the running command, after
     * before_run_command and the invoke hooks fired, and the script may run another command in process. The fake
     * replays before_run_command, as the seam does on request.
     */
    #[Test]
    public function aLateBootInsideTheCallbackStartsTheWpCliSpanAtOnce(): void
    {
        $this->cliHooks->fire('before_run_command', ['post', 'list', 'secret-value'], ['format' => 'secret-option'], []);
        $this->cliHooks->fire('before_invoke:post', 'post');
        $this->cliHooks->fire('before_invoke:post list', 'post list');
        $this->clock->advance(1_000_000); // WP-CLI loads wp-config.php, outside wp.cli

        $collector = $this->collector();

        $this->assertSame([['post', 'list', 'secret-value']], $this->resolved, 'resolved from the arguments the hook received');
        $root = $this->tracer->getRootSpan();
        $span = $this->tracer->getCurrentSpan();
        $this->assertSame('wp.cli', $span->getName());
        $this->assertSame([$this->traceparent($root), $this->traceparent($span)], $this->environment);
        $this->assertSame('wp post list', $root->getName(), 'named at the boot');

        $this->cliHooks->fire('before_run_command', ['cache', 'flush'], [], []); // WP_CLI::run_command() in the script
        $this->cliHooks->fire('before_invoke:cache flush', 'cache flush');
        $this->clock->advance(5_000_000);
        $this->cliHooks->fire('after_invoke:cache flush', 'cache flush');
        $this->cliHooks->fire('after_invoke:post', 'post');
        $this->cliHooks->fire('after_invoke:post list', 'post list');
        $collector->nameTransaction();

        $this->assertSame([['post', 'list', 'secret-value']], $this->resolved, 'the nested command is not resolved');
        $spans = $this->wpCliSpans();
        $this->assertCount(1, $spans);
        $this->assertSame(10_001_000_000, $spans[0]->startEpochNanos, 'wp.cli starts at the boot');
        $this->assertSame(10_006_000_000, $spans[0]->endEpochNanos);
        $this->assertSame([$this->traceparent($root), $this->traceparent($span), $this->traceparent($root)], $this->environment);
        $this->assertSame('wp post list', $root->getName());
        $this->assertSame('post list', $root->getAttributes()->get('wp.cli.command'));
    }

    /**
     * A late boot still runs before wp-settings.php: the trunk phases are root children that wp.cli, already open and
     * also a root child, overlaps (design §5).
     */
    #[Test]
    public function aLateBootRecordsTheTrunkUnderTheRootBesideWpCli(): void
    {
        $this->cliHooks->fire('before_run_command', ['eval-file', 'script.php'], [], []);
        $this->cliHooks->fire('before_invoke:eval-file', 'eval-file');
        $this->clock->advance(1_000_000);
        $hooks = new RecordingHooks();
        $timestart = null;
        $core = new CoreCollector($this->marks, $hooks, $this->clock, new RecordingHookRegistry());
        (new PhaseCollector($core->boundaries(), [], $this->marks, $this->clock, $hooks, 'wp.bootstrap', static function () use (&$timestart): mixed {
            return $timestart;
        }))->register($this->tracer);
        $collector = $this->collector('eval-file');
        $core->register($this->tracer);
        $timestart = 10.002; // timer_start(), once wp-settings.php runs
        foreach (['muplugins_loaded', 'plugins_loaded', 'after_setup_theme', 'init', 'wp_loaded'] as $hook) {
            $this->clock->advance(1_000_000);
            $hooks->fire($hook);
            if ($hook === 'plugins_loaded') {
                // wp.theme is reserved, but wp.cli is open: a span started now keeps wp.cli.
                $this->assertInstanceOf(SpanId::class, $this->tracer->getActiveSpanId());
                $this->assertSame('wp.cli', $this->tracer->getCurrentSpan()->getName());
                $inside = $this->tracer->startSpan('inside');
                $inside->end();
            }
        }
        $this->clock->advance(1_000_000);
        $this->cliHooks->fire('after_invoke:eval-file', 'eval-file');
        $collector->nameTransaction();
        $this->clock->advance(1_000_000);
        $hooks->fire('shutdown');
        $this->tracer->end();

        $root = $this->tracer->getRootSpan()->getSpanId();
        $this->assertTrue($this->processor->get('inside')?->parentSpanId?->equals($this->processor->get('wp.cli')?->spanId ?? $root) ?? false);
        $windows = [];
        foreach ($this->processor->spans as $span) {
            if (!\in_array($span->name, ['wp eval-file', 'wp.shutdown', 'inside'], true)) {
                $this->assertTrue($span->parentSpanId?->equals($root) ?? false, $span->name . ' is a root child');
                $windows[$span->name] = [$span->startEpochNanos, $span->endEpochNanos];
            }
        }
        $this->assertSame([
            'wp.bootstrap' => [9_000_000_000, 10_002_000_000],
            'wp.plugins' => [10_002_000_000, 10_003_000_000],
            'wp.theme' => [10_003_000_000, 10_004_000_000],
            'wp.init' => [10_004_000_000, 10_005_000_000],
            'wp.loaded' => [10_005_000_000, 10_006_000_000],
            'wp.cli' => [10_001_000_000, 10_007_000_000],
        ], $windows);
    }

    /**
     * The phase chain of a run whose package boots in wp-config.php, Bootstrap's order. $timestart is unset at
     * register(), and set once wp-settings.php runs when $loadsWordPress.
     */
    private function chain(RecordingHooks $hooks, bool $loadsWordPress): CoreCollector
    {
        $timestart = null;
        $core = new CoreCollector($this->marks, $hooks, $this->clock, new RecordingHookRegistry());
        (new PhaseCollector($core->boundaries(), [], $this->marks, $this->clock, $hooks, 'wp.bootstrap', static function () use (&$timestart): mixed {
            return $timestart;
        }))->register($this->tracer);
        $this->collector();
        $core->register($this->tracer);
        if ($loadsWordPress) {
            $timestart = 9.5;
            foreach (['muplugins_loaded', 'plugins_loaded', 'after_setup_theme', 'init', 'wp_loaded'] as $hook) {
                $this->clock->advance(1_000_000);
                $hooks->fire($hook);
            }
        }

        return $core;
    }

    /** `wp post list`: WordPress loads first, then the command runs in the neutral stretch, unnamed under WP-CLI. */
    #[Test]
    public function aCommandRunOnceWordPressLoadedIsARootChild(): void
    {
        $this->chain(new RecordingHooks(), true);

        $this->runCommand();

        $this->assertNull($this->tracer->getActiveSpanId(), 'no phase after wp.loaded under WP-CLI');
        $this->assertTrue($this->processor->get('wp.cli')?->parentSpanId?->equals($this->tracer->getRootSpan()->getSpanId()) ?? false);
    }

    /** `@when after_wp_config_load` (wp db export): WordPress never loads, the run never leaves wp.bootstrap. */
    #[Test]
    public function aCommandThatNeverLoadsWordPressIsARootChild(): void
    {
        $hooks = new RecordingHooks();
        $this->chain($hooks, false);

        $this->runCommand();
        $hooks->fire('shutdown');

        $this->assertNull($this->tracer->getActiveSpanId(), 'wp.bootstrap reserves nothing');
        $this->assertTrue($this->processor->get('wp.cli')?->parentSpanId?->equals($this->tracer->getRootSpan()->getSpanId()) ?? false);
        $this->assertNull($this->processor->get('wp.bootstrap'), 'no chain without $timestart');
    }

    /**
     * `wp help a b …` runs the command once before WordPress loads, then again once it loaded: the package boots
     * between the two runs.
     */
    #[Test]
    public function aBootAfterTheEarlyHelpPathWaitsForTheRealRun(): void
    {
        $arguments = ['help', 'post', 'list', 'extra'];
        $this->cliHooks->fire('before_run_command', $arguments, [], []);
        $this->cliHooks->fire('before_invoke:help', 'help');
        $this->cliHooks->fire('after_invoke:help', 'help');

        $collector = $this->collector('help');

        $this->assertSame([$arguments], $this->resolved);
        $this->assertSame($this->tracer->getRootSpan(), $this->tracer->getCurrentSpan(), 'no wp.cli for the run that already ended');
        $this->assertCount(1, $this->environment, 'the root only');
        $this->assertSame('wp help', $this->tracer->getRootSpan()->getName(), 'named at the boot');

        $this->cliHooks->fire('before_run_command', $arguments, [], []);
        $this->cliHooks->fire('before_invoke:help', 'help');
        $this->clock->advance(3_000_000);
        $this->cliHooks->fire('after_invoke:help', 'help');
        $collector->nameTransaction();
        $this->tracer->end(); // a wp.cli span left open would be counted here

        $this->assertSame([$arguments], $this->resolved, 'resolved once');
        $spans = $this->wpCliSpans();
        $this->assertCount(1, $spans);
        $this->assertSame(3_000_000, $spans[0]->endEpochNanos - $spans[0]->startEpochNanos);
        $this->assertSame('wp help', $this->tracer->getRootSpan()->getName());
    }

    /** The late boot runs inside the replayed callback, which the seam runs under Rescue: register() only registers. */
    #[Test]
    public function aFailingLateBootIsContainedByTheSeam(): void
    {
        $logger = new TestLogger();
        $this->cliHooks = new RecordingCliHooks(new Rescue($logger));
        $this->cliHooks->fire('before_run_command', ['post', 'list'], [], []);
        $this->cliHooks->fire('before_invoke:post list', 'post list');

        // register() returns: the failure stays inside the seam.
        $collector = $this->collector(resolve: static fn (array $args): never => throw new \RuntimeException('resolver failure'));
        $collector->nameTransaction();

        $this->assertTrue($logger->hasErrorThatContains('resolver failure'));
        $this->assertFalse($this->tracer->hasEnded());
        $root = $this->tracer->getRootSpan();
        $this->assertSame($root, $this->tracer->getCurrentSpan(), 'no wp.cli');
        $this->assertSame('wp', $root->getName());
        $this->assertSame([$this->traceparent($root)], $this->environment);
    }

    #[Test]
    public function anUnknownCommandIsNeitherBracketedNorNamedAfterItsWords(): void
    {
        $collector = $this->collector(null);

        $this->cliHooks->fire('before_run_command', ['nope'], [], []);
        $this->cliHooks->fire('before_invoke:nope', 'nope');
        $collector->nameTransaction();
        $this->tracer->end(); // a wp.cli span opened by mistake would only be counted once ended

        $this->assertFalse($this->cliHooks->has('before_invoke:nope'));
        $this->assertFalse($this->cliHooks->has('after_invoke:nope'));
        $this->assertFalse($this->cliHooks->has('before_invoke:'), 'null never turns into the empty path');
        $this->assertSame([], $this->wpCliSpans());
        $root = $this->tracer->getRootSpan();
        $this->assertSame('wp', $root->getName());
        $this->assertFalse($root->getAttributes()->has('wp.cli.command'));
    }

    #[Test]
    public function anEmptyPathCountsAsUnresolved(): void
    {
        $collector = $this->collector('');

        $this->cliHooks->fire('before_run_command', [], [], []);
        $this->cliHooks->fire('before_invoke:', '');
        $collector->nameTransaction();
        $this->tracer->end(); // a wp.cli span opened by mistake would only be counted once ended

        $this->assertFalse($this->cliHooks->has('before_invoke:'));
        $this->assertFalse($this->cliHooks->has('after_invoke:'));
        $this->assertSame([], $this->wpCliSpans());
        $this->assertSame('wp', $this->tracer->getRootSpan()->getName(), 'never "wp " with a trailing space');
    }

    #[Test]
    public function aCommandRunningItselfAgainGetsOneSpanEndingWithTheOuterCall(): void
    {
        $this->collector();
        $this->cliHooks->fire('before_run_command', ['post', 'list'], [], []);

        $this->cliHooks->fire('before_invoke:post list', 'post list');
        $this->cliHooks->fire('before_invoke:post list', 'post list');
        $this->clock->advance(1_000_000);
        $this->cliHooks->fire('after_invoke:post list', 'post list');
        $this->assertSame([], $this->wpCliSpans(), 'the inner call does not end it');
        $this->clock->advance(1_000_000);
        $this->cliHooks->fire('after_invoke:post list', 'post list');
        $this->cliHooks->fire('after_invoke:post list', 'post list'); // one too many: ignored
        $this->tracer->end(); // a second wp.cli left open would be counted here

        $spans = $this->wpCliSpans();
        $this->assertCount(1, $spans);
        $this->assertSame(2_000_000, $spans[0]->endEpochNanos - $spans[0]->startEpochNanos);
        $this->assertCount(3, $this->environment, 'the root, wp.cli, the root again: the inner level and the extra call write nothing');
    }

    #[Test]
    public function aCommandThatExitsIsClosedAtShutdownStart(): void
    {
        $this->collector();
        $this->cliHooks->fire('before_run_command', ['post', 'list'], [], []);
        $this->cliHooks->fire('before_invoke:post list', 'post list');

        $this->marks->record('shutdown:start', 10_007_000_000);

        $this->assertSame(10_007_000_000, $this->processor->get('wp.cli')?->endEpochNanos);
    }

    #[Test]
    public function noSpanStartsOnAnEndedTracer(): void
    {
        $this->collector();
        $this->tracer->end();

        $this->runCommand();

        $this->assertNull($this->processor->get('wp.cli'));
        $this->assertCount(1, $this->environment, 'only the root written at registration: nothing for an ended root');
    }

    #[Test]
    public function aWpCliSpanEndedWithTheTracerIsNotEndedAgain(): void
    {
        $this->collector();
        $this->cliHooks->fire('before_run_command', ['post', 'list'], [], []);
        $this->cliHooks->fire('before_invoke:post list', 'post list');
        $this->tracer->end();

        $this->cliHooks->fire('after_invoke:post list', 'post list'); // no LogicException from Span::end()

        $this->assertCount(1, $this->wpCliSpans());
    }

    #[Test]
    public function aWpCliSpanEndedWithTheTracerIsNotEndedAgainAtShutdown(): void
    {
        $this->collector();
        $this->cliHooks->fire('before_run_command', ['post', 'list'], [], []);
        $this->cliHooks->fire('before_invoke:post list', 'post list');
        $this->tracer->end();

        // The command exits: no after_invoke, and no LogicException from Span::end() at the mark.
        $this->marks->record('shutdown:start', 10_007_000_000);

        $this->assertCount(1, $this->wpCliSpans());
    }

    #[Test]
    public function argumentsThatAreNotAnArrayAreIgnored(): void
    {
        $collector = $this->collector();

        $this->cliHooks->fire('before_run_command', 'post list', [], []);
        $collector->nameTransaction();

        $this->assertSame([], $this->resolved);
        $this->assertSame('wp', $this->tracer->getRootSpan()->getName());
    }

    /** @return iterable<string, array{list<mixed>}> */
    public static function argumentsThatAreNotStrings(): iterable
    {
        yield 'an integer after the command' => [['post', 'get', 5]];
        yield 'an integer in the command' => [['post', 5]];
        yield 'null first' => [[null, 'post', 'list']];
        yield 'a list first' => [[['post'], 'list']];
    }

    /**
     * WP-CLI resolves a command from strings (the declared type of Runner::find_command_to_run() since WP-CLI 3):
     * arguments holding anything else are not handed to the resolver.
     *
     * @param list<mixed> $args
     */
    #[Test]
    #[DataProvider('argumentsThatAreNotStrings')]
    public function argumentsThatAreNotAllStringsAreIgnored(array $args): void
    {
        $collector = $this->collector();

        $this->cliHooks->fire('before_run_command', $args, [], []);
        $collector->nameTransaction();

        $this->assertSame([], $this->resolved);
        $this->assertSame('wp', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function theResolverReceivesTheArgumentsAsAList(): void
    {
        $this->collector();

        $this->cliHooks->fire('before_run_command', [2 => 'post', 5 => 'list'], [], []);

        $this->assertSame([['post', 'list']], $this->resolved);
    }

    /**
     * Named as soon as the command is resolved, before it runs: a log record a WP-CLI run sends while the command runs
     * reads the root's name and wp.cli.command then.
     */
    #[Test]
    public function theRootIsNamedOnceTheCommandIsResolved(): void
    {
        $this->collector();

        $this->cliHooks->fire('before_run_command', ['post', 'list', 'secret-value'], [], []);

        $root = $this->tracer->getRootSpan();
        $this->assertSame('wp post list', $root->getName());
        $this->assertSame('post list', $root->getAttributes()->get('wp.cli.command'));
    }

    #[Test]
    public function theRootIsNamedAfterTheCommandOnce(): void
    {
        $collector = $this->collector();
        $this->runCommand();

        $collector->nameTransaction();
        $root = $this->tracer->getRootSpan();
        $this->assertSame('wp post list', $root->getName());
        $this->assertSame('post list', $root->getAttributes()->get('wp.cli.command'));

        $root->updateName('wp import');
        $collector->nameTransaction();
        $this->assertSame('wp import', $root->getName(), 'an integrator\'s later name is kept');
    }

    /** The context changed after the registration: neither the resolution nor the final call names the root. */
    #[Test]
    public function theNamerLeavesAnotherContextAlone(): void
    {
        $collector = $this->collector();
        $root = $this->tracer->getRootSpan();
        $root->updateName('GET');
        $root->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Front->value);
        $this->runCommand();

        $collector->nameTransaction();

        $this->assertSame('GET', $root->getName());
        $this->assertFalse($root->getAttributes()->has('wp.cli.command'));
    }

    /** Ended before the command is resolved: neither the resolution nor the final call names the root. */
    #[Test]
    public function theNamerLeavesAnEndedRootAlone(): void
    {
        $collector = $this->collector();
        $this->tracer->getRootSpan()->end();
        $this->cliHooks->fire('before_run_command', ['post', 'list'], [], []); // no LogicException from updateName()

        $collector->nameTransaction(); // nor here

        $this->assertSame('wp', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function theNamerCannotRunBeforeRegister(): void
    {
        $this->expectException(LogicException::class);

        (new WpCliCollector($this->marks, $this->cliHooks, static fn (array $args): ?string => null, static fn (string $assignment): bool => true))->nameTransaction();
    }

    #[Test]
    public function noArgumentReachesASpan(): void
    {
        $collector = $this->collector();
        $this->runCommand();
        $collector->nameTransaction();
        $this->tracer->end();

        $this->assertNotSame([], $this->processor->spans);
        foreach ($this->processor->spans as $span) {
            $this->assertStringNotContainsString('secret', $span->name . \json_encode($span->attributes->toArray(), \JSON_THROW_ON_ERROR));
        }
    }

    #[Test]
    public function theOutgoingTraceparentFollowsTheWpCliSpan(): void
    {
        $this->collector();
        $root = $this->tracer->getRootSpan();
        $this->assertSame([$this->traceparent($root)], $this->environment, 'the root from the registration on');

        $this->cliHooks->fire('before_run_command', ['post', 'list'], [], []);
        $this->cliHooks->fire('before_invoke:post list', 'post list');
        $span = $this->tracer->getCurrentSpan();
        $this->assertSame('wp.cli', $span->getName());
        $this->assertSame([$this->traceparent($root), $this->traceparent($span)], $this->environment);

        $this->cliHooks->fire('after_invoke:post list', 'post list');
        $this->assertSame([$this->traceparent($root), $this->traceparent($span), $this->traceparent($root)], $this->environment);
    }

    #[Test]
    public function aProcessorFailingOnWpCliLeavesTheRootInTheEnvironment(): void
    {
        $this->tracer->addSpanProcessor(new class implements SpanProcessorInterface {
            public function onEnd(SpanData $span): void
            {
                if ($span->name === 'wp.cli') {
                    throw new \RuntimeException('The collector is down.');
                }
            }

            public function forceFlush(): void
            {
            }
        });
        $this->collector();
        $this->cliHooks->fire('before_run_command', ['post', 'list'], [], []);
        $this->cliHooks->fire('before_invoke:post list', 'post list');

        try {
            $this->cliHooks->fire('after_invoke:post list', 'post list');
            $this->fail('the tracer rethrows the processor failure');
        } catch (\RuntimeException $exception) {
            $this->assertSame('The collector is down.', $exception->getMessage());
        }

        $this->assertSame($this->traceparent($this->tracer->getRootSpan()), $this->environment[\array_key_last($this->environment)]);
    }

    /**
     * Collectors::add() is public: a WpCliCollector added to a web request where WP_CLI autoloads stays inert, or
     * its TRACEPARENT would name a web root to getenv() and to every process the request launches.
     */
    #[Test]
    public function aRootOfAnotherContextWritesNoTraceparent(): void
    {
        $this->startTracer(true, RequestContext::Front);
        $collector = $this->collector();

        $this->runCommand();
        $collector->nameTransaction();
        $this->tracer->end(); // a wp.cli span opened by mistake would only be counted once ended

        $this->assertSame([], $this->environment, 'no write');
        $this->assertFalse($this->cliHooks->has('before_run_command'), 'no WP-CLI hook');
        $this->assertSame([], $this->resolved);
        $this->assertSame([], $this->wpCliSpans(), 'no wp.cli span');
        $this->assertSame('wp', $this->tracer->getRootSpan()->getName(), 'the namer leaves another context alone');
    }

    #[Test]
    public function anUnsampledRunWritesTraceFlags00(): void
    {
        $this->startTracer(false);
        $this->collector();

        $this->assertSame([$this->traceparent($this->tracer->getRootSpan(), '00')], $this->environment);
    }

    /** OTEL_PROPAGATORS without tracecontext: Bootstrap gives no propagator. */
    #[Test]
    public function withoutAPropagatorNothingIsWritten(): void
    {
        $collector = $this->collector(propagator: null);
        $this->runCommand();
        $collector->nameTransaction();

        $this->assertSame([], $this->writes);
        $this->assertCount(1, $this->wpCliSpans(), 'the span and the name stay');
        $this->assertSame('wp post list', $this->tracer->getRootSpan()->getName());
    }

    /** OTel's environment carrier: each field under its upper-case name, TRACESTATE beside TRACEPARENT. */
    #[Test]
    public function theTraceStateIsWrittenBesideTheTraceparent(): void
    {
        $this->startTracer(true, traceState: TraceState::fromString('vendor=value,other=1'));
        $this->collector();
        $root = $this->tracer->getRootSpan();
        $this->cliHooks->fire('before_run_command', ['post', 'list'], [], []);
        $this->cliHooks->fire('before_invoke:post list', 'post list');
        $span = $this->tracer->getCurrentSpan();

        $this->assertSame([
            $this->traceparent($root),
            'TRACESTATE=vendor=value,other=1',
            $this->traceparent($span),
            'TRACESTATE=vendor=value,other=1',
        ], $this->writes);
    }

    /**
     * The environment is a reused carrier: a TRACESTATE the process inherited would otherwise reach a child with a
     * TRACEPARENT that is not its own. putenv() without "=" removes the variable.
     */
    #[Test]
    public function aTraceWithoutStateClearsTraceState(): void
    {
        $this->collector();

        $this->assertSame([$this->traceparent($this->tracer->getRootSpan()), 'TRACESTATE'], $this->writes);
    }

    /** The default putenv() really removes an inherited TRACESTATE (the assignment form alone would not). */
    #[Test]
    public function theDefaultPutenvClearsAnInheritedTraceState(): void
    {
        $previous = [\getenv('TRACEPARENT'), \getenv('TRACESTATE')];
        \putenv('TRACESTATE=inherited=1'); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- sets up the inherited environment the collector clears.
        try {
            (new WpCliCollector($this->marks, $this->cliHooks, static fn (array $args): ?string => null, propagator: new TraceContextPropagator()))->register($this->tracer);

            $this->assertFalse(\getenv('TRACESTATE'));
            $this->assertSame('00-' . $this->tracer->getTraceId()->toString() . '-' . $this->tracer->getRootSpan()->getSpanId()->toString() . '-01', \getenv('TRACEPARENT'));
        } finally {
            foreach (['TRACEPARENT', 'TRACESTATE'] as $index => $name) {
                \putenv(\is_string($previous[$index]) ? $name . '=' . $previous[$index] : $name); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- restores the test process's environment.
            }
        }
    }

    #[Test]
    public function closingAtShutdownWritesNothing(): void
    {
        $this->collector();
        $this->cliHooks->fire('before_run_command', ['post', 'list'], [], []);
        $this->cliHooks->fire('before_invoke:post list', 'post list');

        $this->marks->record('shutdown:start', 10_007_000_000);

        $this->assertCount(2, $this->environment, 'the root, then wp.cli: no child process starts after shutdown');
    }
}
