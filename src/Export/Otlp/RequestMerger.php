<?php

declare(strict_types=1);

namespace n5s\WpObservability\Export\Otlp;

use n5s\WpObservability\Exception\InvalidArgumentException;

/**
 * Merges serialized OTLP/JSON export requests of one signal, as requests wrote them apart, into the few requests a drain
 * sends. It works on the wire format, never on the model: it reads what the package's converters write,
 * those of an older release included, and takes nothing else on trust.
 *
 * - Spans and log records are concatenated: the items of every entry are grouped under identical resources and identical
 *   scopes (compared by their JSON text, every key but the list of the next level), in order of first appearance, and
 *   cut into requests of at most a batch size, whole entries only, an entry larger than it sent alone. An item is
 *   written as it was read: an empty object stays one, an unknown key passes through.
 * - Metric points are added up per series over the window: a series is a resource, a scope, a metric (name, unit,
 *   kind, monotonic flag), the point's attributes whatever their order, and for a histogram its boundaries. Only delta
 *   sums and delta explicit-bucket histograms are added; any other metric is sent as it was written. A merged point has
 *   the window as its start and end, and the keys of its series' first point otherwise; a metric keeps the first
 *   description it meets. Per metric and boundaries, MetricAggregator::CARDINALITY_LIMIT applies again: past its own
 *   series less one, a new set is added into the otel.metric.overflow point, as are the points requests wrote there.
 * - An entry is merged whole or not at all: one that is not a JSON object of the expected shape (cut by a writer that
 *   was killed, damaged, a number JSON cannot carry) is dropped and counted. Keys beside the top-level list are not
 *   carried.
 *
 * The merges are generators: an entry is read when the request it goes into is built, so one request and one decoded
 * entry are held at a time, and the unreadable entries after the last request are the generator's return value. Their
 * arguments are checked when the generator starts.
 */
final class RequestMerger
{
    public const string CONTENT_TYPE = 'application/json';

    /** An integer past PHP's range is kept as its digits, never rounded into a float behind the merge's back. */
    public const int DECODE_FLAGS = \JSON_BIGINT_AS_STRING | \JSON_THROW_ON_ERROR;

    public const int ENCODE_FLAGS = \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR;

    /** json_decode()'s own default, named because the flags must follow it; deeper is unreadable. */
    public const int MAX_DEPTH = 512;

    /**
     * @param iterable<string> $entries serialized ExportTraceServiceRequest bodies
     * @return \Generator<int, ExportRequest, mixed, int>
     */
    public function mergeTraces(iterable $entries, int $maxExportBatchSize): \Generator
    {
        return yield from $this->concatenate($entries, $maxExportBatchSize, 'resourceSpans', 'scopeSpans', 'spans');
    }

    /**
     * @param iterable<string> $entries serialized ExportLogsServiceRequest bodies
     * @return \Generator<int, ExportRequest, mixed, int>
     */
    public function mergeLogs(iterable $entries, int $maxExportBatchSize): \Generator
    {
        return yield from $this->concatenate($entries, $maxExportBatchSize, 'resourceLogs', 'scopeLogs', 'logRecords');
    }

    /**
     * One request at most, whatever the number of entries: the points of a window add up to one per series, bounded by
     * the cardinality limit. None when no entry holds a point.
     *
     * @param iterable<string> $entries         serialized ExportMetricsServiceRequest bodies
     * @param int              $startEpochNanos the window's start, Unix nanoseconds
     * @param int              $epochNanos      the window's end, Unix nanoseconds
     * @return \Generator<int, ExportRequest, mixed, int>
     */
    public function mergeMetrics(iterable $entries, int $startEpochNanos, int $epochNanos): \Generator
    {
        if ($startEpochNanos >= $epochNanos) {
            throw new InvalidArgumentException(\sprintf('A window must end after it starts, %d to %d given.', $startEpochNanos, $epochNanos));
        }
        $merger = new MetricsMerger();
        $offsets = [];
        $unreadableCount = 0;
        $offset = -1;
        foreach ($entries as $entry) {
            ++$offset;
            if (!$merger->add($entry)) {
                ++$unreadableCount;

                continue;
            }
            $offsets[] = $offset;
        }
        [$body, $pointCount] = $merger->build($startEpochNanos, $epochNanos);
        if ($pointCount !== 0) {
            yield new ExportRequest($body, $pointCount, $offsets, $offset + 1, $unreadableCount);
            $unreadableCount = 0;
        }

        return $unreadableCount;
    }

    /**
     * A request's lists, one level after the other: each list of the last level with the JSON text of the resource and
     * of the scope that hold it, which is every key of the object but its list. Null when $request is no object holding
     * these three lists.
     *
     * @internal shared with MetricsMerger
     * @return ?list<array{string, string, list<mixed>}>
     * @throws \JsonException when a resource or a scope holds something JSON cannot write again
     */
    public static function split(mixed $request, string $resourceKey, string $scopeKey, string $itemKey): ?array
    {
        $resources = self::take($request, $resourceKey);
        if ($resources === null) {
            return null;
        }
        $lists = [];
        foreach ($resources as $resource) {
            $scopes = self::take($resource, $scopeKey);
            if ($scopes === null) {
                return null;
            }
            $encodedResource = \json_encode($resource, self::ENCODE_FLAGS);
            foreach ($scopes as $scope) {
                $items = self::take($scope, $itemKey);
                if ($items === null) {
                    return null;
                }
                $lists[] = [$encodedResource, \json_encode($scope, self::ENCODE_FLAGS), $items];
            }
        }

        return $lists;
    }

    /**
     * The list under $key of a JSON object, taken out of it so that the object's text is what identifies it; null when
     * $object is no object or has no such list.
     *
     * @internal shared with MetricsMerger
     * @return ?list<mixed>
     */
    public static function take(mixed $object, string $key): ?array
    {
        if (!$object instanceof \stdClass || !\property_exists($object, $key)) {
            return null;
        }
        $list = $object->{$key};
        if (!\is_array($list) || !\array_is_list($list)) {
            return null;
        }
        unset($object->{$key});

        return $list;
    }

    /**
     * A JSON object's text with one more member, written last.
     *
     * @internal shared with MetricsMerger
     */
    public static function insert(string $object, string $key, string $value): string
    {
        $member = '"' . $key . '":' . $value;

        return $object === '{}' ? '{' . $member . '}' : \substr($object, 0, -1) . ',' . $member . '}';
    }

    /**
     * @param iterable<string> $entries
     * @return \Generator<int, ExportRequest, mixed, int>
     */
    private function concatenate(iterable $entries, int $maxExportBatchSize, string $resourceKey, string $scopeKey, string $itemKey): \Generator
    {
        if ($maxExportBatchSize < 1) {
            throw new InvalidArgumentException(\sprintf('The batch size must be at least 1, %d given.', $maxExportBatchSize));
        }
        /** @var list<array{string, string, list<string>}> $lists items by resource and scope JSON */
        $lists = [];
        $offsets = [];
        $itemCount = 0;
        $unreadableCount = 0;
        $offset = -1;
        foreach ($entries as $entry) {
            ++$offset;
            $entryLists = $this->parse($entry, $resourceKey, $scopeKey, $itemKey);
            if ($entryLists === null) {
                ++$unreadableCount;

                continue;
            }
            $count = 0;
            foreach ($entryLists as [, , $items]) {
                $count += \count($items);
            }
            // No sum of the batch size: it may be PHP_INT_MAX.
            if ($itemCount !== 0 && $count > $maxExportBatchSize - $itemCount) {
                yield new ExportRequest($this->build($lists, $resourceKey, $scopeKey, $itemKey), $itemCount, $offsets, $offset, $unreadableCount);
                $lists = [];
                $offsets = [];
                $itemCount = 0;
                $unreadableCount = 0;
            }
            // One by one: a spread would copy the list at each entry.
            foreach ($entryLists as $list) {
                $lists[] = $list;
            }
            $offsets[] = $offset;
            $itemCount += $count;
        }
        if ($itemCount !== 0) {
            yield new ExportRequest($this->build($lists, $resourceKey, $scopeKey, $itemKey), $itemCount, $offsets, $offset + 1, $unreadableCount);
            $unreadableCount = 0;
        }

        return $unreadableCount;
    }

    /**
     * An entry's items as JSON texts with their resource and scope JSON; null when the entry is not a request of this
     * shape or holds something JSON cannot write again. A scope without an item is left out.
     *
     * @return ?list<array{string, string, list<string>}>
     */
    private function parse(string $entry, string $resourceKey, string $scopeKey, string $itemKey): ?array
    {
        try {
            $lists = self::split(\json_decode($entry, false, self::MAX_DEPTH, self::DECODE_FLAGS), $resourceKey, $scopeKey, $itemKey);
            if ($lists === null) {
                return null;
            }
            $parsed = [];
            foreach ($lists as [$resource, $scope, $objects]) {
                $items = [];
                foreach ($objects as $item) {
                    if (!$item instanceof \stdClass) {
                        return null;
                    }
                    $items[] = \json_encode($item, self::ENCODE_FLAGS);
                }
                $parsed[] = [$resource, $scope, $items];
            }

            return $parsed;
        } catch (\JsonException) {
            return null;
        }
    }

    /**
     * The items grouped under identical resources, then identical scopes, each in order of first appearance.
     *
     * @param list<array{string, string, list<string>}> $lists
     */
    private function build(array $lists, string $resourceKey, string $scopeKey, string $itemKey): string
    {
        $groups = [];
        foreach ($lists as [$resource, $scope, $items]) {
            foreach ($items as $item) {
                $groups[$resource][$scope][] = $item;
            }
        }
        $resources = [];
        foreach ($groups as $resource => $scopes) {
            $encodedScopes = [];
            foreach ($scopes as $scope => $items) {
                $encodedScopes[] = self::insert((string) $scope, $itemKey, '[' . \implode(',', $items) . ']');
            }
            $resources[] = self::insert((string) $resource, $scopeKey, '[' . \implode(',', $encodedScopes) . ']');
        }

        return self::insert('{}', $resourceKey, '[' . \implode(',', $resources) . ']');
    }
}
