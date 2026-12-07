<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Component\Frame;
use n5s\WpObservability\Phase\Mark;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\AttributesFactory;
use n5s\WpObservability\Trace\InstrumentationScope;
use n5s\WpObservability\Trace\SpanEvent;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\StatusCode;
use n5s\WpObservability\Trace\StatusData;
use n5s\WpObservability\Trace\Tracer;

/**
 * The spans third-party code asks for, on every exported trace: the custom type for the package's own API and the hook
 * channel, the otel type for the OpenTelemetry bridge. Each is a detail span: recorded when it ends, without a
 * parent, so it waits under the open span it started in until a span containing it adopts it; it takes a place in the
 * spans limit unless it is shorter than its type's minimum duration, then its estimated size in the trace's size limit;
 * and it is attributed to the code that asked for it. Nothing is ever live on the tracer's stack for them: unbalanced
 * use records nothing or records flat, and never corrupts the trace. The entries call record(); Observability::trace()
 * also keeps its open calls here, between start() and stop(), so that a callback that exits still gets its span: the
 * calls still open are recorded on the start of shutdown, innermost first and ending at that mark, and by end() when
 * the shutdown action never fired. No WordPress hook is listened to: the shutdown is a Marks listener, which register()
 * adds ahead of the phase collector's when the bootstrap registers this collector first, so the phase closed on that
 * mark adopts the spans cut there. Named after what every APM calls manual spans (Elastic's default span type, New
 * Relic's Custom/).
 */
final class CustomCollector implements CollectorInterface
{
    /** The events a caller gives one span at most, the OTel SDK's default limit (SpanLimits): the first ones are kept. */
    public const int EVENT_COUNT_LIMIT = 128;

    /**
     * The frames record() reads when it is given none: enough for the entries' own infrastructure (Observability and
     * Rescue, five frames above the caller for recordSpan(); the hook dispatch, about four) and the frame the caller's
     * function is named from, with room for a wrapper or two. A deeper stack is never read: an unbounded backtrace
     * costs half again as much at a depth of 100. A caller further down than that is not found, and the outermost frame
     * read stands in for it.
     *
     * @internal
     */
    public const int FRAME_COUNT_LIMIT = 16;

    /**
     * What a span costs in the trace's size limit before what the caller gave it: its own fields and the caller
     * attributes the package adds (code.*, wp.component.*), as Logs\LogRecordLimits::RECORD_SIZE for a record.
     */
    public const int SPAN_SIZE = 512;

    private ?Tracer $tracer = null;

    /**
     * The trace() calls still open, by the key start() returned: their name, start, kind, the caller's own attributes
     * and the frames read at the call. Keys only grow, so the last one is the innermost call.
     *
     * @var array<int, array{string, int, SpanKind, array<mixed>, list<array{function: string, class?: string, type?: string, file?: string, line?: int}>}>
     */
    private array $open = [];

    private int $key = 0;

    /**
     * The attributes of each call site, by its file, its line and its enclosing function, kept once the plugins have
     * loaded: what BacktraceFactory resolves at each call (the directories) is then spared.
     *
     * @var array<string, array<string, int|string>>
     */
    private array $callerAttributes = [];

    public function __construct(
        private readonly Marks $marks,
        private readonly ClockInterface $clock,
        private readonly SpansLimit $limit,
        private readonly BacktraceFactory $backtraces,
        private readonly AttributesFactory $attributesFactory = new AttributesFactory(),
    ) {
    }

    /** The trace() calls an exit left open are recorded on the start of shutdown: a Marks listener, no hook. */
    public function register(Tracer $tracer): void
    {
        $this->tracer = $tracer;
        $this->marks->addListener(Mark::start('shutdown')->name, function (int $time): void {
            $this->close($time);
        });
    }

    /**
     * Opens a trace() call, before its callback runs: nothing is checked and nothing is recorded here, so it cannot
     * fail. Named as DropinCollector's start(), stop(), end() and record().
     *
     * @internal called by Observability::trace()
     * @param array<mixed> $attributes the caller's own
     * @param list<array{function: string, class?: string, type?: string, file?: string, line?: int}> $frames the frames read at the call, innermost first
     * @return int the key stop() takes
     */
    public function start(string $name, int $startEpochNanos, SpanKind $kind, array $attributes, array $frames): int
    {
        $this->open[++$this->key] = [$name, $startEpochNanos, $kind, $attributes, $frames];

        return $this->key;
    }

    /**
     * Records the call start() opened, once its callback has returned or thrown: nothing when the call was recorded
     * already, cut on the start of shutdown or by end(). Named as DropinCollector's stop().
     *
     * @internal called by Observability::trace()
     * @param array<mixed> $attributes the entry's (error.type), ahead of the caller's own, given to start(), which win
     *                                 on a shared key
     * @param list<SpanEvent> $events
     */
    public function stop(int $key, int $endEpochNanos, array $attributes = [], ?StatusData $status = null, array $events = []): void
    {
        if (!isset($this->open[$key])) {
            return;
        }
        [$name, $start, $kind, $own, $frames] = $this->open[$key];
        unset($this->open[$key]);
        $this->record('custom', $name, $start, $endEpochNanos, $kind, [...$attributes, ...$own], $status, $events, frames: $frames);
    }

    /**
     * Records the trace() calls still open now, when the shutdown action never fired: an exit before
     * shutdown_action_hook() is registered, a page-cache hit. (An exit inside the shutdown action stops the remaining
     * shutdown functions, the final step included.) ShutdownHandler::handleShutdown() calls it first among the ends.
     * Idempotent: a call is recorded once.
     *
     * @internal called by ShutdownHandler::handleShutdown()
     */
    public function end(): void
    {
        if ($this->open === []) {
            return;
        }
        $this->close($this->clock->now());
    }

    /**
     * Records one span, when the code it measured has ended. The checks run cheapest first, so a span that is not
     * recorded reads no frame and no attribute: nothing before register(), once the tracer has ended or once the root
     * has stopped recording (a third-party span may come after the root, which the block and theme collectors never
     * see); nothing for an empty name, a start before the epoch or before the root span, or a window that ends before
     * it starts, which takes no place; then the place in the spans limit, refused under the type's minimum duration
     * unless the span is kept whatever its duration. Then the span's estimated size in the trace's size limit:
     * SPAN_SIZE, the bytes of its name and of its status description, its scope's bytes as they are held (its name and
     * version, and its key), its kept events' estimates, and its attributes', once filtered and cut. The size known
     * before the attributes are built is checked first (SpansLimit::isFull()), so a span the spent budget cannot hold
     * builds nothing; the whole size is taken by SpansLimit::consumeSize(). Its name, its scope, its keys and a
     * description given to Observability::recordSpan() are counted, never cut (the bridge's description goes through
     * the message rule): a huge one costs its span, not the trace. Refused, nothing is recorded and the
     * place stays taken. Only then the caller, read in FRAME_COUNT_LIMIT frames when none are given, and the record,
     * without a parent. A failing attribution still records the span, with the caller's own attributes, and its
     * failure goes on to Rescue: the place is taken.
     *
     * @internal called by Observability, StopwatchCollector and the OpenTelemetry bridge
     * @param 'custom'|'otel' $type the type the limit counts the span under
     * @param array<mixed> $attributes the caller's own, through AttributesFactory::create(); they win over the
     *                                 package's (code.*, wp.component.*) on a shared key
     * @param list<SpanEvent> $events the first EVENT_COUNT_LIMIT are kept, as given: their attributes are not filtered
     *                              here, the entries build them through AttributesFactory::create(); their sizes count
     * @param ?SpanId $spanId the span's own id, generated when null: an id third-party code has read already
     * @param bool $isKept kept whatever its duration, as a span with an error status or an exception event is: a span
     *                     whose id was read, which a log or an outgoing request may carry
     * @param ?list<array{function: string, class?: string, type?: string, file?: string, line?: int}> $frames the frames read at the call the span is attributed to, innermost first, as debug_backtrace() lists them; null to read them here, where record() is called
     * @param list<string> $classes the entry's own infrastructure classes, subclasses included: never the caller,
     *                              in the frames given as in those read here
     * @param list<string> $functions the entry's own infrastructure functions
     * @param ?InstrumentationScope $instrumentationScope the tracer of the OpenTelemetry bridge that made the span;
     *                                                    null for the package's own API, whose spans are under its
     *                                                    scope. Its bytes are counted in the span's size, never cut
     */
    public function record(
        string $type,
        string $name,
        int $startEpochNanos,
        int $endEpochNanos,
        SpanKind $kind = SpanKind::Internal,
        array $attributes = [],
        ?StatusData $status = null,
        array $events = [],
        ?SpanId $spanId = null,
        bool $isKept = false,
        ?array $frames = null,
        array $classes = [],
        array $functions = [],
        ?InstrumentationScope $instrumentationScope = null,
    ): void {

        $tracer = $this->tracer;
        if (!$tracer instanceof Tracer || $tracer->hasEnded() || !$tracer->getRootSpan()->isRecording()) {
            return;
        }
        // A start before the epoch is no timestamp, and refusing it keeps every duration in the int range. A start
        // before the root's comes from another clock (hrtime(), seconds): it would place the span decades before the
        // trace, where it would adopt every span waiting under the root.
        if ($name === '' || $startEpochNanos < 0 || $startEpochNanos < $tracer->getRootSpan()->getStartEpochNanos() || $endEpochNanos < $startEpochNanos) {
            return;
        }
        $events = \array_slice($events, 0, self::EVENT_COUNT_LIMIT);
        $isKept = $isKept || $status?->code === StatusCode::Error || $this->hasException($events);
        if (!$this->limit->consume($type, $isKept ? null : $endEpochNanos - $startEpochNanos)) {
            return;
        }
        $size = self::SPAN_SIZE + \strlen($name) + \strlen($status->description ?? '')
            + \strlen($instrumentationScope->name ?? '') + \strlen($instrumentationScope->version ?? '')
            + \strlen($instrumentationScope?->getKey() ?? '');
        foreach ($events as $event) {
            $size += $event->getSize();
        }
        if ($this->limit->isFull($size)) {
            $this->limit->drop($type);

            return;
        }
        $own = $this->attributesFactory->create($attributes);
        if (!$this->limit->consumeSize($type, $size + $own->getSize())) {
            return;
        }
        $callerAttributes = [];
        try {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- the frames are the data: the caller's attribution, as BacktraceFactory::create().
            $callerAttributes = $this->callerAttributes($frames ?? \debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, self::FRAME_COUNT_LIMIT), $classes, $functions);
        } finally {
            $tracer->recordSpan($name, $startEpochNanos, $endEpochNanos, $kind, Attributes::create($callerAttributes)->merge($own), status: $status, spanId: $spanId, events: $events, instrumentationScope: $instrumentationScope);
        }
    }

    /**
     * Each open call ends at $time, innermost first, so that its container adopts it; each in its own try, the first
     * failure rethrown once every call is recorded.
     */
    private function close(int $time): void
    {
        $failure = null;
        foreach (\array_reverse(\array_keys($this->open)) as $key) {
            try {
                $this->stop($key, $time);
            } catch (\Throwable $throwable) {
                $failure ??= $throwable;
            }
        }
        if ($failure instanceof \Throwable) {
            throw $failure;
        }
    }

    /** @param list<SpanEvent> $events */
    private function hasException(array $events): bool
    {
        foreach ($events as $event) {
            // The event of a thrown exception, or one a caller named so.
            if ($event->name === SpanEvent::EXCEPTION_EVENT_NAME) {
                return true;
            }
        }

        return false;
    }

    /**
     * Worked out at each span until the plugins have loaded: a file seen before its directory is defined (a plugin
     * directory WordPress has not registered yet, a theme root a plugin adds) must not keep that answer. From the
     * plugins_loaded:end mark, which PhaseCollector records on every request, a call site keeps its attributes for the
     * request: BacktraceFactory::createCaller() names it, by the walk of createAttributesFromCaller() without its
     * directories. A boot after plugins_loaded has fired never sees the mark, and keeps nothing.
     *
     * @param list<array{function: string, class?: string, type?: string, file?: string, line?: int}> $frames
     * @param list<string> $classes
     * @param list<string> $functions
     * @return array<string, int|string>
     */
    private function callerAttributes(array $frames, array $classes, array $functions): array
    {
        if ($this->marks->get(Mark::end('plugins_loaded')->name) === null) {
            return $this->backtraces->createAttributesFromCaller($frames, $classes, $functions);
        }
        $caller = $this->backtraces->createCaller($frames, $classes, $functions);
        if (!$caller instanceof Frame) {
            return [];
        }
        // No file name and no cleaned function or class name holds a NUL byte. The class too: a trait method used by
        // two classes is one file and one line.
        $key = \implode("\0", [$caller->file, $caller->line, $caller->class, $caller->type, $caller->function]);

        return $this->callerAttributes[$key] ??= $this->backtraces->createAttributesFromCaller($frames, $classes, $functions);
    }
}
