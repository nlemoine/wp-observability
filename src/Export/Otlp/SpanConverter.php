<?php

declare(strict_types=1);

namespace n5s\WpObservability\Export\Otlp;

use n5s\WpObservability\Trace\ExceptionData;
use n5s\WpObservability\Trace\InstrumentationScope;
use n5s\WpObservability\Trace\ResourceInfo;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanEvent;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\StatusCode;

/**
 * Maps span data to an OTLP/JSON ExportTraceServiceRequest. Rules from the OTLP specification's
 * JSON encoding: lowerCamelCase keys, ids as hex strings (not base64), 64-bit integers as strings,
 * enums as integers. Nothing here depends on protobuf. An event that carries a captured error renders its exception.*
 * attributes, the event's own winning; without the exception events every such event is left out, the error's log
 * record standing for it, while the statuses and error.type stay. One scopeSpans entry per instrumentation scope: the
 * exporter's for the spans that carry none (the package's own), the tracer's for each span of the OpenTelemetry bridge.
 */
final readonly class SpanConverter
{
    public const string CONTENT_TYPE = 'application/json';

    /**
     * @param bool $exceptionEvents false when the log records stand for the events that carry a captured error
     *                              (OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN=logs with a logs exporter): Bootstrap decides;
     *                              after Bootstrap::withExceptionMessages()'s $exceptionMessages
     */
    public function __construct(private bool $exceptionEvents = true)
    {
    }

    /**
     * @param list<SpanData> $spans
     * @return array<string, mixed>
     */
    public function convert(ResourceInfo $resource, InstrumentationScope $scope, array $spans): array
    {
        $scopeSpans = [];
        foreach ($this->groupByScope($spans) as $group) {
            $scopeSpans[] = [
                'scope' => $this->scope($group[0]->instrumentationScope ?? $scope),
                'spans' => \array_map($this->span(...), $group),
            ];
        }

        return [
            'resourceSpans' => [
                [
                    'resource' => $this->resource($resource),
                    'scopeSpans' => $scopeSpans,
                ],
            ],
        ];
    }

    /**
     * JSON representability is this converter's job, not the model's: Attributes holds any OTel-legal
     * value, so invalid UTF-8 (raw request URIs, latin1 titles) is substituted with U+FFFD here and
     * non-finite doubles are mapped below to the proto3 JSON strings.
     *
     * @param array<string, mixed> $request
     */
    public function toJson(array $request): string
    {
        return \json_encode($request, \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR);
    }

    /**
     * The bytes of toJson(convert()), written one span at a time: only one span is ever held as arrays,
     * so a trace of a thousand spans costs about its JSON at flush, not several times it.
     *
     * @param list<SpanData> $spans
     */
    public function serialize(ResourceInfo $resource, InstrumentationScope $scope, array $spans): string
    {
        $json = '{"resourceSpans":[{"resource":' . $this->toJson($this->resource($resource)) . ',"scopeSpans":[';
        $scopeSeparator = '';
        foreach ($this->groupByScope($spans) as $group) {
            $json .= $scopeSeparator . '{"scope":' . $this->toJson($this->scope($group[0]->instrumentationScope ?? $scope)) . ',"spans":[';
            $separator = '';
            foreach ($group as $span) {
                $json .= $separator . $this->toJson($this->span($span));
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
     * The spans by instrumentation scope, as lists of the spans themselves: the exporter's scope first when a span has
     * none, then each scope in order of first appearance, the spans in their order inside each. Two scopes are one when
     * they share InstrumentationScope::getKey(), never empty: the empty key stands for the exporter's scope. After the
     * OTel PHP exporter's SpanConverter and LogsConverter::groupByScope().
     *
     * @param list<SpanData> $spans
     * @return array<string, non-empty-list<SpanData>> read the scope from a span, never from the key
     */
    private function groupByScope(array $spans): array
    {
        $groups = ['' => []];
        foreach ($spans as $span) {
            $groups[$span->instrumentationScope?->getKey() ?? ''][] = $span;
        }

        return \array_filter($groups);
    }

    /** @return array<string, mixed> */
    private function span(SpanData $span): array
    {
        $encoded = [
            'traceId' => $span->traceId->toString(),
            'spanId' => $span->spanId->toString(),
        ];
        if ($span->parentSpanId instanceof SpanId) {
            $encoded['parentSpanId'] = $span->parentSpanId->toString();
        }
        $encoded += [
            'name' => $span->name,
            'kind' => $span->kind->value,
            'startTimeUnixNano' => (string) $span->startEpochNanos,
            'endTimeUnixNano' => (string) $span->endEpochNanos,
            'attributes' => AttributesConverter::convert($span->attributes),
            'events' => \array_map($this->event(...), $this->events($span)),
            'status' => ['code' => $span->status->code->value],
        ];
        if ($span->status->code === StatusCode::Error && $span->status->description !== '') {
            $encoded['status']['message'] = $span->status->description;
        }

        return $encoded;
    }

    /** @return list<SpanEvent> */
    private function events(SpanData $span): array
    {
        if ($this->exceptionEvents) {
            return $span->events;
        }

        return \array_values(\array_filter($span->events, static fn (SpanEvent $event): bool => !$event->exception instanceof ExceptionData));
    }

    /** @return array<string, mixed> */
    private function event(SpanEvent $event): array
    {
        return [
            'timeUnixNano' => (string) $event->epochNanos,
            'name' => $event->name,
            'attributes' => AttributesConverter::convert($event->attributes, $event->exception),
        ];
    }
}
