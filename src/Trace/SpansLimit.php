<?php

declare(strict_types=1);

namespace n5s\WpObservability\Trace;

use n5s\WpObservability\Exception\InvalidArgumentException;

/**
 * The per-trace limit of detail spans (SQL, HTTP, plugin and drop-in loads, the rendering units a page repeats, dynamic
 * blocks, the spans third-party code asks for), after Datadog's spans_limit, and their minimum duration by type, after
 * Elastic APM's span_min_duration: a span shorter than its type's minimum, or past the limit, is refused and its
 * collector creates nothing. Refusals are counted by type (db, http, plugin, dropin, theme, block, custom, otel) for
 * the root span, whichever the reason, as Elastic counts its dropped spans in one figure: a count says how many spans
 * of that type the trace hides, not that it reached the limit. The durations given with refused spans are summed by
 * type beside the count, after Elastic's dropped_spans_stats. The spans third-party code asks for (custom, otel) also
 * go through a size limit, on the estimated bytes of what the caller gave them (consumeSize()): the package's own
 * detail spans hold bounded texts, a caller's span holds what it is given. Phases, work spans and the first head and
 * footer of a trace never go through it. consume() after Symfony RateLimiter's LimiterInterface.
 */
final class SpansLimit
{
    public const int DEFAULT_LIMIT = 1000;

    /**
     * The estimated bytes the third-party spans of one trace may take, 4 MiB: gRPC's default maximum message, which the
     * OpenTelemetry Collector's OTLP receiver keeps (max_recv_msg_size_mib), as Logs\LogRecordLimits::SIZE_LIMIT.
     */
    public const int SIZE_LIMIT = 4 * 1024 * 1024;

    private int $consumed = 0;

    private int $consumedSize = 0;

    /** @var array<string, int> */
    private array $dropped = [];

    /** @var array<string, int> nanoseconds */
    private array $droppedDurations = [];

    /**
     * @param array<string, int> $minDurations the minimum duration of each type's spans, in nanoseconds; a type without
     *                                         an entry has none. Options builds it from withSpanMinDuration()
     * @param int $sizeLimit the estimated bytes consumeSize() admits in all
     */
    public function __construct(
        private readonly int $limit = self::DEFAULT_LIMIT,
        private readonly array $minDurations = [],
        private readonly int $sizeLimit = self::SIZE_LIMIT,
    ) {

        if ($limit < 0) {
            throw new InvalidArgumentException(\sprintf('The spans limit must be 0 or more, %d given.', $limit));
        }
        if ($sizeLimit < 0) {
            throw new InvalidArgumentException(\sprintf('The spans size limit must be 0 or more, %d given.', $sizeLimit));
        }
        foreach ($minDurations as $type => $minDuration) {
            if ($minDuration < 0) {
                throw new InvalidArgumentException(\sprintf('The minimum duration of %s spans must be 0 or more, %d given.', $type, $minDuration));
            }
        }
    }

    /**
     * Called before any attribute work for a span: false means create nothing, the refusal is counted under $type. A
     * duration strictly below the type's minimum is refused without taking a place, so the limit still admits the next
     * span. A minimum of 0, given or not, refuses no duration, a negative one included. The duration of a refused span
     * is added to its type's sum, a negative one as 0, and the sum stops at PHP_INT_MAX.
     *
     * @param ?int $duration the span's duration in nanoseconds; null skips the minimum, for a span whose place is taken
     *                       before it ends (an outgoing HTTP call) or that is kept whatever its duration (a drop-in, a
     *                       failed query, a query whose measure is negative, a third-party span that failed or whose id
     *                       was read)
     */
    public function consume(string $type, ?int $duration = null): bool
    {
        $minimum = $this->minDurations[$type] ?? 0;
        $isLongEnough = $duration === null || $minimum === 0 || $duration >= $minimum;
        if ($isLongEnough && $this->consumed < $this->limit) {
            ++$this->consumed;

            return true;
        }
        $this->dropped[$type] = ($this->dropped[$type] ?? 0) + 1;
        if ($duration !== null) {
            $sum = $this->droppedDurations[$type] ?? 0;
            // Saturated: past the int range the sum would turn into a float, which no reader expects.
            $this->droppedDurations[$type] = $sum + \min(\PHP_INT_MAX - $sum, \max(0, $duration));
        }

        return false;
    }

    /**
     * Called once a span that consume() admitted has its attributes, with its estimated size in bytes: false means create
     * nothing, the refusal is counted under $type, and the place consume() took stays taken. True takes the size, as long
     * as the sizes taken stay within the size limit; a smaller span still fits after a refusal, and a size of 0 always
     * does.
     */
    public function consumeSize(string $type, int $size): bool
    {
        if ($this->isFull($size)) {
            $this->drop($type);

            return false;
        }
        $this->consumedSize += $size;

        return true;
    }

    /**
     * Whether a span of at least $size bytes would be refused by the size limit, whatever else it holds: what is left of
     * it is less. A caller asks once consume() admitted the span, before building its attributes, and calls drop() when
     * it is. After Logs\LogRecordLimits::isFull().
     */
    public function isFull(int $size): bool
    {
        return $size > $this->sizeLimit - $this->consumedSize;
    }

    /** Counts under $type a span refused before its size was taken (isFull()). After Logs\LogRecordLimits::drop(). */
    public function drop(string $type): void
    {
        $this->dropped[$type] = ($this->dropped[$type] ?? 0) + 1;
    }

    /** @return array<string, int> refusals by type, by the limit, the minimum duration or the size limit, in order of the first refusal */
    public function getDroppedCounts(): array
    {
        return $this->dropped;
    }

    /**
     * The summed durations of the spans consume() refused with a duration, by type, in nanoseconds: a type is absent
     * when none of its refusals had one (an outgoing HTTP call, a drop-in, a query past the limit that failed or whose
     * measure is negative, a span refused for its size). The time the trace does not show only for a type whose spans never contain one another;
     * elsewhere a refused span and the refused spans inside it are both in the sum.
     *
     * @return array<string, int>
     */
    public function getDroppedDurations(): array
    {
        return $this->droppedDurations;
    }
}
