<?php

declare(strict_types=1);

namespace n5s\WpObservability\Metrics;

use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Trace\Attributes;

/**
 * The budget of one meter, on the estimated bytes of what it holds: its instruments, for as long as it lives, and the
 * series they recorded since the last collection. Beside the attribute sets an instrument holds at most
 * (MetricAggregator::CARDINALITY_LIMIT), which bound one instrument and not the number of instruments, nor what each set
 * holds. Once spent, Meter refuses a new instrument and an aggregator sends a new series to its overflow point, whose
 * room each instrument took at its creation, so that every measurement still counts. A collection forgets the series:
 * reset() gives their room back and keeps the instruments'. It bounds the package's own instruments as well as the
 * site's. After Logs\LogRecordLimits and SpansLimit (isFull(), consumeSize()), whose SIZE_LIMIT it shares; no
 * OpenTelemetry SDK has a size budget, cboxdk caps the series of each family.
 *
 * The estimate is calibrated on what a meter holds, measured in process on PHP 8.4 (memory_get_usage() after
 * gc_collect_cycles(), 1,900 series or instruments each): a counter series with one integer attribute held 912 bytes
 * (estimate 898), one with two 20-byte texts 1,116 (1,148), one with a 2,000-byte text 5,460 (4,904); a histogram
 * series with the default boundaries 1,284 (1,410), with five 1,124 (1,090); a counter that never recorded 1,068
 * (1,044 for itself), a histogram with the default boundaries 1,427 (1,524). Each instrument also takes the room of its
 * overflow point, which it does not hold until a measurement goes there. The export of a collection takes about as much
 * again while the body is built (1.1 to 1.5 times what the series hold), and then lets it go.
 */
final class MetricLimits
{
    /**
     * The estimated bytes one meter may hold, 4 MiB: gRPC's default maximum message, which the OpenTelemetry Collector's
     * OTLP receiver keeps (max_recv_msg_size_mib), as SpansLimit::SIZE_LIMIT and Logs\LogRecordLimits::SIZE_LIMIT.
     */
    public const int SIZE_LIMIT = 4 * 1024 * 1024;

    /**
     * What a series holds before its attributes: its aggregate (count, sum, extremes), its array entry and the key that
     * names it.
     */
    public const int POINT_SIZE = 768;

    /** What an instrument holds before its strings and boundaries: the instrument, its aggregator and its objects. */
    public const int INSTRUMENT_SIZE = 1024;

    /** Everything taken: the instruments' and the series'. */
    private int $size = 0;

    /** The part of it the instruments took, which a collection keeps. */
    private int $keptSize = 0;

    /** @throws InvalidArgumentException for a negative limit */
    public function __construct(private readonly int $sizeLimit = self::SIZE_LIMIT)
    {
        if ($sizeLimit < 0) {
            throw new InvalidArgumentException(\sprintf('The metrics size limit must be 0 or more, %d given.', $sizeLimit));
        }
    }

    /** Whether $size bytes would be refused: what is left of the budget is less. A size of 0 always fits. */
    public function isFull(int $size): bool
    {
        return $size > $this->sizeLimit - $this->size;
    }

    /**
     * Takes $size bytes when they fit, else takes nothing and says false. A kept size stays taken until the meter goes
     * (an instrument); any other until the next reset() (a series).
     */
    public function consumeSize(int $size, bool $isKept = false): bool
    {
        if ($this->isFull($size)) {
            return false;
        }
        $this->size += $size;
        if ($isKept) {
            $this->keptSize += $size;
        }

        return true;
    }

    /** At a collection: the series are forgotten, their room given back; the instruments keep theirs. */
    public function reset(): void
    {
        $this->size = $this->keptSize;
    }

    /**
     * The estimated bytes of one series: POINT_SIZE, twice its attributes' estimate (the attributes and the series key
     * each hold their texts), and Attributes::VALUE_SIZE per bucket of a histogram.
     *
     * @param list<int|float>|null $explicitBucketBoundaries the instrument's, null for a counter
     */
    public function size(Attributes $attributes, ?array $explicitBucketBoundaries): int
    {
        $buckets = $explicitBucketBoundaries === null ? 0 : \count($explicitBucketBoundaries) + 1;

        return self::POINT_SIZE + 2 * $attributes->getSize() + Attributes::VALUE_SIZE * $buckets;
    }
}
