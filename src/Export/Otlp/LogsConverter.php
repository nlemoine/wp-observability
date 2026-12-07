<?php

declare(strict_types=1);

namespace n5s\WpObservability\Export\Otlp;

use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Trace\InstrumentationScope;
use n5s\WpObservability\Trace\ResourceInfo;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\TraceId;

/**
 * Maps log records to an OTLP/JSON ExportLogsServiceRequest, by the rules of SpanConverter: lowerCamelCase keys, ids as
 * hex strings, the times as decimal strings (the record's time is also its observed time: it is observed when it
 * happens), the severity number as an integer, the W3C trace flags in flags (1 when sampled, 0 otherwise), the event
 * name when the record has one. A captured error renders its exception.* attributes, the record's own winning. A record
 * without a trace context has no ids. One scopeLogs entry per scope: the exporter's for the records that name none, a
 * name alone for each scope name a record carries (a Monolog channel). After the OTel PHP exporter's LogsConverter.
 */
final class LogsConverter
{
    public const string CONTENT_TYPE = 'application/json';

    /**
     * @param list<LogRecord> $records
     * @return array<string, mixed>
     */
    public function convert(ResourceInfo $resource, InstrumentationScope $scope, array $records): array
    {
        $scopeLogs = [];
        foreach ($this->groupByScope($records) as $group) {
            $scopeLogs[] = [
                'scope' => $this->scope($scope, $group[0]->scopeName),
                'logRecords' => \array_map($this->record(...), $group),
            ];
        }

        return [
            'resourceLogs' => [
                [
                    'resource' => $this->resource($resource),
                    'scopeLogs' => $scopeLogs,
                ],
            ],
        ];
    }

    /**
     * Invalid UTF-8 (a body or a message quoting a raw request) is substituted with U+FFFD, as in SpanConverter.
     *
     * @param array<string, mixed> $request
     */
    public function toJson(array $request): string
    {
        return \json_encode($request, \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR);
    }

    /**
     * The bytes of toJson(convert()), written one record at a time: only one record is ever held as arrays.
     *
     * @param list<LogRecord> $records
     */
    public function serialize(ResourceInfo $resource, InstrumentationScope $scope, array $records): string
    {
        $json = '{"resourceLogs":[{"resource":' . $this->toJson($this->resource($resource)) . ',"scopeLogs":[';
        $scopeSeparator = '';
        foreach ($this->groupByScope($records) as $group) {
            $json .= $scopeSeparator . '{"scope":' . $this->toJson($this->scope($scope, $group[0]->scopeName)) . ',"logRecords":[';
            $separator = '';
            foreach ($group as $record) {
                $json .= $separator . $this->toJson($this->record($record));
                $separator = ',';
            }
            $json .= ']}';
            $scopeSeparator = ',';
        }

        return $json . ']}]}';
    }

    /** @return array{attributes: list<array{key: string, value: array<string, mixed>}>} */
    private function resource(ResourceInfo $resource): array
    {
        return ['attributes' => AttributesConverter::convert($resource->attributes)];
    }

    /**
     * The exporter's scope for a record that names none, its version only when it is a non-empty string; a named scope
     * has its name alone, as the specification asks of a bridge.
     *
     * @return array{name: string, version?: non-empty-string}
     */
    private function scope(InstrumentationScope $scope, ?string $name): array
    {
        if ($name !== null) {
            return ['name' => $name];
        }
        if ($scope->version === null || $scope->version === '') {
            return ['name' => $scope->name];
        }

        return ['name' => $scope->name, 'version' => $scope->version];
    }

    /**
     * The records by scope, as lists of the records themselves: the exporter's scope first when a record names none,
     * then each name in order of first appearance, the records in their order inside each. A name is compared by its
     * bytes. The empty key stands for the exporter's scope: a record's scope name is never empty.
     *
     * @param list<LogRecord> $records
     * @return array<non-empty-list<LogRecord>> keyed by name, a name PHP reads as an integer becoming one: read the
     *     name from a record, never from the key
     */
    private function groupByScope(array $records): array
    {
        $groups = ['' => []];
        foreach ($records as $record) {
            $groups[$record->scopeName ?? ''][] = $record;
        }

        return \array_filter($groups);
    }

    /** @return array<string, mixed> */
    private function record(LogRecord $record): array
    {
        $time = (string) $record->epochNanos;
        $encoded = [
            'timeUnixNano' => $time,
            'observedTimeUnixNano' => $time,
            'severityNumber' => $record->severity->value,
            'severityText' => $record->severityText,
            'body' => ['stringValue' => $record->body],
            'attributes' => AttributesConverter::convert($record->attributes, $record->exception),
            'flags' => $record->sampled ? 1 : 0,
        ];
        if ($record->traceId instanceof TraceId) {
            $encoded['traceId'] = $record->traceId->toString();
        }
        if ($record->spanId instanceof SpanId) {
            $encoded['spanId'] = $record->spanId->toString();
        }
        if ($record->eventName !== null) {
            $encoded['eventName'] = $record->eventName;
        }

        return $encoded;
    }
}
