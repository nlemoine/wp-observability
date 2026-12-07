<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Export\Otlp;

use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Export\Otlp\ExportRequest;
use n5s\WpObservability\Export\Otlp\LogsConverter;
use n5s\WpObservability\Export\Otlp\RequestMerger;
use n5s\WpObservability\Export\Otlp\SpanConverter;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\InstrumentationScope;
use n5s\WpObservability\Trace\ResourceInfo;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use Opentelemetry\Proto\Collector\Logs\V1\ExportLogsServiceRequest;
use Opentelemetry\Proto\Collector\Trace\V1\ExportTraceServiceRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RequestMergerTest extends TestCase
{
    private RequestMerger $merger;

    protected function setUp(): void
    {
        $this->merger = new RequestMerger();
    }

    /** An ExportTraceServiceRequest of $count spans named "{$prefix}{index}", as SpanExporter writes it. */
    private static function traces(string $prefix, int $count = 1, string $service = 'shop', string $scope = ResourceInfo::PACKAGE): string
    {
        $spans = [];
        for ($index = 0; $index < $count; ++$index) {
            $spans[] = SpanData::fromTimestamps(TraceId::generate(), SpanId::generate(), null, $prefix . $index, SpanKind::Server, 1_795_000_000_000_000_000, 1_795_000_000_183_000_000, Attributes::create(['http.request.method' => 'GET', 'wp.db.num_queries' => 12, 'ratio' => 0.5]));
        }

        return (new SpanConverter())->serialize(ResourceInfo::defaultResource($service, '1.2.3'), new InstrumentationScope($scope, '1.2.3'), $spans);
    }

    /**
     * An ExportLogsServiceRequest, as LogRecordExporter writes it.
     *
     * @param list<?string> $scopeNames one record per item, with this scope name
     */
    private function logs(string $prefix, array $scopeNames = [null], string $service = 'shop'): string
    {
        $records = [];
        foreach ($scopeNames as $index => $scopeName) {
            $records[] = new LogRecord(1_795_000_000_000_000_000, Severity::Warn, 'WARNING', $prefix . $index, Attributes::create(['wp.context' => 'front']), TraceId::generate(), SpanId::generate(), true, null, null, $scopeName);
        }

        return (new LogsConverter())->serialize(ResourceInfo::defaultResource($service, '1.2.3'), new InstrumentationScope(ResourceInfo::PACKAGE, '1.2.3'), $records);
    }

    /**
     * @param \Generator<int, ExportRequest, mixed, int> $merge
     * @return list<ExportRequest>
     */
    private function requests(\Generator $merge): array
    {
        return \iterator_to_array($merge, false);
    }

    /** @return array<string, mixed> */
    private function decode(string $json): array
    {
        $decoded = \json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * The items of a request, by resource and scope, in order: list of [resource, scope, item].
     *
     * @return list<array{mixed, mixed, mixed}>
     */
    private function items(string $json, string $resourceKey, string $scopeKey, string $itemKey): array
    {
        $items = [];
        $request = $this->decode($json);
        $this->assertIsArray($request[$resourceKey]);
        foreach ($request[$resourceKey] as $resource) {
            $this->assertIsArray($resource);
            $this->assertIsArray($resource[$scopeKey]);
            foreach ($resource[$scopeKey] as $scope) {
                $this->assertIsArray($scope);
                $this->assertIsArray($scope[$itemKey]);
                foreach ($scope[$itemKey] as $item) {
                    $items[] = [$resource['resource'] ?? null, $scope['scope'] ?? null, $item];
                }
            }
        }

        return $items;
    }

    /** @param list<array{mixed, mixed, mixed}> $items */
    private function sortItems(array $items): array
    {
        \usort($items, static fn (array $a, array $b): int => \strcmp(\serialize($a), \serialize($b)));

        return $items;
    }

    #[Test]
    public function twoEntriesWithOneResourceGiveOneResourceBlock(): void
    {
        $first = self::traces('a', 2);
        $second = self::traces('b', 3);

        $requests = $this->requests($this->merger->mergeTraces([$first, $second], 512));

        $this->assertCount(1, $requests);
        $this->assertSame(5, $requests[0]->itemCount);
        $this->assertSame([0, 1], $requests[0]->offsets);
        $this->assertSame(2, $requests[0]->nextOffset);
        $this->assertSame(0, $requests[0]->unreadableCount);
        $request = $this->decode($requests[0]->body);
        $this->assertSame(['resourceSpans'], \array_keys($request));
        $this->assertIsArray($request['resourceSpans']);
        $this->assertCount(1, $request['resourceSpans']);
        $this->assertIsArray($request['resourceSpans'][0]);
        $this->assertIsArray($request['resourceSpans'][0]['scopeSpans']);
        $this->assertCount(1, $request['resourceSpans'][0]['scopeSpans']);
        // Item for item, in the order the entries held them.
        $this->assertSame(
            [...$this->items($first, 'resourceSpans', 'scopeSpans', 'spans'), ...$this->items($second, 'resourceSpans', 'scopeSpans', 'spans')],
            $this->items($requests[0]->body, 'resourceSpans', 'scopeSpans', 'spans'),
        );
    }

    #[Test]
    public function twoResourcesStayTwoInTheOrderTheyCame(): void
    {
        $shop = self::traces('a', 1, 'shop');
        $blog = self::traces('b', 1, 'blog');
        $shopAgain = self::traces('c', 1, 'shop');

        $requests = $this->requests($this->merger->mergeTraces([$shop, $blog, $shopAgain], 512));

        $this->assertCount(1, $requests);
        $merged = $this->items($requests[0]->body, 'resourceSpans', 'scopeSpans', 'spans');
        $this->assertSame(
            [...$this->items($shop, 'resourceSpans', 'scopeSpans', 'spans'), ...$this->items($shopAgain, 'resourceSpans', 'scopeSpans', 'spans'), ...$this->items($blog, 'resourceSpans', 'scopeSpans', 'spans')],
            $merged,
        );
        $request = $this->decode($requests[0]->body);
        $this->assertIsArray($request['resourceSpans']);
        $this->assertCount(2, $request['resourceSpans']);
    }

    #[Test]
    public function scopesAreGroupedUnderTheirResource(): void
    {
        $package = self::traces('a', 1);
        $other = self::traces('b', 1, 'shop', 'acme/plugin');
        $packageAgain = self::traces('c', 1);

        $requests = $this->requests($this->merger->mergeTraces([$package, $other, $packageAgain], 512));

        $request = $this->decode($requests[0]->body);
        $this->assertIsArray($request['resourceSpans']);
        $this->assertCount(1, $request['resourceSpans']);
        $this->assertIsArray($request['resourceSpans'][0]);
        $scopes = $request['resourceSpans'][0]['scopeSpans'];
        $this->assertIsArray($scopes);
        $this->assertSame([ResourceInfo::PACKAGE, 'acme/plugin'], \array_map(static fn (mixed $scope): mixed => \is_array($scope) && \is_array($scope['scope']) ? $scope['scope']['name'] : null, $scopes));
        $this->assertIsArray($scopes[0]);
        $this->assertIsArray($scopes[0]['spans']);
        $this->assertCount(2, $scopes[0]['spans']);
    }

    /**
     * Two bodies with several span scopes, as the bridge's tracers make them (one of them without a version), merge
     * into one entry per scope, the spans in the order they came.
     *
     * @param list<array{string, ?InstrumentationScope}> $spans name and scope of each span
     */
    private function scopedTraces(array $spans): string
    {
        $data = \array_map(
            static fn (array $span): SpanData => SpanData::fromTimestamps(TraceId::generate(), SpanId::generate(), null, $span[0], SpanKind::Client, 1, 2, Attributes::create(), instrumentationScope: $span[1]),
            $spans,
        );

        return (new SpanConverter())->serialize(ResourceInfo::defaultResource('shop', '1.2.3'), new InstrumentationScope(ResourceInfo::PACKAGE, '1.2.3'), $data);
    }

    #[Test]
    public function spanScopesOfTwoBodiesMergeIntoOneEntryEach(): void
    {
        $first = $this->scopedTraces([['a0', new InstrumentationScope('Redis', '6.3.0')], ['a1', null], ['a2', new InstrumentationScope('acme')]]);
        $second = $this->scopedTraces([['b0', new InstrumentationScope('acme', '')], ['b1', new InstrumentationScope('Redis', '6.3.0')], ['b2', null]]);

        $requests = $this->requests($this->merger->mergeTraces([$first, $second], 512));

        $this->assertCount(1, $requests);
        $this->assertSame(6, $requests[0]->itemCount);
        $this->assertSame(
            [
                [['name' => ResourceInfo::PACKAGE, 'version' => '1.2.3'], 'a1'],
                [['name' => ResourceInfo::PACKAGE, 'version' => '1.2.3'], 'b2'],
                [['name' => 'Redis', 'version' => '6.3.0'], 'a0'],
                [['name' => 'Redis', 'version' => '6.3.0'], 'b1'],
                [['name' => 'acme'], 'a2'],
                [['name' => 'acme'], 'b0'],
            ],
            \array_map(static fn (array $item): array => [$item[1], \is_array($item[2]) ? $item[2]['name'] : null], $this->items($requests[0]->body, 'resourceSpans', 'scopeSpans', 'spans')),
        );
        $request = $this->decode($requests[0]->body);
        $this->assertIsArray($request['resourceSpans']);
        $this->assertIsArray($request['resourceSpans'][0]);
        $this->assertIsArray($request['resourceSpans'][0]['scopeSpans']);
        $this->assertCount(3, $request['resourceSpans'][0]['scopeSpans'], 'one entry per scope, an empty version and none being one');
    }

    /**
     * A body stored before the bridge carried a scope: its span under the package's scope, the scope written as two
     * attributes. It merges with a body of today's shape, each span staying under the scope it was written under, the
     * old one with its attributes.
     */
    private const string OLD_SHAPE_TRACES = '{"resourceSpans":[{"resource":{"attributes":['
        . '{"key":"service.name","value":{"stringValue":"shop"}},{"key":"telemetry.sdk.name","value":{"stringValue":"n5s/wp-observability"}},'
        . '{"key":"telemetry.sdk.language","value":{"stringValue":"php"}},{"key":"telemetry.sdk.version","value":{"stringValue":"1.2.3"}}]},'
        . '"scopeSpans":[{"scope":{"name":"n5s/wp-observability","version":"1.2.3"},"spans":['
        . '{"traceId":"4bf92f3577b34da6a3ce929d0e0e4736","spanId":"1112131415161718","name":"old","kind":3,"startTimeUnixNano":"1","endTimeUnixNano":"2",'
        . '"attributes":[{"key":"otel.scope.name","value":{"stringValue":"Redis"}},{"key":"otel.scope.version","value":{"stringValue":"6.3.0"}}],'
        . '"events":[],"status":{"code":0}}]}]}]}';

    #[Test]
    public function aBodyOfTheOldShapeMergesWithOneOfTheNewShape(): void
    {
        $new = $this->scopedTraces([['new', new InstrumentationScope('Redis', '6.3.0')], ['own', null]]);

        $requests = $this->requests($this->merger->mergeTraces([self::OLD_SHAPE_TRACES, $new], 512));

        $this->assertCount(1, $requests);
        $this->assertSame(3, $requests[0]->itemCount);
        $items = $this->items($requests[0]->body, 'resourceSpans', 'scopeSpans', 'spans');
        $this->assertSame(
            [
                [['name' => ResourceInfo::PACKAGE, 'version' => '1.2.3'], 'old'],
                [['name' => ResourceInfo::PACKAGE, 'version' => '1.2.3'], 'own'],
                [['name' => 'Redis', 'version' => '6.3.0'], 'new'],
            ],
            \array_map(static fn (array $item): array => [$item[1], \is_array($item[2]) ? $item[2]['name'] : null], $items),
        );
        $this->assertIsArray($items[0][2]);
        $this->assertSame(
            [['key' => 'otel.scope.name', 'value' => ['stringValue' => 'Redis']], ['key' => 'otel.scope.version', 'value' => ['stringValue' => '6.3.0']]],
            $items[0][2]['attributes'],
            'the old span keeps its attributes',
        );
        $request = $this->decode($requests[0]->body);
        $this->assertIsArray($request['resourceSpans']);
        $this->assertCount(1, $request['resourceSpans'], 'one resource');
        (new ExportTraceServiceRequest())->mergeFromJsonString($requests[0]->body);
    }

    #[Test]
    public function aLogScopeNameIsKeptApartFromThePackageScope(): void
    {
        $first = $this->logs('a', [null, 'app']);
        $second = $this->logs('b', ['app', null, 'security']);

        $requests = $this->requests($this->merger->mergeLogs([$first, $second], 512));

        $this->assertCount(1, $requests);
        $this->assertSame(5, $requests[0]->itemCount);
        $request = $this->decode($requests[0]->body);
        $this->assertIsArray($request['resourceLogs']);
        $this->assertIsArray($request['resourceLogs'][0]);
        $scopes = $request['resourceLogs'][0]['scopeLogs'];
        $this->assertIsArray($scopes);
        $this->assertSame(
            [['name' => ResourceInfo::PACKAGE, 'version' => '1.2.3'], ['name' => 'app'], ['name' => 'security']],
            \array_map(static fn (mixed $scope): mixed => \is_array($scope) ? $scope['scope'] : null, $scopes),
        );
        $this->assertSame(
            ['a0', 'b1', 'a1', 'b0', 'b2'],
            \array_map(static fn (array $item): mixed => \is_array($item[2]) && \is_array($item[2]['body']) ? $item[2]['body']['stringValue'] : null, $this->items($requests[0]->body, 'resourceLogs', 'scopeLogs', 'logRecords')),
        );
    }

    /** @return iterable<string, array{list<int>, int, list<array{list<int>, int, int}>}> spans per entry, batch size, then offsets, end and items per request */
    public static function batches(): iterable
    {
        yield 'all in one' => [[3, 3], 6, [[[0, 1], 2, 6]]];
        yield 'cut between entries' => [[3, 3], 5, [[[0], 1, 3], [[1], 2, 3]]];
        yield 'filled to the size' => [[2, 3, 1], 5, [[[0, 1], 2, 5], [[2], 3, 1]]];
        yield 'an entry larger than the size alone' => [[2, 7, 1], 5, [[[0], 1, 2], [[1], 2, 7], [[2], 3, 1]]];
        yield 'a first entry larger than the size' => [[7, 1], 5, [[[0], 1, 7], [[1], 2, 1]]];
        yield 'a size of one' => [[1, 1, 1], 1, [[[0], 1, 1], [[1], 2, 1], [[2], 3, 1]]];
        yield 'the largest size' => [[2, 2], \PHP_INT_MAX, [[[0, 1], 2, 4]]];
    }

    /**
     * @param list<int> $counts
     * @param list<array{list<int>, int, int}> $expected
     */
    #[Test]
    #[DataProvider('batches')]
    public function requestsCarryWholeEntriesUpToTheBatchSize(array $counts, int $size, array $expected): void
    {
        $entries = [];
        foreach ($counts as $index => $count) {
            $entries[] = self::traces('e' . $index . '-', $count);
        }

        $requests = $this->requests($this->merger->mergeTraces($entries, $size));

        $this->assertSame($expected, \array_map(static fn (ExportRequest $request): array => [$request->offsets, $request->nextOffset, $request->itemCount], $requests));
        $all = [];
        foreach ($requests as $request) {
            $items = $this->items($request->body, 'resourceSpans', 'scopeSpans', 'spans');
            $this->assertCount($request->itemCount, $items);
            $all = [...$all, ...$items];
        }
        $inputs = [];
        foreach ($entries as $entry) {
            $inputs = [...$inputs, ...$this->items($entry, 'resourceSpans', 'scopeSpans', 'spans')];
        }
        $this->assertSame($inputs, $all);
    }

    #[Test]
    public function mergedBodiesAreAcceptedByTheProtobufClasses(): void
    {
        $traces = [self::traces('a', 2), self::traces('b', 1, 'blog'), self::traces('c', 2, 'shop', 'acme/plugin')];
        $logs = [$this->logs('a', [null, 'app']), $this->logs('b', ['app'], 'blog')];

        [$tracesRequest] = $this->requests($this->merger->mergeTraces($traces, 512));
        [$logsRequest] = $this->requests($this->merger->mergeLogs($logs, 512));

        $merged = new ExportTraceServiceRequest();
        $merged->mergeFromJsonString($tracesRequest->body);
        $inputs = new ExportTraceServiceRequest();
        foreach ($traces as $entry) {
            $input = new ExportTraceServiceRequest();
            $input->mergeFromJsonString($entry);
            $inputs->mergeFrom($input);
        }
        $this->assertSame(
            $this->sortItems($this->items($inputs->serializeToJsonString(), 'resourceSpans', 'scopeSpans', 'spans')),
            $this->sortItems($this->items($merged->serializeToJsonString(), 'resourceSpans', 'scopeSpans', 'spans')),
        );
        $this->assertCount(2, $merged->getResourceSpans());

        $mergedLogs = new ExportLogsServiceRequest();
        $mergedLogs->mergeFromJsonString($logsRequest->body);
        $inputLogs = new ExportLogsServiceRequest();
        foreach ($logs as $entry) {
            $input = new ExportLogsServiceRequest();
            $input->mergeFromJsonString($entry);
            $inputLogs->mergeFrom($input);
        }
        $this->assertSame(
            $this->sortItems($this->items($inputLogs->serializeToJsonString(), 'resourceLogs', 'scopeLogs', 'logRecords')),
            $this->sortItems($this->items($mergedLogs->serializeToJsonString(), 'resourceLogs', 'scopeLogs', 'logRecords')),
        );
    }

    #[Test]
    public function anItemIsWrittenAsItWasRead(): void
    {
        // An empty object stays one, an unknown key passes through, an integer past PHP's range keeps its digits, the
        // proto3 names of the non-finite doubles are strings.
        $entry = '{"resourceSpans":[{"resource":{},"schemaUrl":"https://opentelemetry.io/schemas/1.26.0","scopeSpans":[{"scope":{"name":"s"},"spans":[{"traceId":"0af7651916cd43dd8448eb211c80319c","spanId":"b7ad6b7169203331","name":"x","status":{},"attributes":[{"key":"d","value":{"doubleValue":"NaN"}},{"key":"i","value":{"intValue":"-9223372036854775808"}},{"key":"u","value":{"stringValue":"\u00e9/\u00fc"}}],"future":{"big":99999999999999999999,"list":[],"map":{}}}]}]}]}';

        [$request] = $this->requests($this->merger->mergeTraces([$entry, $entry], 512));

        $this->assertSame(
            '{"resourceSpans":[{"resource":{},"schemaUrl":"https://opentelemetry.io/schemas/1.26.0","scopeSpans":[{"scope":{"name":"s"},"spans":['
            . '{"traceId":"0af7651916cd43dd8448eb211c80319c","spanId":"b7ad6b7169203331","name":"x","status":{},"attributes":[{"key":"d","value":{"doubleValue":"NaN"}},{"key":"i","value":{"intValue":"-9223372036854775808"}},{"key":"u","value":{"stringValue":"\u00e9/\u00fc"}}],"future":{"big":"99999999999999999999","list":[],"map":{}}},'
            . '{"traceId":"0af7651916cd43dd8448eb211c80319c","spanId":"b7ad6b7169203331","name":"x","status":{},"attributes":[{"key":"d","value":{"doubleValue":"NaN"}},{"key":"i","value":{"intValue":"-9223372036854775808"}},{"key":"u","value":{"stringValue":"\u00e9/\u00fc"}}],"future":{"big":"99999999999999999999","list":[],"map":{}}}'
            . ']}]}]}',
            $request->body,
        );
    }

    #[Test]
    public function anotherUnknownKeyOnAResourceMakesAnotherResource(): void
    {
        $plain = '{"resourceSpans":[{"resource":{"attributes":[]},"scopeSpans":[{"scope":{"name":"s"},"spans":[{"name":"a"}]}]}]}';
        $schema = '{"resourceSpans":[{"resource":{"attributes":[]},"schemaUrl":"u","scopeSpans":[{"scope":{"name":"s"},"spans":[{"name":"b"}]}]}]}';
        $scopeSchema = '{"resourceSpans":[{"resource":{"attributes":[]},"scopeSpans":[{"scope":{"name":"s"},"schemaUrl":"u","spans":[{"name":"c"}]}]}]}';

        [$request] = $this->requests($this->merger->mergeTraces([$plain, $schema, $scopeSchema], 512));

        $this->assertSame(
            '{"resourceSpans":[{"resource":{"attributes":[]},"scopeSpans":[{"scope":{"name":"s"},"spans":[{"name":"a"}]},{"scope":{"name":"s"},"schemaUrl":"u","spans":[{"name":"c"}]}]},'
            . '{"resource":{"attributes":[]},"schemaUrl":"u","scopeSpans":[{"scope":{"name":"s"},"spans":[{"name":"b"}]}]}]}',
            $request->body,
        );
    }

    #[Test]
    public function aKeyBesideTheTopLevelListIsNotCarried(): void
    {
        $entry = '{"resourceLogs":[{"resource":{},"scopeLogs":[{"scope":{},"logRecords":[{"body":{"stringValue":"x"}}]}]}],"extra":true}';

        [$request] = $this->requests($this->merger->mergeLogs([$entry], 512));

        $this->assertSame('{"resourceLogs":[{"resource":{},"scopeLogs":[{"scope":{},"logRecords":[{"body":{"stringValue":"x"}}]}]}]}', $request->body);
    }

    /** @return iterable<string, array{string}> */
    public static function unreadable(): iterable
    {
        $whole = self::traces('a');
        yield 'cut by a killed writer' => [\substr($whole, 0, -7)];
        yield 'empty' => [''];
        yield 'not JSON' => ['spans'];
        yield 'null' => ['null'];
        yield 'a list' => ['[]'];
        yield 'a string' => ['"resourceSpans"'];
        yield 'no list' => ['{}'];
        yield 'the protobuf spelling' => ['{"resource_spans":[]}'];
        yield 'an object for the list' => ['{"resourceSpans":{}}'];
        yield 'an object with numeric keys for the list' => ['{"resourceSpans":{"0":{"scopeSpans":[]}}}'];
        yield 'a resource that is no object' => ['{"resourceSpans":[[]]}'];
        yield 'a resource without scopes' => ['{"resourceSpans":[{"resource":{}}]}'];
        yield 'scopes that are no list' => ['{"resourceSpans":[{"resource":{},"scopeSpans":"x"}]}'];
        yield 'a scope that is no object' => ['{"resourceSpans":[{"scopeSpans":[1]}]}'];
        yield 'a scope without spans' => ['{"resourceSpans":[{"scopeSpans":[{"scope":{}}]}]}'];
        yield 'spans that are no list' => ['{"resourceSpans":[{"scopeSpans":[{"spans":null}]}]}'];
        yield 'a span that is no object' => ['{"resourceSpans":[{"scopeSpans":[{"spans":[{"name":"a"},"b"]}]}]}'];
        yield 'a number past a double' => ['{"resourceSpans":[{"scopeSpans":[{"spans":[{"name":"a","x":1e400}]}]}]}'];
        yield 'a number past a double in the resource' => ['{"resourceSpans":[{"resource":{"x":-1e400},"scopeSpans":[{"spans":[{"name":"a"}]}]}]}'];
        yield 'invalid UTF-8' => ["{\"resourceSpans\":[{\"scopeSpans\":[{\"spans\":[{\"name\":\"\xC3\x28\"}]}]}]}"];
        yield 'an unpaired surrogate' => ['{"resourceSpans":[{"scopeSpans":[{"spans":[{"name":"\ud800"}]}]}]}'];
        yield 'a line break between two entries' => [$whole . "\n" . $whole];
        yield 'too deep' => ['{"resourceSpans":[{"scopeSpans":[{"spans":[{"x":' . \str_repeat('[', 600) . \str_repeat(']', 600) . '}]}]}]}'];
    }

    #[Test]
    #[DataProvider('unreadable')]
    public function anUnreadableEntryIsDroppedAndCounted(string $entry): void
    {
        $before = self::traces('a', 2);
        $after = self::traces('b', 1);

        $merge = $this->merger->mergeTraces([$before, $entry, $after], 512);
        $requests = $this->requests($merge);

        $this->assertCount(1, $requests);
        $this->assertSame([0, 2], $requests[0]->offsets);
        $this->assertSame(3, $requests[0]->nextOffset);
        $this->assertSame(1, $requests[0]->unreadableCount);
        $this->assertSame(3, $requests[0]->itemCount);
        $this->assertSame(0, $merge->getReturn());
        $this->assertSame(
            [...$this->items($before, 'resourceSpans', 'scopeSpans', 'spans'), ...$this->items($after, 'resourceSpans', 'scopeSpans', 'spans')],
            $this->items($requests[0]->body, 'resourceSpans', 'scopeSpans', 'spans'),
        );
    }

    #[Test]
    public function unreadableEntriesAreCountedOnTheRequestWhoseRangeHoldsThem(): void
    {
        $merge = $this->merger->mergeLogs(['x', $this->logs('a', [null, null]), 'y', $this->logs('b', [null]), 'z'], 2);
        $requests = $this->requests($merge);

        $this->assertSame(
            [[[1], 3, 1 + 1], [[3], 5, 1]],
            \array_map(static fn (ExportRequest $request): array => [$request->offsets, $request->nextOffset, $request->unreadableCount], $requests),
        );
        $this->assertSame(0, $merge->getReturn());
    }

    #[Test]
    public function anEntryAsDeepAsJsonDecodeReadsIsMerged(): void
    {
        $nested = static fn (int $depth): string => '{"resourceSpans":[{"scopeSpans":[{"spans":[{"x":' . \str_repeat('[', $depth) . \str_repeat(']', $depth) . '}]}]}]}';

        [$request] = $this->requests($this->merger->mergeTraces([$nested(504), $nested(505)], 512));

        $this->assertSame([0], $request->offsets);
        $this->assertSame(1, $request->unreadableCount);
    }

    #[Test]
    public function unreadableEntriesWithoutARequestAreTheReturnValue(): void
    {
        $merge = $this->merger->mergeTraces(['x', 'y'], 512);

        $this->assertSame([], $this->requests($merge));
        $this->assertSame(2, $merge->getReturn());
    }

    #[Test]
    public function entriesWithoutItemsMakeNoRequestOfTheirOwn(): void
    {
        $empty = '{"resourceSpans":[]}';
        $emptyScope = '{"resourceSpans":[{"resource":{"attributes":[]},"scopeSpans":[{"scope":{"name":"s"},"spans":[]}]}]}';

        $alone = $this->merger->mergeTraces([$empty, $emptyScope], 512);
        $this->assertSame([], $this->requests($alone));
        $this->assertSame(0, $alone->getReturn());

        // Carried by the request they are in, and leave nothing in its body.
        $spans = self::traces('a', 2);
        $requests = $this->requests($this->merger->mergeTraces([$empty, $spans, $emptyScope], 2));
        $this->assertCount(1, $requests);
        $this->assertSame([0, 1, 2], $requests[0]->offsets);
        $this->assertSame(3, $requests[0]->nextOffset);
        $this->assertSame($this->items($spans, 'resourceSpans', 'scopeSpans', 'spans'), $this->items($requests[0]->body, 'resourceSpans', 'scopeSpans', 'spans'));
        $this->assertStringNotContainsString('"name":"s"', $requests[0]->body);
    }

    #[Test]
    public function entriesAreReadWhenTheirRequestIsBuilt(): void
    {
        $read = [];
        $entries = (static function () use (&$read): \Generator {
            foreach (['a', 'b', 'c'] as $prefix) {
                $read[] = $prefix;
                yield self::traces($prefix, 2);
            }
        })();

        $merge = $this->merger->mergeTraces($entries, 2);

        $this->assertSame([], $read);
        $first = $merge->current();
        $this->assertInstanceOf(ExportRequest::class, $first);
        // The second entry is read to know the first request is full, never the third.
        $this->assertSame(['a', 'b'], $read);
    }

    #[Test]
    public function aBatchSizeBelowOneIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The batch size must be at least 1, 0 given.');

        $this->merger->mergeLogs([], 0)->current();
    }

    #[Test]
    public function aBatchSizeBelowOneIsRefusedForTracesToo(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The batch size must be at least 1, -1 given.');

        $this->merger->mergeTraces([], -1)->current();
    }

    #[Test]
    public function aBatchSizeOfOneIsAccepted(): void
    {
        $this->assertCount(1, $this->requests($this->merger->mergeLogs([$this->logs('a')], 1)));
    }
}
