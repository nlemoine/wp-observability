<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\CoreCollector;
use n5s\WpObservability\Collector\PhaseCollector;
use n5s\WpObservability\Collector\TemplateRequestCollector;
use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Phase\Boundary;
use n5s\WpObservability\Phase\Mark;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Phase\SubPhase;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Tests\Support\RecordingHookRegistry;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpanProcessorInterface;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PhaseCollectorTest extends TestCase
{
    private const int ROOT_START = 9_000_000_000;

    private TestClock $clock;

    private RecordingHooks $hooks;

    private RecordingProcessor $processor;

    private Marks $marks;

    private Tracer $tracer;

    /** What the injected reader returns as WordPress's $timestart: the unit suite also runs under Mantle, where it is set. */
    private mixed $timestart = null;

    /** @var array<string, true> the constants the injected defined() reader reports */
    private array $defined = [];

    protected function setUp(): void
    {
        $this->clock = new TestClock(10_000_000_000);
        $this->hooks = new RecordingHooks();
        $this->processor = new RecordingProcessor();
        $this->marks = new Marks();
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET', SpanKind::Server, self::ROOT_START);
    }

    /**
     * @param list<Boundary> $boundaries
     * @param list<SubPhase> $subPhases
     */
    private function collector(array $boundaries, ?string $state = null, array $subPhases = []): PhaseCollector
    {
        $collector = new PhaseCollector(
            $boundaries,
            $subPhases,
            $this->marks,
            $this->clock,
            $this->hooks,
            $state,
            fn (): mixed => $this->timestart,
            fn (string $name): bool => isset($this->defined[$name]),
        );
        $collector->register($this->tracer);

        return $collector;
    }

    /**
     * A collector booted before wp-settings.php, which then runs timer_start(): the chain exists.
     *
     * @param list<Boundary> $boundaries
     * @param list<SubPhase> $subPhases
     */
    private function chain(array $boundaries, ?string $state = 'first', array $subPhases = []): PhaseCollector
    {
        $this->timestart = null;
        $collector = $this->collector($boundaries, $state, $subPhases);
        $this->timestart = 9.5;

        return $collector;
    }

    /** @return list<Boundary> fake boundaries: first, then second, then third, closed by the hooks one, two, three */
    private function boundaries(): array
    {
        return [
            Boundary::end('one')->withFrom('first')->withTo('second'),
            Boundary::end('two')->withFrom('second')->withTo('third'),
            Boundary::start('three')->withFrom('third')->withTo('fourth'),
        ];
    }

    private function tick(string $hook, ?int $priority = null, int $nanoseconds = 1_000_000): void
    {
        $this->clock->advance($nanoseconds);
        $this->hooks->fire($hook, $priority);
    }

    /** @return list<string> */
    private function names(): array
    {
        return \array_map(static fn (SpanData $span): string => $span->name, $this->processor->spans);
    }

    /** @return array{int, int} */
    private function window(string $name): array
    {
        $span = $this->processor->get($name);
        $this->assertInstanceOf(SpanData::class, $span, $name . ' was emitted');

        return [$span->startEpochNanos, $span->endEpochNanos];
    }

    private function isRootChild(string $name): bool
    {
        return $this->processor->get($name)?->parentSpanId?->equals($this->tracer->getRootSpan()->getSpanId()) ?? false;
    }

    #[Test]
    public function aStartBoundaryIsAnActionAtTheFirstPriority(): void
    {
        $this->chain([Boundary::start('three')->withFrom('first')->withTo('second')]);

        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('three'));
        $this->assertSame([0], $this->hooks->acceptedArgs('three'));
    }

    #[Test]
    public function anEndBoundaryIsArmedWhenItsHookStartsAndRunsAfterThePluginCallbacksAtTheLastPriority(): void
    {
        $this->chain($this->boundaries());
        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('one'));
        $this->hooks->addAction('one', fn () => $this->clock->advance(5_000_000), \PHP_INT_MAX, 0);

        $this->tick('one');

        $this->assertSame([\PHP_INT_MAX], $this->hooks->priorities('one'), 'the arming left once it had armed');
        $this->assertSame([self::ROOT_START, 10_006_000_000], $this->window('first'), 'the plugin callback is inside the phase');
    }

    #[Test]
    public function aFilterBoundaryIsASideEffectWithOneArgument(): void
    {
        $this->chain([Boundary::startFilter('filter')->withFrom('first')->withTo('second')]);

        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('filter'));
        $this->assertSame([1], $this->hooks->acceptedArgs('filter'));
        $this->clock->advance(1_000_000);
        $this->hooks->fire('filter', null, true);

        $this->assertSame([self::ROOT_START, 10_001_000_000], $this->window('first'));
    }

    #[Test]
    public function anAcceptedBoundaryClosesTheStretchFromTheRootStartAsAPhaseNamedAfterTheState(): void
    {
        $this->chain($this->boundaries());

        $this->tick('one', nanoseconds: 2_000_000);

        $this->assertSame(['first'], $this->names());
        $this->assertSame([self::ROOT_START, 10_002_000_000], $this->window('first'));
        $this->assertTrue($this->isRootChild('first'));
        $this->assertSame(SpanKind::Internal, $this->processor->get('first')?->kind);
        $this->assertSame(10_002_000_000, $this->marks->get('one:end'), 'the accepted mark');
    }

    #[Test]
    public function phasesAreContiguous(): void
    {
        $this->chain($this->boundaries());

        $this->tick('one');
        $this->tick('two', nanoseconds: 3_000_000);
        $this->tick('three', nanoseconds: 2_000_000);

        $this->assertSame(['first', 'second', 'third'], $this->names());
        $this->assertSame([self::ROOT_START, 10_001_000_000], $this->window('first'));
        $this->assertSame([10_001_000_000, 10_004_000_000], $this->window('second'));
        $this->assertSame([10_004_000_000, 10_006_000_000], $this->window('third'));
        $this->assertTrue($this->isRootChild('second'));
        $this->assertTrue($this->isRootChild('third'));
    }

    #[Test]
    public function aBoundaryFiredOutsideItsStatesIsIgnored(): void
    {
        $this->chain($this->boundaries());

        $this->tick('two');

        $this->assertSame([], $this->processor->spans);
        $this->assertNull($this->marks->get('two:end'), 'an ignored boundary records no mark');
    }

    #[Test]
    public function aBoundaryIgnoredEarlyIsAcceptedAtItsRealFiring(): void
    {
        $this->chain($this->boundaries());

        $this->tick('two'); // fired by hand before its time
        $this->tick('one');
        $this->tick('two');

        $this->assertSame([10_002_000_000, 10_003_000_000], $this->window('second'));
        $this->assertSame(10_003_000_000, $this->marks->get('two:end'));
    }

    #[Test]
    public function aBoundaryThatNeitherClosesNorNamesIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('one:end');

        new PhaseCollector([Boundary::end('one')->withFrom('first')], [], $this->marks, $this->clock, $this->hooks, 'first');
    }

    /** @return iterable<string, array{Boundary}> */
    public static function stateless(): iterable
    {
        yield 'a closing boundary' => [Boundary::end('one')->withTo('second')];
        yield 'a naming boundary' => [Boundary::end('one')->withName('named')];
    }

    #[Test]
    #[DataProvider('stateless')]
    public function aBoundaryAcceptedFromNoStateIsRefused(Boundary $boundary): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('one:end');

        new PhaseCollector([$boundary], [], $this->marks, $this->clock, $this->hooks, 'first');
    }

    #[Test]
    public function aFailingGuardIsReportedEvenWhenTheAcceptedBoundaryFailsToo(): void
    {
        $collector = new PhaseCollector(
            [
                Boundary::end('one')->withFrom('first')->withConstant('FIRST')->withTo('refused'),
                Boundary::end('one')->withFrom('first')->withTo('second'),
            ],
            [],
            $this->marks,
            $this->clock,
            $this->hooks,
            'first',
            fn (): mixed => $this->timestart,
            static fn (string $name): never => throw new \RuntimeException($name),
        );
        $this->timestart = null;
        $collector->register($this->tracer);
        $this->timestart = 9.5;
        $this->marks->addListener('one:end', static function (): never {
            throw new \RuntimeException('listener');
        });

        try {
            $this->tick('one');
            self::fail('expected the first failure to propagate');
        } catch (\RuntimeException $exception) {
            $this->assertSame('FIRST', $exception->getMessage(), 'the guard failed first');
        }

        $this->assertSame(['first'], $this->names(), 'the second boundary was accepted all the same');
        $this->tick('shutdown', \PHP_INT_MIN);
        $this->assertSame(['first', 'second'], $this->names());
    }

    #[Test]
    public function aSecondRegistrationIsRefused(): void
    {
        $collector = $this->chain($this->boundaries());

        try {
            $collector->register($this->tracer);
            self::fail('expected a LogicException');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('already registered', $exception->getMessage());
        }
        $this->tick('one');

        $this->assertSame(['first'], $this->names(), 'the hooks were not added twice');
        $this->assertSame([0], $this->hooks->acceptedArgs('two'));
    }

    #[Test]
    public function aBoundaryIsAcceptedFromAnyOfItsStates(): void
    {
        $this->chain([
            Boundary::end('one')->withFrom('first')->withTo('second'),
            Boundary::end('two')->withFrom('third', 'second')->withTo('fourth'),
        ]);

        $this->tick('one');
        $this->tick('two');

        $this->assertSame(['first', 'second'], $this->names());
    }

    #[Test]
    public function oneBoundaryAtMostIsAcceptedPerFiring(): void
    {
        $this->chain([
            Boundary::end('one')->withFrom('first')->withTo('second'),
            Boundary::end('one')->withFrom('second')->withTo('third'),
        ]);

        $this->tick('one');

        $this->assertSame(['first'], $this->names());
        $this->assertSame([0], $this->hooks->acceptedArgs('one'), 'one end callback for the two boundaries of the mark, the arming gone');

        $this->tick('one');

        $this->assertSame(['first', 'second'], $this->names(), 'the second boundary at the next firing');
    }

    #[Test]
    public function aConstantGuardIsReadWhenTheHookFires(): void
    {
        $this->chain([Boundary::start('three')->withFrom('first')->withConstant('REST_REQUEST')->withTo('second')]);

        $this->tick('three');
        $this->assertSame([], $this->processor->spans);

        $this->defined['REST_REQUEST'] = true;
        $this->tick('three');

        $this->assertSame([self::ROOT_START, 10_002_000_000], $this->window('first'));
    }

    #[Test]
    public function aContextGuardReadsTheRootContextWhenTheHookFires(): void
    {
        $this->chain([Boundary::start('three')->withFrom('first')->withContexts(RequestContext::Front->value, RequestContext::Rest->value)->withTo('second')]);
        $root = $this->tracer->getRootSpan();

        $this->tick('three'); // no context on the root
        $root->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Admin->value);
        $this->tick('three');
        $this->assertSame([], $this->processor->spans);

        $root->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Rest->value);
        $this->tick('three');

        $this->assertSame([self::ROOT_START, 10_003_000_000], $this->window('first'));
    }

    #[Test]
    public function bothGuardsMustHold(): void
    {
        $this->chain([Boundary::start('three')->withFrom('first')->withConstant('REST_REQUEST')->withContexts(RequestContext::Rest->value)->withTo('second')]);
        $root = $this->tracer->getRootSpan();

        $root->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Rest->value);
        $this->tick('three');
        $this->assertSame([], $this->processor->spans, 'the context holds, the constant is undefined');

        $root->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Front->value);
        $this->defined['REST_REQUEST'] = true;
        $this->tick('three');
        $this->assertSame([], $this->processor->spans, 'the constant is defined, the context does not hold');

        $root->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Rest->value);
        $this->tick('three');
        $this->assertSame(['first'], $this->names());
    }

    #[Test]
    public function theDefaultConstantReaderIsDefined(): void
    {
        $this->timestart = null;
        $collector = new PhaseCollector(
            [
                Boundary::start('three')->withFrom('first')->withConstant('WPOBS_NEVER_DEFINED')->withTo('second'),
                Boundary::start('three')->withFrom('first')->withConstant('PHP_VERSION')->withTo('third'),
            ],
            [],
            $this->marks,
            $this->clock,
            $this->hooks,
            'first',
            fn (): mixed => $this->timestart,
        );
        $collector->register($this->tracer);
        $this->timestart = 9.5;

        $this->tick('three');
        $collector->end();

        $this->assertSame(['first', 'third'], $this->names(), 'the undefined constant refused the first boundary');
    }

    #[Test]
    public function aNameIsGivenToAnUnnamedStretchTheBoundaryCloses(): void
    {
        $this->chain([
            Boundary::end('one')->withFrom('first')->withTo(null),
            Boundary::end('two')->withFrom(null)->withName('named')->withTo('third'),
            Boundary::start('three')->withFrom('third')->withName('ignored')->withTo('fourth'),
        ]);

        $this->tick('one');
        $this->tick('two');
        $this->tick('three');

        $this->assertSame(['first', 'named', 'third'], $this->names(), 'a named stretch keeps its own name');
        $this->assertSame([10_001_000_000, 10_002_000_000], $this->window('named'));
    }

    #[Test]
    public function anUnnamedStretchIsRootTimeAndTheCursorStillMoves(): void
    {
        $this->chain([
            Boundary::end('one')->withFrom('first')->withTo(null),
            Boundary::end('two')->withFrom(null)->withTo('third'),
        ]);

        $this->tick('one');
        $this->tick('two', nanoseconds: 4_000_000);
        $this->tick('shutdown', \PHP_INT_MIN);

        $this->assertSame(['first', 'third'], $this->names());
        $this->assertSame([10_005_000_000, 10_006_000_000], $this->window('third'));
        $this->assertSame(10_005_000_000, $this->marks->get('two:end'), 'the boundary closing an unnamed stretch is accepted');
    }

    #[Test]
    public function anUnnamedInitialStateEmitsNothingFromTheRootStart(): void
    {
        $this->chain([...$this->boundaries(), Boundary::start('three')->withFrom(null)->withTo('second')], null);

        $this->tick('three');
        $this->tick('two');

        $this->assertSame(['second'], $this->names());
        $this->assertSame([10_001_000_000, 10_002_000_000], $this->window('second'));
    }

    #[Test]
    public function aBoundaryAcceptedAtAnExplicitEarlierTime(): void
    {
        $this->chain([
            Boundary::end('one')->withFrom('first')->withTimestamp(static fn (): int => 9_600_000_000)->withTo('second'),
            Boundary::end('two')->withFrom('second')->withTo('third'),
        ]);
        $this->marks->addListener('one:end', function (int $time): void {
            $this->assertSame(9_600_000_000, $time, 'the accepted mark carries the explicit time');
        });

        $this->tick('one');
        $this->tick('two');

        $this->assertSame([self::ROOT_START, 9_600_000_000], $this->window('first'));
        $this->assertSame([9_600_000_000, 10_002_000_000], $this->window('second'));
        $this->assertSame(9_600_000_000, $this->marks->get('one:end'));
    }

    #[Test]
    public function aBoundaryWithoutATimeIsRefusedAndTheNextOneOfTheFiringIsAccepted(): void
    {
        $this->chain([
            Boundary::end('one')->withFrom('first')->withTimestamp(static fn (): ?int => null)->withTo('refused'),
            Boundary::end('one')->withFrom('first')->withTo('second'),
            Boundary::start('three')->withFrom('second')->withTimestamp(static fn (): ?int => null)->withTo('refused'),
        ]);

        $this->tick('one');
        $this->tick('three');
        $this->tick('shutdown', \PHP_INT_MIN);

        $this->assertSame(['first', 'second'], $this->names());
        $this->assertSame([10_001_000_000, 10_003_000_000], $this->window('second'), 'three refused: second runs to the shutdown');
        $this->assertNull($this->marks->get('three:start'));
    }

    #[Test]
    public function aBoundaryEarlierThanTheCursorEmitsNothingMovesTheStateAndKeepsTheCursor(): void
    {
        // Named at its close, the stretch reserved nothing: a reserved one is emitted at the cursor instead.
        $this->chain([
            Boundary::end('one')->withFrom('first')->withTo(null),
            Boundary::end('two')->withFrom(null)->withName('second')->withTimestamp(static fn (): int => 10_000_500_000)->withTo('third'),
            Boundary::start('three')->withFrom('third')->withTo('fourth'),
        ]);

        $this->tick('one');
        $this->tick('two'); // a wall-clock step: earlier than the cursor
        $this->tick('three');

        $this->assertSame(['first', 'third'], $this->names());
        $this->assertSame([10_001_000_000, 10_003_000_000], $this->window('third'));
        $this->assertSame(10_000_500_000, $this->marks->get('two:end'));
    }

    #[Test]
    public function aFirstBoundaryEarlierThanTheRootStartEmitsNothing(): void
    {
        $this->chain([
            Boundary::end('one')->withFrom('first')->withTimestamp(static fn (): int => self::ROOT_START - 1)->withTo('second'),
            Boundary::end('two')->withFrom('second')->withTo('third'),
        ]);

        $this->tick('one');
        $this->tick('two');

        $this->assertSame(['second'], $this->names());
        $this->assertSame([self::ROOT_START, 10_002_000_000], $this->window('second'));
    }

    #[Test]
    public function aZeroLengthStretchIsEmitted(): void
    {
        $this->chain([Boundary::end('one')->withFrom('first')->withTimestamp(static fn (): int => self::ROOT_START)->withTo('second')]);

        $this->tick('one');

        $this->assertSame([self::ROOT_START, self::ROOT_START], $this->window('first'));
    }

    #[Test]
    public function aStateIsNamedLaterWithoutMovingTheCursor(): void
    {
        $this->chain([
            Boundary::end('one')->withFrom('first')->withTo('later'),
            Boundary::start('three')->withFrom('later')->withName('later'),
        ]);

        $this->tick('one');
        $this->tick('three', nanoseconds: 3_000_000);
        $this->tick('shutdown', \PHP_INT_MIN);

        $this->assertSame(['first', 'later'], $this->names());
        $this->assertSame([10_001_000_000, 10_005_000_000], $this->window('later'), 'from the boundary that opened it');
        $this->assertSame(10_004_000_000, $this->marks->get('three:start'), 'the naming boundary records its mark');
    }

    #[Test]
    public function aStateNamedLaterIsRootTimeUntilItIsNamed(): void
    {
        $this->chain([
            Boundary::end('one')->withFrom('first')->withTo('later'),
            Boundary::start('three')->withFrom('later')->withName('later'),
        ]);

        $this->tick('one');
        $this->tick('shutdown', \PHP_INT_MIN);

        $this->assertSame(['first'], $this->names());
        $this->assertNull($this->marks->get('three:start'));
    }

    #[Test]
    public function everyStateANamingBoundaryIsAcceptedFromOpensUnnamed(): void
    {
        $this->chain([
            Boundary::start('three')->withFrom('a')->withName('a'),
            Boundary::start('three')->withFrom('other', 'b')->withName('b'),
            Boundary::end('one')->withFrom('first')->withTo('a'),
            Boundary::end('two')->withFrom('a')->withTo('b'),
            Boundary::end('one')->withFrom('b')->withTo('c'),
        ]);

        $this->tick('one');
        $this->tick('two');
        $this->tick('one');
        $this->tick('shutdown', \PHP_INT_MIN);

        $this->assertSame(['first', 'c'], $this->names(), 'a and b were never named');
    }

    #[Test]
    public function theUnnamedStateIsNamedLaterOnceAndTheNamingBoundaryDoesNotCloseIt(): void
    {
        $this->chain([
            Boundary::end('one')->withFrom('first')->withTo(null),
            Boundary::startFilter('filter')->withFrom(null)->withName('named'),
            Boundary::start('three')->withFrom(null)->withName('renamed'),
            Boundary::end('two')->withFrom(null)->withName('closing')->withTo('second'),
        ]);

        $this->tick('one');
        $this->clock->advance(1_000_000);
        $this->hooks->fire('filter', null, true);
        $this->tick('three');
        $this->tick('two');

        $this->assertSame(['first', 'named'], $this->names(), 'the first name wins, the state never changed');
        $this->assertSame([10_001_000_000, 10_004_000_000], $this->window('named'));
    }

    #[Test]
    public function aNamingBoundaryDeclaredBeforeAClosingOneOnTheSameMarkTakesPrecedence(): void
    {
        $this->chain([
            Boundary::end('one')->withFrom('first')->withTo(null),
            Boundary::end('two')->withFrom(null)->withName('named'),
            Boundary::end('two')->withFrom(null)->withTo('third'),
        ]);

        $this->tick('one');
        $this->tick('two', nanoseconds: 2_000_000);
        $this->tick('shutdown', \PHP_INT_MIN);

        $this->assertSame(['first', 'named'], $this->names(), 'one acceptance per firing: the stretch was named, not closed');
        $this->assertSame([10_001_000_000, 10_004_000_000], $this->window('named'));
    }

    #[Test]
    public function theOpenStretchClosesAtShutdownBeforeTheShutdownSpanOpens(): void
    {
        $core = new CoreCollector($this->marks, $this->hooks, $this->clock, new RecordingHookRegistry());
        $this->chain($this->boundaries());
        $core->register($this->tracer);
        $this->marks->addListener('shutdown:start', function (): void {
            $this->assertSame(['first', 'second'], $this->names(), 'closed before the later listeners run');
            $this->assertSame('wp.shutdown', $this->tracer->getCurrentSpan()->getName());
        });

        $this->tick('one');
        $this->tick('shutdown', \PHP_INT_MIN);

        $this->assertSame([10_001_000_000, 10_002_000_000], $this->window('second'));
        $this->assertSame(10_002_000_000, $this->tracer->getCurrentSpan()->getStartEpochNanos());
    }

    #[Test]
    public function noBoundaryIsAcceptedAfterTheClose(): void
    {
        $collector = $this->chain($this->boundaries());

        $this->tick('shutdown', \PHP_INT_MIN);
        $this->tick('one');
        $collector->end();

        $this->assertSame(['first'], $this->names());
        $this->assertNull($this->marks->get('one:end'));
    }

    #[Test]
    public function endClosesTheOpenStretchWhenTheShutdownActionNeverFired(): void
    {
        $collector = $this->chain($this->boundaries());
        $this->tick('one');
        $this->clock->advance(7_000_000);

        $collector->end();
        $collector->end();
        $this->tick('shutdown', \PHP_INT_MIN);
        $this->tick('two');

        $this->assertSame(['first', 'second'], $this->names(), 'closed once');
        $this->assertSame([10_001_000_000, 10_008_000_000], $this->window('second'));
    }

    #[Test]
    public function endAppliesTheFirstAcceptedNameDeclaredOnTheStartOfShutdown(): void
    {
        $collector = $this->chain([
            Boundary::end('one')->withFrom('first')->withTo(null),
            Boundary::start('two')->withFrom(null)->withName('another hook'),
            Boundary::start('shutdown')->withFrom(null)->withName('closing')->withTo('second'),
            Boundary::start('shutdown')->withFrom('other')->withName('refused'),
            Boundary::start('shutdown')->withFrom(null)->withName('named'),
            Boundary::start('shutdown')->withFrom(null)->withName('later'),
        ]);
        $this->tick('one');
        $this->clock->advance(1_000_000);

        $collector->end();

        $this->assertSame(['first', 'named'], $this->names());
        $this->assertSame([10_001_000_000, 10_002_000_000], $this->window('named'));
        $this->assertNull($this->marks->get('shutdown:start'));
    }

    #[Test]
    public function endEvaluatesNoNameAfterTheAcceptedOne(): void
    {
        $this->timestart = null;
        $collector = new PhaseCollector(
            [
                Boundary::start('shutdown')->withFrom('first')->withName('named'),
                Boundary::start('shutdown')->withFrom('first')->withConstant('BROKEN')->withName('broken'),
                Boundary::end('one')->withFrom('first')->withTo(null),
            ],
            [],
            $this->marks,
            $this->clock,
            $this->hooks,
            'first',
            fn (): mixed => $this->timestart,
            static fn (): never => throw new \RuntimeException('reader'),
        );
        $collector->register($this->tracer);
        $this->timestart = 9.5;
        $this->clock->advance(1_000_000);

        $collector->end(); // no failure from the second guard

        $this->assertSame(['named'], $this->names());
    }

    #[Test]
    public function endKeepsANameGivenEarlierAndIgnoresAClosingBoundaryOnTheStartOfShutdown(): void
    {
        $collector = $this->chain([
            Boundary::end('one')->withFrom('first')->withTo(null),
            Boundary::start('three')->withFrom(null)->withName('earlier'),
            Boundary::start('shutdown')->withFrom(null)->withTo('closing'),
            Boundary::start('shutdown')->withFrom(null)->withName('named'),
        ]);
        $this->tick('one');
        $this->tick('three');

        $collector->end();

        $this->assertSame(['first', 'earlier'], $this->names(), 'the first name wins; no closing boundary is accepted by end()');
    }

    #[Test]
    public function endStillClosesTheStretchWhenANamingGuardFails(): void
    {
        $this->timestart = null;
        $collector = new PhaseCollector(
            [
                Boundary::start('shutdown')->withFrom('first')->withConstant('BROKEN')->withName('named'),
                Boundary::end('one')->withFrom('first')->withTo('second'),
            ],
            [],
            $this->marks,
            $this->clock,
            $this->hooks,
            'first',
            fn (): mixed => $this->timestart,
            static fn (): never => throw new \RuntimeException('reader'),
        );
        $collector->register($this->tracer);
        $this->timestart = 9.5;

        try {
            $collector->end();
            self::fail('expected the reader failure to propagate');
        } catch (\RuntimeException $exception) {
            $this->assertSame('reader', $exception->getMessage());
        }
        $this->tick('one');

        $this->assertNull($this->marks->get('one:end'), 'closed: no boundary is accepted afterwards');
    }

    #[Test]
    public function endAfterTheShutdownCloseEmitsNothing(): void
    {
        $collector = $this->chain($this->boundaries());
        $this->tick('shutdown', \PHP_INT_MIN);

        $collector->end();

        $this->assertSame(['first'], $this->names());
    }

    #[Test]
    public function endBeforeRegisterDoesNothing(): void
    {
        $collector = new PhaseCollector($this->boundaries(), [], $this->marks, $this->clock, $this->hooks, 'first', static fn (): float => 9.5);

        $collector->end();

        $this->assertSame([], $this->processor->spans);
    }

    #[Test]
    public function aPhaseCutByAnExitAdoptsTheWaitingDetailSpansUpToItsClose(): void
    {
        $collector = $this->chain($this->boundaries());
        $this->tick('one');
        // Detail spans wait under the root for a span that contains them.
        $this->tracer->recordSpan('detail', 10_002_000_000, 10_003_000_000);
        $this->tracer->recordSpan('late', 10_004_000_000, 10_006_000_000);
        $this->clock->advance(5_000_000);

        $collector->end();

        $second = $this->processor->get('second');
        $this->assertInstanceOf(SpanData::class, $second);
        $this->assertTrue($this->processor->get('detail')?->parentSpanId?->equals($second->spanId) ?? false);
        $this->assertTrue($this->processor->get('late')?->parentSpanId?->equals($second->spanId) ?? false);
    }

    #[Test]
    public function aSpanRecordedByAListenerOfTheAcceptedMarkIsAChildOfTheClosedPhase(): void
    {
        $this->chain($this->boundaries());
        $this->marks->addListener('one:end', function (int $time): void {
            $this->assertSame([], $this->processor->spans, 'the listener runs before the phase is emitted');
            $this->tracer->recordSpan('detail', $time - 500_000, $time);
        });

        $this->tick('one');

        $first = $this->processor->get('first');
        $this->assertInstanceOf(SpanData::class, $first);
        $this->assertTrue($this->processor->get('detail')?->parentSpanId?->equals($first->spanId) ?? false);
    }

    #[Test]
    public function aFailingListenerOfTheAcceptedMarkLosesNeitherThePhaseNorTheMove(): void
    {
        $this->chain($this->boundaries());
        $this->marks->addListener('one:end', static function (): never {
            throw new \RuntimeException('listener');
        });

        try {
            $this->tick('one');
            self::fail('expected the listener failure to propagate');
        } catch (\RuntimeException $exception) {
            $this->assertSame('listener', $exception->getMessage());
        }
        $this->tick('two');

        $this->assertSame(['first', 'second'], $this->names());
    }

    #[Test]
    public function aListenerFiringTheHookAgainCannotHaveTheBoundaryAcceptedTwice(): void
    {
        $this->chain([Boundary::start('three')->withFrom('first')->withTo('second')]);
        $fired = false;
        $this->marks->addListener('three:start', function () use (&$fired): void {
            if (!$fired) {
                $fired = true;
                $this->hooks->fire('three');
            }
        });

        $this->tick('three');

        $this->assertSame(['first'], $this->names(), 'the inner firing found the state already moved');
    }

    #[Test]
    public function aHookFiredAgainFromItsOwnCallbackIsAcceptedAtTheInnerFiring(): void
    {
        $this->chain($this->boundaries());
        $fired = false;
        $this->hooks->addAction('one', function () use (&$fired): void {
            if ($fired) {
                return;
            }
            $fired = true;
            $this->clock->advance(2_000_000);
            $this->hooks->fire('one');
            $this->clock->advance(3_000_000);
        }, 10, 0);

        $this->tick('one');
        $this->tick('two');

        $this->assertSame(['first', 'second'], $this->names());
        $this->assertSame([self::ROOT_START, 10_003_000_000], $this->window('first'));
        $this->assertSame([10_003_000_000, 10_007_000_000], $this->window('second'));
        $this->assertSame(10_003_000_000, $this->marks->get('one:end'));
    }

    #[Test]
    public function withoutTimestartBoundariesMoveTheStateButEmitNothing(): void
    {
        $this->timestart = null; // a WP-CLI command that never loads WordPress
        $collector = $this->collector($this->boundaries(), 'first');

        $this->tick('one');
        $this->tick('two');
        $this->tick('shutdown', \PHP_INT_MIN);
        $collector->end();

        $this->assertSame([], $this->processor->spans);
        $this->assertSame(10_001_000_000, $this->marks->get('one:end'));
        $this->assertSame(10_002_000_000, $this->marks->get('two:end'));
    }

    #[Test]
    public function aBootAfterWpSettingsHasNoChainButTheShutdownSpanStillOpens(): void
    {
        $this->timestart = 9.5; // already set: the package booted from a plugin
        $core = new CoreCollector($this->marks, $this->hooks, $this->clock, new RecordingHookRegistry());
        $this->collector($this->boundaries(), 'first');
        $core->register($this->tracer);

        $this->tick('one');
        $this->tick('shutdown', \PHP_INT_MIN);

        $this->assertSame([], $this->processor->spans);
        $this->assertSame(10_001_000_000, $this->marks->get('one:end'), 'the state still moves');
        $this->assertSame('wp.shutdown', $this->tracer->getCurrentSpan()->getName());
        $this->assertSame(10_002_000_000, $this->marks->get('shutdown:start'));
    }

    #[Test]
    public function aMarkOtherCollectorsReadIsRecordedOnItsFirstFiringWithoutAChain(): void
    {
        $this->timestart = 9.5;
        $this->collector([]);

        $this->tick('muplugins_loaded');
        $this->tick('plugins_loaded');
        $this->tick('muplugins_loaded');
        $this->tick('shutdown', \PHP_INT_MIN);

        $this->assertSame(10_001_000_000, $this->marks->get('muplugins_loaded:end'));
        $this->assertSame(10_002_000_000, $this->marks->get('plugins_loaded:end'));
        $this->assertSame(10_004_000_000, $this->marks->get('shutdown:start'));
        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('shutdown'));
    }

    #[Test]
    public function aRecordedMarkIsRecordedOnItsFirstFiringWhenItsBoundaryIsIgnored(): void
    {
        $this->chain([Boundary::end('plugins_loaded')->withFrom('second')->withTo('third')]);

        $this->tick('plugins_loaded'); // in the state first: ignored
        $this->assertSame(10_001_000_000, $this->marks->get('plugins_loaded:end'));
        $this->assertSame([], $this->processor->spans);
    }

    #[Test]
    public function aRecordedMarkIsRecordedWhenEvaluatingItsBoundaryFails(): void
    {
        $this->timestart = null;
        (new PhaseCollector(
            [Boundary::end('plugins_loaded')->withFrom('first')->withConstant('REST_REQUEST')->withTo('second')],
            [],
            $this->marks,
            $this->clock,
            $this->hooks,
            'first',
            fn (): mixed => $this->timestart,
            static fn (): never => throw new \RuntimeException('reader'),
        ))->register($this->tracer);

        try {
            $this->tick('plugins_loaded');
            self::fail('expected the reader failure to propagate');
        } catch (\RuntimeException $exception) {
            $this->assertSame('reader', $exception->getMessage());
        }

        $this->assertSame(10_001_000_000, $this->marks->get('plugins_loaded:end'));
    }

    #[Test]
    public function aThrowingGuardReaderStopsNoOtherBoundaryOfTheMark(): void
    {
        $this->timestart = null;
        (new PhaseCollector(
            [
                Boundary::end('one')->withFrom('first')->withConstant('BROKEN')->withTo('broken'),
                Boundary::end('one')->withFrom('first')->withConstant('FINE')->withTo('second'),
            ],
            [],
            $this->marks,
            $this->clock,
            $this->hooks,
            'first',
            fn (): mixed => $this->timestart,
            static fn (string $name): bool => $name === 'FINE' ? true : throw new \RuntimeException('reader'),
        ))->register($this->tracer);
        $this->timestart = 9.5;

        try {
            $this->tick('one');
            self::fail('expected the reader failure to propagate');
        } catch (\RuntimeException $exception) {
            $this->assertSame('reader', $exception->getMessage());
        }

        $this->assertSame(['first'], $this->names(), 'the next boundary was evaluated and accepted');
        $this->assertSame(10_001_000_000, $this->marks->get('one:end'));
        $this->tick('shutdown', \PHP_INT_MIN);
        $this->assertSame(['first', 'second'], $this->names());
    }

    #[Test]
    public function theFirstOfTwoGuardReaderFailuresIsRethrown(): void
    {
        $this->timestart = null;
        (new PhaseCollector(
            [
                Boundary::end('one')->withFrom('first')->withConstant('FIRST')->withTo('second'),
                Boundary::end('one')->withFrom('first')->withConstant('SECOND')->withTo('third'),
            ],
            [],
            $this->marks,
            $this->clock,
            $this->hooks,
            'first',
            fn (): mixed => $this->timestart,
            static fn (string $name): never => throw new \RuntimeException($name),
        ))->register($this->tracer);

        try {
            $this->tick('one');
            self::fail('expected the reader failure to propagate');
        } catch (\RuntimeException $exception) {
            $this->assertSame('FIRST', $exception->getMessage());
        }
    }

    #[Test]
    public function aRecordedMarkIsRecordedWhenTheAcceptedTimeFails(): void
    {
        $this->chain([Boundary::end('plugins_loaded')->withFrom('first')->withTimestamp(static fn (): never => throw new \RuntimeException('timestamp'))->withTo('second')]);

        try {
            $this->tick('plugins_loaded');
            self::fail('expected the timestamp failure to propagate');
        } catch (\RuntimeException $exception) {
            $this->assertSame('timestamp', $exception->getMessage());
        }

        $this->assertSame(10_001_000_000, $this->marks->get('plugins_loaded:end'), 'at the firing');
    }

    #[Test]
    public function aFailingAcceptedTimeStopsNoneOfTheNextBoundaries(): void
    {
        $this->chain([
            Boundary::end('one')->withFrom('first')->withTimestamp(static fn (): never => throw new \RuntimeException('timestamp'))->withTo('refused'),
            Boundary::end('one')->withFrom('first')->withTo('second'),
        ]);

        try {
            $this->tick('one');
            self::fail('expected the timestamp failure to propagate');
        } catch (\RuntimeException $exception) {
            $this->assertSame('timestamp', $exception->getMessage());
        }

        $this->assertSame(['first'], $this->names());
        $this->assertSame(10_001_000_000, $this->marks->get('one:end'), 'the next boundary was accepted');
    }

    #[Test]
    public function aRecordedMarkOfAnAcceptedBoundaryKeepsTheAcceptedTime(): void
    {
        $this->chain([Boundary::end('plugins_loaded')->withFrom('first')->withTimestamp(static fn (): int => 9_700_000_000)->withTo('second')]);

        $this->tick('plugins_loaded');

        $this->assertSame(9_700_000_000, $this->marks->get('plugins_loaded:end'));
    }

    #[Test]
    public function anEndedTracerGetsNoPhaseButTheStateStillMoves(): void
    {
        $collector = $this->chain($this->boundaries());
        $this->tracer->end();
        $count = \count($this->processor->spans);

        $this->tick('one');
        $this->tick('shutdown', \PHP_INT_MIN);
        $collector->end();

        $this->assertCount($count, $this->processor->spans);
        $this->assertSame(10_001_000_000, $this->marks->get('one:end'));
    }

    #[Test]
    public function aRootSpanEndedByTheIntegratorGetsNoLaterPhaseButTheReservedOne(): void
    {
        $collector = $this->chain($this->boundaries());
        $this->tick('one');
        $this->tracer->getRootSpan()->end();

        $this->tick('two');
        $collector->end();

        $this->assertSame(['first', 'GET', 'second'], $this->names(), 'second was reserved before the root ended; third opened after it, reserving nothing');
        $this->assertSame(10_002_000_000, $this->marks->get('two:end'), 'the state still moves');
        $this->assertNull($this->tracer->getActiveSpanId());
    }

    #[Test]
    public function aWorkSpanStartedInANamedStretchIsAChildOfItsPhase(): void
    {
        $this->chain($this->boundaries());
        $before = $this->tracer->startSpan('before');
        $before->end();
        $this->tick('one');

        $work = $this->tracer->startSpan('work');
        $this->clock->advance(500_000);
        $work->end();
        $this->tick('two');

        $second = $this->processor->get('second');
        $this->assertInstanceOf(SpanData::class, $second);
        $this->assertTrue($this->processor->get('work')?->parentSpanId?->equals($second->spanId) ?? false);
        $this->assertTrue($this->isRootChild('before'), 'the stretch the chain starts in reserves nothing (wp.bootstrap)');
        $this->assertTrue($this->isRootChild('second'));
        $third = $this->tracer->getActiveSpanId();
        $this->assertInstanceOf(SpanId::class, $third, 'third is reserved in turn');
        $this->assertFalse($third->equals($second->spanId));
    }

    #[Test]
    public function aWorkSpanStartedInsideAnotherKeepsIt(): void
    {
        $this->chain($this->boundaries());
        $this->tick('one');

        $outer = $this->tracer->startSpan('outer');
        $inner = $this->tracer->startSpan('inner');

        $this->assertTrue($inner->getParentSpanId()?->equals($outer->getSpanId()) ?? false);
        $this->assertTrue($outer->getParentSpanId()?->equals($this->tracer->getActiveSpanId() ?? $outer->getSpanId()) ?? false);
    }

    #[Test]
    public function aDetailSpanRecordedWhileTheRootIsTheOnlyOpenSpanWaitsUnderItAndThePhaseAdoptsIt(): void
    {
        $this->chain($this->boundaries());
        $this->tick('one');

        $this->assertNull($this->tracer->recordSpan('detail', 10_001_500_000, 10_001_800_000), 'it waits under the root');
        $this->tick('two');

        $second = $this->processor->get('second');
        $this->assertInstanceOf(SpanData::class, $second);
        $this->assertTrue($this->processor->get('detail')?->parentSpanId?->equals($second->spanId) ?? false);
    }

    /** @return iterable<string, array{mixed}> */
    public static function uncertainChains(): iterable
    {
        yield 'a late boot' => [9.5];
        yield 'no timestart' => [null];
    }

    #[Test]
    #[DataProvider('uncertainChains')]
    public function withoutACertainChainNothingIsReserved(mixed $timestart): void
    {
        $this->timestart = $timestart;
        $this->collector($this->boundaries(), 'first');
        $this->tick('one');

        $work = $this->tracer->startSpan('work');

        $this->assertTrue($work->getParentSpanId()?->equals($this->tracer->getRootSpan()->getSpanId()) ?? false);
        $this->assertNull($this->tracer->getActiveSpanId());
    }

    #[Test]
    public function aStateNamedLaterReservesWhenItGetsItsName(): void
    {
        $this->chain([
            Boundary::end('one')->withFrom('first')->withTo('later'),
            Boundary::start('three')->withFrom('later')->withName('later'),
        ]);
        $this->tick('one');
        $unnamed = $this->tracer->startSpan('unnamed');
        $unnamed->end();

        $this->tick('three');
        $named = $this->tracer->startSpan('named');
        $named->end();
        $this->tick('shutdown', \PHP_INT_MIN);

        $later = $this->processor->get('later');
        $this->assertInstanceOf(SpanData::class, $later);
        $this->assertTrue($this->isRootChild('unnamed'), 'root time until it is named');
        $this->assertTrue($this->processor->get('named')?->parentSpanId?->equals($later->spanId) ?? false);
        $this->assertNull($this->tracer->getActiveSpanId(), 'detached at the close');
    }

    #[Test]
    public function aSecondNamingKeepsTheFirstReservation(): void
    {
        $this->chain([
            Boundary::end('one')->withFrom('first')->withTo(null),
            Boundary::start('two')->withFrom(null)->withName('named'),
            Boundary::start('three')->withFrom(null)->withName('renamed'),
        ]);
        $this->tick('one');
        $this->tick('two');
        $this->tracer->startSpan('work')->end();

        $this->tick('three');
        $this->tick('shutdown', \PHP_INT_MIN);

        $named = $this->processor->get('named');
        $this->assertInstanceOf(SpanData::class, $named);
        $this->assertTrue($this->processor->get('work')?->parentSpanId?->equals($named->spanId) ?? false);
    }

    #[Test]
    public function stretchesUnnamedOrNamedAtTheirCloseReserveNothing(): void
    {
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Login->value);
        $this->chain([
            Boundary::end('one')->withFrom('first')->withTo(null),
            Boundary::end('two')->withFrom(null)->withName('closing')->withTo(null),
            Boundary::start('shutdown')->withFrom(null)->withContexts(RequestContext::Login->value)->withName('wp.login'),
        ]);
        $this->tick('one');
        $this->tracer->startSpan('in closing')->end();
        $this->tick('two');
        $this->tracer->startSpan('in wp.login')->end();
        $this->tick('shutdown', \PHP_INT_MIN);

        $this->assertSame(['first', 'in closing', 'closing', 'in wp.login', 'wp.login'], $this->names());
        foreach (['in closing', 'in wp.login'] as $name) {
            $this->assertTrue($this->isRootChild($name), $name . ' keeps the root');
        }
    }

    /** @return iterable<string, array{RequestContext, string}> */
    public static function nonCorrectableContexts(): iterable
    {
        yield 'cron' => [RequestContext::Cron, 'wp.cron'];
        yield 'xmlrpc' => [RequestContext::XmlRpc, 'wp.xmlrpc'];
    }

    #[Test]
    #[DataProvider('nonCorrectableContexts')]
    public function theNeutralStretchOfANonCorrectableContextIsNamedAndReservedAtItsOpening(RequestContext $context, string $name): void
    {
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, $context->value);
        $core = new CoreCollector($this->marks, $this->hooks, $this->clock, new RecordingHookRegistry());
        $this->chain($core->boundaries(), 'wp.loaded');

        $this->tick('wp_loaded');
        $work = $this->tracer->startSpan('work');
        $work->end();
        $this->tick('shutdown', \PHP_INT_MIN);

        $phase = $this->processor->get($name);
        $this->assertInstanceOf(SpanData::class, $phase);
        $this->assertTrue($this->processor->get('work')?->parentSpanId?->equals($phase->spanId) ?? false);
        $this->assertSame([10_001_000_000, 10_002_000_000], $this->window($name));
    }

    /**
     * ALTERNATE_WP_CRON: an event ran inside wp_loaded (the root corrected to cron), then another process stole the
     * lock and wp-cron.php returned (wp-cron.php:194-195), so the front request goes on. Only the context at the boot
     * names the neutral stretch at its opening; the shutdown still names it after the corrected one.
     */
    #[Test]
    public function aContextCorrectedAfterTheBootNamesTheNeutralStretchAtItsCloseOnly(): void
    {
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Front->value);
        $core = new CoreCollector($this->marks, $this->hooks, $this->clock, new RecordingHookRegistry());
        $this->chain($core->boundaries(), 'wp.loaded');
        RequestContext::Cron->correct($this->tracer->getRootSpan());

        $this->tick('wp_loaded');
        $this->assertNull($this->tracer->getActiveSpanId());
        $this->tracer->startSpan('front work')->end();
        $this->tick('shutdown', \PHP_INT_MIN);

        $this->assertSame(['wp.loaded', 'front work', 'wp.cron'], $this->names());
        $this->assertTrue($this->isRootChild('front work'), 'not a child of wp.cron');
    }

    /** @return iterable<string, array{?RequestContext}> */
    public static function contextsNamedAtTheClose(): iterable
    {
        yield 'a correctable context' => [RequestContext::Login];
        yield 'no context' => [null];
        yield 'a non-correctable context without a name' => [RequestContext::Ajax];
    }

    #[Test]
    #[DataProvider('contextsNamedAtTheClose')]
    public function otherwiseTheNeutralStretchReservesNothing(?RequestContext $context): void
    {
        if ($context instanceof RequestContext) {
            $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, $context->value);
        }
        $core = new CoreCollector($this->marks, $this->hooks, $this->clock, new RecordingHookRegistry());
        $this->chain($core->boundaries(), 'wp.loaded');

        $this->tick('wp_loaded');
        $work = $this->tracer->startSpan('work');

        $this->assertTrue($work->getParentSpanId()?->equals($this->tracer->getRootSpan()->getSpanId()) ?? false);
        $this->assertNull($this->tracer->getActiveSpanId());
    }

    #[Test]
    public function aNameGuardedByAConstantIsNeverGivenAtTheOpening(): void
    {
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Cron->value);
        $this->defined['GUARD'] = true;
        $this->chain([
            Boundary::end('one')->withFrom('first')->withTo(null),
            Boundary::start('shutdown')->withFrom(null)->withConstant('GUARD')->withName('guarded'),
            Boundary::start('shutdown')->withFrom(null)->withContexts(RequestContext::Cron->value)->withName('wp.cron'),
        ]);

        $this->tick('one');
        $this->tracer->startSpan('work')->end();
        $this->tick('shutdown', \PHP_INT_MIN);

        $this->assertSame(['first', 'work', 'wp.cron'], $this->names(), 'the opening skips the guarded name; the close gives the first accepted one');
        $this->assertTrue($this->processor->get('work')?->parentSpanId?->equals($this->processor->get('wp.cron')?->spanId ?? SpanId::generate()) ?? false);
    }

    #[Test]
    public function theReservationIsDetachedAtTheCloseBeforeTheShutdownSpanOpens(): void
    {
        $core = new CoreCollector($this->marks, $this->hooks, $this->clock, new RecordingHookRegistry());
        $this->chain($this->boundaries());
        $core->register($this->tracer);
        $this->tick('one');

        $this->tick('shutdown', \PHP_INT_MIN);

        $shutdown = $this->tracer->getCurrentSpan();
        $this->assertSame('wp.shutdown', $shutdown->getName());
        $this->assertTrue($shutdown->getParentSpanId()?->equals($this->tracer->getRootSpan()->getSpanId()) ?? false);
    }

    #[Test]
    public function endDetachesAndEmitsTheReservedStretch(): void
    {
        $collector = $this->chain($this->boundaries());
        $this->tick('one');
        $this->tracer->startSpan('work')->end();
        $this->clock->advance(1_000_000);

        $collector->end();

        $second = $this->processor->get('second');
        $this->assertInstanceOf(SpanData::class, $second);
        $this->assertTrue($this->processor->get('work')?->parentSpanId?->equals($second->spanId) ?? false);
        $this->assertNull($this->tracer->getActiveSpanId());
    }

    #[Test]
    public function aReservedStretchClosedByABoundaryEarlierThanTheCursorIsEmittedAtTheCursor(): void
    {
        $this->chain([
            Boundary::end('one')->withFrom('first')->withTo('second'),
            Boundary::end('two')->withFrom('second')->withTimestamp(static fn (): int => 10_000_500_000)->withTo('third'),
        ]);
        $this->tick('one');
        $this->tracer->startSpan('work')->end();

        $this->tick('two'); // a wall-clock step

        $second = $this->processor->get('second');
        $this->assertInstanceOf(SpanData::class, $second);
        $this->assertSame([10_001_000_000, 10_001_000_000], $this->window('second'), 'zero length at the cursor');
        $this->assertTrue($this->processor->get('work')?->parentSpanId?->equals($second->spanId) ?? false);
    }

    #[Test]
    public function aPhaseEndsAtItsBoundaryWhileItsWorkSpanRunsOn(): void
    {
        $this->chain($this->boundaries());
        $this->tick('one');
        $work = $this->tracer->startSpan('work');

        $this->tick('two');
        $this->clock->advance(4_000_000);
        $work->end();

        $second = $this->processor->get('second');
        $this->assertInstanceOf(SpanData::class, $second);
        $this->assertSame([10_001_000_000, 10_002_000_000], $this->window('second'), 'never extended');
        $this->assertTrue($this->processor->get('work')?->parentSpanId?->equals($second->spanId) ?? false);
        $this->assertSame(10_006_000_000, $this->processor->get('work')?->endEpochNanos);
    }

    /** A truncated trace: the integrator ends the tracer while a reserved stretch is open (a documented limit). */
    #[Test]
    public function aTracerEndedEarlyLeavesTheWorkSpansUnderAPhaseNeverEmitted(): void
    {
        $collector = $this->chain($this->boundaries());
        $this->tick('one');
        $reserved = $this->tracer->getActiveSpanId();
        $this->tracer->startSpan('work');

        $this->tracer->end();
        $this->tick('two');
        $collector->end();

        $this->assertSame(['first', 'work', 'GET'], $this->names());
        $this->assertInstanceOf(SpanId::class, $reserved);
        $this->assertTrue($this->processor->get('work')?->parentSpanId?->equals($reserved) ?? false);
    }

    #[Test]
    public function theDefaultTimestartReaderIsTheGlobal(): void
    {
        $saved = $GLOBALS['timestart'] ?? null;
        try {
            $GLOBALS['timestart'] = 9.5;
            (new PhaseCollector($this->boundaries(), [], $this->marks, $this->clock, $this->hooks, 'first'))->register($this->tracer);
            $this->tick('one');

            $this->assertSame(9_500_000_000, $this->marks->get(Mark::TIMER_START));
            $this->assertSame([], $this->processor->spans, 'set at register(): a late boot');
        } finally {
            unset($GLOBALS['timestart']);
            if ($saved !== null) {
                $GLOBALS['timestart'] = $saved;
            }
        }
    }

    #[Test]
    public function itRegistersOneCallbackPerDistinctHookMark(): void
    {
        $this->collector([
            Boundary::end('muplugins_loaded')->withFrom('first')->withTo('second'),
            Boundary::start('init')->withFrom('second')->withTo('third'),
            Boundary::end('init')->withFrom('third')->withTo('fourth'),
        ], 'first');

        // An end mark is armed at PHP_INT_MIN; its PHP_INT_MAX callback is added when the hook starts.
        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('muplugins_loaded'));
        $this->assertSame([0], $this->hooks->acceptedArgs('muplugins_loaded'), 'the recorded mark and the boundary share one callback');
        $this->assertSame([0, 0], $this->hooks->acceptedArgs('init'), 'the init:start boundary and the init:end arming');
        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('plugins_loaded'), 'a recorded mark without a boundary');
        $this->assertFalse($this->hooks->has('timer_start'));
    }

    #[Test]
    public function anEndBoundaryIsArmedOnceForAHookThatFiresAgain(): void
    {
        $this->chain($this->boundaries());

        $this->tick('one');
        $this->tick('one');

        $this->assertSame([\PHP_INT_MAX], $this->hooks->priorities('one'));
        $this->assertSame([0], $this->hooks->acceptedArgs('one'), 'one one:end callback, not one per firing');
    }

    #[Test]
    public function anEndBoundaryAfterAStartBoundaryOfTheSameHookIsRegistered(): void
    {
        $this->chain([
            Boundary::start('setup_theme')->withFrom('first')->withTo('second'),
            Boundary::end('setup_theme')->withFrom('second')->withTo('third'),
        ]);

        $this->assertSame([0, 0], $this->hooks->acceptedArgs('setup_theme'), 'the setup_theme:start boundary and the setup_theme:end arming');
        $this->clock->advance(1_000_000);
        $this->hooks->fire('setup_theme', \PHP_INT_MIN);
        $this->assertSame([\PHP_INT_MIN, \PHP_INT_MAX], $this->hooks->priorities('setup_theme'));
        $this->clock->advance(1_000_000);
        $this->hooks->fire('setup_theme', \PHP_INT_MAX);

        $this->assertSame(['first', 'second'], $this->names());
    }

    #[Test]
    public function anIntegerTimestartIsAccepted(): void
    {
        $this->timestart = 9;
        $this->collector($this->boundaries(), 'first');

        $this->tick('one');

        $this->assertSame(9_000_000_000, $this->marks->get(Mark::TIMER_START));
    }

    /** @return iterable<string, array{float, int}> */
    public static function floatTimestarts(): iterable
    {
        yield 'nine decimals' => [9.123456789, 9_123_456_789];
        yield 'truncation would lose a nanosecond' => [1.000001, 1_000_001_000]; // 1.000001 * 1e9 = 1000000999.99…
        yield 'rounding, not ceiling' => [1.0000000001, 1_000_000_000]; // 1.0000000001 * 1e9 = 1000000000.1…
    }

    #[Test]
    #[DataProvider('floatTimestarts')]
    public function aFloatTimestartIsRoundedToTheNearestNanosecond(float $timestart, int $expected): void
    {
        $this->timestart = $timestart;
        $this->collector($this->boundaries(), 'first');

        $this->tick('one');

        $this->assertSame($expected, $this->marks->get(Mark::TIMER_START));
    }

    /** @return iterable<string, array{mixed}> */
    public static function absentTimestarts(): iterable
    {
        yield 'a numeric string' => ['9.5'];
        yield 'zero' => [0.0];
        yield 'negative' => [-1];
    }

    #[Test]
    #[DataProvider('absentTimestarts')]
    public function aTimestartThatIsNoPositiveNumberIsNoLateBoot(mixed $timestart): void
    {
        $this->timestart = null;
        $this->collector($this->boundaries(), 'first');
        $this->timestart = $timestart;

        $this->tick('one');

        $this->assertNull($this->marks->get(Mark::TIMER_START));
        $this->assertSame([], $this->processor->spans);
    }

    #[Test]
    #[DataProvider('absentTimestarts')]
    public function aTimestartThatIsNoPositiveNumberAtBootLeavesTheChainOn(mixed $timestart): void
    {
        $this->timestart = $timestart;
        $this->collector($this->boundaries(), 'first');
        $this->timestart = 9.5;

        $this->tick('one');

        $this->assertSame(['first'], $this->names());
    }

    #[Test]
    public function aThrowingTimerStartListenerLosesNeitherTheHookMarkNorTheBoundary(): void
    {
        $this->chain([Boundary::end('muplugins_loaded')->withFrom('first')->withTo('second')]);
        $this->marks->addListener(Mark::TIMER_START, static function (): never {
            throw new \RuntimeException('timer_start listener');
        });

        try {
            $this->tick('muplugins_loaded');
            self::fail('expected the listener failure to propagate');
        } catch (\RuntimeException $exception) {
            $this->assertSame('timer_start listener', $exception->getMessage());
        }

        $this->assertSame(10_001_000_000, $this->marks->get('muplugins_loaded:end'));
        $this->assertSame(['first'], $this->names());
    }

    #[Test]
    public function theShutdownSpanOpensOnTheMarkThatEndsTheTemplatePhase(): void
    {
        // Bootstrap's order: the phase collector, the template collector, then the core one, whose wp.shutdown
        // opens on the same mark that closes wp.template.
        $core = new CoreCollector($this->marks, $this->hooks, $this->clock, new RecordingHookRegistry());
        $template = new TemplateRequestCollector($this->hooks);
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Front->value);
        $this->chain([...$core->boundaries(), ...$template->boundaries()], 'wp.bootstrap');
        $template->register($this->tracer);
        $core->register($this->tracer);

        $this->tick('muplugins_loaded', \PHP_INT_MIN);
        $this->tick('muplugins_loaded', \PHP_INT_MAX);
        $this->tick('plugins_loaded');
        $this->tick('setup_theme');
        $this->tick('after_setup_theme');
        $this->tick('init', \PHP_INT_MIN);
        $this->tick('init', \PHP_INT_MAX);
        $this->tick('wp_loaded');
        $this->clock->advance(1_000_000);
        $this->hooks->fire('do_parse_request', null, true);
        $this->tick('wp');
        $this->tick('template_redirect');
        $this->tick('shutdown', \PHP_INT_MIN);

        $this->assertSame(['wp.bootstrap', 'wp.plugins', 'wp.theme', 'wp.init', 'wp.loaded', 'wp.main', 'wp.template'], $this->names());
        $shutdown = $this->tracer->getCurrentSpan();
        $this->assertSame('wp.shutdown', $shutdown->getName());
        $this->assertSame(10_012_000_000, $shutdown->getStartEpochNanos());
        $this->assertSame($shutdown->getStartEpochNanos(), $this->processor->get('wp.template')?->endEpochNanos);
    }

    /**
     * A chain first → second → third (hooks one, two), a sub-phase "sub" in second between the start and the end of
     * the action "x".
     *
     * @param list<SubPhase> $subPhases
     */
    private function subPhaseChain(array $subPhases = []): PhaseCollector
    {
        return $this->chain(
            [
                Boundary::end('one')->withFrom('first')->withTo('second'),
                Boundary::end('two')->withFrom('second')->withTo('third'),
            ],
            'first',
            $subPhases === [] ? [new SubPhase('sub', Mark::start('x'), Mark::end('x'), 'second')] : $subPhases,
        );
    }

    private function parentName(string $name): ?string
    {
        $parent = $this->processor->get($name)?->parentSpanId;
        foreach ($this->processor->spans as $span) {
            if ($parent instanceof SpanId && $span->spanId->equals($parent)) {
                return $span->name;
            }
        }

        return $parent instanceof SpanId && $parent->equals($this->tracer->getRootSpan()->getSpanId()) ? 'root' : null;
    }

    /** @return list<string> */
    private function namesOf(string $name): array
    {
        return \array_values(\array_filter($this->names(), static fn (string $recorded): bool => $recorded === $name));
    }

    #[Test]
    public function twoSubPhasesOfOneNameAreRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Two sub-phases are named sub');

        new PhaseCollector([], [new SubPhase('sub', Mark::start('x'), Mark::end('x'), 'first'), new SubPhase('sub', Mark::start('y'), Mark::end('y'), 'second')], $this->marks, $this->clock, $this->hooks, 'first');
    }

    #[Test]
    public function aSubPhaseInNoPhaseIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The sub-phase sub lives in no phase');

        new PhaseCollector([], [new SubPhase('other', Mark::start('y'), Mark::end('y'), 'first'), new SubPhase('sub', Mark::start('x'), Mark::end('x'), '')], $this->marks, $this->clock, $this->hooks, 'first');
    }

    #[Test]
    public function aSubPhaseWithoutANameIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('A sub-phase of second has no name');

        new PhaseCollector([], [new SubPhase('other', Mark::start('y'), Mark::end('y'), 'first'), new SubPhase('', Mark::start('x'), Mark::end('x'), 'second')], $this->marks, $this->clock, $this->hooks, 'first');
    }

    /** @return iterable<string, array{Mark, Mark}> */
    public static function sameMarks(): iterable
    {
        yield 'two starts' => [Mark::start('x'), Mark::start('x')];
        yield 'an action end and a filter end' => [Mark::end('x'), Mark::endFilter('x')];
    }

    #[Test]
    #[DataProvider('sameMarks')]
    public function aSubPhaseStartingAndEndingOnTheSameMarkIsRefused(Mark $start, Mark $end): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The sub-phase sub starts and ends on ' . $start->name);

        new PhaseCollector([], [new SubPhase('other', Mark::start('y'), Mark::end('y'), 'first'), new SubPhase('sub', $start, $end, 'first')], $this->marks, $this->clock, $this->hooks, 'first');
    }

    #[Test]
    public function aSubPhaseIsRecordedInsideItsPhaseWhichAdoptsIt(): void
    {
        $this->subPhaseChain();
        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('x'), 'the start, and the end armed at the first priority');

        $this->tick('one');
        $this->clock->advance(1_000_000);
        $this->hooks->addAction('x', fn () => $this->clock->advance(3_000_000), \PHP_INT_MAX, 0);
        $this->hooks->fire('x');
        $this->tick('two');

        $this->assertSame(['sub', 'second'], \array_slice($this->names(), 1));
        $this->assertSame([10_002_000_000, 10_005_000_000], $this->window('sub'), 'one clock read per firing, the plugin callback at the last priority inside');
        $this->assertSame('second', $this->parentName('sub'));
        $this->assertSame(SpanKind::Internal, $this->processor->get('sub')?->kind);
        $this->assertSame([], $this->processor->get('sub')?->attributes->toArray());
        $this->assertNull($this->marks->get('x:start'), 'sub-phase marks are not recorded');
        $this->assertNull($this->marks->get('x:end'));
    }

    #[Test]
    public function aSubPhaseStartedOutsideItsPhaseIsIgnored(): void
    {
        $this->subPhaseChain();

        $this->tick('x'); // in first
        $this->tick('one');
        $this->tick('two');
        $this->tick('x'); // in third

        $this->assertSame(['first', 'second'], $this->names());
    }

    #[Test]
    public function onlyTheFirstCompletePairIsRecorded(): void
    {
        $this->subPhaseChain();
        $this->tick('one');

        $this->tick('x');
        $this->tick('x');
        $this->tick('two');

        $this->assertSame(['sub'], $this->namesOf('sub'));
        $this->assertSame([10_002_000_000, 10_002_000_000], $this->window('sub'));
    }

    #[Test]
    public function aNestedFiringOfTheOneHookOfAPairKeepsTheOutermostPair(): void
    {
        $this->subPhaseChain();
        $this->tick('one');
        $fired = false;
        $this->hooks->addAction('x', function () use (&$fired): void {
            if ($fired) {
                return;
            }
            $fired = true;
            $this->clock->advance(1_000_000);
            $this->hooks->fire('x'); // a callback firing the hook again
            $this->clock->advance(1_000_000);
        }, 10, 0);

        $this->tick('x');
        $this->tick('two');

        $this->assertSame(['sub'], $this->namesOf('sub'));
        $this->assertSame([10_002_000_000, 10_004_000_000], $this->window('sub'), 'from the outer start to the outer end');
    }

    #[Test]
    public function aSecondStartOnAnotherHookThanTheEndReplacesTheFirst(): void
    {
        $this->subPhaseChain([new SubPhase('sub', Mark::end('x'), Mark::start('y'), 'second')]);
        $this->tick('one');

        $this->tick('x');
        $this->tick('x');
        $this->tick('y');
        $this->tick('y'); // done: one of each name
        $this->tick('two');

        $this->assertSame(['sub'], $this->namesOf('sub'));
        $this->assertSame([10_003_000_000, 10_004_000_000], $this->window('sub'), 'the latest start');
    }

    #[Test]
    public function anEndWithoutAStartIsIgnored(): void
    {
        $this->subPhaseChain([new SubPhase('sub', Mark::end('x'), Mark::start('y'), 'second')]);
        $this->tick('one');

        $this->tick('y');
        $this->tick('x');
        $this->tick('y');
        $this->tick('two');

        $this->assertSame([10_003_000_000, 10_004_000_000], $this->window('sub'));
    }

    #[Test]
    public function anOpenSubPhaseIsCutWhenItsPhaseCloses(): void
    {
        $this->subPhaseChain();
        $this->tick('one');
        $this->clock->advance(1_000_000);
        $this->hooks->fire('x', \PHP_INT_MIN); // an exit inside x

        $this->tick('two');
        $this->tick('x'); // too late: the phase closed

        $this->assertSame(['first', 'sub', 'second'], $this->names());
        $this->assertSame([10_002_000_000, 10_003_000_000], $this->window('sub'), 'it ends with its phase');
        $this->assertSame('second', $this->parentName('sub'));
    }

    #[Test]
    public function aSubPhaseThatIsNotCuttableIsDroppedWhenItsPhaseCloses(): void
    {
        $this->subPhaseChain([new SubPhase('sub', Mark::start('x'), Mark::end('x'), 'second', isCuttable: false)]);
        $this->tick('one');
        $this->clock->advance(1_000_000);
        $this->hooks->fire('x', \PHP_INT_MIN);

        $this->tick('two');

        $this->assertSame(['first', 'second'], $this->names());
    }

    #[Test]
    public function anOpenSubPhaseIsCutAtTheShutdown(): void
    {
        // The dropped one declared first: the cut goes on to the next.
        $this->subPhaseChain([new SubPhase('dropped', Mark::start('y'), Mark::end('y'), 'third', isCuttable: false), new SubPhase('sub', Mark::start('x'), Mark::end('x'), 'third')]);
        $this->tick('one');
        $this->tick('two');
        $this->clock->advance(1_000_000);
        $this->hooks->fire('x', \PHP_INT_MIN);
        $this->clock->advance(1_000_000);
        $this->hooks->fire('y', \PHP_INT_MIN);

        $this->tick('shutdown', \PHP_INT_MIN);
        $this->tick('x', \PHP_INT_MAX);

        $this->assertSame(['first', 'second', 'sub', 'third'], $this->names());
        $this->assertSame([10_003_000_000, 10_005_000_000], $this->window('sub'));
        $this->assertSame('third', $this->parentName('sub'));
    }

    #[Test]
    public function anOpenSubPhaseIsCutByEnd(): void
    {
        $collector = $this->subPhaseChain([new SubPhase('sub', Mark::start('x'), Mark::end('x'), 'second'), new SubPhase('dropped', Mark::start('y'), Mark::end('y'), 'second', isCuttable: false)]);
        $this->tick('one');
        $this->clock->advance(1_000_000);
        $this->hooks->fire('x', \PHP_INT_MIN);
        $this->clock->advance(1_000_000);
        $this->hooks->fire('y', \PHP_INT_MIN);
        $this->clock->advance(1_000_000);

        $collector->end();
        $this->tick('x'); // after the close: nothing starts or ends

        $this->assertSame(['first', 'sub', 'second'], $this->names());
        $this->assertSame([10_002_000_000, 10_004_000_000], $this->window('sub'));
    }

    #[Test]
    public function aSubPhaseOpenedInTheNextStretchByAListenerOfTheClosingMarkIsNotCut(): void
    {
        $this->subPhaseChain();
        $this->marks->addListener('one:end', fn (): mixed => $this->hooks->fire('x', \PHP_INT_MIN));

        $this->tick('one');
        $this->tick('x', \PHP_INT_MAX);
        $this->tick('two');

        $this->assertSame([10_001_000_000, 10_002_000_000], $this->window('sub'));
    }

    #[Test]
    public function onTheMarkThatClosesItsPhaseASubPhaseEndsFirstAndIsRecordedOnce(): void
    {
        $this->subPhaseChain([new SubPhase('sub', Mark::start('x'), Mark::end('two'), 'second')]);
        $this->tick('one');
        $this->tick('x');

        $this->tick('two');

        $this->assertSame(['first', 'sub', 'second'], $this->names());
        $this->assertSame([10_002_000_000, 10_003_000_000], $this->window('sub'));
        $this->assertSame('second', $this->parentName('sub'));
    }

    #[Test]
    public function onTheMarkThatNamesItsPhaseASubPhaseStartsAfterTheNaming(): void
    {
        $this->chain(
            [Boundary::end('one')->withFrom('first')->withTo('second'), Boundary::start('x')->withFrom('second')->withName('second')],
            'first',
            [new SubPhase('sub', Mark::start('x'), Mark::end('x'), 'second')],
        );
        $this->tick('one');

        $this->tick('x');
        $this->tick('shutdown', \PHP_INT_MIN);

        $this->assertSame([10_002_000_000, 10_002_000_000], $this->window('sub'));
    }

    #[Test]
    public function aStartOnTheMarkOfAnotherEndFollowsIt(): void
    {
        $this->subPhaseChain([new SubPhase('sub', Mark::start('x'), Mark::end('x'), 'second'), new SubPhase('next', Mark::end('x'), Mark::start('y'), 'second')]);
        $this->tick('one');

        $this->tick('x');
        $this->tick('y');
        $this->tick('two');

        $this->assertSame([10_002_000_000, 10_002_000_000], $this->window('sub'));
        $this->assertSame([10_002_000_000, 10_003_000_000], $this->window('next'));
    }

    #[Test]
    public function aFilterEndIsArmedWhenTheFilterStartsAndRunsAfterThePluginCallbacksAtTheLastPriority(): void
    {
        $this->subPhaseChain([new SubPhase('sub', Mark::start('x'), Mark::endFilter('filter'), 'second')]);
        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('filter'));
        $this->assertSame([1], $this->hooks->acceptedArgs('filter'));
        $this->tick('one');
        $this->tick('x');
        $this->hooks->addFilterSideEffect('filter', fn () => $this->clock->advance(5_000_000), \PHP_INT_MAX, 1);

        $this->clock->advance(1_000_000);
        $this->hooks->fire('filter', null, 'value');
        $this->tick('two');

        $this->assertSame([\PHP_INT_MAX], $this->hooks->priorities('filter'), 'the arming left once it had armed');
        $this->assertSame([1, 1], $this->hooks->acceptedArgs('filter'));
        $this->assertSame([10_002_000_000, 10_008_000_000], $this->window('sub'));
    }

    #[Test]
    public function aDetailSpanInsideASubPhaseIsItsChild(): void
    {
        $this->subPhaseChain();
        $this->tick('one');
        $this->tick('x', \PHP_INT_MIN);
        $this->clock->advance(1_000_000);
        $this->tracer->recordSpan('SELECT', 10_002_500_000, 10_003_000_000);

        $this->tick('x', \PHP_INT_MAX);
        $this->tick('two');

        $this->assertSame('sub', $this->parentName('SELECT'));
        $this->assertSame(['SELECT', 'sub', 'second'], \array_slice($this->names(), 1));
    }

    #[Test]
    public function aSubPhaseWaitsUnderAnOpenWorkSpan(): void
    {
        $this->subPhaseChain();
        $this->tick('one');
        $work = $this->tracer->startSpan('wp.cli'); // a wp eval late boot: wp.cli opened before WordPress loaded

        $this->tick('x');
        $this->tick('two');
        $work->end();

        $this->assertSame('wp.cli', $this->parentName('sub'));
    }

    /** @return iterable<string, array{\Closure(self): void}> */
    public static function stoppedRecording(): iterable
    {
        yield 'the tracer ended' => [static fn (self $test) => $test->tracer->end()];
        yield 'the root ended directly' => [static fn (self $test): SpanData => $test->tracer->getRootSpan()->end()];
    }

    #[Test]
    #[DataProvider('stoppedRecording')]
    public function noSubPhaseOnceTheTraceStoppedRecording(\Closure $stop): void
    {
        $this->subPhaseChain();
        $this->tick('one');
        $this->tick('x', \PHP_INT_MIN);
        $stop($this);

        $this->tick('x', \PHP_INT_MAX); // no LogicException from the tracer, so nothing for Rescue to log
        $this->tick('two');

        $this->assertNotContains('sub', $this->names());
    }

    #[Test]
    public function noSubPhaseOnALateBoot(): void
    {
        $this->timestart = 9.5;
        $this->collector([Boundary::end('one')->withFrom('first')->withTo('second')], 'first', [new SubPhase('sub', Mark::start('x'), Mark::end('x'), 'second')]);
        $this->tick('one');

        $this->tick('x');
        $this->tracer->end(); // a waiting span would be dispatched now

        $this->assertSame(['GET'], $this->names());
    }

    #[Test]
    public function noSubPhaseWithoutTimestart(): void
    {
        $this->subPhaseChain();
        $this->tick('one');
        $this->timestart = null; // wp-settings.php never ran timer_start()

        $this->tick('x');
        $this->tracer->end(); // a waiting span would be dispatched now

        $this->assertNotContains('sub', $this->names());
    }

    #[Test]
    public function noSubPhaseOnAClockStep(): void
    {
        $this->subPhaseChain();
        $this->tick('one');
        $this->tick('x', \PHP_INT_MIN);
        $this->clock->advance(-5_000_000);

        $this->hooks->fire('x', \PHP_INT_MAX);

        $this->assertNotContains('sub', $this->names());
    }

    #[Test]
    public function aSubPhaseIsRecordedOnAnUnsampledTrace(): void
    {
        $this->tracer = new Tracer($this->clock, TraceId::generate(), false);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET', SpanKind::Server, self::ROOT_START);
        $this->subPhaseChain();
        $this->tick('one');

        $this->tick('x');
        $this->tick('two');

        $this->assertSame('second', $this->parentName('sub'));
    }

    #[Test]
    public function aFailingSubPhaseEndStopsNeitherTheBoundaryNorTheStartsOfTheFiring(): void
    {
        $this->subPhaseChain([new SubPhase('sub', Mark::start('x'), Mark::end('two'), 'second'), new SubPhase('next', Mark::end('two'), Mark::end('y'), 'third')]);
        $this->tracer->addSpanProcessor(new class implements SpanProcessorInterface {
            public function onEnd(SpanData $span): void
            {
                if ($span->name === 'detail') {
                    throw new \RuntimeException('processor');
                }
            }

            public function forceFlush(): void
            {
            }
        });
        $this->tick('one');
        $this->tick('x');
        $this->tracer->recordSpan('detail', 10_002_000_000, 10_002_500_000); // adopted, so dispatched, by sub

        try {
            $this->tick('two');
            $this->fail('the failure is rethrown');
        } catch (\RuntimeException $exception) {
            $this->assertSame('processor', $exception->getMessage());
        }
        $this->tick('y');
        $this->tick('shutdown', \PHP_INT_MIN);

        $this->assertSame(['first', 'detail', 'sub', 'second', 'next', 'third'], $this->names(), 'sub waited for its phase before the processor failed on the span it adopted');
        $this->assertSame(10_003_000_000, $this->marks->get('two:end'));
        $this->assertSame([10_003_000_000, 10_004_000_000], $this->window('next'));
    }

    #[Test]
    public function aFailingCutStillEmitsThePhase(): void
    {
        $this->subPhaseChain([new SubPhase('sub', Mark::start('x'), Mark::end('x'), 'second'), new SubPhase('other', Mark::start('y'), Mark::end('y'), 'second')]);
        $this->tracer->addSpanProcessor(new class implements SpanProcessorInterface {
            public function onEnd(SpanData $span): void
            {
                if ($span->name === 'detail') {
                    throw new \RuntimeException('processor');
                }
            }

            public function forceFlush(): void
            {
            }
        });
        $this->tick('one');
        $this->tick('x', \PHP_INT_MIN);
        $this->tick('y', \PHP_INT_MIN);
        $this->tracer->recordSpan('detail', 10_002_000_000, 10_002_500_000);

        try {
            $this->tick('two');
            $this->fail('the failure is rethrown');
        } catch (\RuntimeException $exception) {
            $this->assertSame('processor', $exception->getMessage());
        }

        $this->assertContains('second', $this->names());
        $this->assertSame('second', $this->parentName('other'), 'the next sub-phase is cut too');
    }

    #[Test]
    public function aTripleNestingKeepsTheOutermostPair(): void
    {
        $this->subPhaseChain();
        $this->tick('one');
        $depth = 0;
        $this->hooks->addAction('x', function () use (&$depth): void {
            if ($depth >= 2) {
                return;
            }
            ++$depth;
            $this->clock->advance(1_000_000);
            $this->hooks->fire('x');
            $this->clock->advance(1_000_000);
        }, 10, 0);

        // 10.002, fired again at 10.003 and 10.004; the inner ends at 10.004 and 10.005, the outer one at 10.006.
        $this->tick('x');
        $this->tick('two');

        $this->assertSame([10_002_000_000, 10_006_000_000], $this->window('sub'), 'the outermost end');
    }

    private function throwingProcessor(string ...$names): SpanProcessorInterface
    {
        return new readonly class ($names) implements SpanProcessorInterface {
            /** @param list<string> $names */
            public function __construct(private array $names)
            {
            }

            public function onEnd(SpanData $span): void
            {
                if (\in_array($span->name, $this->names, true)) {
                    throw new \RuntimeException($span->name);
                }
            }

            public function forceFlush(): void
            {
            }
        };
    }

    #[Test]
    public function theFirstOfTwoFailingSubPhaseEndsIsRethrown(): void
    {
        // b, declared first, ends first and adopts the second detail span only; a then adopts the first.
        $this->subPhaseChain([new SubPhase('b', Mark::start('z'), Mark::end('y'), 'second'), new SubPhase('a', Mark::start('x'), Mark::end('y'), 'second')]);
        $this->tracer->addSpanProcessor($this->throwingProcessor('first-detail', 'second-detail'));
        $this->tick('one');
        $this->tick('x');
        $this->tracer->recordSpan('first-detail', 10_002_000_000, 10_002_000_000);
        $this->tick('z');
        $this->tracer->recordSpan('second-detail', 10_003_000_000, 10_003_000_000);

        try {
            $this->tick('y');
            $this->fail('the failure is rethrown');
        } catch (\RuntimeException $exception) {
            $this->assertSame('second-detail', $exception->getMessage());
        }
    }

    #[Test]
    public function theFirstOfTwoFailingCutsIsRethrownAndThePhaseStillEmitted(): void
    {
        // b, declared first, is cut first and adopts the second detail span only; a then adopts the first.
        $this->subPhaseChain([new SubPhase('b', Mark::start('z'), Mark::end('z'), 'third'), new SubPhase('a', Mark::start('x'), Mark::end('x'), 'third')]);
        $this->tracer->addSpanProcessor($this->throwingProcessor('first-detail', 'second-detail'));
        $this->tick('one');
        $this->tick('two');
        $this->tick('x', \PHP_INT_MIN);
        $this->tracer->recordSpan('first-detail', 10_003_000_000, 10_003_000_000);
        $this->tick('z', \PHP_INT_MIN);
        $this->tracer->recordSpan('second-detail', 10_004_000_000, 10_004_000_000);

        try {
            $this->tick('shutdown', \PHP_INT_MIN);
            $this->fail('the failure is rethrown');
        } catch (\RuntimeException $exception) {
            $this->assertSame('second-detail', $exception->getMessage());
        }

        $this->assertSame([10_002_000_000, 10_005_000_000], $this->window('third'), 'emitted at the shutdown all the same');
    }

    #[Test]
    public function aSubPhaseEndingOnTheMarkThatClosesItsPhaseAdoptsTheSpansItsListenersRecord(): void
    {
        $this->subPhaseChain([new SubPhase('sub', Mark::start('x'), Mark::end('two'), 'second')]);
        // A listener ending a span on the boundary, at the mark's timestamp (contiguous design §2).
        $this->marks->addListener('two:end', fn (int $time): ?SpanData => $this->tracer->recordSpan('listener', $time - 500_000, $time));
        $this->tick('one');
        $this->tick('x');

        $this->tick('two');

        $this->assertSame(['first', 'listener', 'sub', 'second'], $this->names());
        $this->assertSame('sub', $this->parentName('listener'));
        $this->assertSame([10_002_000_000, 10_003_000_000], $this->window('sub'), 'a complete pair, ended at the firing');
    }

    #[Test]
    public function aListenerFiringAnotherHookKeepsTheSubPhaseEndedByTheOuterFiring(): void
    {
        $this->subPhaseChain([new SubPhase('sub', Mark::start('x'), Mark::end('two'), 'second'), new SubPhase('inner', Mark::start('y'), Mark::end('y'), 'third')]);
        $this->marks->addListener('two:end', function (int $time): void {
            $this->hooks->fire('y'); // a sub-phase of the next stretch, started and ended inside the listener
            $this->tracer->recordSpan('listener', $time - 500_000, $time);
        });
        $this->tick('one');
        $this->tick('x');

        $this->tick('two');
        $this->tick('shutdown', \PHP_INT_MIN);

        $this->assertSame('sub', $this->parentName('listener'));
        $this->assertSame('second', $this->parentName('sub'));
        $this->assertContains('inner', $this->names(), 'recorded by its own firing');
    }

    #[Test]
    public function aSubPhaseEndingOnAFiringWhoseBoundaryIsRefusedIsRecordedAfterTheBoundaries(): void
    {
        $this->chain(
            [Boundary::end('one')->withFrom('first')->withTo('second'), Boundary::end('two')->withFrom('second')->withConstant('NEVER')->withTo('third')],
            'first',
            [new SubPhase('sub', Mark::start('x'), Mark::end('two'), 'second')],
        );
        $this->tick('one');
        $this->tick('x');

        $this->tick('two'); // the boundary is refused: wp.second stays open
        $this->tick('shutdown', \PHP_INT_MIN);

        $this->assertSame(['first', 'sub', 'second'], $this->names());
        $this->assertSame([10_002_000_000, 10_003_000_000], $this->window('sub'));
    }

    #[Test]
    public function aSubPhaseEndedOnAFiringWhoseGuardFailsIsRecordedAndTheFailureRethrown(): void
    {
        $this->timestart = null;
        $collector = new PhaseCollector(
            [Boundary::end('one')->withFrom('first')->withTo('second'), Boundary::end('two')->withFrom('second')->withConstant('BROKEN')->withTo('third')],
            [new SubPhase('sub', Mark::start('x'), Mark::end('two'), 'second')],
            $this->marks,
            $this->clock,
            $this->hooks,
            'first',
            fn (): mixed => $this->timestart,
            static fn (string $name): never => throw new \RuntimeException($name),
        );
        $collector->register($this->tracer);
        $this->timestart = 9.5;
        $this->tick('one');
        $this->tick('x');

        try {
            $this->tick('two'); // the guard reader fails: the phase does not close on this firing
            $this->fail('the failure is rethrown');
        } catch (\RuntimeException $exception) {
            $this->assertSame('BROKEN', $exception->getMessage());
        }
        $this->tick('shutdown', \PHP_INT_MIN);

        $this->assertSame(['first', 'sub', 'second'], $this->names());
        $this->assertSame([10_002_000_000, 10_003_000_000], $this->window('sub'));
    }

    /** @return iterable<string, array{list<Boundary>, list<SubPhase>, string}> */
    public static function marksOfOneName(): iterable
    {
        yield 'an action end boundary and a filter end sub-phase' => [
            [Boundary::end('template_include')->withFrom('first')->withTo('second')],
            [new SubPhase('sub', Mark::start('x'), Mark::endFilter('template_include'), 'first')],
            'template_include:end',
        ];
        yield 'a filter start boundary and an action start sub-phase' => [
            [Boundary::startFilter('x')->withFrom('first')->withTo('second')],
            [new SubPhase('sub', Mark::start('x'), Mark::end('y'), 'first')],
            'x:start',
        ];
        yield 'two sub-phases' => [
            [],
            [new SubPhase('a', Mark::start('x'), Mark::end('y'), 'first'), new SubPhase('b', Mark::startFilter('x'), Mark::end('z'), 'first')],
            'x:start',
        ];
        yield 'a boundary and a recorded mark' => [
            [Boundary::startFilter('shutdown')->withFrom('first')->withTo('second')],
            [],
            'shutdown:start',
        ];
    }

    /**
     * @param list<Boundary> $boundaries
     * @param list<SubPhase> $subPhases
     */
    #[Test]
    #[DataProvider('marksOfOneName')]
    public function marksOfOneNameOnAnActionAndAFilterAreRefused(array $boundaries, array $subPhases, string $name): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Two marks are named ' . $name);

        new PhaseCollector($boundaries, $subPhases, $this->marks, $this->clock, $this->hooks, 'first');
    }

    /** @return iterable<string, array{?string, string}> */
    public static function unnamedPhases(): iterable
    {
        yield 'a typo' => ['first', 'secnod'];
        yield 'a first state named later' => ['later', 'later'];
        yield 'an opened state named later' => ['first', 'later'];
    }

    #[Test]
    #[DataProvider('unnamedPhases')]
    public function aSubPhaseInAPhaseTheChainNeverNamesIsRefused(?string $state, string $phase): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(\sprintf('The sub-phase sub lives in %s, a phase the chain never names', $phase));

        new PhaseCollector(
            [
                Boundary::end('one')->withFrom('first')->withTo('second'),
                Boundary::end('two')->withFrom('second')->withTo('later'),
                Boundary::start('three')->withFrom('later')->withName('named'),
                Boundary::end('three')->withFrom('later')->withName('closed')->withTo(null),
            ],
            [new SubPhase('sub', Mark::start('x'), Mark::end('x'), $phase)],
            $this->marks,
            $this->clock,
            $this->hooks,
            $state,
        );
    }

    /** @return iterable<string, array{?string, string}> */
    public static function namedPhases(): iterable
    {
        yield 'the first state' => ['first', 'first'];
        yield 'an opened state' => ['first', 'second'];
        yield 'a name given later' => ['first', 'named'];
        yield 'a name given at the close' => ['first', 'closed'];
    }

    #[Test]
    #[DataProvider('namedPhases')]
    public function aSubPhaseInAPhaseTheChainNamesIsAccepted(?string $state, string $phase): void
    {
        $this->expectNotToPerformAssertions();

        new PhaseCollector(
            [
                Boundary::end('one')->withFrom('first')->withTo('second'),
                Boundary::end('two')->withFrom('second')->withTo('later'),
                Boundary::start('three')->withFrom('later')->withName('named'),
                Boundary::end('three')->withFrom('later')->withName('closed')->withTo(null),
            ],
            [new SubPhase('sub', Mark::start('x'), Mark::end('x'), $phase)],
            $this->marks,
            $this->clock,
            $this->hooks,
            $state,
        );
    }

    /** @return iterable<string, array{Mark, Mark}> */
    public static function invertedPairs(): iterable
    {
        yield 'an action' => [Mark::end('x'), Mark::start('x')];
        yield 'a filter' => [Mark::endFilter('x'), Mark::startFilter('x')];
    }

    #[Test]
    #[DataProvider('invertedPairs')]
    public function aSubPhaseFromTheEndOfAHookToItsStartIsRefused(Mark $start, Mark $end): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The sub-phase sub starts at the end of x and ends at its start.');

        new PhaseCollector([], [new SubPhase('sub', $start, $end, 'first')], $this->marks, $this->clock, $this->hooks, 'first');
    }

    #[Test]
    public function aSubPhaseFromTheEndOfAHookToTheStartOfAnotherIsAccepted(): void
    {
        $this->expectNotToPerformAssertions();

        new PhaseCollector([], [new SubPhase('sub', Mark::end('x'), Mark::start('y'), 'first'), new SubPhase('next', Mark::start('y'), Mark::end('x'), 'first')], $this->marks, $this->clock, $this->hooks, 'first');
    }
}
