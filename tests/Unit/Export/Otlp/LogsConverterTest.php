<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Export\Otlp;

use n5s\WpObservability\Component\Frame;
use n5s\WpObservability\Export\Otlp\LogsConverter;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\ExceptionData;
use n5s\WpObservability\Trace\InstrumentationScope;
use n5s\WpObservability\Trace\ResourceInfo;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\TraceId;
use Opentelemetry\Proto\Collector\Logs\V1\ExportLogsServiceRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LogsConverterTest extends TestCase
{
    /** A repeated warning a plugin raised, as the collector records it. */
    private static function record(): LogRecord
    {
        return new LogRecord(
            1_700_000_000_100_000_000,
            Severity::Warn,
            'Warning',
            'Warning: Undefined array key "x"',
            Attributes::create(['code.file.path' => 'wp-content/plugins/shop/shop.php', 'code.line.number' => 12, 'log_count' => 3]),
            TraceId::fromString('4bf92f3577b34da6a3ce929d0e0e4736'),
            SpanId::fromString('00f067aa0ba902b7'),
            true,
            'exception',
            new ExceptionData('E_WARNING', 'Undefined array key "x"', [new Frame('checkout', 'wp-content/plugins/shop/shop.php', 12), new Frame(null, 'index.php', 17)]),
        );
    }

    /**
     * @param list<LogRecord> $records
     * @return array<string, mixed>
     */
    private function convert(array $records): array
    {
        return (new LogsConverter())->convert(ResourceInfo::defaultResource('shop', '1.2.3'), new InstrumentationScope(ResourceInfo::PACKAGE, '1.2.3'), $records);
    }

    /** @return array<string, mixed> the one record of the request */
    private function encoded(LogRecord $record): array
    {
        $converter = new LogsConverter();
        $json = $converter->toJson($this->convert([$record]));

        return \json_decode($json, true, 512, \JSON_THROW_ON_ERROR)['resourceLogs'][0]['scopeLogs'][0]['logRecords'][0];
    }

    /** @return array<string, array<string, mixed>> the record's attributes by key */
    private function attributes(LogRecord $record): array
    {
        return \array_column($this->encoded($record)['attributes'], 'value', 'key');
    }

    #[Test]
    public function itMatchesTheOtlpJsonFixture(): void
    {
        $expected = \json_decode((string) \file_get_contents(__DIR__ . '/../../../fixtures/otlp/single-log-record.json'), true, 512, \JSON_THROW_ON_ERROR);

        $this->assertSame($expected, $this->convert([self::record()]));
    }

    #[Test]
    public function theOfficialProtobufClassesReadTheFixtureRecordBack(): void
    {
        $request = new ExportLogsServiceRequest();
        $request->mergeFromJsonString((new LogsConverter())->toJson($this->convert([self::record()])));

        $scopeLogs = $request->getResourceLogs()[0]->getScopeLogs()[0];
        $record = $scopeLogs->getLogRecords()[0];
        $this->assertSame('1700000000100000000', (string) $record->getTimeUnixNano());
        $this->assertSame('1700000000100000000', (string) $record->getObservedTimeUnixNano());
        $this->assertSame(13, $record->getSeverityNumber());
        $this->assertSame('Warning', $record->getSeverityText());
        $this->assertSame('Warning: Undefined array key "x"', $record->getBody()?->getStringValue());
        $this->assertSame(1, $record->getFlags());
        // protobuf's JSON parser reads our hex ids as base64: the bytes it holds encode back to our hex.
        $this->assertSame('4bf92f3577b34da6a3ce929d0e0e4736', \base64_encode($record->getTraceId()));
        $this->assertSame('00f067aa0ba902b7', \base64_encode($record->getSpanId()));
        $this->assertSame('exception', $record->getEventName());
        $this->assertCount(6, $record->getAttributes());
        $this->assertSame('3', (string) $record->getAttributes()[5]->getValue()?->getIntValue());
        $this->assertSame('n5s/wp-observability', $scopeLogs->getScope()?->getName());
    }

    /** @return iterable<string, array{LogRecord}> */
    public static function records(): iterable
    {
        yield 'the fixture record' => [self::record()];
        yield 'a record the site logged, unsampled' => [new LogRecord(5, Severity::Info, 'info', 'Order paid', Attributes::create(['order' => 42]), TraceId::generate(), SpanId::generate())];
        yield 'a record without a trace context' => [new LogRecord(5, Severity::Error, 'error', 'x', Attributes::create())];
        yield 'an empty body' => [new LogRecord(5, Severity::Debug, 'debug', '', Attributes::create())];
        yield 'a captured error without frames' => [new LogRecord(5, Severity::Error, 'Error', 'x', Attributes::create(), eventName: 'exception', exception: new ExceptionData('RuntimeException'))];
        yield 'non-finite doubles and invalid UTF-8' => [new LogRecord(5, Severity::Info, 'info', "caf\xE9", Attributes::create(['nan' => \NAN, 'list' => [1.5, -\INF], "caf\xE9" => "/caf\xE9"]))];
    }

    /** Acceptance only, as SpanConverterTest's: the camelCase spelling is the fixture test's. */
    #[Test]
    #[DataProvider('records')]
    public function theOfficialProtobufClassesAcceptTheOutput(LogRecord $record): void
    {
        $request = new ExportLogsServiceRequest();

        $request->mergeFromJsonString((new LogsConverter())->toJson($this->convert([$record])));

        $this->assertCount(1, $request->getResourceLogs()[0]->getScopeLogs()[0]->getLogRecords());
    }

    #[Test]
    public function anUnsampledRecordHasFlagsZeroAndItsIds(): void
    {
        $traceId = TraceId::generate();
        $spanId = SpanId::generate();

        $encoded = $this->encoded(new LogRecord(5, Severity::Info, 'info', 'x', Attributes::create(), $traceId, $spanId));

        $this->assertSame([0, $traceId->toString(), $spanId->toString()], [$encoded['flags'], $encoded['traceId'], $encoded['spanId']]);
        $this->assertArrayNotHasKey('eventName', $encoded, 'a record the site logged is no event');
    }

    #[Test]
    public function aRecordWithoutATraceContextHasNoIds(): void
    {
        $encoded = $this->encoded(new LogRecord(5, Severity::Info, 'info', 'x', Attributes::create()));

        $this->assertArrayNotHasKey('traceId', $encoded);
        $this->assertArrayNotHasKey('spanId', $encoded);
        $this->assertSame(0, $encoded['flags']);
    }

    #[Test]
    public function aTraceIdWithoutASpanIdHasNoSpanId(): void
    {
        $encoded = $this->encoded(new LogRecord(5, Severity::Info, 'info', 'x', Attributes::create(), TraceId::fromString('4bf92f3577b34da6a3ce929d0e0e4736'), sampled: true));

        $this->assertSame(['4bf92f3577b34da6a3ce929d0e0e4736', 1], [$encoded['traceId'], $encoded['flags']]);
        $this->assertArrayNotHasKey('spanId', $encoded);
    }

    #[Test]
    public function anExceptionWithoutFramesHasNoStackTraceAndWithoutAMessageNoMessage(): void
    {
        $attributes = $this->attributes(new LogRecord(5, Severity::Error, 'Error', 'Uncaught RuntimeException', Attributes::create(), exception: new ExceptionData('RuntimeException')));

        $this->assertSame(['exception.type' => ['stringValue' => 'RuntimeException']], $attributes);
    }

    #[Test]
    public function anAttributeOfTheRecordWinsOverARenderedKey(): void
    {
        $record = new LogRecord(5, Severity::Error, 'Error', 'x', Attributes::create(['exception.message' => 'mine', 'exception.type' => 'Mine']), exception: new ExceptionData('RuntimeException', 'theirs', [new Frame(null, '/srv/a.php', 3)]));

        $attributes = $this->attributes($record);

        $this->assertSame(['stringValue' => 'Mine'], $attributes['exception.type']);
        $this->assertSame(['stringValue' => 'mine'], $attributes['exception.message']);
        $this->assertSame(['stringValue' => "RuntimeException: theirs in /srv/a.php:3\nStack trace:\n#0 {main}"], $attributes['exception.stacktrace'], 'the text is the data\'s');
    }

    #[Test]
    public function theSeverityNumberIsAnIntegerAndLogCountAnIntValue(): void
    {
        $encoded = $this->encoded(self::record());

        $this->assertSame(13, $encoded['severityNumber']);
        $this->assertSame(['intValue' => '3'], \array_column($encoded['attributes'], 'value', 'key')['log_count']);
    }

    #[Test]
    public function invalidUtf8InABodyAndInAMessageIsSubstituted(): void
    {
        $record = new LogRecord(5, Severity::Error, 'Error', "Uncaught caf\xE9", Attributes::create(), exception: new ExceptionData('RuntimeException', "caf\xE9", [new Frame(null, "/srv/caf\xE9.php", 3)]));

        $encoded = $this->encoded($record);
        $attributes = \array_column($encoded['attributes'], 'value', 'key');

        $this->assertSame("Uncaught caf\u{FFFD}", $encoded['body']['stringValue']);
        $this->assertSame("caf\u{FFFD}", $attributes['exception.message']['stringValue']);
        $this->assertStringContainsString("/srv/caf\u{FFFD}.php:3", (string) $attributes['exception.stacktrace']['stringValue']);
    }

    /** @return iterable<string, array{ResourceInfo, list<LogRecord>}> */
    public static function requests(): iterable
    {
        $resource = ResourceInfo::defaultResource('shop', '1.2.3');
        yield 'no record' => [$resource, []];
        yield 'one record' => [$resource, [self::record()]];
        yield 'several records' => [$resource, \array_column(\iterator_to_array(self::records()), 0)];
        yield 'invalid UTF-8 in the resource' => [ResourceInfo::defaultResource("caf\xE9/shop", '1.2.3'), [self::record()]];
    }

    /** @param list<LogRecord> $records */
    #[Test]
    #[DataProvider('requests')]
    public function serializeWritesTheBytesOfTheConvertedRequest(ResourceInfo $resource, array $records): void
    {
        $converter = new LogsConverter();
        $scope = new InstrumentationScope(ResourceInfo::PACKAGE, '1.2.3');

        $this->assertSame($converter->toJson($converter->convert($resource, $scope, $records)), $converter->serialize($resource, $scope, $records));
    }

    /** A record the site logged under $scopeName, its body naming it apart. */
    private static function named(string $body, ?string $scopeName): LogRecord
    {
        return new LogRecord(5, Severity::Info, 'INFO', $body, Attributes::create(), scopeName: $scopeName);
    }

    /**
     * @param list<LogRecord> $records
     * @return list<array{scope: array<string, mixed>, bodies: list<string>}> each scopeLogs entry of the request
     */
    private function scopes(array $records): array
    {
        $converter = new LogsConverter();
        $request = \json_decode($converter->toJson($this->convert($records)), true, 512, \JSON_THROW_ON_ERROR);

        return \array_map(
            static fn (array $scopeLogs): array => [
                'scope' => $scopeLogs['scope'],
                'bodies' => \array_column(\array_column($scopeLogs['logRecords'], 'body'), 'stringValue'),
            ],
            $request['resourceLogs'][0]['scopeLogs'],
        );
    }

    #[Test]
    public function recordsNamingNoScopeLeaveUnderTheExportersScopeAlone(): void
    {
        $this->assertSame(
            [['scope' => ['name' => 'n5s/wp-observability', 'version' => '1.2.3'], 'bodies' => ['a', 'b']]],
            $this->scopes([self::named('a', null), self::named('b', null)]),
        );
    }

    #[Test]
    public function theExportersScopeComesFirstThenEachNameInOrderOfFirstAppearance(): void
    {
        $records = [
            self::named('a', 'app'),
            self::named('b', null),
            self::named('c', 'security'),
            self::named('d', 'app'),
            self::named('e', null),
            self::named('f', 'security'),
        ];

        $this->assertSame([
            ['scope' => ['name' => 'n5s/wp-observability', 'version' => '1.2.3'], 'bodies' => ['b', 'e']],
            ['scope' => ['name' => 'app'], 'bodies' => ['a', 'd']],
            ['scope' => ['name' => 'security'], 'bodies' => ['c', 'f']],
        ], $this->scopes($records));
    }

    #[Test]
    public function theExportersScopeIsAbsentWhenEveryRecordNamesOne(): void
    {
        $this->assertSame([
            ['scope' => ['name' => 'security'], 'bodies' => ['a', 'c']],
            ['scope' => ['name' => 'app'], 'bodies' => ['b']],
        ], $this->scopes([self::named('a', 'security'), self::named('b', 'app'), self::named('c', 'security')]));
    }

    #[Test]
    public function aChannelNamedLikeThePackageIsAnEntryOfItsOwnWithoutAVersion(): void
    {
        $this->assertSame([
            ['scope' => ['name' => 'n5s/wp-observability', 'version' => '1.2.3'], 'bodies' => ['b']],
            ['scope' => ['name' => 'n5s/wp-observability'], 'bodies' => ['a']],
        ], $this->scopes([self::named('a', ResourceInfo::PACKAGE), self::named('b', null)]));
    }

    #[Test]
    public function namesThatDifferByCaseAreTwoScopes(): void
    {
        $this->assertSame([
            ['scope' => ['name' => 'App'], 'bodies' => ['a']],
            ['scope' => ['name' => 'app'], 'bodies' => ['b']],
        ], $this->scopes([self::named('a', 'App'), self::named('b', 'app')]));
    }

    /** The grouping keys an array by name: a name PHP reads as an integer key is written back as the string it was. */
    #[Test]
    public function aNameThatLooksLikeAnIntegerStaysAString(): void
    {
        $this->assertSame([
            ['scope' => ['name' => '0'], 'bodies' => ['a', 'c']],
            ['scope' => ['name' => '123'], 'bodies' => ['b']],
        ], $this->scopes([self::named('a', '0'), self::named('b', '123'), self::named('c', '0')]));
    }

    /**
     * Grouped by their bytes, written with U+FFFD: two names that differ only by an invalid byte are two entries of
     * the same written name. Nothing is lost, and a backend reading by name sees the records of both.
     */
    #[Test]
    public function namesThatDifferOnlyByInvalidUtf8AreTwoEntriesWrittenAlike(): void
    {
        $this->assertSame([
            ['scope' => ['name' => "caf\u{FFFD}"], 'bodies' => ['a']],
            ['scope' => ['name' => "caf\u{FFFD}"], 'bodies' => ['b']],
        ], $this->scopes([self::named('a', "caf\xE9"), self::named('b', "caf\xE8")]));
    }

    /** @return iterable<string, array{?string}> */
    public static function emptyVersions(): iterable
    {
        yield 'null' => [null];
        yield 'empty string' => [''];
    }

    /** The version key is written only for a non-empty version: null and '' are one scope, as for spans. */
    #[Test]
    #[DataProvider('emptyVersions')]
    public function anExportersScopeWithoutAVersionWritesNoVersionKey(?string $version): void
    {
        $converter = new LogsConverter();
        $resource = ResourceInfo::defaultResource('shop', '1.2.3');
        $scope = new InstrumentationScope(ResourceInfo::PACKAGE, $version);

        $request = $converter->convert($resource, $scope, [self::named('a', null)]);

        $this->assertSame(['name' => 'n5s/wp-observability'], $request['resourceLogs'][0]['scopeLogs'][0]['scope']);
        $this->assertSame($converter->toJson($request), $converter->serialize($resource, $scope, [self::named('a', null)]));
    }

    /** A version of '0' is a version, not an empty one. */
    #[Test]
    public function anExportersVersionOf0IsWritten(): void
    {
        $request = (new LogsConverter())->convert(ResourceInfo::defaultResource('shop', '1.2.3'), new InstrumentationScope(ResourceInfo::PACKAGE, '0'), [self::named('a', null)]);

        $this->assertSame(['name' => 'n5s/wp-observability', 'version' => '0'], $request['resourceLogs'][0]['scopeLogs'][0]['scope']);
    }

    #[Test]
    public function aRequestWithoutARecordHasNoScope(): void
    {
        $this->assertSame([], $this->scopes([]));
    }

    #[Test]
    public function itMatchesTheOtlpJsonFixtureWithTwoScopes(): void
    {
        $expected = \json_decode((string) \file_get_contents(__DIR__ . '/../../../fixtures/otlp/log-records-two-scopes.json'), true, 512, \JSON_THROW_ON_ERROR);

        $this->assertSame($expected, $this->convert(self::twoScopes()));
    }

    /** @return list<LogRecord> the records of the two-scope fixture: a Monolog record of "app", then the fixture's error */
    private static function twoScopes(): array
    {
        return [
            new LogRecord(
                1_700_000_000_050_000_000,
                Severity::Info,
                'INFO',
                'Order {id} paid',
                Attributes::create(['order.id' => 42]),
                TraceId::fromString('4bf92f3577b34da6a3ce929d0e0e4736'),
                SpanId::fromString('00f067aa0ba902b7'),
                true,
                scopeName: 'app',
            ),
            self::record(),
        ];
    }

    #[Test]
    public function theOfficialProtobufClassesReadThreeScopesBack(): void
    {
        $request = new ExportLogsServiceRequest();
        $request->mergeFromJsonString((new LogsConverter())->toJson($this->convert([
            self::named('a', 'app'),
            self::record(),
            self::named('c', 'security'),
            self::named('d', 'app'),
        ])));

        $scopes = [];
        foreach ($request->getResourceLogs()[0]->getScopeLogs() as $scopeLogs) {
            $bodies = [];
            foreach ($scopeLogs->getLogRecords() as $record) {
                $bodies[] = $record->getBody()?->getStringValue();
            }
            $scopes[] = [$scopeLogs->getScope()?->getName(), $scopeLogs->getScope()?->getVersion(), $bodies];
        }

        $this->assertSame([
            ['n5s/wp-observability', '1.2.3', ['Warning: Undefined array key "x"']],
            ['app', '', ['a', 'd']],
            ['security', '', ['c']],
        ], $scopes);
    }

    #[Test]
    public function theOfficialProtobufClassesAcceptARequestWithoutARecord(): void
    {
        $request = new ExportLogsServiceRequest();

        $request->mergeFromJsonString((new LogsConverter())->toJson($this->convert([])));

        $this->assertCount(0, $request->getResourceLogs()[0]->getScopeLogs());
    }

    /** @return iterable<string, array{list<LogRecord>}> */
    public static function scopedRequests(): iterable
    {
        yield 'only named scopes' => [[self::named('a', 'app'), self::named('b', 'security')]];
        yield 'interleaved scopes' => [[self::named('a', 'app'), self::record(), self::named('c', 'security'), self::named('d', 'app'), self::named('e', null)]];
        yield 'the two-scope fixture' => [self::twoScopes()];
        yield 'a channel named like the package' => [[self::named('a', ResourceInfo::PACKAGE), self::named('b', null)]];
        yield 'names that look like integers' => [[self::named('a', '0'), self::named('b', '123'), self::named('c', '0')]];
        yield 'invalid UTF-8 in names' => [[self::named('a', "caf\xE9"), self::named('b', "caf\xE8")]];
        yield 'names that differ by case' => [[self::named('a', 'App'), self::named('b', 'app')]];
        yield 'one name per record' => [\array_map(static fn (int $index): LogRecord => self::named((string) $index, 'channel-' . $index), \range(1, 300))];
    }

    /** @param list<LogRecord> $records */
    #[Test]
    #[DataProvider('scopedRequests')]
    public function serializeWritesTheBytesOfTheConvertedRequestWithScopes(array $records): void
    {
        $converter = new LogsConverter();
        $resource = ResourceInfo::defaultResource('shop', '1.2.3');
        $scope = new InstrumentationScope(ResourceInfo::PACKAGE, '1.2.3');

        $this->assertSame($converter->toJson($converter->convert($resource, $scope, $records)), $converter->serialize($resource, $scope, $records));
    }

    /**
     * serialize() holds one record as arrays at a time, the grouping by scope included: 400 records of 50 attributes
     * in 101 scopes cost a converted request about nine times its JSON; serialize() about twice, the string it
     * writes and the copy its last growth makes (measured with and without scopes on PHP 8.4).
     */
    #[Test]
    public function serializeHoldsOneRecordAsArraysAtATimeAcrossScopes(): void
    {
        $converter = new LogsConverter();
        $resource = ResourceInfo::defaultResource('shop', '1.2.3');
        $scope = new InstrumentationScope(ResourceInfo::PACKAGE, '1.2.3');
        $attributes = Attributes::create(\array_combine(
            \array_map(static fn (int $index): string => 'key.' . $index, \range(1, 50)),
            \array_map(static fn (int $index): string => \str_repeat('v', 40) . $index, \range(1, 50)),
        ));
        $records = \array_map(
            static fn (int $index): LogRecord => new LogRecord(5, Severity::Info, 'INFO', 'x', $attributes, scopeName: $index % 4 === 0 ? null : 'channel-' . ($index % 100)),
            \range(1, 400),
        );

        // The cycles earlier tests left are collected first: a collection run while one measure allocates would free
        // them inside it and lower its peak, which the order of the suite decides (seed 1794952152).
        \gc_collect_cycles();
        \memory_reset_peak_usage();
        $before = \memory_get_usage();
        $json = $converter->serialize($resource, $scope, $records);
        $serialized = \memory_get_peak_usage() - $before;
        unset($json);

        \gc_collect_cycles();
        \memory_reset_peak_usage();
        $before = \memory_get_usage();
        $converted = $converter->convert($resource, $scope, $records);
        $held = \memory_get_peak_usage() - $before;
        $json = $converter->toJson($converted);
        unset($converted);

        $this->assertGreaterThan(6 * \strlen($json), $held, 'the converted request holds every record as arrays');
        $this->assertLessThan(3 * \strlen($json), $serialized, 'serialize() holds its output, its growth and one record');
    }

    #[Test]
    public function toJsonIsCompactAndKeepsSlashes(): void
    {
        $json = (new LogsConverter())->toJson($this->convert([self::record()]));

        $this->assertStringContainsString('"name":"n5s/wp-observability"', $json);
        $this->assertStringNotContainsString("\n", $json);
        $this->assertSame('application/json', LogsConverter::CONTENT_TYPE);
    }
}
