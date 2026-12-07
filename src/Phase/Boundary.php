<?php

declare(strict_types=1);

namespace n5s\WpObservability\Phase;

/**
 * A hook firing that may move the phase chain: PhaseCollector keeps one cursor per request and a state naming the open
 * stretch; a boundary accepted in that state closes the stretch as a phase and opens the next state. Plain data: the
 * edge (named constructors after Mark's), then immutable with*() modifiers in the PSR-7 style.
 *
 * States are open strings, each one the name of the phase its stretch becomes; null is the unnamed state. A boundary
 * without withTo() closes nothing: it names the open stretch later (withName()), without moving the cursor, and a
 * state such a boundary is accepted from opens unnamed until it fires. PhaseCollector refuses a boundary with
 * neither.
 */
final readonly class Boundary
{
    /**
     * @param list<?string> $from
     * @param list<string> $contexts
     * @param ?\Closure(): ?int $timestamp
     */
    private function __construct(
        public Mark $mark,
        public array $from = [],
        public bool $isClosing = false,
        public ?string $to = null,
        public ?string $constant = null,
        public array $contexts = [],
        public ?string $name = null,
        public ?\Closure $timestamp = null,
    ) {
    }

    public static function start(string $hook): self
    {
        return new self(Mark::start($hook));
    }

    /** The start of a filter, observed as a side effect: the filtered value passes through. */
    public static function startFilter(string $hook): self
    {
        return new self(Mark::startFilter($hook));
    }

    /** The end of an action, after the callbacks it holds when it first fires, those at PHP_INT_MAX included. */
    public static function end(string $hook): self
    {
        return new self(Mark::end($hook));
    }

    /** The states the boundary is accepted from; null is the unnamed state. Without them PhaseCollector refuses it. */
    public function withFrom(?string ...$states): self
    {
        return new self($this->mark, \array_values($states), $this->isClosing, $this->to, $this->constant, $this->contexts, $this->name, $this->timestamp);
    }

    /** Closes the open stretch at the boundary and opens this state; null opens the unnamed state. */
    public function withTo(?string $state): self
    {
        return new self($this->mark, $this->from, true, $state, $this->constant, $this->contexts, $this->name, $this->timestamp);
    }

    /** Accepted only while this constant is defined, read when the hook fires. */
    public function withConstant(string $constant): self
    {
        return new self($this->mark, $this->from, $this->isClosing, $this->to, $constant, $this->contexts, $this->name, $this->timestamp);
    }

    /** Accepted only while the request context is one of these RequestContext values, read when the hook fires. */
    public function withContexts(string ...$contexts): self
    {
        return new self($this->mark, $this->from, $this->isClosing, $this->to, $this->constant, \array_values($contexts), $this->name, $this->timestamp);
    }

    /**
     * The name given to the stretch the boundary closes (with withTo()), or to the open stretch (without it), when that
     * stretch has none.
     */
    public function withName(string $name): self
    {
        return new self($this->mark, $this->from, $this->isClosing, $this->to, $this->constant, $this->contexts, $name, $this->timestamp);
    }

    /**
     * Accepted at the time the callable returns, read when the hook fires, rather than at the firing itself; refused
     * when it returns null, so that a later boundary of the same firing may be accepted (the bootstrap boundary, at
     * the latest candidate's time or not at all).
     *
     * @param callable(): ?int $timestamp Unix nanoseconds
     */
    public function withTimestamp(callable $timestamp): self
    {
        return new self($this->mark, $this->from, $this->isClosing, $this->to, $this->constant, $this->contexts, $this->name, $timestamp(...));
    }
}
