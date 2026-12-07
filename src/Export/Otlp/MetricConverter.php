<?php

declare(strict_types=1);

namespace n5s\WpObservability\Export\Otlp;

use n5s\WpObservability\Metrics\Data\Histogram;
use n5s\WpObservability\Metrics\Data\HistogramDataPoint;
use n5s\WpObservability\Metrics\Data\Metric;
use n5s\WpObservability\Metrics\Data\NumberDataPoint;
use n5s\WpObservability\Metrics\Data\Sum;
use n5s\WpObservability\Trace\InstrumentationScope;
use n5s\WpObservability\Trace\ResourceInfo;

/**
 * Maps metrics to an OTLP/JSON ExportMetricsServiceRequest, by the rules of SpanConverter and LogsConverter:
 * lowerCamelCase keys, 64-bit integers as decimal strings, enums as integers, invalid UTF-8 substituted, non-finite
 * doubles as the proto3 JSON strings. One resourceMetrics entry, one scopeMetrics entry per instrumentation scope (the
 * exporter's for the metrics that carry none, a version only when not empty), one metrics entry per metric in order.
 * An integer sum is asInt, a float one asDouble; a histogram point writes its count and bucket counts as strings, its
 * sum, minimum, maximum and bounds as numbers. A null unit or description writes no key, and a point without a start
 * no startTimeUnixNano: the proto reads both as unknown. No serialize(): a request's metrics are a few kilobytes.
 * After the OTel PHP exporter's MetricConverter.
 */
final readonly class MetricConverter
{
    public const string CONTENT_TYPE = 'application/json';

    /**
     * @param iterable<Metric> $batch
     * @return array<string, mixed>
     */
    public function convert(ResourceInfo $resource, InstrumentationScope $scope, iterable $batch): array
    {
        $scopeMetrics = [];
        foreach ($this->groupByScope($batch) as $group) {
            $scopeMetrics[] = [
                'scope' => $this->scope($group[0]->instrumentationScope ?? $scope),
                'metrics' => \array_map($this->metric(...), $group),
            ];
        }

        return [
            'resourceMetrics' => [
                [
                    'resource' => ['attributes' => AttributesConverter::convert($resource->attributes)],
                    'scopeMetrics' => $scopeMetrics,
                ],
            ],
        ];
    }

    /**
     * Invalid UTF-8 (a transaction name built from a raw request) is substituted with U+FFFD, as in SpanConverter.
     *
     * @param array<string, mixed> $request
     */
    public function toJson(array $request): string
    {
        return \json_encode($request, \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR);
    }

    /**
     * A version only when it is a non-empty string, as the OTel PHP exporter writes it: null and '' are one scope.
     *
     * @return array{name: string, version?: non-empty-string}
     */
    private function scope(InstrumentationScope $scope): array
    {
        if ($scope->version === null || $scope->version === '') {
            return ['name' => $scope->name];
        }

        return ['name' => $scope->name, 'version' => $scope->version];
    }

    /**
     * The metrics by instrumentation scope, as SpanConverter::groupByScope() groups spans: the exporter's scope first
     * when a metric has none, then each scope in order of first appearance, the metrics in their order inside each, two
     * scopes being one when they share InstrumentationScope::getKey().
     *
     * @param iterable<Metric> $batch
     * @return array<string, non-empty-list<Metric>> read the scope from a metric, never from the key
     */
    private function groupByScope(iterable $batch): array
    {
        $groups = ['' => []];
        foreach ($batch as $metric) {
            $groups[$metric->instrumentationScope?->getKey() ?? ''][] = $metric;
        }

        return \array_filter($groups);
    }

    /** @return array<string, mixed> */
    private function metric(Metric $metric): array
    {
        $encoded = ['name' => $metric->name];
        if ($metric->unit !== null) {
            $encoded['unit'] = $metric->unit;
        }
        if ($metric->description !== null) {
            $encoded['description'] = $metric->description;
        }

        return $metric->data instanceof Sum
            ? $encoded + ['sum' => $this->sum($metric->data)]
            : $encoded + ['histogram' => $this->histogram($metric->data)];
    }

    /** @return array<string, mixed> */
    private function sum(Sum $sum): array
    {
        return [
            'aggregationTemporality' => $sum->temporality->value,
            'isMonotonic' => $sum->monotonic,
            'dataPoints' => \array_map($this->numberDataPoint(...), $sum->dataPoints),
        ];
    }

    /** @return array<string, mixed> */
    private function histogram(Histogram $histogram): array
    {
        return [
            'aggregationTemporality' => $histogram->temporality->value,
            'dataPoints' => \array_map($this->histogramDataPoint(...), $histogram->dataPoints),
        ];
    }

    /** @return array<string, mixed> */
    private function numberDataPoint(NumberDataPoint $point): array
    {
        $value = \is_int($point->value) ? ['asInt' => (string) $point->value] : ['asDouble' => AttributesConverter::double($point->value)];

        return $this->times($point->startEpochNanos, $point->epochNanos) + $value + ['attributes' => AttributesConverter::convert($point->attributes)];
    }

    /** @return array<string, mixed> */
    private function histogramDataPoint(HistogramDataPoint $point): array
    {
        return $this->times($point->startEpochNanos, $point->epochNanos) + [
            'count' => (string) $point->count,
            'sum' => AttributesConverter::double($point->sum),
            'min' => AttributesConverter::double($point->min),
            'max' => AttributesConverter::double($point->max),
            'bucketCounts' => \array_map(\strval(...), $point->bucketCounts),
            'explicitBounds' => \array_map(AttributesConverter::double(...), $point->explicitBounds),
            'attributes' => AttributesConverter::convert($point->attributes),
        ];
    }

    /**
     * The start only when it is known: a missing key is the proto's unknown, where a zero would be a start at the epoch.
     *
     * @return array{startTimeUnixNano?: string, timeUnixNano: string}
     */
    private function times(?int $startEpochNanos, int $epochNanos): array
    {
        $times = [];
        if ($startEpochNanos !== null) {
            $times['startTimeUnixNano'] = (string) $startEpochNanos;
        }
        $times['timeUnixNano'] = (string) $epochNanos;

        return $times;
    }
}
