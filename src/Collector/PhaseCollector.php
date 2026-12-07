<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Hook\HooksInterface;
use n5s\WpObservability\Phase\Boundary;
use n5s\WpObservability\Phase\Mark;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Phase\SubPhase;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\Tracer;

/**
 * Turns the request into a chain of phases, retroactive spans whose parent is the root. One cursor, starting at the
 * root's start, and a state naming the open stretch: a declared boundary accepted in that state closes the stretch
 * [cursor, boundary] as a phase named after the state, then the cursor and the state move. A boundary is evaluated on
 * every firing of its hook, so a firing ignored early does not consume the real one; one boundary at most is accepted
 * per firing, the first declared. Accepting one records its mark first, so the mark's listeners may record spans
 * ending there and the phase adopts them. The open stretch closes at the shutdown:start mark, or at end() when the
 * shutdown action never fired; no boundary is accepted after that. An unnamed stretch stays root time.
 *
 * The chain exists only when the package booted before wp-settings.php and saw it run: no late boot ($timestart unset
 * at register(), read through Timestart) and $timestart set when a phase is emitted. Without it boundaries still move
 * the state and record their marks.
 *
 * Work spans (wp.rest.dispatch, cron.{hook}) start live while phases are retroactive: a named stretch opened once the
 * chain is certain reserves the id its phase is emitted under and activates it on the tracer, so the spans started
 * while the root is the only open span nest in it. The stretch the chain starts in (wp.bootstrap) opens before that,
 * at register(), and reserves nothing; a state named later reserves when it gets its name; an unnamed stretch, or one
 * named only at its close, reserves nothing. The neutral stretch of a context that cannot be corrected (cron, xmlrpc)
 * is named at its opening, from the names declared on the start of shutdown. The reservation is detached at the
 * close, before CoreCollector opens wp.shutdown, and a reserved stretch is always emitted, its work spans naming it as
 * their parent: also on a clock step and once the root ended directly, never after Tracer::end(). A phase never
 * extends to contain a work span that outlives it.
 *
 * Sub-phases split a phase between two hook edges. One starts only while the open stretch carries its phase's name, and
 * once per request: the first complete pair. A pair whose edges share a hook nests by depth, from the outermost start
 * to the outermost end (a hook fired from its own callback); with edges on two hooks, a second start while it is open
 * replaces the first. A sub-phase still open when its phase closes is cut there, after the mark's listeners and before
 * the phase is emitted, or dropped when it is not cuttable. Within one firing, one clock read: sub-phase ends, then
 * boundaries, then sub-phase starts, so a start may follow the boundary naming its phase and an end comes before the
 * boundary closing it. A sub-phase ending on the firing that closes its phase is recorded by the close, as a complete
 * pair, after the mark's listeners like a cut one, so it adopts the spans they record; any other one once the
 * boundaries of its firing are evaluated. They are recorded under the conditions phases are emitted under, without an
 * explicit parent, as rendering units: each adopts the detail spans inside its window and waits under the current span
 * until its phase adopts it. Their marks are not recorded: Marks keeps the first value only.
 *
 * Every hook callback is registered here: one per distinct mark, recording the clock once per firing. Besides the
 * accepted marks of boundaries, shutdown:start, muplugins_loaded:end and plugins_loaded:end are recorded on their first
 * firing, chain or not (other collectors read them). timer_start is read from $timestart before any other mark.
 */
final class PhaseCollector implements CollectorInterface // phpcs:ignore Syde.Classes.PropertyLimit.TooManyProperties -- the cursor's state machine: the state, its name, its reservation, the boot-time facts and the sub-phases' state.
{
    /** @var list<Boundary> */
    private readonly array $boundaries;

    /** @var list<SubPhase> */
    private readonly array $subPhases;

    /** @var array<string, array{int, int}> the start and the depth of each open sub-phase, by name */
    private array $open = [];

    /** @var list<string> the names of the sub-phases recorded, cut or dropped: one of each name per request */
    private array $done = [];

    /** @var array<string, array{int, int}> the start and the end of each sub-phase ended by the current firing, by name */
    private array $ended = [];

    /** @var list<?string> the states a boundary without withTo() names later: they open unnamed */
    private readonly array $namedLater;

    private readonly Timestart $timestart;

    /** @var \Closure(string): bool */
    private readonly \Closure $defined;

    private ?Tracer $tracer = null;

    private int $cursor = 0;

    /** The name the open stretch is emitted under; null leaves it root time. */
    private ?string $name;

    /** $timestart was set when the collector registered: the package booted after wp-settings.php began. */
    private bool $isLateBoot = false;

    private bool $isClosed = false;

    /** The id the open stretch is emitted under, active on the tracer while it is open. */
    private ?SpanId $reserved = null;

    /** The root's context at register(), before any correction: the one the opening name reads. */
    private ?RequestContext $context = null;

    /**
     * @param list<Boundary> $boundaries
     * @param list<SubPhase> $subPhases
     * @param ?string $state the state of the first stretch, from the root's start
     * @param ?callable(): mixed $timestart reads WordPress's $timestart (float seconds, set by timer_start()); defaults to the global
     * @param ?callable(string): bool $defined defaults to defined(), read when a guarded boundary fires
     */
    public function __construct(
        array $boundaries,
        array $subPhases,
        private readonly Marks $marks,
        private readonly ClockInterface $clock,
        private readonly HooksInterface $hooks,
        private ?string $state = null,
        ?callable $timestart = null,
        ?callable $defined = null,
    ) {

        $namedLater = [];
        foreach ($boundaries as $boundary) {
            if ($boundary->from === []) {
                throw new LogicException(\sprintf('The boundary on %s is accepted from no state (withFrom()): it could never be accepted.', $boundary->mark->name));
            }
            if ($boundary->isClosing) {
                continue;
            }
            // It would make the states it is accepted from unnamed for nothing.
            if ($boundary->name === null) {
                throw new LogicException(\sprintf('The boundary on %s neither closes the open stretch (withTo()) nor names it (withName()).', $boundary->mark->name));
            }
            $namedLater = [...$namedLater, ...$boundary->from];
        }
        $this->boundaries = $boundaries;
        $this->namedLater = $namedLater;
        $this->checkSubPhases($subPhases, $state);
        $this->subPhases = $subPhases;
        // Checks the marks now rather than half-way through register().
        $this->marks();
        $this->name = $this->nameOf($state);
        $this->timestart = new Timestart($timestart);
        $this->defined = $defined === null ? \defined(...) : $defined(...);
    }

    /**
     * A programmer error: each sub-phase has a name, two distinct marks in order and a phase the chain can name, and no
     * two share a name.
     *
     * @param list<SubPhase> $subPhases
     */
    private function checkSubPhases(array $subPhases, ?string $state): void
    {
        $phases = $this->phases($state);
        $names = [];
        foreach ($subPhases as $subPhase) {
            if ($subPhase->name === '') {
                throw new LogicException(\sprintf('A sub-phase of %s has no name: it would be a span without one.', $subPhase->phase));
            }
            if ($subPhase->start->name === $subPhase->end->name) {
                throw new LogicException(\sprintf('The sub-phase %s starts and ends on %s: it could never be recorded.', $subPhase->name, $subPhase->start->name));
            }
            // isNesting() takes one hook for a pair from its start to its end.
            if ($subPhase->start->name === Mark::end($subPhase->start->hook)->name && $subPhase->end->name === Mark::start($subPhase->start->hook)->name) {
                throw new LogicException(\sprintf('The sub-phase %s starts at the end of %s and ends at its start.', $subPhase->name, $subPhase->start->hook));
            }
            if ($subPhase->phase === '') {
                throw new LogicException(\sprintf('The sub-phase %s lives in no phase: it could never be recorded.', $subPhase->name));
            }
            if (\in_array($subPhase->name, $names, true)) {
                throw new LogicException(\sprintf('Two sub-phases are named %s: one sub-phase of each name is recorded per request.', $subPhase->name));
            }
            if (!\in_array($subPhase->phase, $phases, true)) {
                throw new LogicException(\sprintf('The sub-phase %s lives in %s, a phase the chain never names: it could never be recorded.', $subPhase->name, $subPhase->phase));
            }
            $names[] = $subPhase->name;
        }
    }

    /**
     * The names a stretch can carry: the first state's unless it is named later, each state a boundary opens unless it
     * is named later, and each name a boundary gives.
     *
     * @return list<?string>
     */
    private function phases(?string $state): array
    {
        $phases = [$this->nameOf($state)];
        foreach ($this->boundaries as $boundary) {
            $phases[] = $this->nameOf($boundary->to);
            $phases[] = $boundary->name;
        }

        return $phases;
    }

    /**
     * Adds the shutdown:start listener that closes the open stretch, then one hook callback per mark. Marks listeners
     * fire in registration order: this one runs ahead of CoreCollector's, which Container::getCollectors() queues
     * later, so the stretch closes before wp.shutdown opens. It is not the first listener of that mark: CustomCollector,
     * registered before it, records the trace() calls still open first, so that the stretch adopts them.
     */
    public function register(Tracer $tracer): void
    {
        if ($this->tracer instanceof Tracer) {
            throw new LogicException('PhaseCollector is already registered: a second registration would add every hook callback twice.');
        }
        $this->tracer = $tracer;
        $this->cursor = $tracer->getRootSpan()->getStartEpochNanos();
        $this->isLateBoot = $this->timestart->get() !== null;
        $this->context = RequestContext::fromSpan($tracer->getRootSpan());
        $this->marks->addListener(Mark::start('shutdown')->name, function (int $time) use ($tracer): void {
            $this->close($tracer, $time);
        });

        foreach ($this->marks() as [$mark, $boundaries, $isRecorded]) {
            $this->registerMark($tracer, $mark, $boundaries, $isRecorded);
        }
    }

    /**
     * Closes the open stretch now, when the shutdown action never fired (a page-cache hit, an exit before
     * shutdown_action_hook() is registered). ShutdownHandler::handleShutdown() calls it before ending the tracer.
     * Idempotent. The names declared on the start of shutdown (the neutral names) apply as at the shutdown:start close; a closing
     * boundary there is not accepted, and no mark is recorded.
     */
    public function end(): void
    {
        if (!$this->tracer instanceof Tracer || $this->isClosed) {
            return;
        }
        $tracer = $this->tracer;
        $now = $this->clock->now();
        try {
            foreach ($this->boundaries as $boundary) {
                if ($this->isShutdownName($tracer, $boundary)) {
                    $this->name ??= $boundary->name;

                    break;
                }
            }
        } finally {
            $this->close($tracer, $now);
        }
    }

    /**
     * One entry per distinct mark, in declaration order: the boundaries evaluated on its firing, and whether the mark is
     * recorded on its first firing whatever they decide.
     *
     * @return array<string, array{Mark, list<Boundary>, bool}> the mark, its boundaries, whether recorded
     */
    private function marks(): array
    {
        $marks = [];
        $recorded = [Mark::start('shutdown'), Mark::end('muplugins_loaded'), Mark::end('plugins_loaded')];
        foreach ([...$this->boundaries, ...$recorded] as $item) {
            $mark = $item instanceof Boundary ? $item->mark : $item;
            $this->checkMark($marks[$mark->name][0] ?? null, $mark);
            $marks[$mark->name] ??= [$mark, [], false];
            if ($item instanceof Boundary) {
                $marks[$mark->name][1][] = $item;

                continue;
            }
            $marks[$mark->name][2] = true;
        }
        foreach ($this->subPhases as $subPhase) {
            foreach ([$subPhase->start, $subPhase->end] as $mark) {
                $this->checkMark($marks[$mark->name][0] ?? null, $mark);
                $marks[$mark->name] ??= [$mark, [], false];
            }
        }

        return $marks;
    }

    /**
     * Marks of one name share one callback: an action mark and a filter mark of one hook (Mark::end() and
     * Mark::endFilter()) would register an action callback on a filter, whose null return becomes the filtered value.
     * Their priority needs no check: the name's suffix fixes it.
     */
    private function checkMark(?Mark $registered, Mark $mark): void
    {
        if ($registered instanceof Mark && $registered->filter !== $mark->filter) {
            throw new LogicException(\sprintf('Two marks are named %s, one on an action and one on a filter: they would share one callback.', $mark->name));
        }
    }

    /**
     * The callback ignores its arguments; a filter mark takes one only because the side-effect wrapper needs it.
     *
     * @param list<Boundary> $boundaries
     */
    private function registerMark(Tracer $tracer, Mark $mark, array $boundaries, bool $isRecorded): void
    {
        $callback = function () use ($tracer, $mark, $boundaries, $isRecorded): void {
            $now = $this->clock->now();
            // A failing timer_start listener must not lose the hook's own mark, nor a boundary.
            try {
                $this->recordTimerStart();
            } finally {
                $this->fire($tracer, $mark, $boundaries, $isRecorded, $now);
            }
        };
        if ($mark->filter && $mark->priority === \PHP_INT_MAX) {
            // A filter end: added last for the same reason as an action end, below.
            $this->hooks->addFilterSideEffectLast($mark->hook, $callback, 1);

            return;
        }
        if ($mark->filter) {
            $this->hooks->addFilterSideEffect($mark->hook, $callback, $mark->priority, 1);

            return;
        }
        if ($mark->priority !== \PHP_INT_MAX) {
            $this->hooks->addAction($mark->hook, $callback, $mark->priority, 0);

            return;
        }
        // WP_Hook runs one priority in insertion order, so an end mark added at PHP_INT_MAX at boot would run before
        // every plugin callback there. Added last, it runs after them and they stay inside the phase. A callback
        // added at PHP_INT_MAX while the hook runs still comes after the mark.
        $this->hooks->addActionLast($mark->hook, $callback, 0);
    }

    /**
     * Sub-phase ends, then boundaries, then sub-phase starts, each in its own try: a failing guard reader, accepted
     * time or recorded sub-phase stops none of the next ones. The first failure is rethrown once the mark is recorded.
     *
     * @param list<Boundary> $boundaries
     */
    private function fire(Tracer $tracer, Mark $mark, array $boundaries, bool $isRecorded, int $now): void
    {
        // A listener may fire another hook: each firing keeps its own ended sub-phases. None of the three throws:
        // evaluate() and recordEnded() return their failures.
        $outer = $this->ended;
        $this->ended = [];
        $this->endSubPhases($mark, $now);
        $failure = $this->evaluate($tracer, $boundaries, $now);
        // Recorded whatever evaluate() did: they are done already.
        $recorded = $this->recordEnded($tracer);
        $failure ??= $recorded;
        $this->ended = $outer;
        foreach ($this->subPhases as $subPhase) {
            if ($subPhase->start->name === $mark->name) {
                $this->startSubPhase($subPhase, $now);
            }
        }
        if ($isRecorded) {
            $this->marks->record($mark->name, $now);
        }
        if ($failure instanceof \Throwable) {
            throw $failure;
        }
    }

    /**
     * Accepts the first boundary accepted now.
     *
     * @param list<Boundary> $boundaries
     * @return ?\Throwable the first failure, a guard's or the accepted boundary's
     */
    private function evaluate(Tracer $tracer, array $boundaries, int $now): ?\Throwable
    {
        $failure = null;
        foreach ($boundaries as $boundary) {
            try {
                $time = $this->isAccepted($tracer, $boundary) ? $this->acceptedTime($boundary, $now) : null;
            } catch (\Throwable $throwable) {
                $failure ??= $throwable;

                continue;
            }
            if ($time !== null) {
                // A failure in there comes after the accepted mark, the mark of this firing, is recorded; one of an
                // earlier guard stays the one reported.
                try {
                    $this->accept($tracer, $boundary, $time);
                } catch (\Throwable $throwable) {
                    $failure ??= $throwable;
                }

                break;
            }
        }

        return $failure;
    }

    private function endSubPhases(Mark $mark, int $now): void
    {
        foreach ($this->subPhases as $subPhase) {
            if ($subPhase->end->name === $mark->name) {
                $this->endSubPhase($subPhase, $now);
            }
        }
    }

    /** @return ?\Throwable the first failure of the sub-phases ended by this firing that no close recorded, each in its own try */
    private function recordEnded(Tracer $tracer): ?\Throwable
    {
        $failure = null;
        foreach ($this->ended as $name => [$start, $end]) {
            try {
                $this->recordSubPhase($tracer, $name, $start, $end);
            } catch (\Throwable $throwable) {
                $failure ??= $throwable;
            }
        }
        $this->ended = [];

        return $failure;
    }

    private function isAccepted(Tracer $tracer, Boundary $boundary): bool
    {
        if ($this->isClosed || !\in_array($this->state, $boundary->from, true)) {
            return false;
        }
        if ($boundary->constant !== null && !($this->defined)($boundary->constant)) {
            return false;
        }

        return $boundary->contexts === [] || \in_array(RequestContext::fromSpan($tracer->getRootSpan())?->value, $boundary->contexts, true);
    }

    /** The firing's time, or the boundary's own (withTimestamp()): null refuses it. */
    private function acceptedTime(Boundary $boundary, int $now): ?int
    {
        return $boundary->timestamp instanceof \Closure ? ($boundary->timestamp)() : $now;
    }

    /**
     * The state moves before the mark is recorded, so that a listener firing the hook again cannot have the boundary
     * accepted twice; the stretch is emitted after the listeners, so it adopts the spans they recorded.
     */
    private function accept(Tracer $tracer, Boundary $boundary, int $time): void
    {
        if (!$boundary->isClosing) {
            $isNamed = $this->name !== null;
            // Before the mark is recorded: on shutdown:start its listener closes the stretch, under this name.
            $this->name ??= $boundary->name;
            // Named at its close, the start of shutdown: nothing starts in it any more.
            if (!$isNamed && $boundary->mark->name !== Mark::start('shutdown')->name) {
                $this->reserve($tracer);
            }
            $this->marks->record($boundary->mark->name, $time);

            return;
        }
        $start = $this->cursor;
        $name = $this->name ?? $boundary->name;
        $reserved = $this->detach($tracer);
        try {
            $this->state = $boundary->to;
            // A boundary earlier than the cursor (a wall-clock step) emits nothing and keeps the cursor.
            $this->cursor = \max($start, $time);
            // The closed stretch's name goes before anything can throw: the close never emits it a second time.
            $this->name = $this->nameOf($boundary->to);
            $this->name ??= $this->openingName($tracer);
            $this->reserve($tracer);
            $this->marks->record($boundary->mark->name, $time);
        } finally {
            // After the mark's listeners, so a sub-phase they open in the next stretch is not the closed stretch's.
            try {
                $this->cut($tracer, $name, $time);
            } finally {
                $this->emit($tracer, $name, $start, $time, $reserved);
            }
        }
    }

    private function close(Tracer $tracer, int $time): void
    {
        if ($this->isClosed) {
            return;
        }
        $this->isClosed = true;
        try {
            $this->cut($tracer, $this->name, $time);
        } finally {
            $this->emit($tracer, $this->name, $this->cursor, $time, $this->detach($tracer));
        }
    }

    /**
     * Only while the open stretch carries the sub-phase's phase name, not the state: wp.main and wp.template are named
     * later. A second start while it is open counts one level deeper when both edges are on one hook, else replaces the
     * first start.
     */
    private function startSubPhase(SubPhase $subPhase, int $now): void
    {
        $name = $subPhase->name;
        if ($this->isClosed || \in_array($name, $this->done, true) || $this->name !== $subPhase->phase) {
            return;
        }
        if (isset($this->open[$name]) && $this->isNesting($subPhase)) {
            ++$this->open[$name][1];

            return;
        }
        $this->open[$name] = [$now, 1];
    }

    /**
     * Ended at the outermost end, and done there, so that a failure records it no second time; recorded by the close
     * when this firing closes its phase, else once the boundaries are evaluated.
     */
    private function endSubPhase(SubPhase $subPhase, int $now): void
    {
        $name = $subPhase->name;
        if (!isset($this->open[$name])) {
            return;
        }
        [$start, $depth] = $this->open[$name];
        if ($depth > 1) {
            $this->open[$name][1] = $depth - 1;

            return;
        }
        unset($this->open[$name]);
        $this->done[] = $name;
        $this->ended[$name] = [$start, $now];
    }

    /** Edges on one hook: a firing of that hook from one of its callbacks nests. */
    private function isNesting(SubPhase $subPhase): bool
    {
        return $subPhase->start->hook === $subPhase->end->hook;
    }

    /**
     * The sub-phases of the closing phase ended by this firing are recorded as they ended; the open ones end with the
     * phase, or are dropped when they are not cuttable. Each one is recorded in its own try; the first failure is
     * rethrown.
     */
    private function cut(Tracer $tracer, ?string $phase, int $time): void
    {
        $failure = null;
        foreach ($this->subPhases as $subPhase) {
            $name = $subPhase->name;
            $window = $subPhase->phase === $phase ? $this->closeSubPhase($subPhase, $time) : null;
            if ($window === null) {
                continue;
            }
            [$start, $end] = $window;
            try {
                $this->recordSubPhase($tracer, $name, $start, $end);
            } catch (\Throwable $throwable) {
                $failure ??= $throwable;
            }
        }
        if ($failure instanceof \Throwable) {
            throw $failure;
        }
    }

    /**
     * Takes a sub-phase of the closing phase out of the current state.
     *
     * @return ?array{int, int} the window to record: as it ended on this firing, else cut at the phase's end; null when
     *                          it is neither ended nor open, or open and not cuttable (dropped)
     */
    private function closeSubPhase(SubPhase $subPhase, int $time): ?array
    {
        $name = $subPhase->name;
        if (isset($this->ended[$name])) {
            $window = $this->ended[$name];
            unset($this->ended[$name]);

            return $window;
        }
        if (!isset($this->open[$name])) {
            return null;
        }
        $start = $this->open[$name][0];
        unset($this->open[$name]);
        $this->done[] = $name;

        return $subPhase->isCuttable ? [$start, $time] : null;
    }

    /**
     * Under the conditions a phase is emitted under, and never once the tracer ended or the root stopped recording:
     * that is no misuse to report. Without an explicit parent: its phase, recorded later, adopts it.
     */
    private function recordSubPhase(Tracer $tracer, string $name, int $start, int $end): void
    {
        if ($end < $start || $tracer->hasEnded() || !$tracer->getRootSpan()->isRecording() || $this->isLateBoot || $this->timestart->get() === null) {
            return;
        }
        $tracer->recordSpan($name, $start, $end, SpanKind::Internal);
    }

    /**
     * @param ?SpanId $reserved the id the stretch reserved: its work spans name it as their parent, so it is emitted
     *                          whatever the clock and the root did, unless the tracer ended (a truncated trace)
     */
    private function emit(Tracer $tracer, ?string $name, int $start, int $end, ?SpanId $reserved): void
    {
        if ($name === null) {
            return;
        }
        $root = $tracer->getRootSpan()->getSpanId();
        if ($reserved instanceof SpanId) {
            if (!$tracer->hasEnded()) {
                $tracer->recordSpan($name, $start, \max($start, $end), SpanKind::Internal, parentSpanId: $root, spanId: $reserved);
            }

            return;
        }
        // A root that stopped recording, through Tracer::end() or ended directly by the integrator, gets no phase: no
        // root child may outlive it, and that is no misuse to report.
        if ($end < $start || !$tracer->getRootSpan()->isRecording() || $this->isLateBoot || $this->timestart->get() === null) {
            return;
        }
        $tracer->recordSpan($name, $start, $end, SpanKind::Internal, parentSpanId: $root);
    }

    /**
     * Once the chain is certain: wp.bootstrap opens at register(), before $timestart is set, so a WP-CLI command that
     * never loads WordPress, or a wp eval late boot, keeps wp.cli a root child. None once the root stopped recording,
     * which Tracer::end() stops too.
     */
    private function reserve(Tracer $tracer): void
    {
        if ($this->name === null || $this->isLateBoot || $this->timestart->get() === null || !$tracer->getRootSpan()->isRecording()) {
            return;
        }
        $this->reserved = SpanId::generate();
        $tracer->activate($this->reserved);
    }

    /** @return ?SpanId the id the closing stretch reserved */
    private function detach(Tracer $tracer): ?SpanId
    {
        $reserved = $this->reserved;
        if ($reserved instanceof SpanId) {
            $this->reserved = null;
            $tracer->detach();
        }

        return $reserved;
    }

    /**
     * The name the open stretch gets at its opening when it is certain then: the root's context at the boot cannot be
     * corrected (cron, xmlrpc), so the first name declared on the start of shutdown that is accepted now is the one
     * the close gives. The boot context, not the current one: under ALTERNATE_WP_CRON an event corrects a front root
     * to cron, and when another process steals the cron lock wp-cron.php returns and the page goes on. Never the
     * constants, which ALTERNATE_WP_CRON defines inside a front request. A name guarded by a constant is given at the
     * close only.
     */
    private function openingName(Tracer $tracer): ?string
    {
        if (!$this->context instanceof RequestContext || $this->context->isCorrectable()) {
            return null;
        }
        foreach ($this->boundaries as $boundary) {
            if ($boundary->constant === null && $this->isShutdownName($tracer, $boundary)) {
                return $boundary->name;
            }
        }

        return null;
    }

    /** A boundary naming the open stretch at the start of shutdown, accepted now. */
    private function isShutdownName(Tracer $tracer, Boundary $boundary): bool
    {
        return $boundary->mark->name === Mark::start('shutdown')->name && !$boundary->isClosing && $this->isAccepted($tracer, $boundary);
    }

    private function nameOf(?string $state): ?string
    {
        return \in_array($state, $this->namedLater, true) ? null : $state;
    }

    private function recordTimerStart(): void
    {
        // Marks keeps the first value: a later read changes nothing.
        $timestart = $this->timestart->get();
        if ($timestart !== null) {
            $this->marks->record(Mark::TIMER_START, $timestart);
        }
    }
}
