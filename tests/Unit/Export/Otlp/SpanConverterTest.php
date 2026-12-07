<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Export\Otlp;

use n5s\WpObservability\Component\Frame;
use n5s\WpObservability\Export\Otlp\SpanConverter;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\ExceptionData;
use n5s\WpObservability\Trace\InstrumentationScope;
use n5s\WpObservability\Trace\ResourceInfo;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanEvent;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\StatusData;
use n5s\WpObservability\Trace\TraceId;
use Opentelemetry\Proto\Collector\Trace\V1\ExportTraceServiceRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SpanConverterTest extends TestCase
{
    private static function span(): SpanData
    {
        return new SpanData(
            TraceId::fromString('4bf92f3577b34da6a3ce929d0e0e4736'),
            SpanId::fromString('00f067aa0ba902b7'),
            SpanId::fromString('0102030405060708'),
            'GET single.post',
            SpanKind::Server,
            1_700_000_000_000_000_000,
            1_700_000_000_250_000_000,
            Attributes::create([
                'http.request.method' => 'GET',
                'http.response.status_code' => 200,
                'ratio' => 0.5,
                'cached' => true,
                'tags' => ['a', 'b'],
            ]),
            [new SpanEvent('cache.miss', 1_700_000_000_100_000_000, Attributes::create(['key' => 'k']))],
            StatusData::error('boom'),
        );
    }

    /** @return array<string, mixed> */
    private function convert(): array
    {
        return (new SpanConverter())->convert(ResourceInfo::defaultResource('shop', '1.2.3'), new InstrumentationScope(ResourceInfo::PACKAGE, '1.2.3'), [self::span()]);
    }

    #[Test]
    public function itMatchesTheOtlpJsonFixture(): void
    {
        $expected = \json_decode((string) \file_get_contents(__DIR__ . '/../../../fixtures/otlp/single-span.json'), true, 512, \JSON_THROW_ON_ERROR);

        $this->assertSame($expected, $this->convert());
    }

    #[Test]
    public function itOmitsParentAndStatusMessageWhenAbsent(): void
    {
        $span = SpanData::fromTimestamps(TraceId::generate(), SpanId::generate(), null, 'x', SpanKind::Internal, 1, 2, Attributes::create());

        $json = (new SpanConverter())->convert(ResourceInfo::defaultResource('s', '1'), new InstrumentationScope(ResourceInfo::PACKAGE, '1'), [$span]);
        $encoded = $json['resourceSpans'][0]['scopeSpans'][0]['spans'][0];

        $this->assertArrayNotHasKey('parentSpanId', $encoded);
        $this->assertSame(['code' => 0], $encoded['status']);
        $this->assertSame([], $encoded['events']);
    }

    #[Test]
    public function anErrorWithoutADescriptionHasNoStatusMessage(): void
    {
        $span = SpanData::fromTimestamps(TraceId::generate(), SpanId::generate(), null, 'x', SpanKind::Internal, 1, 2, Attributes::create(), StatusData::error());

        $json = (new SpanConverter())->convert(ResourceInfo::defaultResource('s', '1'), new InstrumentationScope(ResourceInfo::PACKAGE, '1'), [$span]);

        $this->assertSame(['code' => 2], $json['resourceSpans'][0]['scopeSpans'][0]['spans'][0]['status']);
    }

    #[Test]
    public function toJsonIsCompactAndKeepsSlashes(): void
    {
        $json = (new SpanConverter())->toJson($this->convert());

        $this->assertStringContainsString('"name":"n5s/wp-observability"', $json);
        $this->assertStringNotContainsString("\n", $json);
    }

    #[Test]
    public function nonFiniteDoublesBecomeProto3JsonStrings(): void
    {
        $span = SpanData::fromTimestamps(TraceId::generate(), SpanId::generate(), null, 'x', SpanKind::Internal, 1, 2, Attributes::create([
            'nan' => \NAN,
            'inf' => \INF,
            'neg' => -\INF,
            'list' => [1.5, \INF],
        ]));

        $attributes = (new SpanConverter())->convert(ResourceInfo::defaultResource('s', '1'), new InstrumentationScope(ResourceInfo::PACKAGE, '1'), [$span])['resourceSpans'][0]['scopeSpans'][0]['spans'][0]['attributes'];

        $this->assertSame(['doubleValue' => 'NaN'], $attributes[0]['value']);
        $this->assertSame(['doubleValue' => 'Infinity'], $attributes[1]['value']);
        $this->assertSame(['doubleValue' => '-Infinity'], $attributes[2]['value']);
        $this->assertSame(['doubleValue' => 'Infinity'], $attributes[3]['value']['arrayValue']['values'][1]);
    }

    #[Test]
    public function invalidUtf8IsSubstitutedInsteadOfFailingTheExport(): void
    {
        $span = SpanData::fromTimestamps(TraceId::generate(), SpanId::generate(), null, "caf\xE9", SpanKind::Internal, 1, 2, Attributes::create(['url.path' => "/caf\xE9"]));
        $converter = new SpanConverter();

        $json = $converter->toJson($converter->convert(ResourceInfo::defaultResource('s', '1'), new InstrumentationScope(ResourceInfo::PACKAGE, '1'), [$span]));

        // json_encode() escapes the substitute as \ufffd (no JSON_UNESCAPED_UNICODE): compare decoded values.
        $encoded = \json_decode($json, true, 512, \JSON_THROW_ON_ERROR)['resourceSpans'][0]['scopeSpans'][0]['spans'][0];
        $this->assertSame("caf\u{FFFD}", $encoded['name']);
        $this->assertSame(['stringValue' => "/caf\u{FFFD}"], $encoded['attributes'][0]['value']);
    }

    /** @return iterable<string, array{ResourceInfo, list<SpanData>}> */
    public static function traces(): iterable
    {
        $resource = ResourceInfo::defaultResource('shop', '1.2.3');
        $span = static fn (?SpanId $parent, Attributes $attributes, ?StatusData $status = null): SpanData => SpanData::fromTimestamps(TraceId::generate(), SpanId::generate(), $parent, "caf\xE9/x", SpanKind::Internal, 1, 2, $attributes, $status);

        yield 'no span' => [$resource, []];
        yield 'the fixture span' => [$resource, [self::span()]];
        yield 'several spans' => [
            $resource,
            [
                self::span(),
                $span(null, Attributes::create()),
                $span(SpanId::generate(), Attributes::create(['list' => [], 'max' => \PHP_INT_MAX, 'min' => \PHP_INT_MIN]), StatusData::error()),
                $span(SpanId::generate(), Attributes::create(['nan' => \NAN, 'inf' => \INF, 'list' => [1.5, -\INF], "caf\xE9" => "/caf\xE9"])),
            ],
        ];
        yield 'invalid UTF-8 in the resource' => [ResourceInfo::defaultResource("caf\xE9/shop", '1.2.3'), [self::span()]];
    }

    /** @param list<SpanData> $spans */
    #[Test]
    #[DataProvider('traces')]
    public function serializeWritesTheBytesOfTheConvertedRequest(ResourceInfo $resource, array $spans): void
    {
        $converter = new SpanConverter();
        $scope = new InstrumentationScope(ResourceInfo::PACKAGE, '1.2.3');

        $this->assertSame($converter->toJson($converter->convert($resource, $scope, $spans)), $converter->serialize($resource, $scope, $spans));
    }

    /** @return iterable<string, array{SpanData}> */
    public static function spans(): iterable
    {
        $span = static fn (Attributes $attributes): SpanData => SpanData::fromTimestamps(TraceId::generate(), SpanId::generate(), null, 'x', SpanKind::Internal, 1, 2, $attributes);

        yield 'the fixture span' => [self::span()];
        yield 'no attributes' => [$span(Attributes::create())];
        yield 'an empty list value' => [$span(Attributes::create(['list' => []]))];
        yield 'integer extremes' => [$span(Attributes::create(['max' => \PHP_INT_MAX, 'min' => \PHP_INT_MIN]))];
        yield 'non-finite doubles, also in a list' => [$span(Attributes::create(['nan' => \NAN, 'inf' => \INF, 'neg' => -\INF, 'list' => [1.5, \NAN, -\INF]]))];
        yield 'invalid UTF-8 in a key and a value' => [$span(Attributes::create(["caf\xE9" => "/caf\xE9"]))];
    }

    /**
     * Acceptance only: protobuf's JSON parser reads our hex ids as base64, so they cannot be checked here, and it
     * also accepts snake_case keys, so the camelCase spelling is guarded by the fixture test, not by this one.
     */
    #[Test]
    #[DataProvider('spans')]
    public function theOfficialProtobufClassesAcceptTheOutput(SpanData $span): void
    {
        $converter = new SpanConverter();
        $request = new ExportTraceServiceRequest();

        $request->mergeFromJsonString($converter->toJson($converter->convert(ResourceInfo::defaultResource('s', '1'), new InstrumentationScope(ResourceInfo::PACKAGE, '1'), [$span])));

        $this->assertCount(1, $request->getResourceSpans());
        $this->assertCount(1, $request->getResourceSpans()[0]->getScopeSpans()[0]->getSpans());
    }

    /** @return array<string, array<string, mixed>> the attributes of the span's events, by event name */
    private function events(SpanData $span, bool $exceptionEvents = true): array
    {
        $encoded = (new SpanConverter($exceptionEvents))->convert(ResourceInfo::defaultResource('s', '1'), new InstrumentationScope(ResourceInfo::PACKAGE, '1'), [$span])['resourceSpans'][0]['scopeSpans'][0]['spans'][0];
        $events = [];
        foreach ($encoded['events'] as $event) {
            $events[$event['name']] = \array_column($event['attributes'], 'value', 'key');
        }

        return $events;
    }

    /** @param list<SpanEvent> $events */
    private function spanWith(array $events, ?StatusData $status = null): SpanData
    {
        return SpanData::fromTimestamps(TraceId::generate(), SpanId::generate(), null, 'x', SpanKind::Server, 1, 9, Attributes::create(['error.type' => 'RuntimeException']), $status, $events);
    }

    #[Test]
    public function anExceptionEventWithFramesRendersItsTypeItsMessageAndItsStackTrace(): void
    {
        $data = new ExceptionData('RuntimeException', 'Payment refused', [new Frame('pay', '/srv/shop.php', 12), new Frame(null, '/srv/index.php', 3)]);

        $events = $this->events($this->spanWith([new SpanEvent('exception', 5, Attributes::create(['order' => 42]), $data)]));

        $this->assertSame([
            'exception.type' => ['stringValue' => 'RuntimeException'],
            'exception.message' => ['stringValue' => 'Payment refused'],
            'exception.stacktrace' => ['stringValue' => "RuntimeException: Payment refused in /srv/shop.php:12\nStack trace:\n#0 /srv/index.php(3): pay()\n#1 {main}"],
            'order' => ['intValue' => '42'],
        ], $events['exception']);
    }

    #[Test]
    public function anExceptionEventWithoutFramesHasNoStackTrace(): void
    {
        $events = $this->events($this->spanWith([new SpanEvent('exception', 5, Attributes::create(), new ExceptionData('E_WARNING', 'Undefined variable $x'))]));

        $this->assertSame(['exception.type' => ['stringValue' => 'E_WARNING'], 'exception.message' => ['stringValue' => 'Undefined variable $x']], $events['exception']);
    }

    #[Test]
    public function aCallersExceptionMessageWinsOverTheRenderedOne(): void
    {
        $events = $this->events($this->spanWith([new SpanEvent('exception', 5, Attributes::create(['exception.message' => 'Card declined']), new ExceptionData('RuntimeException', 'Payment refused'))]));

        $this->assertSame(['exception.type' => ['stringValue' => 'RuntimeException'], 'exception.message' => ['stringValue' => 'Card declined']], $events['exception']);
    }

    #[Test]
    public function anOrdinaryEventIsKeptWithOrWithoutTheExceptionEvents(): void
    {
        $span = $this->spanWith([new SpanEvent('cache.miss', 5, Attributes::create(['key' => 'k']))]);

        foreach ([true, false] as $exceptionEvents) {
            $this->assertSame(['cache.miss' => ['key' => ['stringValue' => 'k']]], $this->events($span, $exceptionEvents));
        }
    }

    #[Test]
    public function withoutTheExceptionEventsTheRestOfTheSpanStays(): void
    {
        $span = $this->spanWith([
            new SpanEvent('cache.miss', 4, Attributes::create()),
            new SpanEvent('exception', 5, Attributes::create(), new ExceptionData('RuntimeException', 'x')),
            new SpanEvent('exception', 6, Attributes::create(['exception.type' => 'Mine'])),
            new SpanEvent('retry', 7, Attributes::create()),
        ], StatusData::error('x'));

        $encoded = (new SpanConverter(false))->convert(ResourceInfo::defaultResource('s', '1'), new InstrumentationScope(ResourceInfo::PACKAGE, '1'), [$span])['resourceSpans'][0]['scopeSpans'][0]['spans'][0];

        // An exception event the caller wrote by hand carries no data: it is not the package's, and stays.
        $this->assertSame(['cache.miss', 'exception', 'retry'], \array_column($encoded['events'], 'name'));
        $this->assertSame(['6', [['key' => 'exception.type', 'value' => ['stringValue' => 'Mine']]]], [$encoded['events'][1]['timeUnixNano'], $encoded['events'][1]['attributes']]);
        $this->assertSame(['code' => 2, 'message' => 'x'], $encoded['status']);
        $this->assertSame([['key' => 'error.type', 'value' => ['stringValue' => 'RuntimeException']]], $encoded['attributes']);
    }

    #[Test]
    public function theExceptionEventsAreKeptByDefault(): void
    {
        $span = $this->spanWith([new SpanEvent('exception', 5, Attributes::create(), new ExceptionData('RuntimeException', 'x', [new Frame(null, '/srv/a.php', 1)]))]);
        $resource = ResourceInfo::defaultResource('s', '1');
        $scope = new InstrumentationScope(ResourceInfo::PACKAGE, '1');

        $this->assertSame((new SpanConverter())->convert($resource, $scope, [$span]), (new SpanConverter(true))->convert($resource, $scope, [$span]));
        $this->assertCount(1, (new SpanConverter())->convert($resource, $scope, [$span])['resourceSpans'][0]['scopeSpans'][0]['spans'][0]['events']);
    }

    #[Test]
    public function theOfficialProtobufClassesReadTheFixtureSpanBack(): void
    {
        $request = new ExportTraceServiceRequest();
        $request->mergeFromJsonString((new SpanConverter())->toJson($this->convert()));

        $resourceSpans = $request->getResourceSpans();
        $this->assertCount(1, $resourceSpans);
        $scopeSpans = $resourceSpans[0]->getScopeSpans();
        $span = $scopeSpans[0]->getSpans()[0];

        // protobuf's JSON parser reads our hex ids as base64: the bytes it holds encode back to our hex.
        $this->assertSame('4bf92f3577b34da6a3ce929d0e0e4736', \base64_encode($span->getTraceId()));
        $this->assertSame('00f067aa0ba902b7', \base64_encode($span->getSpanId()));
        $this->assertSame(2, $span->getKind());
        $this->assertSame('1700000000000000000', (string) $span->getStartTimeUnixNano());
        $this->assertSame(2, $span->getStatus()->getCode());
        $this->assertSame('boom', $span->getStatus()->getMessage());
        $this->assertCount(5, $span->getAttributes());
        $this->assertSame('200', (string) $span->getAttributes()[1]->getValue()->getIntValue());
        $this->assertSame('n5s/wp-observability', $scopeSpans[0]->getScope()->getName());
    }

    /** A span of the trace, named apart, made by $scope: null for the package's own. */
    private static function scoped(string $name, ?InstrumentationScope $scope): SpanData
    {
        return SpanData::fromTimestamps(TraceId::generate(), SpanId::generate(), null, $name, SpanKind::Internal, 1, 2, Attributes::create(), instrumentationScope: $scope);
    }

    /**
     * @param list<SpanData> $spans
     * @return list<array{scope: array<string, mixed>, names: list<string>}> each scopeSpans entry of the request
     */
    private function scopes(array $spans): array
    {
        $converter = new SpanConverter();
        $request = \json_decode($converter->toJson($converter->convert(ResourceInfo::defaultResource('shop', '1.2.3'), new InstrumentationScope(ResourceInfo::PACKAGE, '1.2.3'), $spans)), true, 512, \JSON_THROW_ON_ERROR);

        return \array_map(
            static fn (array $scopeSpans): array => ['scope' => $scopeSpans['scope'], 'names' => \array_column($scopeSpans['spans'], 'name')],
            $request['resourceSpans'][0]['scopeSpans'],
        );
    }

    #[Test]
    public function spansWithoutAScopeLeaveUnderTheExportersScopeAlone(): void
    {
        $this->assertSame(
            [['scope' => ['name' => 'n5s/wp-observability', 'version' => '1.2.3'], 'names' => ['a', 'b']]],
            $this->scopes([self::scoped('a', null), self::scoped('b', null)]),
        );
    }

    #[Test]
    public function theExportersScopeComesFirstThenEachScopeInOrderOfFirstAppearance(): void
    {
        $redis = new InstrumentationScope('Redis', '6.3.0');
        $shop = new InstrumentationScope('acme/shop');

        $this->assertSame([
            ['scope' => ['name' => 'n5s/wp-observability', 'version' => '1.2.3'], 'names' => ['b', 'e']],
            ['scope' => ['name' => 'Redis', 'version' => '6.3.0'], 'names' => ['a', 'd']],
            ['scope' => ['name' => 'acme/shop'], 'names' => ['c', 'f']],
        ], $this->scopes([
            self::scoped('a', $redis),
            self::scoped('b', null),
            self::scoped('c', $shop),
            self::scoped('d', $redis),
            self::scoped('e', null),
            self::scoped('f', $shop),
        ]));
    }

    #[Test]
    public function theExportersScopeIsAbsentWhenEverySpanCarriesOne(): void
    {
        $this->assertSame([
            ['scope' => ['name' => 'Redis', 'version' => '6.3.0'], 'names' => ['a']],
        ], $this->scopes([self::scoped('a', new InstrumentationScope('Redis', '6.3.0'))]));
    }

    #[Test]
    public function oneNameWithTwoVersionsIsTwoEntries(): void
    {
        $this->assertSame([
            ['scope' => ['name' => 'Redis', 'version' => '6.3.0'], 'names' => ['a', 'c']],
            ['scope' => ['name' => 'Redis', 'version' => '6.4.0'], 'names' => ['b']],
        ], $this->scopes([
            self::scoped('a', new InstrumentationScope('Redis', '6.3.0')),
            self::scoped('b', new InstrumentationScope('Redis', '6.4.0')),
            self::scoped('c', new InstrumentationScope('Redis', '6.3.0')),
        ]));
    }

    #[Test]
    public function twoVersionsAreComparedByTheirBytes(): void
    {
        $this->assertSame([
            ['scope' => ['name' => 'Redis', 'version' => '6.3.0'], 'names' => ['a']],
            ['scope' => ['name' => 'Redis', 'version' => '6.3.00'], 'names' => ['b']],
            ['scope' => ['name' => 'Redis', 'version' => '6.3'], 'names' => ['c']],
        ], $this->scopes([
            self::scoped('a', new InstrumentationScope('Redis', '6.3.0')),
            self::scoped('b', new InstrumentationScope('Redis', '6.3.00')),
            self::scoped('c', new InstrumentationScope('Redis', '6.3')),
        ]));
    }

    #[Test]
    public function namesThatDifferByCaseAreTwoEntries(): void
    {
        $this->assertSame([
            ['scope' => ['name' => 'Redis'], 'names' => ['a']],
            ['scope' => ['name' => 'redis'], 'names' => ['b']],
        ], $this->scopes([self::scoped('a', new InstrumentationScope('Redis')), self::scoped('b', new InstrumentationScope('redis'))]));
    }

    /** @return iterable<string, array{?string}> */
    public static function emptyVersions(): iterable
    {
        yield 'null' => [null];
        yield 'empty string' => [''];
    }

    #[Test]
    #[DataProvider('emptyVersions')]
    public function anExportersScopeWithoutAVersionWritesNoVersionKey(?string $version): void
    {
        $converter = new SpanConverter();
        $resource = ResourceInfo::defaultResource('shop', '1.2.3');
        $scope = new InstrumentationScope(ResourceInfo::PACKAGE, $version);

        $spans = [self::scoped('a', null)];

        $request = $converter->convert($resource, $scope, $spans);

        $this->assertSame(['name' => 'n5s/wp-observability'], $request['resourceSpans'][0]['scopeSpans'][0]['scope']);
        $this->assertSame($converter->toJson($request), $converter->serialize($resource, $scope, $spans));
    }

    /** A version of '0' is a version, and a name of '0' a name: neither is taken for an empty one. */
    #[Test]
    public function aVersionOrANameOf0IsWritten(): void
    {
        $converter = new SpanConverter();
        $resource = ResourceInfo::defaultResource('shop', '1.2.3');
        $spans = [$this->scoped('a', new InstrumentationScope('x', '0')), $this->scoped('b', new InstrumentationScope('x')), $this->scoped('c', new InstrumentationScope('0', '0'))];

        $this->assertSame([
            ['scope' => ['name' => 'x', 'version' => '0'], 'names' => ['a']],
            ['scope' => ['name' => 'x'], 'names' => ['b']],
            ['scope' => ['name' => '0', 'version' => '0'], 'names' => ['c']],
        ], $this->scopes($spans));
        $this->assertSame(['name' => ResourceInfo::PACKAGE, 'version' => '0'], $converter->convert($resource, new InstrumentationScope(ResourceInfo::PACKAGE, '0'), [$this->scoped('d', null)])['resourceSpans'][0]['scopeSpans'][0]['scope']);
    }

    #[Test]
    public function equalScopesFromTwoObjectsAreOneEntry(): void
    {
        $this->assertSame([
            ['scope' => ['name' => 'Redis', 'version' => '6.3.0'], 'names' => ['a', 'b']],
        ], $this->scopes([self::scoped('a', new InstrumentationScope('Redis', '6.3.0')), self::scoped('b', new InstrumentationScope('Redis', '6.3.0'))]));
    }

    #[Test]
    public function aNullAndAnEmptyVersionAreOneEntryWithoutAVersionKey(): void
    {
        $this->assertSame([
            ['scope' => ['name' => 'acme'], 'names' => ['a', 'b', 'c']],
        ], $this->scopes([
            self::scoped('a', new InstrumentationScope('acme')),
            self::scoped('b', new InstrumentationScope('acme', '')),
            self::scoped('c', new InstrumentationScope('acme')),
        ]));
    }

    #[Test]
    public function aScopeNamedLikeThePackageIsAnEntryOfItsOwn(): void
    {
        $this->assertSame([
            ['scope' => ['name' => 'n5s/wp-observability', 'version' => '1.2.3'], 'names' => ['b']],
            ['scope' => ['name' => 'n5s/wp-observability', 'version' => '1.2.3'], 'names' => ['a']],
        ], $this->scopes([self::scoped('a', new InstrumentationScope(ResourceInfo::PACKAGE, '1.2.3')), self::scoped('b', null)]));
    }

    /** The key is never read back: a name PHP would read as an integer is written as the string it was. */
    #[Test]
    public function aNameThatLooksLikeAnIntegerStaysAString(): void
    {
        $this->assertSame([
            ['scope' => ['name' => '0'], 'names' => ['a', 'c']],
            ['scope' => ['name' => '123', 'version' => '1'], 'names' => ['b']],
        ], $this->scopes([
            self::scoped('a', new InstrumentationScope('0')),
            self::scoped('b', new InstrumentationScope('123', '1')),
            self::scoped('c', new InstrumentationScope('0')),
        ]));
    }

    /** A separator a key built by concatenation would use cannot make two pairs one. */
    #[Test]
    public function aNameHoldingASeparatorDoesNotMergeTwoScopes(): void
    {
        $this->assertSame([
            ['scope' => ['name' => 'a', 'version' => "b\0c"], 'names' => ['x']],
            ['scope' => ['name' => "a\0b", 'version' => 'c'], 'names' => ['y']],
            ['scope' => ['name' => 'a@b', 'version' => 'c'], 'names' => ['z']],
            ['scope' => ['name' => 'a', 'version' => 'b@c'], 'names' => ['w']],
        ], $this->scopes([
            self::scoped('x', new InstrumentationScope('a', "b\0c")),
            self::scoped('y', new InstrumentationScope("a\0b", 'c')),
            self::scoped('z', new InstrumentationScope('a@b', 'c')),
            self::scoped('w', new InstrumentationScope('a', 'b@c')),
        ]));
    }

    /** A tracer asked without a name: its scope is an entry of its own, with an empty name. */
    #[Test]
    public function anEmptyNameIsAnEntryOfItsOwn(): void
    {
        $this->assertSame([
            ['scope' => ['name' => 'n5s/wp-observability', 'version' => '1.2.3'], 'names' => ['b']],
            ['scope' => ['name' => ''], 'names' => ['a']],
        ], $this->scopes([self::scoped('a', new InstrumentationScope('')), self::scoped('b', null)]));
    }

    #[Test]
    public function aRequestWithoutASpanHasNoScope(): void
    {
        $this->assertSame([], $this->scopes([]));
    }

    /** @return list<SpanData> the spans of the scoped fixture: a Redis span, the fixture span, a span of a scope without a version */
    private static function threeScopes(): array
    {
        $traceId = TraceId::fromString('4bf92f3577b34da6a3ce929d0e0e4736');
        $root = SpanId::fromString('00f067aa0ba902b7');

        return [
            SpanData::fromTimestamps($traceId, SpanId::fromString('1112131415161718'), $root, 'HGET', SpanKind::Client, 1_700_000_000_010_000_000, 1_700_000_000_011_000_000, Attributes::create(['db.system.name' => 'redis']), instrumentationScope: new InstrumentationScope('Redis', '6.3.0')),
            self::span(),
            SpanData::fromTimestamps($traceId, SpanId::fromString('2122232425262728'), $root, 'checkout', SpanKind::Internal, 1_700_000_000_020_000_000, 1_700_000_000_030_000_000, Attributes::create(), instrumentationScope: new InstrumentationScope('acme/shop')),
        ];
    }

    #[Test]
    public function itMatchesTheOtlpJsonFixtureWithScopes(): void
    {
        $expected = \json_decode((string) \file_get_contents(__DIR__ . '/../../../fixtures/otlp/spans-three-scopes.json'), true, 512, \JSON_THROW_ON_ERROR);

        $this->assertSame($expected, (new SpanConverter())->convert(ResourceInfo::defaultResource('shop', '1.2.3'), new InstrumentationScope(ResourceInfo::PACKAGE, '1.2.3'), self::threeScopes()));
    }

    #[Test]
    public function theOfficialProtobufClassesReadTheScopesBack(): void
    {
        $converter = new SpanConverter();
        $request = new ExportTraceServiceRequest();
        $request->mergeFromJsonString($converter->serialize(ResourceInfo::defaultResource('shop', '1.2.3'), new InstrumentationScope(ResourceInfo::PACKAGE, '1.2.3'), [
            ...self::threeScopes(),
            self::scoped('nameless', new InstrumentationScope('')),
            self::scoped('again', new InstrumentationScope('Redis', '6.3.0')),
        ]));

        $scopes = [];
        foreach ($request->getResourceSpans()[0]->getScopeSpans() as $scopeSpans) {
            $names = [];
            foreach ($scopeSpans->getSpans() as $span) {
                $names[] = $span->getName();
            }
            $scopes[] = [$scopeSpans->getScope()?->getName(), $scopeSpans->getScope()?->getVersion(), $names];
        }

        $this->assertSame([
            ['n5s/wp-observability', '1.2.3', ['GET single.post']],
            ['Redis', '6.3.0', ['HGET', 'again']],
            ['acme/shop', '', ['checkout']],
            ['', '', ['nameless']],
        ], $scopes);
    }

    /** @return iterable<string, array{list<SpanData>}> */
    public static function scopedTraces(): iterable
    {
        $redis = new InstrumentationScope('Redis', '6.3.0');

        yield 'the scoped fixture' => [self::threeScopes()];
        yield 'interleaved scopes' => [[self::scoped('a', $redis), self::span(), self::scoped('c', new InstrumentationScope('acme')), self::scoped('d', $redis), self::scoped('e', null), self::scoped('f', new InstrumentationScope('acme', ''))]];
        yield 'only scoped spans' => [[self::scoped('a', $redis), self::scoped('b', new InstrumentationScope('acme'))]];
        yield 'a scope named like the package' => [[self::scoped('a', new InstrumentationScope(ResourceInfo::PACKAGE, '1.2.3')), self::scoped('b', null)]];
        yield 'invalid UTF-8 in names' => [[self::scoped('a', new InstrumentationScope("caf\xE9", "1\xE9")), self::scoped('b', new InstrumentationScope("caf\xE8"))]];
        yield 'one scope per span' => [\array_map(static fn (int $index): SpanData => self::scoped((string) $index, new InstrumentationScope('lib-' . $index, (string) $index)), \range(1, 300))];
    }

    /** @param list<SpanData> $spans */
    #[Test]
    #[DataProvider('scopedTraces')]
    public function serializeWritesTheBytesOfTheConvertedRequestWithScopes(array $spans): void
    {
        $converter = new SpanConverter();
        $resource = ResourceInfo::defaultResource('shop', '1.2.3');
        $scope = new InstrumentationScope(ResourceInfo::PACKAGE, '1.2.3');

        $this->assertSame($converter->toJson($converter->convert($resource, $scope, $spans)), $converter->serialize($resource, $scope, $spans));
    }

    /**
     * serialize() holds one span as arrays at a time, the grouping by scope included, as LogsConverter's measure shows
     * for records: 400 spans of 50 attributes in 101 scopes.
     */
    #[Test]
    public function serializeHoldsOneSpanAsArraysAtATimeAcrossScopes(): void
    {
        $converter = new SpanConverter();
        $resource = ResourceInfo::defaultResource('shop', '1.2.3');
        $scope = new InstrumentationScope(ResourceInfo::PACKAGE, '1.2.3');
        $attributes = Attributes::create(\array_combine(
            \array_map(static fn (int $index): string => 'key.' . $index, \range(1, 50)),
            \array_map(static fn (int $index): string => \str_repeat('v', 40) . $index, \range(1, 50)),
        ));
        $spans = \array_map(
            static fn (int $index): SpanData => SpanData::fromTimestamps(TraceId::generate(), SpanId::generate(), null, 'x', SpanKind::Internal, 1, 2, $attributes, instrumentationScope: $index % 4 === 0 ? null : new InstrumentationScope('lib-' . ($index % 100), '1')),
            \range(1, 400),
        );

        // The cycles earlier tests left are collected first, as in LogsConverterTest.
        \gc_collect_cycles();
        \memory_reset_peak_usage();
        $before = \memory_get_usage();
        $json = $converter->serialize($resource, $scope, $spans);
        $serialized = \memory_get_peak_usage() - $before;
        unset($json);

        \gc_collect_cycles();
        \memory_reset_peak_usage();
        $before = \memory_get_usage();
        $converted = $converter->convert($resource, $scope, $spans);
        $held = \memory_get_peak_usage() - $before;
        $json = $converter->toJson($converted);
        unset($converted);

        $this->assertGreaterThan(6 * \strlen($json), $held, 'the converted request holds every span as arrays');
        $this->assertLessThan(3 * \strlen($json), $serialized, 'serialize() holds its output, its growth and one span');
    }
}
