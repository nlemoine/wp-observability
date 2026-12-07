<?php

declare(strict_types=1);

namespace n5s\WpObservability\Logs;

use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\AttributesFactory;
use n5s\WpObservability\Trace\ExceptionData;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;

/**
 * What one request keeps of the log records it builds from the site's input: the PSR-3 logger's and those of
 * recordException(). The body of a record is cut at a length, as AttributesFactory cuts its attributes; a request keeps
 * RECORD_COUNT_LIMIT records at most, and records while their estimated sizes stay within SIZE_LIMIT bytes in all. A
 * record past either is refused whole, before it reaches a processor, and counted; the count is said once at the end
 * of the request. The first record refused for its size spends the budget: every later one is refused before it is
 * built, so that a request logging a large value at each record stops paying for its encoding there. Captured errors
 * never go through it: they have their own limit and bounded messages. One per boot, shared by both callers. After the
 * OTel SDK's LogRecordLimits (the cut) and this codebase's SpansLimit (consume()).
 *
 * With a flushOnOverflow closure (a WP-CLI run, where the closure is Logger::forceFlush()), the two limits bound what
 * waits for the next send instead of what the process keeps: it is never full, and a record that does not fit calls
 * the closure, then the count and the size start again, then the record is taken if it fits what is left. A record no
 * budget can hold is refused before any send. While the closure runs, a record is measured against the count and the
 * size of before the send: one that fits is taken and waits for the next send, one that does not is refused and
 * counted, and no second send starts. The count and the size start again whether the closure returned or threw; a
 * throw reaches the caller, the record that made the send not taken but counted. No refusal spends the budget. After
 * Monolog's BufferHandler.
 *
 * The estimate is cheap, a budget's unit rather than a measure of what a record costs: the bytes of its body and of its
 * scope name, plus its attributes' and its exception's own estimates (Attributes::getSize(), ExceptionData::getSize(): the bytes of their
 * strings, plus Attributes::VALUE_SIZE for each value, list item, attribute and frame), plus RECORD_SIZE for the
 * record itself and the request's attributes the exporter adds to it. Two costs are not counted: the OTLP converter
 * holds a few hundred bytes per value while it writes a record, and JSON escaping writes a control character as six
 * bytes.
 */
final class LogRecordLimits
{
    /**
     * The records one request keeps: the OpenTelemetry batch log record processor's default queue size
     * (OTEL_BLRP_MAX_QUEUE_SIZE), which drops a record past it as this does.
     */
    public const int RECORD_COUNT_LIMIT = 2048;

    /**
     * The estimated bytes the records of one request may take, 4 MiB: gRPC's default maximum message, which the
     * OpenTelemetry Collector's OTLP receiver keeps (max_recv_msg_size_mib).
     */
    public const int SIZE_LIMIT = 4 * 1024 * 1024;

    /**
     * The bytes kept of the body, and only of the body despite its OTel name: the length AttributesFactory cuts each
     * attribute value at, itself.
     */
    public const int ATTRIBUTE_VALUE_LENGTH_LIMIT = AttributesFactory::ATTRIBUTE_VALUE_LENGTH_LIMIT;

    /** What a record costs before its strings: its own fields and the request's attributes added at the export. */
    public const int RECORD_SIZE = 512;

    private int $count = 0;

    private int $size = 0;

    private int $dropped = 0;

    /** True while the flushOnOverflow closure runs: a record that does not fit is then refused, and no send nests. */
    private bool $isFlushing = false;

    /**
     * The records taken since the closure was last called, and their size: once it returns, what waits for the next
     * send. Only read then.
     */
    private int $pendingCount = 0;

    private int $pendingSize = 0;

    /**
     * @param int $attributeValueLengthLimit the bytes kept of the body, and of nothing else: the attributes come cut from
     *                                       AttributesFactory, at its own limit
     * @param ?\Closure(): void $flushOnOverflow sends what waits when a record does not fit (Logger::forceFlush() in a
     *                                           WP-CLI run); null refuses the record instead, as a web request does
     * @throws InvalidArgumentException for a negative limit
     */
    public function __construct(
        private readonly int $recordCountLimit = self::RECORD_COUNT_LIMIT,
        private readonly int $sizeLimit = self::SIZE_LIMIT,
        private readonly int $attributeValueLengthLimit = self::ATTRIBUTE_VALUE_LENGTH_LIMIT,
        private readonly ?\Closure $flushOnOverflow = null,
    ) {

        foreach ([$recordCountLimit, $sizeLimit, $attributeValueLengthLimit] as $limit) {
            if ($limit < 0) {
                throw new InvalidArgumentException(\sprintf('A log record limit must be 0 or more, %d given.', $limit));
            }
        }
    }

    /**
     * Whether the next record would be refused whatever its size: the record count limit is reached, what is left of
     * the size limit is less than a record costs, or a record was refused for its size. Never with the flushOnOverflow
     * closure, also while it runs: a send makes room. A caller asks before building anything, and calls drop() when it
     * is.
     */
    public function isFull(): bool
    {
        return !$this->flushOnOverflow instanceof \Closure
            && ($this->count >= $this->recordCountLimit || $this->sizeLimit - $this->size < self::RECORD_SIZE);
    }

    /**
     * Called once a record is built, with its size(): false means the record is dropped, the refusal counted; true takes
     * one place and the size. Without the closure, a refusal for the size spends what is left of the budget; with it, a
     * record that does not fit calls it first, outside a call of it (see the class).
     */
    public function consume(int $size): bool
    {
        if ($this->flushOnOverflow instanceof \Closure && !$this->isFlushing && !$this->fits($size)) {
            // No send makes room for a record larger than the whole budget: refused before one, not after.
            if ($size > $this->sizeLimit) {
                $this->drop();

                return false;
            }
            $this->flush($this->flushOnOverflow);
        }
        if ($this->count >= $this->recordCountLimit) {
            $this->drop();

            return false;
        }
        if ($size > $this->sizeLimit - $this->size) {
            if (!$this->flushOnOverflow instanceof \Closure) {
                $this->size = $this->sizeLimit;
            }
            $this->drop();

            return false;
        }
        ++$this->count;
        $this->size += $size;
        ++$this->pendingCount;
        $this->pendingSize += $size;

        return true;
    }

    /**
     * Starts the count and the size again: nothing waits. The dropped count stays, said once at the end. Records taken
     * while the closure runs still wait once it returned, whatever it reset.
     */
    public function reset(): void
    {
        $this->count = 0;
        $this->size = 0;
    }

    /** The records the count limit lets wait: what a request keeps, or one batch in a WP-CLI run. */
    public function getRecordCountLimit(): int
    {
        return $this->recordCountLimit;
    }

    /** The estimated bytes the size limit lets wait, in a request or until the next send of a WP-CLI run. */
    public function getSizeLimit(): int
    {
        return $this->sizeLimit;
    }

    /** Whether a record that does not fit sends what waits (a WP-CLI run) instead of being refused. */
    public function hasFlushOnOverflow(): bool
    {
        return $this->flushOnOverflow instanceof \Closure;
    }

    /** Counts a record refused before it was built (isFull()). */
    public function drop(): void
    {
        ++$this->dropped;
    }

    /** The records refused so far, by either limit. */
    public function getDroppedCount(): int
    {
        return $this->dropped;
    }

    /**
     * The estimated size of a record, in bytes: see the class. The previous throwables of an exception count too, and
     * so does the scope name, which is never cut.
     *
     * @param Attributes $attributes as AttributesFactory built and cut them
     * @param ?string $scopeName the record's own scope, null for the exporter's, whose cost RECORD_SIZE holds
     */
    public function size(string $body, Attributes $attributes, ?ExceptionData $exception = null, ?string $scopeName = null): int
    {
        return self::RECORD_SIZE + \strlen($body) + $attributes->getSize() + ($exception?->getSize() ?? 0) + \strlen($scopeName ?? '');
    }

    /** The body, at most attributeValueLengthLimit bytes, never cut inside a UTF-8 sequence: ExceptionMessageSanitizer::truncate(). */
    public function cut(string $value): string
    {
        return ExceptionMessageSanitizer::truncate($value, $this->attributeValueLengthLimit);
    }

    private function fits(int $size): bool
    {
        return $this->count < $this->recordCountLimit && $size <= $this->sizeLimit - $this->size;
    }

    /**
     * Calls the closure with the flag raised; then, returned or thrown, lowers the flag and starts the count and the
     * size again at what was taken meanwhile: those records reached the exporter after its flush took its buffer. A
     * throw loses the record that made the send, which is counted before the throw goes on.
     */
    private function flush(\Closure $flushOnOverflow): void
    {
        $this->isFlushing = true;
        $this->pendingCount = 0;
        $this->pendingSize = 0;
        try {
            $flushOnOverflow();
        } catch (\Throwable $exception) {
            $this->drop();

            throw $exception;
        } finally {
            $this->isFlushing = false;
            $this->count = $this->pendingCount;
            $this->size = $this->pendingSize;
        }
    }
}
