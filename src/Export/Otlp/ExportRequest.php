<?php

declare(strict_types=1);

namespace n5s\WpObservability\Export\Otlp;

/**
 * One OTLP/JSON export request RequestMerger built from serialized requests, with what it accounts for among them: the
 * entries it carries by their position, and the unreadable ones it passed over. After OTLP's Export*ServiceRequest and
 * the Collector's exporterhelper.Request.
 *
 * The entries a request accounts for run from the previous request's $nextOffset up to its own, excluded: those of
 * $offsets are in $body, the others were unreadable ($unreadableCount) or held no item. So the entries still to deliver
 * after this request failed are those of $offsets and every one from $nextOffset on.
 */
final readonly class ExportRequest
{
    /**
     * @param string    $body            the merged request, OTLP/JSON
     * @param int       $itemCount       the spans, log records or data points the body carries
     * @param list<int> $offsets         the entries the body carries, by their position among those merged, in order
     * @param int       $nextOffset      the position after the last entry this request accounts for
     * @param int       $unreadableCount the entries before $end, after the previous request, that were not a request
     *                                   of the expected shape and were dropped
     */
    public function __construct(
        public string $body,
        public int $itemCount,
        public array $offsets,
        public int $nextOffset,
        public int $unreadableCount,
    ) {
    }
}
