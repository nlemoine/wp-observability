<?php

declare(strict_types=1);

namespace n5s\WpObservability\Export\Otlp;

use n5s\WpObservability\Metrics\Data\Temporality;
use n5s\WpObservability\Metrics\MetricAggregator;

/**
 * The metrics half of RequestMerger: the points of one window's entries, added up per series. Its rules are written on
 * RequestMerger; it is built per window and read once.
 *
 * - A sum point adds its asInt as an integer (a float past PHP's range, as MetricAggregator makes it) and its asDouble
 *   as a float; a series that met both is a float.
 * - A histogram point adds its count, its sum and each bucket count, and keeps the smallest minimum and the largest
 *   maximum; a sum, minimum or maximum one point of the series lacks is unknown for the series, and written as none.
 *   A count is an integer: one past PHP's range makes its entry unreadable, and so does an entry whose counts would
 *   take a series' past it, so that a count is never rounded into a float and written as a uint64 it is not.
 *
 * One shape holds both kinds: a sum point is a count of zero, its value as the sum, no extremes and no bucket.
 *
 * @internal
 * @phpstan-type Values array{count: int, sum: int|float|null, min: ?float, max: ?float, buckets: list<int>}
 * @phpstan-type Point array{group: string, attributes: string, point: \stdClass, values: Values}
 * @phpstan-type Contribution array{key: string, kind: string, metric: \stdClass, data: \stdClass, points: list<Point>}
 * @phpstan-type Raw array{raw: string, count: int}
 * @phpstan-type Series array{point: \stdClass, values: Values}
 * @phpstan-type State array{kind: string, metric: \stdClass, data: \stdClass, series: array<string, array<string, Series>>}
 */
final class MetricsMerger
{
    /** The attributes of the overflow point, as the converters write them: its series key. */
    private const string OVERFLOW_ATTRIBUTES = '[{"key":"otel.metric.overflow","value":{"boolValue":true}}]';

    private const string OVERFLOW_KEY = 'otel.metric.overflow';

    /** The data keys of a metric (its oneof): a metric with more than one is unreadable. */
    private const array DATA_KEYS = ['gauge', 'sum', 'histogram', 'exponentialHistogram', 'summary'];

    /**
     * What each scope holds, by resource and scope JSON, in order of first appearance: the key of a merged metric
     * (true), or the JSON text of a metric sent as it was written (false).
     *
     * @var array<string, array<string, list<array{bool, string}>>>
     */
    private array $layout = [];

    /**
     * The merged metrics by resource and scope JSON and metric key; a metric's series by boundaries, then attributes.
     *
     * @var array<string, array<string, array<string, State>>>
     */
    private array $metrics = [];

    /** The points of the metrics sent as they were written. */
    private int $rawPointCount = 0;

    /**
     * Adds an entry whole; false, and nothing added, when it is not a metrics request of the expected shape, or when
     * one of its counts would take a series' past PHP's integer range.
     */
    public function add(string $entry): bool
    {
        $contributions = $this->parse($entry);
        if ($contributions === null) {
            return false;
        }
        // Arrays are values: what the entry changes is dropped with these if a count overflows. The stored objects
        // it changes, a metric's description, are changed once it is added.
        $layout = $this->layout;
        $metrics = $this->metrics;
        $rawPointCount = $this->rawPointCount;
        $descriptions = [];
        foreach ($contributions as [$resource, $scope, $contribution]) {
            if (isset($contribution['raw'])) {
                $layout[$resource][$scope][] = [false, $contribution['raw']];
                $rawPointCount += $contribution['count'];

                continue;
            }
            if (!$this->addMetric($layout, $metrics, $resource, $scope, $contribution)) {
                return false;
            }
            $descriptions[] = [$metrics[$resource][$scope][$contribution['key']]['metric'] ?? null, $contribution['metric']];
        }
        $this->layout = $layout;
        $this->metrics = $metrics;
        $this->rawPointCount = $rawPointCount;
        foreach ($descriptions as [$metric, $other]) {
            if ($metric !== null && !\property_exists($metric, 'description') && \property_exists($other, 'description')) {
                $metric->description = $other->description;
            }
        }

        return true;
    }

    /**
     * The merged request, every merged point over the window, and the number of points it carries.
     *
     * @return array{string, int}
     */
    public function build(int $startEpochNanos, int $epochNanos): array
    {
        $count = $this->rawPointCount;
        $resources = [];
        foreach ($this->layout as $resource => $scopes) {
            $encodedScopes = [];
            foreach ($scopes as $scope => $metrics) {
                $encodedMetrics = [];
                foreach ($metrics as [$isMerged, $metric]) {
                    if (!$isMerged) {
                        $encodedMetrics[] = $metric;

                        continue;
                    }
                    [$json, $pointCount] = $this->encodeMetric($this->metrics[$resource][$scope][$metric], $startEpochNanos, $epochNanos);
                    $encodedMetrics[] = $json;
                    $count += $pointCount;
                }
                $encodedScopes[] = RequestMerger::insert((string) $scope, 'metrics', '[' . \implode(',', $encodedMetrics) . ']');
            }
            $resources[] = RequestMerger::insert((string) $resource, 'scopeMetrics', '[' . \implode(',', $encodedScopes) . ']');
        }

        return [RequestMerger::insert('{}', 'resourceMetrics', '[' . \implode(',', $resources) . ']'), $count];
    }

    /**
     * Each metric of an entry with its resource and scope JSON: what it adds, or its JSON text and point count when it is
     * sent as it was written. Null for an entry that is not a request of this shape: nothing of it is taken.
     *
     * @return ?list<array{string, string, Contribution|Raw}>
     */
    private function parse(string $entry): ?array
    {
        try {
            $request = \json_decode($entry, false, RequestMerger::MAX_DEPTH, RequestMerger::DECODE_FLAGS);
            // What JSON cannot write again (a number past a double's range, read as INF) refuses the entry here, not the
            // whole merged body when it is written.
            \json_encode($request, RequestMerger::ENCODE_FLAGS);
            $lists = RequestMerger::split($request, 'resourceMetrics', 'scopeMetrics', 'metrics');
            if ($lists === null) {
                return null;
            }
            $contributions = [];
            foreach ($lists as [$resource, $scope, $metrics]) {
                foreach ($metrics as $metric) {
                    $contribution = $this->parseMetric($metric);
                    if ($contribution === null) {
                        return null;
                    }
                    $contributions[] = [$resource, $scope, $contribution];
                }
            }

            return $contributions;
        } catch (\JsonException) {
            return null;
        }
    }

    /**
     * @return Contribution|Raw|null
     * @throws \JsonException
     */
    private function parseMetric(mixed $metric): ?array
    {
        $header = $this->parseHeader($metric);
        if ($header === null) {
            return null;
        }
        [$metric, $name, $unit, $kind] = $header;
        if ($kind === null) {
            return ['raw' => \json_encode($metric, RequestMerger::ENCODE_FLAGS), 'count' => 0];
        }
        $data = $metric->{$kind};
        if (!$data instanceof \stdClass) {
            return null;
        }
        if (($kind !== 'sum' && $kind !== 'histogram') || ($data->aggregationTemporality ?? null) !== Temporality::Delta->value) {
            // Sent as it was written: a gauge, a cumulative sum, a kind the merge does not know.
            $points = $data->dataPoints ?? null;

            return ['raw' => \json_encode($metric, RequestMerger::ENCODE_FLAGS), 'count' => \is_array($points) ? \count($points) : 0];
        }
        $monotonic = $kind === 'sum' ? $data->isMonotonic ?? false : null;
        $dataPoints = RequestMerger::take($data, 'dataPoints');
        if ($dataPoints === null || ($monotonic !== null && !\is_bool($monotonic))) {
            return null;
        }
        $points = [];
        foreach ($dataPoints as $point) {
            $parsed = $this->parsePoint($kind, $point);
            if ($parsed === null) {
                return null;
            }
            $points[] = $parsed;
        }
        unset($metric->{$kind});

        return ['key' => \json_encode([$name, $unit, $kind, $monotonic], RequestMerger::ENCODE_FLAGS), 'kind' => $kind, 'metric' => $metric, 'data' => $data, 'points' => $points];
    }

    /**
     * A metric object with its name, its unit (a missing one, or null, is none, as proto3 reads it) and the key of its
     * data, null for none; null when it is no object, has more than one kind, or a name, unit or description that is no
     * string.
     *
     * @return ?array{\stdClass, string, string, ?string}
     */
    private function parseHeader(mixed $metric): ?array
    {
        if (!$metric instanceof \stdClass) {
            return null;
        }
        $kinds = \array_values(\array_filter(self::DATA_KEYS, static fn (string $kind): bool => \property_exists($metric, $kind)));
        $name = $metric->name ?? '';
        $unit = $metric->unit ?? '';
        if (\count($kinds) > 1 || !\is_string($name) || !\is_string($unit) || !\is_string($metric->description ?? '')) {
            return null;
        }

        return [$metric, $name, $unit, $kinds[0] ?? null];
    }

    /**
     * @return ?Point
     * @throws \JsonException
     */
    private function parsePoint(string $kind, mixed $point): ?array
    {
        if (!$point instanceof \stdClass) {
            return null;
        }
        $attributes = $this->parseAttributes($point->attributes ?? []);
        if ($attributes === null) {
            return null;
        }
        if ($kind === 'sum') {
            $values = $this->parseNumber($point);

            return $values === null ? null : ['group' => '', 'attributes' => $attributes, 'point' => $point, 'values' => $values];
        }
        $histogram = $this->parseHistogram($point);
        if ($histogram === null) {
            return null;
        }
        [$values, $bounds] = $histogram;

        return ['group' => \serialize($bounds), 'attributes' => $attributes, 'point' => $point, 'values' => $values];
    }

    /**
     * The series key of a point's attributes: the list sorted by key bytes, as JSON. Null for anything but a list of
     * objects with a string key.
     *
     * @throws \JsonException
     */
    private function parseAttributes(mixed $attributes): ?string
    {
        if (!\is_array($attributes) || !\array_is_list($attributes)) {
            return null;
        }
        $keys = [];
        foreach ($attributes as $index => $attribute) {
            if (!$attribute instanceof \stdClass || !\is_string($attribute->key ?? null)) {
                return null;
            }
            $keys[$index] = $attribute->key;
        }
        // Stable: two attributes under one key keep their order.
        \asort($keys, \SORT_STRING);
        $sorted = [];
        foreach (\array_keys($keys) as $index) {
            $sorted[] = $attributes[$index];
        }

        return \json_encode($sorted, RequestMerger::ENCODE_FLAGS);
    }

    /**
     * A sum point: exactly one of asInt and asDouble.
     *
     * @return ?Values
     */
    private function parseNumber(\stdClass $point): ?array
    {
        $hasInt = \property_exists($point, 'asInt');
        if ($hasInt === \property_exists($point, 'asDouble')) {
            return null;
        }
        $value = $hasInt ? $this->integer($point->asInt) : $this->double($point->asDouble);

        return $value === null ? null : ['count' => 0, 'sum' => $value, 'min' => null, 'max' => null, 'buckets' => []];
    }

    /**
     * A histogram point and its boundaries: a count, one bucket count more than boundaries, and a sum, minimum and
     * maximum that are numbers when they are there.
     *
     * @return ?array{Values, list<float>}
     */
    private function parseHistogram(\stdClass $point): ?array
    {
        $count = $this->count($point->count ?? null);
        $bucketCounts = $point->bucketCounts ?? null;
        $explicitBounds = $point->explicitBounds ?? null;
        if ($count === null || !\is_array($bucketCounts) || !\is_array($explicitBounds) || \count($bucketCounts) !== \count($explicitBounds) + 1) {
            return null;
        }
        $buckets = $this->parseList($bucketCounts, $this->count(...));
        $bounds = $this->parseList($explicitBounds, $this->double(...));
        if ($buckets === null || $bounds === null) {
            return null;
        }
        $extremes = [];
        foreach (['sum', 'min', 'max'] as $key) {
            $extremes[$key] = null;
            if (\property_exists($point, $key)) {
                $extremes[$key] = $this->double($point->{$key});
                if ($extremes[$key] === null) {
                    return null;
                }
            }
        }

        return [['count' => $count, 'sum' => $extremes['sum'], 'min' => $extremes['min'], 'max' => $extremes['max'], 'buckets' => $buckets], $bounds];
    }

    /**
     * Each value of a list through $parse; null when one is refused.
     *
     * @template T of int|float
     * @param array<mixed> $values
     * @param \Closure(mixed): ?T $parse
     * @return ?list<T>
     */
    private function parseList(array $values, \Closure $parse): ?array
    {
        $parsed = [];
        foreach ($values as $value) {
            $number = $parse($value);
            if ($number === null) {
                return null;
            }
            $parsed[] = $number;
        }

        return $parsed;
    }

    /** An int64 as OTLP/JSON writes it, its digits in a string, or a JSON integer; past PHP's range a float. */
    private function integer(mixed $value): int|float|null
    {
        if (\is_int($value)) {
            return $value;
        }
        if (!\is_string($value) || \preg_match('/\A-?[0-9]+\z/', $value) !== 1 || !\is_numeric($value)) {
            return null;
        }

        // PHP's own rule: an integer while it fits, a float past it.
        return +$value;
    }

    /** A count, a uint64 the merge can add: an integer from zero to PHP_INT_MAX. */
    private function count(mixed $value): ?int
    {
        $number = $this->integer($value);

        return \is_int($number) && $number >= 0 ? $number : null;
    }

    /** A double as OTLP/JSON writes it: a number, the three names of the non-finite values, or a number in a string. */
    private function double(mixed $value): ?float
    {
        return match (true) {
            // An integer is returned as a float: the return type converts it.
            \is_int($value), \is_float($value) => $value,
            $value === 'NaN' => \NAN,
            $value === 'Infinity' => \INF,
            $value === '-Infinity' => -\INF,
            \is_string($value) && \is_numeric($value) => (float) $value,
            default => null,
        };
    }

    /**
     * The metric's points into the layout and the metrics given; false when a count would overflow.
     *
     * @param array<string, array<string, list<array{bool, string}>>> $layout
     * @param array<string, array<string, array<string, State>>> $metrics
     * @param Contribution $contribution
     */
    private function addMetric(array &$layout, array &$metrics, string $resource, string $scope, array $contribution): bool
    {
        $key = $contribution['key'];
        foreach ($contribution['points'] as $point) {
            if (!isset($metrics[$resource][$scope][$key])) {
                $metrics[$resource][$scope][$key] = ['kind' => $contribution['kind'], 'metric' => $contribution['metric'], 'data' => $contribution['data'], 'series' => []];
                $layout[$resource][$scope][] = [true, $key];
            }
            if (!$this->addPoint($metrics[$resource][$scope][$key]['series'], $point)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A point into its series, or into the overflow series of its boundaries once they hold the limit less one series of
     * their own.
     *
     * @param array<string, array<string, Series>> $groups the metric's series by boundaries, then attributes
     * @param Point $point
     * @return bool false when a count would overflow
     */
    private function addPoint(array &$groups, array $point): bool
    {
        $groups[$point['group']] ??= [];
        $series = &$groups[$point['group']];
        $attributes = $point['attributes'];
        $ownCount = \count($series) - (isset($series[self::OVERFLOW_ATTRIBUTES]) ? 1 : 0);
        if (!isset($series[$attributes]) && $attributes !== self::OVERFLOW_ATTRIBUTES && $ownCount >= MetricAggregator::CARDINALITY_LIMIT - 1) {
            $attributes = self::OVERFLOW_ATTRIBUTES;
            $overflow = new \stdClass();
            $overflow->key = self::OVERFLOW_KEY;
            $overflow->value = new \stdClass();
            $overflow->value->boolValue = true;
            $point['point']->attributes = [$overflow];
        }
        if (!isset($series[$attributes])) {
            $series[$attributes] = ['point' => $point['point'], 'values' => $point['values']];

            return true;
        }
        $values = $this->addValues($series[$attributes]['values'], $point['values']);
        if ($values === null) {
            return false;
        }
        $series[$attributes]['values'] = $values;

        return true;
    }

    /**
     * @param Values $values
     * @param Values $other
     * @return ?Values null when a count would pass PHP_INT_MAX
     */
    private function addValues(array $values, array $other): ?array
    {
        // One series has one set of boundaries: the two lists have the same length.
        $buckets = [];
        foreach ($values['buckets'] as $index => $bucket) {
            $buckets[] = $this->addCounts($bucket, $other['buckets'][$index]);
        }
        $count = $this->addCounts($values['count'], $other['count']);
        if ($count === null || \in_array(null, $buckets, true)) {
            return null;
        }

        return [
            'count' => $count,
            'sum' => $values['sum'] === null || $other['sum'] === null ? null : $values['sum'] + $other['sum'],
            // The first kept on a tie, and against NAN, which compares false.
            'min' => $values['min'] === null || $other['min'] === null ? null : ($other['min'] < $values['min'] ? $other['min'] : $values['min']),
            'max' => $values['max'] === null || $other['max'] === null ? null : ($other['max'] > $values['max'] ? $other['max'] : $values['max']),
            'buckets' => $buckets,
        ];
    }

    /** Two counts added, null when the sum would pass PHP_INT_MAX. */
    private function addCounts(int $count, int $other): ?int
    {
        // Both are zero or more: only the upper bound can be passed.
        return $count > \PHP_INT_MAX - $other ? null : $count + $other;
    }

    /**
     * The metric's JSON text and its number of points.
     *
     * @param State $state
     * @return array{string, int}
     * @throws \JsonException
     */
    private function encodeMetric(array $state, int $startEpochNanos, int $epochNanos): array
    {
        $points = [];
        foreach ($state['series'] as $group) {
            foreach ($group as $series) {
                $points[] = $this->encodePoint($state['kind'], $series, $startEpochNanos, $epochNanos);
            }
        }
        // The state's own objects: writing them again gives the same request.
        $data = $state['data'];
        $data->dataPoints = $points;
        $metric = $state['metric'];
        $metric->{$state['kind']} = $data;

        return [\json_encode($metric, RequestMerger::ENCODE_FLAGS), \count($points)];
    }

    /** @param Series $series */
    private function encodePoint(string $kind, array $series, int $startEpochNanos, int $epochNanos): \stdClass
    {
        // The times first, as the converters write them, then the first point's keys in their order.
        $point = new \stdClass();
        $point->startTimeUnixNano = (string) $startEpochNanos;
        $point->timeUnixNano = (string) $epochNanos;
        foreach (\get_object_vars($series['point']) as $key => $value) {
            if ($key !== 'startTimeUnixNano' && $key !== 'timeUnixNano') {
                $point->{$key} = $value;
            }
        }
        $values = $series['values'];
        if ($kind === 'sum') {
            // An integer only while every point was one, so the first point wrote asInt; never null for a sum point.
            $value = $values['sum'];
            if (\is_float($value)) {
                unset($point->asInt);
                $point->asDouble = AttributesConverter::double($value);

                return $point;
            }
            $point->asInt = (string) $value;

            return $point;
        }
        $point->count = (string) $values['count'];
        foreach (['sum', 'min', 'max'] as $key) {
            if ($values[$key] === null) {
                unset($point->{$key});

                continue;
            }
            $point->{$key} = AttributesConverter::double($values[$key]);
        }
        $point->bucketCounts = \array_map(\strval(...), $values['buckets']);

        return $point;
    }
}
