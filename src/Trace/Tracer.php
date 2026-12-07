<?php

declare(strict_types=1);

namespace n5s\WpObservability\Trace;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Exception\LogicException;

/**
 * Per-request span recorder: keeps the open-span stack and the retroactive spans waiting under their default
 * parent, the root or a work span, until a span recorded later adopts them or that parent ends; hands finished spans
 * to processors. A span started while the root is the only open span takes the parent given to activate(), if any: the
 * id of a span recorded later (a phase), so that live spans nest in it. One instance per PHP request, built by the
 * bootstrap and held through closures; never static.
 */
final class Tracer
{
    private ?Span $root = null;

    /** @var list<Span> open spans, innermost last */
    private array $stack = [];

    /** @var array<string, list<SpanData>> retroactive spans waiting for a span that contains them, by the span id of their default parent, each list sorted by end timestamp */
    private array $waiting = [];

    /** @var list<SpanProcessorInterface> */
    private array $processors = [];

    private bool $ended = false;

    /** The parent of a span started while the root is the only open span, instead of the root: activate(). */
    private ?SpanId $active = null;

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly TraceId $traceId,
        private readonly bool $sampled,
        private readonly ?SpanId $parentSpanId = null,
        private readonly ?TraceState $traceState = null,
    ) {
    }

    /**
     * The new span's parent is the innermost open span, or the parent given to activate() when that span is the root;
     * with no open span, the root span (even when the root has already ended through a direct
     * $tracer->getRootSpan()->end()), else the incoming parent.
     */
    public function startSpan(string $name, SpanKind $kind = SpanKind::Internal, ?int $startEpochNanos = null, ?Attributes $attributes = null): Span
    {
        $this->checkNotEnded();
        $parent = match (true) {
            $this->stack === [] => $this->root?->getSpanId() ?? $this->parentSpanId,
            $this->stack === [$this->root] => $this->active ?? $this->stack[0]->getSpanId(),
            default => $this->stack[\array_key_last($this->stack)]->getSpanId(),
        };

        $span = new Span(
            $this->clock,
            $this->traceId,
            SpanId::generate(),
            $parent,
            $name,
            $kind,
            $startEpochNanos ?? $this->clock->now(),
            $attributes ?? Attributes::create(),
            $this->onSpanEnd(...),
        );
        $this->root ??= $span;
        $this->stack[] = $span;

        return $span;
    }

    /**
     * Retroactive span from two known timestamps. With an explicit parent (phases pass the root) it is dispatched at
     * once. Without one, its parent is the innermost open span that had started when it started (a span starting at
     * the very instant an open span started is inside it): the current span for a span that began inside it, as every
     * built-in detail span does; an outer open span for one that began before the current span (a timer started on init
     * and stopped inside a work span); the root for one that began before every open span, and when the stack is empty.
     * One rule for every recorded span. It waits there: the first span recorded later with the same parent whose window
     * contains it adopts it, so a detail span lands under the phase, plugin load or rendering unit that contains it,
     * inside a work span as under the root. A span still waiting when its parent ends is dispatched then, before that
     * parent. Every recorded span adopts the waiting spans of its own parent inside its window; they are dispatched
     * before it. The parent given to activate() plays no part here: a span recorded with only the root open waits under
     * the root.
     *
     * @param ?SpanId $spanId the span's own id, generated when null: a span recorded once its children started under
     *                        that id (the id given to activate())
     * @param list<SpanEvent> $events the span's events: a span that only exists at its end has no addEvent() to call
     *                                (an exception third-party code recorded on it)
     * @param ?InstrumentationScope $instrumentationScope the tracer of the OpenTelemetry bridge that made the span;
     *                                                    null for the package's own spans
     * @return ?SpanData null while the span waits for adoption
     */
    public function recordSpan(
        string $name,
        int $startEpochNanos,
        int $endEpochNanos,
        SpanKind $kind = SpanKind::Internal,
        ?Attributes $attributes = null,
        ?SpanId $parentSpanId = null,
        ?StatusData $status = null,
        ?SpanId $spanId = null,
        array $events = [],
        ?InstrumentationScope $instrumentationScope = null,
    ): ?SpanData {

        $this->checkNotEnded();
        [$parent, $isWaiting] = $this->resolveParent($parentSpanId, $startEpochNanos);
        $data = SpanData::fromTimestamps(
            $this->traceId,
            $spanId ?? SpanId::generate(),
            $parent,
            $name,
            $kind,
            $startEpochNanos,
            $endEpochNanos,
            $attributes ?? Attributes::create(),
            $status,
            $events,
            $instrumentationScope,
        );
        $key = $parent->toString();
        $adopted = $this->adopt($data, $key);
        if ($isWaiting) {
            $this->wait($data, $key);
            $this->dispatchAll($adopted);

            return null;
        }
        $this->dispatchAll([...$adopted, $data]);

        return $data;
    }

    /**
     * The parent of the spans started while the root is the only open span, until detach(): a span recorded later
     * under that id, with recordSpan(), becomes their parent. A span started inside another keeps that one. Named
     * after the OTel SDK's Span::activate().
     */
    public function activate(SpanId $spanId): void
    {
        $this->active = $spanId;
    }

    /** The root is again the parent of the spans started while it is the only open span: ScopeInterface::detach(). */
    public function detach(): void
    {
        $this->active = null;
    }

    /**
     * The id given to activate(), null once detached: the default parent of the spans started while the root is the
     * only open span. Not the current span, which getCurrentSpan() returns.
     */
    public function getActiveSpanId(): ?SpanId
    {
        return $this->active;
    }

    public function getRootSpan(): Span
    {
        return $this->root ?? throw new LogicException('No span has been started yet.');
    }

    public function getCurrentSpan(): Span
    {
        if ($this->stack === []) {
            throw new LogicException('No span is active.');
        }

        return $this->stack[\array_key_last($this->stack)];
    }

    /**
     * What a record written now is correlated with: the trace id, the id of the innermost open span, the root's when no
     * span is open (the root ended directly, the tracer ended), and the sampled flag. Not the id given to activate(),
     * which no open span carries. The trace state is the trace's: every span of it carries the incoming one. After the
     * OTel JS API's trace.getSpanContext().
     */
    public function getSpanContext(): SpanContext
    {
        $span = $this->stack === [] ? $this->getRootSpan() : $this->stack[\array_key_last($this->stack)];

        return new SpanContext($this->traceId, $span->getSpanId(), $this->sampled, $this->traceState);
    }

    public function getTraceId(): TraceId
    {
        return $this->traceId;
    }

    /**
     * The tracestate the trace continues, forwarded unchanged wherever its context goes out; null for a trace started
     * here or continued without one. OTel's SpanContextInterface::getTraceState().
     */
    public function getTraceState(): ?TraceState
    {
        return $this->traceState;
    }

    public function isSampled(): bool
    {
        return $this->sampled;
    }

    public function addSpanProcessor(SpanProcessorInterface $processor): void
    {
        $this->processors[] = $processor;
    }

    /** @return list<SpanProcessorInterface> every processor added so far, in order of addition */
    public function getSpanProcessors(): array
    {
        return $this->processors;
    }

    /**
     * Closes every open span, innermost first, at the given end timestamp (now by default) clamped to each span's
     * start. Idempotent. Does not call forceFlush(). The tracer is marked ended first, so a processor starting a span
     * from onEnd() throws instead of looping. A throwing processor does not stop the loop: every span is closed and
     * delivered to every processor, then the first failure is rethrown. The spans waiting under the root are dispatched
     * first; each span the loop closes dispatches the spans waiting under it, before itself.
     */
    public function end(?int $endEpochNanos = null): void
    {
        if ($this->ended) {
            return;
        }
        $this->ended = true;
        $endEpochNanos ??= $this->clock->now();
        $failure = null;
        try {
            // Before the stack closes: the root may have ended directly, and then the loop below never ends it.
            $this->dispatchAll($this->root instanceof Span ? $this->pull($this->root->getSpanId()) : []);
        } catch (\Throwable $throwable) {
            $failure = $throwable;
        }
        while ($this->stack !== []) {
            $span = \array_pop($this->stack);
            try {
                // A span never ends before it started: the shared timestamp is clamped to each span's start.
                $span->end(\max($endEpochNanos, $span->getStartEpochNanos()));
            } catch (\Throwable $e) {
                $failure ??= $e;
            }
        }
        if ($failure instanceof \Throwable) {
            throw $failure;
        }
    }

    public function hasEnded(): bool
    {
        return $this->ended;
    }

    /**
     * The spans still waiting under a span that ends become its children, dispatched before it. A default parent is
     * always an open span or the root, so no list is left under a span that has ended, with one exception: once
     * the root has ended directly, a later span recorded without a parent that started before every open span (or with
     * no span open) waits under the ended root until end() dispatches it.
     */
    private function onSpanEnd(Span $span, SpanData $data): void
    {
        $this->stack = \array_values(\array_filter($this->stack, static fn (Span $open): bool => $open !== $span));
        $this->dispatchAll([...$this->pull($span->getSpanId()), $data]);
    }

    /** @return list<SpanData> the spans waiting under this parent, removed from the waiting lists: Laravel's Arr::pull() */
    private function pull(SpanId $parentSpanId): array
    {
        $key = $parentSpanId->toString();
        $waiting = $this->waiting[$key] ?? [];
        unset($this->waiting[$key]);

        return $waiting;
    }

    /**
     * Without an explicit parent, the innermost open span whose start is not after the recorded span's start: a span
     * starting at the very instant an open span started is inside it. The root when no open span had started then (a
     * span stamped before the root), and when the stack is empty (the root ended directly), as in startSpan().
     *
     * @return array{SpanId, bool} the parent, and whether the span waits under it: always, without an explicit parent
     */
    private function resolveParent(?SpanId $parentSpanId, int $startEpochNanos): array
    {
        if ($parentSpanId instanceof SpanId) {
            return [$parentSpanId, false];
        }
        for ($index = \count($this->stack) - 1; $index >= 0; --$index) {
            if ($this->stack[$index]->getStartEpochNanos() <= $startEpochNanos) {
                return [$this->stack[$index]->getSpanId(), true];
            }
        }

        return [$this->getRootSpan()->getSpanId(), true];
    }

    /**
     * Removes from its parent's waiting list the spans inside the adopter's window (bounds inclusive) and returns them
     * re-parented, in end order. Spans waiting under another parent are never adopted: they end inside that parent.
     * The list is sorted by end: the scan from the most recent stops at the first span that ended before the adopter
     * started.
     *
     * @return list<SpanData>
     */
    private function adopt(SpanData $adopter, string $key): array
    {
        // Nothing waits under this parent (an explicit one, the root of a phase with nothing pending): no list is made.
        if (!isset($this->waiting[$key])) {
            return [];
        }
        $waiting = $this->waiting[$key];
        $adopted = [];
        // A local copy: unset() on the list itself fails PHPStan (the property only accepts lists).
        $kept = $waiting;
        for ($index = \count($waiting) - 1; $index >= 0; --$index) {
            $span = $waiting[$index];
            if ($span->endEpochNanos < $adopter->startEpochNanos) {
                break;
            }
            if ($span->startEpochNanos < $adopter->startEpochNanos || $span->endEpochNanos > $adopter->endEpochNanos) {
                continue;
            }
            unset($kept[$index]);
            $adopted[] = $this->withParent($span, $adopter->spanId);
        }
        // A parent whose waiting spans were all adopted keeps no empty list.
        unset($this->waiting[$key]);
        if ($kept !== []) {
            $this->waiting[$key] = \array_values($kept);
        }

        return \array_reverse($adopted);
    }

    /**
     * Inserted from the tail of its parent's list: detail spans end "now", so this is nearly always an append, in
     * constant time (no local copy of the list is held while appending). Only a span that ends before the last one of
     * its list rebuilds that list.
     */
    private function wait(SpanData $span, string $key): void
    {
        $count = \count($this->waiting[$key] ?? []);
        $index = $count;
        while ($index > 0 && $this->waiting[$key][$index - 1]->endEpochNanos > $span->endEpochNanos) {
            --$index;
        }
        if ($index === $count) {
            $this->waiting[$key][] = $span;

            return;
        }
        $waiting = $this->waiting[$key];
        \array_splice($waiting, $index, 0, [$span]);
        $this->waiting[$key] = $waiting;
    }

    private function withParent(SpanData $span, SpanId $parentSpanId): SpanData
    {
        // Copies every SpanData field: a field added to SpanData must be added here, or it is dropped silently.
        return new SpanData(
            $span->traceId,
            $span->spanId,
            $parentSpanId,
            $span->name,
            $span->kind,
            $span->startEpochNanos,
            $span->endEpochNanos,
            $span->attributes,
            $span->events,
            $span->status,
            $span->instrumentationScope,
        );
    }

    /**
     * Every span reaches every processor, even after a failure; the first failure is rethrown after the last span.
     *
     * @param list<SpanData> $spans
     */
    private function dispatchAll(array $spans): void
    {
        $failure = null;
        foreach ($spans as $span) {
            try {
                $this->dispatch($span);
            } catch (\Throwable $throwable) {
                $failure ??= $throwable;
            }
        }
        if ($failure instanceof \Throwable) {
            throw $failure;
        }
    }

    /** Every processor receives the span, even after one threw; the first failure is rethrown afterwards. */
    private function dispatch(SpanData $data): void
    {
        $failure = null;
        foreach ($this->processors as $processor) {
            try {
                $processor->onEnd($data);
            } catch (\Throwable $e) {
                $failure ??= $e;
            }
        }
        if ($failure instanceof \Throwable) {
            throw $failure;
        }
    }

    private function checkNotEnded(): void
    {
        if ($this->ended) {
            throw new LogicException('The tracer has ended; no span can be started or recorded.');
        }
    }
}
