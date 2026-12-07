<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Configuration;

use n5s\WpObservability\Configuration\Compression;
use n5s\WpObservability\Configuration\Configuration;
use n5s\WpObservability\Configuration\ExceptionSignal;
use n5s\WpObservability\Configuration\LogsExporter;
use n5s\WpObservability\Configuration\MetricsExporter;
use n5s\WpObservability\Configuration\Propagator;
use n5s\WpObservability\Configuration\ResponsePropagator;
use n5s\WpObservability\Configuration\Sampler;
use n5s\WpObservability\Configuration\TracesExporter;
use n5s\WpObservability\Logs\LogRecordLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ConfigurationTest extends TestCase
{
    /** @param array<string, string> $env */
    private function configuration(array $env): Configuration
    {
        return Configuration::fromEnvironment(static fn (string $name): ?string => $env[$name] ?? null);
    }

    /**
     * No warning when $variable is null; otherwise at least one, naming $variable, containing every
     * $expected fragment and none of the $secrets.
     *
     * @param list<string> $expected
     * @param list<string> $secrets
     */
    private function assertWarnings(Configuration $configuration, ?string $variable, array $expected = [], array $secrets = []): void
    {
        if ($variable === null) {
            $this->assertSame([], $configuration->warnings);

            return;
        }
        $this->assertNotSame([], $configuration->warnings);
        $warnings = \implode("\n", $configuration->warnings);
        $this->assertStringContainsString($variable, $warnings);
        foreach ($expected as $fragment) {
            $this->assertStringContainsString($fragment, $warnings);
        }
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $warnings);
        }
    }

    #[Test]
    public function defaultsWhenNothingIsSet(): void
    {
        $configuration = $this->configuration([]);

        $this->assertFalse($configuration->disabled);
        $this->assertSame('unknown_service:php', $configuration->serviceName);
        $this->assertSame([], $configuration->resourceAttributes->toArray());
        $this->assertSame(Sampler::ParentBasedAlwaysOn, $configuration->sampler);
        $this->assertEqualsWithDelta(1.0, $configuration->samplingRate, \PHP_FLOAT_EPSILON);
        $this->assertSame(TracesExporter::Otlp, $configuration->tracesExporter);
        $this->assertNull($configuration->tracesEndpoint);
        $this->assertSame([], $configuration->tracesHeaders);
        $this->assertSame(LogsExporter::Otlp, $configuration->logsExporter);
        $this->assertNull($configuration->logsEndpoint);
        $this->assertSame([], $configuration->logsHeaders);
        $this->assertSame(ExceptionSignal::LogsDup, $configuration->exceptionSignal);
        $this->assertSame([], $configuration->responsePropagators);
        $this->assertSame([Propagator::TraceContext, Propagator::Baggage], $configuration->propagators);
        $this->assertDeliveryDefaults($configuration);
        $this->assertSame([], $configuration->warnings);
    }

    private function assertDeliveryDefaults(Configuration $configuration): void
    {
        $this->assertSame(10000, $configuration->tracesTimeout);
        $this->assertSame(10000, $configuration->logsTimeout);
        $this->assertSame(Compression::None, $configuration->tracesCompression);
        $this->assertSame(Compression::None, $configuration->logsCompression);
        $this->assertSame(512, $configuration->tracesMaxExportBatchSize);
        $this->assertSame(512, $configuration->logsMaxExportBatchSize);
        $this->assertSame(MetricsExporter::None, $configuration->metricsExporter);
        $this->assertNull($configuration->metricsEndpoint);
        $this->assertSame([], $configuration->metricsHeaders);
        $this->assertSame(10000, $configuration->metricsTimeout);
        $this->assertSame(Compression::None, $configuration->metricsCompression);
    }

    #[Test]
    public function theConstructorDefaultsMatchAnEmptyEnvironment(): void
    {
        $configuration = new Configuration();

        $this->assertFalse($configuration->disabled);
        $this->assertSame('unknown_service:php', $configuration->serviceName);
        $this->assertSame([], $configuration->resourceAttributes->toArray());
        $this->assertSame(Sampler::ParentBasedAlwaysOn, $configuration->sampler);
        $this->assertEqualsWithDelta(1.0, $configuration->samplingRate, \PHP_FLOAT_EPSILON);
        $this->assertSame(TracesExporter::Otlp, $configuration->tracesExporter);
        $this->assertNull($configuration->tracesEndpoint);
        $this->assertSame([], $configuration->tracesHeaders);
        $this->assertSame(LogsExporter::Otlp, $configuration->logsExporter);
        $this->assertNull($configuration->logsEndpoint);
        $this->assertSame([], $configuration->logsHeaders);
        $this->assertSame(ExceptionSignal::LogsDup, $configuration->exceptionSignal);
        $this->assertSame([], $configuration->responsePropagators);
        $this->assertSame([Propagator::TraceContext, Propagator::Baggage], $configuration->propagators);
        $this->assertDeliveryDefaults($configuration);
        $this->assertSame([], $configuration->warnings);
    }

    #[Test]
    public function itReadsEveryVariable(): void
    {
        $configuration = $this->configuration([
            'OTEL_SDK_DISABLED' => 'false',
            'OTEL_SERVICE_NAME' => 'shop',
            'OTEL_RESOURCE_ATTRIBUTES' => 'deployment.environment.name=prod,service.version=1.2.3%2Bbuild',
            'OTEL_TRACES_SAMPLER' => 'traceidratio',
            'OTEL_TRACES_SAMPLER_ARG' => '0.25',
            'OTEL_TRACES_EXPORTER' => 'none',
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => 'https://collector.test/custom',
            'OTEL_EXPORTER_OTLP_HEADERS' => 'Authorization=Bearer%20t, X-Scope=a',
            'OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS' => 'servertiming',
            'OTEL_PROPAGATORS' => 'tracecontext',
            'OTEL_LOGS_EXPORTER' => 'none',
            'OTEL_EXPORTER_OTLP_LOGS_ENDPOINT' => 'https://collector.test/logs',
            'OTEL_EXPORTER_OTLP_LOGS_HEADERS' => 'X-Logs=l',
            'OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN' => 'logs',
            'OTEL_METRICS_EXPORTER' => 'otlp',
            'OTEL_EXPORTER_OTLP_METRICS_ENDPOINT' => 'https://collector.test/metrics',
            'OTEL_EXPORTER_OTLP_METRICS_HEADERS' => 'X-Metrics=m',
            'OTEL_EXPORTER_OTLP_METRICS_TIMEOUT' => '500',
            'OTEL_EXPORTER_OTLP_METRICS_COMPRESSION' => 'gzip',
            'OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE' => 'delta',
            'OTEL_EXPORTER_OTLP_METRICS_DEFAULT_HISTOGRAM_AGGREGATION' => 'explicit_bucket_histogram',
        ]);

        $this->assertFalse($configuration->disabled);
        $this->assertSame('shop', $configuration->serviceName);
        $this->assertSame(['deployment.environment.name' => 'prod', 'service.version' => '1.2.3+build'], $configuration->resourceAttributes->toArray());
        $this->assertSame(Sampler::TraceIdRatio, $configuration->sampler);
        $this->assertEqualsWithDelta(0.25, $configuration->samplingRate, \PHP_FLOAT_EPSILON);
        $this->assertSame(TracesExporter::None, $configuration->tracesExporter);
        $this->assertSame('https://collector.test/custom', $configuration->tracesEndpoint);
        $this->assertSame(['Authorization' => 'Bearer t', 'X-Scope' => 'a'], $configuration->tracesHeaders);
        $this->assertSame([ResponsePropagator::ServerTiming], $configuration->responsePropagators);
        $this->assertSame([Propagator::TraceContext], $configuration->propagators);
        $this->assertSame(LogsExporter::None, $configuration->logsExporter);
        $this->assertSame('https://collector.test/logs', $configuration->logsEndpoint);
        $this->assertSame(['X-Logs' => 'l'], $configuration->logsHeaders);
        $this->assertSame(ExceptionSignal::Logs, $configuration->exceptionSignal);
        $this->assertSame(MetricsExporter::Otlp, $configuration->metricsExporter);
        $this->assertSame('https://collector.test/metrics', $configuration->metricsEndpoint);
        $this->assertSame(['X-Metrics' => 'm'], $configuration->metricsHeaders);
        $this->assertSame(500, $configuration->metricsTimeout);
        $this->assertSame(Compression::Gzip, $configuration->metricsCompression);
        $this->assertSame([], $configuration->warnings);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function killSwitch(): iterable
    {
        yield 'true' => ['true', true];
        yield 'TRUE' => ['TRUE', true];
        yield 'true with surrounding spaces' => [' true ', true];
        yield '1 is not true' => ['1', false];
        yield 'yes is not true' => ['yes', false];
    }

    #[Test]
    #[DataProvider('killSwitch')]
    public function onlyTrueDisablesTheSdk(string $value, bool $disabled): void
    {
        $configuration = $this->configuration(['OTEL_SDK_DISABLED' => $value]);

        $this->assertSame($disabled, $configuration->disabled);
        $this->assertSame([], $configuration->warnings);
    }

    /** @return iterable<string, array{mixed}> */
    public static function nonStrings(): iterable
    {
        yield 'false, as getenv() returns for an unset variable' => [false];
        yield 'an integer' => [1];
    }

    #[Test]
    #[DataProvider('nonStrings')]
    public function aNonStringFromTheReaderCountsAsUnset(mixed $value): void
    {
        $configuration = Configuration::fromEnvironment(static fn (string $name): mixed => $value);

        $this->assertFalse($configuration->disabled);
        $this->assertSame('unknown_service:php', $configuration->serviceName);
        $this->assertNull($configuration->tracesEndpoint);
        $this->assertSame([], $configuration->warnings);
    }

    #[Test]
    public function aDisabledSdkParsesNothingElse(): void
    {
        $configuration = $this->configuration([
            'OTEL_SDK_DISABLED' => 'true',
            'OTEL_TRACES_SAMPLER' => 'nope',
            'OTEL_LOGS_EXPORTER' => 'nope',
            'OTEL_EXPORTER_OTLP_LOGS_ENDPOINT' => 'https://collector.test/logs',
            'OTEL_EXPORTER_OTLP_ENDPOINT' => 'https://collector.test',
            'OTEL_EXPORTER_OTLP_LOGS_HEADERS' => 'a=1',
            'OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN' => 'logs',
        ]);

        $this->assertTrue($configuration->disabled);
        $this->assertSame([], $configuration->warnings);
        $this->assertSame([LogsExporter::Otlp, null, null, [], ExceptionSignal::LogsDup], [$configuration->logsExporter, $configuration->logsEndpoint, $configuration->tracesEndpoint, $configuration->logsHeaders, $configuration->exceptionSignal]);
    }

    /** @return iterable<string, array{array<string, string>, Sampler, TracesExporter, ?string, list<string>}> */
    public static function samplersAndExporters(): iterable
    {
        yield 'unknown sampler' => [['OTEL_TRACES_SAMPLER' => 'coin_flip'], Sampler::ParentBasedAlwaysOn, TracesExporter::Otlp, 'OTEL_TRACES_SAMPLER', ['"coin_flip"']];
        yield 'sampler in mixed case' => [['OTEL_TRACES_SAMPLER' => 'TraceIdRatio'], Sampler::TraceIdRatio, TracesExporter::Otlp, null, []];
        yield 'unknown exporter' => [['OTEL_TRACES_EXPORTER' => 'zipkin'], Sampler::ParentBasedAlwaysOn, TracesExporter::Otlp, 'OTEL_TRACES_EXPORTER', ['"zipkin"']];
        yield 'exporter list of another SDK' => [['OTEL_TRACES_EXPORTER' => 'otlp,console'], Sampler::ParentBasedAlwaysOn, TracesExporter::Otlp, 'OTEL_TRACES_EXPORTER', ['"otlp,console"']];
        yield 'exporter none' => [['OTEL_TRACES_EXPORTER' => 'none'], Sampler::ParentBasedAlwaysOn, TracesExporter::None, null, []];
    }

    /**
     * @param array<string, string> $env
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('samplersAndExporters')]
    public function anUnknownSamplerOrExporterWarnsAndKeepsTheDefault(array $env, Sampler $sampler, TracesExporter $exporter, ?string $variable, array $expected): void
    {
        $configuration = $this->configuration($env);

        $this->assertSame($sampler, $configuration->sampler);
        $this->assertSame($exporter, $configuration->tracesExporter);
        $this->assertWarnings($configuration, $variable, $expected);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function quotedValues(): iterable
    {
        yield 'sampler' => [['OTEL_TRACES_SAMPLER' => "coin\nflip"], '"coin\nflip"'];
        yield 'exporter' => [['OTEL_TRACES_EXPORTER' => "zip\r\nkin"], '"zip\r\nkin"'];
        yield 'rate' => [['OTEL_TRACES_SAMPLER' => 'traceidratio', 'OTEL_TRACES_SAMPLER_ARG' => "0.5\nx"], '"0.5\nx"'];
        yield 'a slash stays unescaped' => [['OTEL_TRACES_SAMPLER' => 'coin/flip'], '"coin/flip"'];
        yield 'invalid UTF-8 is substituted' => [['OTEL_TRACES_SAMPLER' => "coin\xFFflip"], '"coin\ufffdflip"'];
    }

    /** @param array<string, string> $env */
    #[Test]
    #[DataProvider('quotedValues')]
    public function aQuotedValueCannotBreakTheLogLine(array $env, string $quoted): void
    {
        $configuration = $this->configuration($env);

        $this->assertCount(1, $configuration->warnings);
        $this->assertStringNotContainsString("\n", $configuration->warnings[0]);
        $this->assertStringNotContainsString("\r", $configuration->warnings[0]);
        $this->assertStringContainsString($quoted, $configuration->warnings[0]);
    }

    /** @return iterable<string, array{?string, float, bool}> */
    public static function rates(): iterable
    {
        yield 'zero' => ['0', 0.0, false];
        yield 'one' => ['1', 1.0, false];
        yield 'a quarter' => ['0.25', 0.25, false];
        yield 'negative' => ['-0.1', 1.0, true];
        yield 'above one' => ['1.5', 1.0, true];
        yield 'not numeric' => ['half', 1.0, true];
        yield 'unset' => [null, 1.0, false];
    }

    #[Test]
    #[DataProvider('rates')]
    public function anInvalidRateWarnsAndSamplesEverything(?string $value, float $rate, bool $warned): void
    {
        $env = ['OTEL_TRACES_SAMPLER' => 'traceidratio'];
        if ($value !== null) {
            $env['OTEL_TRACES_SAMPLER_ARG'] = $value;
        }

        $configuration = $this->configuration($env);

        $this->assertEqualsWithDelta($rate, $configuration->samplingRate, \PHP_FLOAT_EPSILON);
        $this->assertWarnings($configuration, $warned ? 'OTEL_TRACES_SAMPLER_ARG' : null, $warned ? [\sprintf('"%s"', $value)] : []);
    }

    #[Test]
    public function theSamplerArgIsIgnoredForNonRatioSamplers(): void
    {
        $configuration = $this->configuration(['OTEL_TRACES_SAMPLER' => 'always_on', 'OTEL_TRACES_SAMPLER_ARG' => 'garbage']);

        $this->assertEqualsWithDelta(1.0, $configuration->samplingRate, \PHP_FLOAT_EPSILON);
        $this->assertSame([], $configuration->warnings);
    }

    /** @return iterable<string, array{array<string, string>, ?string, ?string}> */
    public static function endpoints(): iterable
    {
        $traces = 'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT';
        $generic = 'OTEL_EXPORTER_OTLP_ENDPOINT';

        yield 'traces endpoint' => [[$traces => 'https://collector.test/custom'], 'https://collector.test/custom', null];
        yield 'traces endpoint wins' => [[$traces => 'https://traces.test/t', $generic => 'https://generic.test'], 'https://traces.test/t', null];
        yield 'generic endpoint gets the traces path' => [[$generic => 'http://collector:4318/'], 'http://collector:4318/v1/traces', null];
        // The OTel specification appends the path to the generic variable unconditionally.
        yield 'generic endpoint already ending with the traces path' => [[$generic => 'http://collector:4318/v1/traces'], 'http://collector:4318/v1/traces/v1/traces', null];
        yield 'kept exactly as given' => [[$traces => 'HTTPS://Collector.Test:443/v1/traces'], 'HTTPS://Collector.Test:443/v1/traces', null];
        yield 'query on the traces endpoint' => [[$traces => 'https://collector.test/v1/traces?key=1'], 'https://collector.test/v1/traces?key=1', null];
        yield 'not a url' => [[$traces => 'not a url'], null, $traces];
        yield 'not http' => [[$traces => 'ftp://x/y'], null, $traces];
        yield 'no host' => [[$traces => 'http:///path'], null, $traces];
        yield 'userinfo on the traces endpoint' => [[$traces => 'http://u:p@collector/v1/traces'], null, $traces];
        yield 'userinfo on the generic endpoint' => [[$generic => 'http://u:p@collector:4318'], null, $generic];
        // A URL rejected for its credentials must not make the exporter send somewhere else.
        yield 'a rejected traces endpoint does not fall back to the generic one' => [[$traces => 'http://u:p@c/v1/traces', $generic => 'http://collector:4318'], null, $traces];
        yield 'user-only userinfo on the traces endpoint' => [[$traces => 'http://token@collector/v1/traces'], null, $traces];
        yield 'user-only userinfo on the generic endpoint' => [[$generic => 'http://token@collector:4318'], null, $generic];
        yield 'a space in the endpoint' => [[$traces => 'http://ho st/x'], null, $traces];
        yield 'a line break in the endpoint' => [[$traces => "http://collector/x\ny"], null, $traces];
        yield 'a DEL in the endpoint' => [[$generic => "http://collector\x7F:4318"], null, $generic];
        yield 'a whitespace-only traces endpoint is unset' => [[$traces => ' ', $generic => 'http://collector:4318'], 'http://collector:4318/v1/traces', null];
        yield 'query on the generic endpoint' => [[$generic => 'http://c:4318?k=1'], null, $generic];
        yield 'fragment on the generic endpoint' => [[$generic => 'http://c:4318#f'], null, $generic];
    }

    /** @param array<string, string> $env */
    #[Test]
    #[DataProvider('endpoints')]
    public function anInvalidEndpointWarnsWithoutTheUrlAndConfiguresNone(array $env, ?string $endpoint, ?string $variable): void
    {
        $configuration = $this->configuration($env);

        $this->assertSame($endpoint, $configuration->tracesEndpoint);
        $this->assertWarnings($configuration, $variable, secrets: \array_values(\array_filter($env, static fn (string $value): bool => \trim($value) !== '')));
    }

    #[Test]
    public function anEndpointWithControlCharactersIsReportedAsSuch(): void
    {
        $configuration = $this->configuration(['OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => "http://collector/x\ny"]);

        $this->assertWarnings($configuration, 'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT', ['whitespace or control characters'], ['collector']);
    }

    /** @return iterable<string, array{string, string, array<string, string>, ?string, list<string>}> */
    public static function pairs(): iterable
    {
        $common = [
            'spaces around the equals sign' => ['a = b', ['a' => 'b'], null, []],
            'equals sign in the value' => ['k=a=b', ['k' => 'a=b'], null, []],
            'empty item' => ['a=1,,b=2', ['a' => '1', 'b' => '2'], null, []],
            'blank item' => ['a=1, ,b=2', ['a' => '1', 'b' => '2'], null, []],
            'empty key' => ['=v', [], 'pair 1', []],
            'no equals sign' => ['novalue', [], 'pair 1', ['novalue']],
            'valid pair after one without an equals sign' => ['novalue,a=1', ['a' => '1'], 'pair 1', ['novalue']],
            'integer-like key' => ['123=x', [], 'pair 1', []],
            'valid pair after an integer-like key' => ['123=x,a=1', ['a' => '1'], 'pair 1', []],
            'key ending with a digit' => ['v2=x', ['v2' => 'x'], null, []],
            'position counts empty items' => ['a=1,,novalue', ['a' => '1'], 'pair 3', ['novalue']],
            'whitespace only' => ['   ', [], null, []],
        ];
        foreach (['resource' => 'OTEL_RESOURCE_ATTRIBUTES', 'headers' => 'OTEL_EXPORTER_OTLP_HEADERS'] as $label => $variable) {
            foreach ($common as $name => [$value, $expected, $position, $secrets]) {
                yield $label . ', ' . $name => [$variable, $value, $expected, $position, $secrets];
            }
        }
        yield 'header with a colon instead of an equals sign' => ['OTEL_EXPORTER_OTLP_HEADERS', 'Authorization: Bearer s3cr3t', [], 'pair 1', ['s3cr3t']];
        yield 'header name that is not a token' => ['OTEL_EXPORTER_OTLP_TRACES_HEADERS', 'X Key=a', [], 'pair 1', ['X Key']];
        yield 'valid header after a dropped one' => ['OTEL_EXPORTER_OTLP_TRACES_HEADERS', 'X Key=a,b=2', ['b' => '2'], 'pair 1', ['X Key']];
        yield 'header value with a line break' => ['OTEL_EXPORTER_OTLP_HEADERS', 'a=x%0D%0Ab', [], 'pair 1', []];
        yield 'header value with a NUL byte' => ['OTEL_EXPORTER_OTLP_HEADERS', 'a=x%00', [], 'pair 1', []];
        yield 'valid header after an invalid value' => ['OTEL_EXPORTER_OTLP_HEADERS', 'a=x%00,b=2', ['b' => '2'], 'pair 1', []];
        yield 'header value with DEL' => ['OTEL_EXPORTER_OTLP_HEADERS', 'a=x%7F', [], 'pair 1', []];
        yield 'header value in UTF-8' => ['OTEL_EXPORTER_OTLP_HEADERS', 'a=caf%C3%A9', ['a' => 'café'], null, []];
        yield 'line break in a resource value' => ['OTEL_RESOURCE_ATTRIBUTES', 'a=x%0D%0Ab', ['a' => "x\r\nb"], null, []];
    }

    /**
     * @param array<string, string> $expected
     * @param list<string> $secrets
     */
    #[Test]
    #[DataProvider('pairs')]
    public function aMalformedPairIsDroppedWithAPositionalWarning(string $variable, string $value, array $expected, ?string $position, array $secrets): void
    {
        $configuration = $this->configuration([$variable => $value]);

        $actual = $variable === 'OTEL_RESOURCE_ATTRIBUTES' ? $configuration->resourceAttributes->toArray() : $configuration->tracesHeaders;
        $this->assertSame($expected, $actual);
        $this->assertWarnings($configuration, $position === null ? null : $variable, $position === null ? [] : [$position], $secrets);
    }

    #[Test]
    public function tracesHeadersTakePrecedenceOverTheGenericHeaders(): void
    {
        $configuration = $this->configuration(['OTEL_EXPORTER_OTLP_HEADERS' => 'novalue', 'OTEL_EXPORTER_OTLP_TRACES_HEADERS' => 'b=2', 'OTEL_EXPORTER_OTLP_LOGS_HEADERS' => 'c=3']);

        $this->assertSame(['b' => '2'], $configuration->tracesHeaders);
        $this->assertSame(['c' => '3'], $configuration->logsHeaders);
        $this->assertSame([], $configuration->warnings, 'the generic headers are not parsed when no signal falls back to them');
    }

    #[Test]
    public function theServiceNameVariableWinsOverTheResourceAttribute(): void
    {
        $configuration = $this->configuration(['OTEL_SERVICE_NAME' => 'shop', 'OTEL_RESOURCE_ATTRIBUTES' => 'service.name=legacy,env=prod']);

        $this->assertSame('shop', $configuration->serviceName);
        $this->assertSame(['env' => 'prod'], $configuration->resourceAttributes->toArray());
    }

    #[Test]
    public function theServiceNameFallsBackToTheResourceAttribute(): void
    {
        $configuration = $this->configuration(['OTEL_RESOURCE_ATTRIBUTES' => 'service.name=from-resource']);

        $this->assertSame('from-resource', $configuration->serviceName);
        $this->assertSame([], $configuration->resourceAttributes->toArray());
    }

    #[Test]
    public function anEmptyServiceNameAttributeCountsAsUnset(): void
    {
        $configuration = $this->configuration(['OTEL_RESOURCE_ATTRIBUTES' => 'service.name=']);

        $this->assertSame('unknown_service:php', $configuration->serviceName);
        $this->assertSame([], $configuration->resourceAttributes->toArray());
    }

    /** @return iterable<string, array{string, list<ResponsePropagator>, list<string>}> */
    public static function responsePropagators(): iterable
    {
        $on = [ResponsePropagator::ServerTiming];
        $unknown = static fn (string $quoted): string => \sprintf('OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS: %s is not supported (expected one of servertiming, none), ignored.', $quoted);

        yield 'empty' => ['', [], []];
        yield 'whitespace only' => ['  ', [], []];
        yield 'servertiming' => ['servertiming', $on, []];
        yield 'in another case, with spaces' => [' ServerTiming ', $on, []];
        yield 'a duplicate is ignored' => ['servertiming,servertiming', $on, []];
        yield 'a trailing comma' => ['servertiming,', $on, []];
        yield 'empty entries' => [',servertiming, ,', $on, []];
        yield 'none' => ['none', [], []];
        yield 'none in another case' => [' NONE ', [], []];
        yield 'none twice' => ['none,none', [], []];
        // The package writes no traceresponse header: an unknown entry like any other.
        yield 'traceresponse' => ['traceresponse', [], [$unknown('"traceresponse"')]];
        yield 'servertiming next to an unknown entry' => ['servertiming,traceresponse', $on, [$unknown('"traceresponse"')]];
        yield 'an unknown entry quoted as given' => ['servertiming, TraceResponse ', $on, [$unknown('"TraceResponse"')]];
        yield 'each unknown entry warns' => ['b3,servertiming,xray', $on, [$unknown('"b3"'), $unknown('"xray"')]];
        yield 'a line break cannot forge a log line' => ["serv\nertiming", [], [$unknown('"serv\nertiming"')]];
        yield 'none next to servertiming' => ['none,servertiming', $on, ['OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS: none is ignored next to another propagator.']];
        yield 'servertiming next to none' => ['servertiming,none', $on, ['OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS: none is ignored next to another propagator.']];
        yield 'none next to an unknown entry only' => ['none,b3', [], [$unknown('"b3"')]];
        yield 'a repeated unknown entry warns once' => ['b3,servertiming,B3', $on, [$unknown('"b3"')]];
    }

    /**
     * @param list<ResponsePropagator> $expected
     * @param list<string> $warnings
     */
    #[Test]
    #[DataProvider('responsePropagators')]
    public function theResponsePropagatorsAreAListOfKnownNames(string $value, array $expected, array $warnings): void
    {
        $configuration = $this->configuration(['OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS' => $value]);

        $this->assertSame($expected, $configuration->responsePropagators);
        $this->assertSame($warnings, $configuration->warnings);
    }

    #[Test]
    public function aDisabledSdkReadsNoResponsePropagator(): void
    {
        $configuration = $this->configuration(['OTEL_SDK_DISABLED' => 'true', 'OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS' => 'servertiming,b3']);

        $this->assertSame([], $configuration->responsePropagators);
        $this->assertSame([], $configuration->warnings);
    }

    /** @return iterable<string, array{string, list<Propagator>, list<string>}> */
    public static function propagators(): iterable
    {
        $default = [Propagator::TraceContext, Propagator::Baggage];
        $traceContext = [Propagator::TraceContext];
        $unknown = static fn (string $quoted): string => \sprintf('OTEL_PROPAGATORS: %s is not supported (expected one of tracecontext, baggage, none), ignored.', $quoted);
        $none = 'OTEL_PROPAGATORS: none is ignored next to another propagator.';

        yield 'empty: the specification\'s default' => ['', $default, []];
        yield 'whitespace only' => ['  ', $default, []];
        yield 'commas and spaces only' => [' , ,', $default, []];
        yield 'the default written out' => ['tracecontext,baggage', $default, []];
        yield 'the default in the other order' => ['baggage,tracecontext', [Propagator::Baggage, Propagator::TraceContext], []];
        yield 'tracecontext' => ['tracecontext', $traceContext, []];
        yield 'in another case, with spaces' => [' TraceContext ', $traceContext, []];
        yield 'a duplicate is ignored' => ['tracecontext, TRACECONTEXT', $traceContext, []];
        yield 'empty entries' => [',tracecontext, ,', $traceContext, []];
        yield 'baggage alone' => ['baggage', [Propagator::Baggage], []];
        yield 'none' => ['none', [], []];
        yield 'none in another case' => [' None ', [], []];
        yield 'none twice' => ['none,none', [], []];
        yield 'none next to tracecontext' => ['none,tracecontext', $traceContext, [$none]];
        yield 'tracecontext next to none' => ['tracecontext,none', $traceContext, [$none]];
        yield 'none next to baggage' => ['baggage,none', [Propagator::Baggage], [$none]];
        yield 'none next to an unknown entry only' => ['none,b3', [], [$unknown('"b3"')]];
        yield 'b3 alone' => ['b3', [], [$unknown('"b3"')]];
        yield 'each other format warns once' => ['b3,b3multi,jaeger,xray,ottrace', [], [$unknown('"b3"'), $unknown('"b3multi"'), $unknown('"jaeger"'), $unknown('"xray"'), $unknown('"ottrace"')]];
        yield 'an unknown entry next to tracecontext' => ['b3, tracecontext', $traceContext, [$unknown('"b3"')]];
        yield 'an unknown entry quoted as given' => ['tracecontext, XRay ', $traceContext, [$unknown('"XRay"')]];
        yield 'a repeated unknown entry warns once' => ['b3,b3', [], [$unknown('"b3"')]];
        yield 'the entries after a duplicate count' => ['b3,b3,tracecontext', $traceContext, [$unknown('"b3"')]];
        yield 'a repeated unknown entry in another case warns once, as first written' => ['B3, b3', [], [$unknown('"B3"')]];
        yield 'a line break cannot forge a log line' => ["trace\ncontext", [], [$unknown('"trace\ncontext"')]];
        yield 'a response propagator is no propagator' => ['servertiming', [], [$unknown('"servertiming"')]];
    }

    /**
     * @param list<Propagator> $expected
     * @param list<string> $warnings
     */
    #[Test]
    #[DataProvider('propagators')]
    public function thePropagatorsAreAListOfKnownNamesDefaultingToTheSpecifications(string $value, array $expected, array $warnings): void
    {
        $configuration = $this->configuration(['OTEL_PROPAGATORS' => $value]);

        $this->assertSame($expected, $configuration->propagators);
        $this->assertSame($warnings, $configuration->warnings);
    }

    #[Test]
    public function aDisabledSdkReadsNoPropagator(): void
    {
        $configuration = $this->configuration(['OTEL_SDK_DISABLED' => 'true', 'OTEL_PROPAGATORS' => 'none,b3']);

        $this->assertSame([Propagator::TraceContext, Propagator::Baggage], $configuration->propagators, 'the constructor default, unread');
        $this->assertSame([], $configuration->warnings);
    }

    #[Test]
    public function thePropagatorsWarningsFollowTheResponsePropagatorsOnes(): void
    {
        $configuration = $this->configuration(['OTEL_PROPAGATORS' => 'b3', 'OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS' => 'b3', 'OTEL_EXPORTER_OTLP_TIMEOUT' => 'x', 'OTEL_TRACES_SAMPLER' => 'x']);

        $this->assertSame([
            'OTEL_TRACES_SAMPLER: "x" is not supported (expected one of always_on, always_off, traceidratio, parentbased_always_on, parentbased_always_off, parentbased_traceidratio), using parentbased_always_on.',
            'OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS: "b3" is not supported (expected one of servertiming, none), ignored.',
            'OTEL_PROPAGATORS: "b3" is not supported (expected one of tracecontext, baggage, none), ignored.',
        ], \array_slice($configuration->warnings, 0, 3));
        $this->assertCount(4, $configuration->warnings, 'the timeout\'s after them');
    }

    /** @return iterable<string, array{?string, list<string>, list<string>}> */
    public static function requestCapturedHeaders(): iterable
    {
        $invalid = static fn (int $position): string => \sprintf('OTEL_INSTRUMENTATION_HTTP_SERVER_CAPTURE_REQUEST_HEADERS: entry %d is not a header name (letters, digits and hyphens), dropped.', $position);
        yield 'unset' => [null, [], []];
        yield 'empty' => ['', [], []];
        yield 'commas and spaces only' => [' , ,', [], []];
        yield 'one name' => ['referer', ['referer'], []];
        yield 'the list form' => ['referer,x-forwarded-for,content-type', ['referer', 'x-forwarded-for', 'content-type'], []];
        yield 'spaces' => ['  referer ,  x-forwarded-for  ', ['referer', 'x-forwarded-for'], []];
        yield 'upper case' => ['Referer,X-Forwarded-For', ['referer', 'x-forwarded-for'], []];
        yield 'a name twice in two cases' => ['referer,REFERER,referer', ['referer'], []];
        yield 'digits' => ['123,x-1', ['123', 'x-1'], []];
        yield 'an underscore' => ['x_foo,accept', ['accept'], [$invalid(1)]];
        yield 'a space inside' => ['x foo', [], [$invalid(1)]];
        yield 'a colon' => ['referer,accept:planted-secret', ['referer'], [$invalid(2)]];
        yield 'a non-ASCII letter' => ["x-caf\u{E9}", [], [$invalid(1)]];
        yield 'positions count the empty entries' => [',,x.y,accept', ['accept'], [$invalid(3)]];
        yield 'an invalid name twice warns twice' => ['x.y,x.y', [], [$invalid(1), $invalid(2)]];
        yield 'a line break' => ["accept\nreferer", [], [$invalid(1)]];
    }

    /**
     * @param list<string> $expected
     * @param list<string> $warnings
     */
    #[Test]
    #[DataProvider('requestCapturedHeaders')]
    public function theCapturedRequestHeadersAreAListOfHeaderNames(?string $value, array $expected, array $warnings): void
    {
        $configuration = $this->configuration($value === null ? [] : ['OTEL_INSTRUMENTATION_HTTP_SERVER_CAPTURE_REQUEST_HEADERS' => $value]);

        $this->assertSame($expected, $configuration->requestCapturedHeaders);
        $this->assertSame($warnings, $configuration->warnings);
        $this->assertStringNotContainsString('planted-secret', \implode("\n", $configuration->warnings));
    }

    #[Test]
    public function aDisabledSdkReadsNoCapturedRequestHeader(): void
    {
        $configuration = $this->configuration(['OTEL_SDK_DISABLED' => 'true', 'OTEL_INSTRUMENTATION_HTTP_SERVER_CAPTURE_REQUEST_HEADERS' => 'referer,x.y']);

        $this->assertSame([], $configuration->requestCapturedHeaders);
        $this->assertSame([], $configuration->warnings);
    }

    #[Test]
    public function theCapturedRequestHeadersWarningsFollowThePropagatorsOnes(): void
    {
        $configuration = $this->configuration(['OTEL_PROPAGATORS' => 'b3', 'OTEL_INSTRUMENTATION_HTTP_SERVER_CAPTURE_REQUEST_HEADERS' => 'x.y', 'OTEL_EXPORTER_OTLP_TIMEOUT' => 'x']);

        $this->assertSame([
            'OTEL_PROPAGATORS: "b3" is not supported (expected one of tracecontext, baggage, none), ignored.',
            'OTEL_INSTRUMENTATION_HTTP_SERVER_CAPTURE_REQUEST_HEADERS: entry 1 is not a header name (letters, digits and hyphens), dropped.',
        ], \array_slice($configuration->warnings, 0, 2));
        $this->assertCount(3, $configuration->warnings, 'the timeout\'s after them');
    }

    #[Test]
    public function thePropagatorValuesAreTheSdkNames(): void
    {
        $this->assertSame(['tracecontext', 'baggage'], \array_column(Propagator::cases(), 'value'));
    }

    /** @return iterable<string, array{?string, LogsExporter, bool}> */
    public static function logsExporters(): iterable
    {
        yield 'unset' => [null, LogsExporter::Otlp, false];
        yield 'otlp' => ['otlp', LogsExporter::Otlp, false];
        yield 'none' => ['none', LogsExporter::None, false];
        yield 'in another case, with spaces' => [' NONE ', LogsExporter::None, false];
        yield 'another value' => ['console', LogsExporter::Otlp, true];
        yield 'a list of another SDK' => ['otlp,console', LogsExporter::Otlp, true];
    }

    #[Test]
    #[DataProvider('logsExporters')]
    public function theLogsExporterIsOtlpOrNoneAnotherValueWarnsAndKeepsTheDefault(?string $value, LogsExporter $exporter, bool $warned): void
    {
        $configuration = $this->configuration($value === null ? [] : ['OTEL_LOGS_EXPORTER' => $value]);

        $this->assertSame($exporter, $configuration->logsExporter);
        $this->assertWarnings($configuration, $warned ? 'OTEL_LOGS_EXPORTER' : null, $warned ? [\sprintf('"%s"', \trim((string) $value)), 'using otlp'] : []);
    }

    /** @return iterable<string, array{array<string, string>, ?string, ?string, ?string}> the variables, the traces and logs endpoints, the variable warned about */
    public static function logsEndpoints(): iterable
    {
        $logs = 'OTEL_EXPORTER_OTLP_LOGS_ENDPOINT';
        $traces = 'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT';
        $generic = 'OTEL_EXPORTER_OTLP_ENDPOINT';

        yield 'the logs variable as given' => [[$logs => 'https://collector.test/custom?k=1'], null, 'https://collector.test/custom?k=1', null];
        yield 'the generic one with the logs path' => [[$generic => 'http://collector:4318'], 'http://collector:4318/v1/traces', 'http://collector:4318/v1/logs', null];
        yield 'the generic one with a trailing slash' => [[$generic => 'http://collector:4318/'], 'http://collector:4318/v1/traces', 'http://collector:4318/v1/logs', null];
        yield 'the generic one under a path' => [[$generic => 'https://in.example.com/otlp/'], 'https://in.example.com/otlp/v1/traces', 'https://in.example.com/otlp/v1/logs', null];
        // The OTel specification appends the path to the generic variable unconditionally, as for traces.
        yield 'the generic one already ending with the logs path' => [[$generic => 'http://collector:4318/v1/logs'], 'http://collector:4318/v1/logs/v1/traces', 'http://collector:4318/v1/logs/v1/logs', null];
        yield 'the logs variable wins over the generic one' => [[$logs => 'https://logs.test/l', $generic => 'https://generic.test'], 'https://generic.test/v1/traces', 'https://logs.test/l', null];
        yield 'a logs endpoint and a traces endpoint, each kept' => [[$logs => 'https://logs.test/l', $traces => 'https://traces.test/t'], 'https://traces.test/t', 'https://logs.test/l', null];
        yield 'a traces endpoint alone gives no logs endpoint' => [[$traces => 'https://traces.test/t'], 'https://traces.test/t', null, null];
        yield 'a whitespace-only logs variable is unset' => [[$logs => ' ', $generic => 'http://collector:4318'], 'http://collector:4318/v1/traces', 'http://collector:4318/v1/logs', null];
        yield 'an invalid logs variable does not fall back to the generic one' => [[$logs => 'http://u:p@c/v1/logs', $generic => 'http://collector:4318'], 'http://collector:4318/v1/traces', null, $logs];
        yield 'credentials on the logs variable' => [[$logs => 'http://token@collector/v1/logs'], null, null, $logs];
        yield 'not http' => [[$logs => 'ftp://x/y'], null, null, $logs];
        yield 'a line break in the logs variable' => [[$logs => "http://collector/x\ny"], null, null, $logs];
        yield 'a DEL in the logs variable' => [[$logs => "http://collector\x7F/x"], null, null, $logs];
        yield 'a query on the generic one' => [[$generic => 'http://c:4318?k=1'], null, null, $generic];
        yield 'credentials on the generic one' => [[$generic => 'http://u:p@collector:4318'], null, null, $generic];
        yield 'the generic one unread when both signals have their own' => [[$logs => 'https://logs.test/l', $traces => 'https://traces.test/t', $generic => 'not a url'], 'https://traces.test/t', 'https://logs.test/l', null];
        yield 'the generic one read for the logs alone' => [[$traces => 'https://traces.test/t', $generic => 'not a url'], 'https://traces.test/t', null, $generic];
        yield 'the generic one read for the traces alone' => [[$logs => 'https://logs.test/l', $generic => 'not a url'], null, 'https://logs.test/l', $generic];
    }

    /** @param array<string, string> $env */
    #[Test]
    #[DataProvider('logsEndpoints')]
    public function theLogsEndpointFollowsTheTracesRules(array $env, ?string $traces, ?string $logs, ?string $variable): void
    {
        $configuration = $this->configuration($env);

        $this->assertSame([$traces, $logs], [$configuration->tracesEndpoint, $configuration->logsEndpoint]);
        $this->assertWarnings($configuration, $variable, secrets: \array_values(\array_filter($env, static fn (string $value): bool => \trim($value) !== '')));
        $this->assertCount($variable === null ? 0 : 1, $configuration->warnings, 'one warning, whatever the number of signals');
    }

    #[Test]
    public function theGenericEndpointsWarningNamesNoSignalsPath(): void
    {
        $configuration = $this->configuration(['OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://c:4318#f']);

        $this->assertSame(['OTEL_EXPORTER_OTLP_ENDPOINT must not carry a query or a fragment, the signal paths are appended to it; no endpoint is taken from it.'], $configuration->warnings);
    }

    /** @return iterable<string, array{array<string, string>, array<string, string>, array<string, string>, list<string>}> */
    public static function logsHeaders(): iterable
    {
        yield 'the logs variable' => [['OTEL_EXPORTER_OTLP_LOGS_HEADERS' => 'a=1'], [], ['a' => '1'], []];
        yield 'else the generic one, for both signals' => [['OTEL_EXPORTER_OTLP_HEADERS' => 'a=1'], ['a' => '1'], ['a' => '1'], []];
        yield 'the logs variable wins over the generic one' => [['OTEL_EXPORTER_OTLP_LOGS_HEADERS' => 'b=2', 'OTEL_EXPORTER_OTLP_HEADERS' => 'a=1'], ['a' => '1'], ['b' => '2'], []];
        yield 'the traces variable does not leak into the logs' => [['OTEL_EXPORTER_OTLP_TRACES_HEADERS' => 'secret=t'], ['secret' => 't'], [], []];
        yield 'the traces variable does not stop the logs from reading the generic one' => [['OTEL_EXPORTER_OTLP_TRACES_HEADERS' => 't=1', 'OTEL_EXPORTER_OTLP_HEADERS' => 'a=1'], ['t' => '1'], ['a' => '1'], []];
        yield 'a malformed logs pair dropped with its position' => [['OTEL_EXPORTER_OTLP_LOGS_HEADERS' => 'a=1,novalue'], [], ['a' => '1'], ['OTEL_EXPORTER_OTLP_LOGS_HEADERS: pair 2 is not a key=value pair, dropped.']];
        yield 'a logs header that is not a token' => [['OTEL_EXPORTER_OTLP_LOGS_HEADERS' => 'X Key=a,b=2'], [], ['b' => '2'], ['OTEL_EXPORTER_OTLP_LOGS_HEADERS: pair 1 has a name that is not an HTTP token, dropped.']];
        yield 'a malformed generic pair warned once for both signals' => [['OTEL_EXPORTER_OTLP_HEADERS' => 'novalue,a=1'], ['a' => '1'], ['a' => '1'], ['OTEL_EXPORTER_OTLP_HEADERS: pair 1 is not a key=value pair, dropped.']];
        yield 'an invalid generic value warned once for both signals' => [['OTEL_EXPORTER_OTLP_HEADERS' => 'a=x%00'], [], [], ['OTEL_EXPORTER_OTLP_HEADERS: pair 1 has a value that is not a valid HTTP field value, dropped.']];
    }

    /**
     * @param array<string, string> $env
     * @param array<string, string> $traces
     * @param array<string, string> $logs
     * @param list<string> $warnings
     */
    #[Test]
    #[DataProvider('logsHeaders')]
    public function theLogsHeadersAreTheirVariableElseTheGenericOne(array $env, array $traces, array $logs, array $warnings): void
    {
        $configuration = $this->configuration($env);

        $this->assertSame($traces, $configuration->tracesHeaders);
        $this->assertSame($logs, $configuration->logsHeaders);
        $this->assertSame($warnings, $configuration->warnings);
    }

    /** @return iterable<string, array{?string, ExceptionSignal, bool}> */
    public static function exceptionSignals(): iterable
    {
        yield 'unset: both signals' => [null, ExceptionSignal::LogsDup, false];
        yield 'logs' => ['logs', ExceptionSignal::Logs, false];
        yield 'logs/dup' => ['logs/dup', ExceptionSignal::LogsDup, false];
        yield 'in another case, with spaces' => [' LOGS ', ExceptionSignal::Logs, false];
        yield 'another value: both signals' => ['spans', ExceptionSignal::LogsDup, true];
    }

    #[Test]
    #[DataProvider('exceptionSignals')]
    public function theExceptionSignalIsLogsOrBoth(?string $value, ExceptionSignal $signal, bool $warned): void
    {
        $configuration = $this->configuration($value === null ? [] : ['OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN' => $value]);

        $this->assertSame($signal, $configuration->exceptionSignal);
        $this->assertSame($warned ? ['OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN: "spans" is not supported (expected one of logs, logs/dup), using logs/dup.'] : [], $configuration->warnings);
    }

    #[Test]
    public function itReadsTheDeliveryVariables(): void
    {
        $configuration = $this->configuration([
            'OTEL_EXPORTER_OTLP_TRACES_TIMEOUT' => '2500',
            'OTEL_EXPORTER_OTLP_LOGS_TIMEOUT' => '3000',
            'OTEL_EXPORTER_OTLP_TRACES_COMPRESSION' => 'gzip',
            'OTEL_EXPORTER_OTLP_LOGS_COMPRESSION' => 'none',
            'OTEL_BSP_MAX_EXPORT_BATCH_SIZE' => '100',
            'OTEL_BLRP_MAX_EXPORT_BATCH_SIZE' => '200',
        ]);

        $this->assertSame([2500, 3000], [$configuration->tracesTimeout, $configuration->logsTimeout]);
        $this->assertSame([Compression::Gzip, Compression::None], [$configuration->tracesCompression, $configuration->logsCompression]);
        $this->assertSame([100, 200], [$configuration->tracesMaxExportBatchSize, $configuration->logsMaxExportBatchSize]);
        $this->assertSame([], $configuration->warnings);
    }

    private static function timeoutWarning(string $variable, string $quoted): string
    {
        return \sprintf('%s: %s is not a whole number of milliseconds from 1 to 2147483647, using 10000.', $variable, $quoted);
    }

    private static function zeroTimeoutWarning(string $variable, string $quoted): string
    {
        return \sprintf('%s: %s is refused (zero would mean no limit), using 10000.', $variable, $quoted);
    }

    private static function compressionWarning(string $variable, string $quoted): string
    {
        return \sprintf('%s: %s is not supported (expected one of none, gzip), using none.', $variable, $quoted);
    }

    private static function batchSizeWarning(string $variable, string $quoted): string
    {
        return \sprintf('%s: %s is not a positive whole number, using 512.', $variable, $quoted);
    }

    private static function logsBatchSizeCapWarning(string $quoted): string
    {
        return \sprintf('OTEL_BLRP_MAX_EXPORT_BATCH_SIZE: %s is above 2048, the most log records a request keeps, using 2048.', $quoted);
    }

    private static function tracesBatchSizeCapWarning(string $quoted): string
    {
        return \sprintf('OTEL_BSP_MAX_EXPORT_BATCH_SIZE: %s is above 2048, the batch span processor\'s default queue size, using 2048.', $quoted);
    }

    /** @return iterable<string, array{string, ?int, ?string}> the value, the timeout kept (null: the default with a warning), the zero warning instead */
    private static function timeoutValues(): iterable
    {
        yield 'one' => ['1', 1, null];
        yield 'the default' => ['10000', 10000, null];
        yield 'the 32-bit maximum' => ['2147483647', 2147483647, null];
        yield 'leading zeros' => ['007', 7, null];
        yield 'many leading zeros before the maximum' => ['000000000000000000002147483647', 2147483647, null];
        yield 'surrounded by spaces' => [' 250 ', 250, null];
        yield 'surrounded by a tab and a line break' => ["\t250\n", 250, null];
        yield 'zero' => ['0', null, '"0"'];
        yield 'zeros' => ['000', null, '"000"'];
        yield 'negative' => ['-1', null, null];
        yield 'negative zero' => ['-0', null, null];
        yield 'a unit' => ['10s', null, null];
        yield 'a decimal' => ['1.5', null, null];
        yield 'a whole decimal' => ['1.0', null, null];
        yield 'an exponent' => ['1e3', null, null];
        yield 'a plus sign' => ['+5', null, null];
        yield 'hexadecimal' => ['0x10', null, null]; // phpcs:ignore PHPCompatibility.Numbers.RemovedHexadecimalNumericStrings.Found -- a value the parser must refuse
        yield 'octal notation' => ['0o10', null, null];
        yield 'binary notation' => ['0b1', null, null];
        yield 'a digit separator' => ['1_000', null, null];
        yield 'a space inside' => ['1 000', null, null];
        yield 'a line break inside' => ["1\n0", null, null];
        yield 'a NUL byte inside' => ["1\x000", null, null];
        yield 'Arabic-Indic digits' => ['١٠', null, null];
        yield 'fullwidth digits' => ['１０', null, null];
        yield 'one past the 32-bit maximum' => ['2147483648', null, null];
        yield 'same length, above the maximum' => ['9999999999', null, null];
        yield 'one digit longer than the maximum' => ['10000000000', null, null];
        yield 'past the 64-bit range' => ['99999999999999999999999', null, null];
        yield 'PHP_INT_MAX' => ['9223372036854775807', null, null];
        yield 'a word' => ['never', null, null];
        yield 'infinity' => ['INF', null, null];
    }

    /** @return iterable<string, array{string, string, int, int, list<string>}> the variable, its value, the traces and logs timeouts, the warnings */
    public static function timeouts(): iterable
    {
        $variables = [
            'generic' => ['OTEL_EXPORTER_OTLP_TIMEOUT', true, true],
            'traces' => ['OTEL_EXPORTER_OTLP_TRACES_TIMEOUT', true, false],
            'logs' => ['OTEL_EXPORTER_OTLP_LOGS_TIMEOUT', false, true],
        ];
        foreach ($variables as $label => [$variable, $traces, $logs]) {
            foreach (self::timeoutValues() as $name => [$value, $timeout, $zero]) {
                $kept = $timeout ?? 10000;
                $warnings = match (true) {
                    $zero !== null => [self::zeroTimeoutWarning($variable, $zero)],
                    $timeout === null => [self::timeoutWarning($variable, (string) \json_encode(\trim($value), \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE))],
                    default => [],
                };

                yield $label . ', ' . $name => [$variable, $value, $traces ? $kept : 10000, $logs ? $kept : 10000, $warnings];
            }
        }
    }

    /** @param list<string> $warnings */
    #[Test]
    #[DataProvider('timeouts')]
    public function aTimeoutIsAWholeNumberOfMillisecondsFromOneToThe32BitMaximum(string $variable, string $value, int $traces, int $logs, array $warnings): void
    {
        $configuration = $this->configuration([$variable => $value]);

        $this->assertSame([$traces, $logs], [$configuration->tracesTimeout, $configuration->logsTimeout]);
        $this->assertSame($warnings, $configuration->warnings);
    }

    /** @return iterable<string, array{array<string, string>, int, int, list<string>}> the variables, the traces and logs timeouts, the warnings */
    public static function timeoutFallbacks(): iterable
    {
        $generic = 'OTEL_EXPORTER_OTLP_TIMEOUT';
        $traces = 'OTEL_EXPORTER_OTLP_TRACES_TIMEOUT';
        $logs = 'OTEL_EXPORTER_OTLP_LOGS_TIMEOUT';

        yield 'nothing set' => [[], 10000, 10000, []];
        yield 'empty values are unset' => [[$generic => '', $traces => '', $logs => ''], 10000, 10000, []];
        yield 'blank values are unset' => [[$generic => ' ', $traces => "\t", $logs => ' '], 10000, 10000, []];
        yield 'the generic one for both signals' => [[$generic => '4000'], 4000, 4000, []];
        yield 'a blank signal value falls back' => [[$generic => '4000', $traces => ' '], 4000, 4000, []];
        yield 'the traces one wins over the generic one' => [[$generic => '4000', $traces => '2000'], 2000, 4000, []];
        yield 'the logs one wins over the generic one' => [[$generic => '4000', $logs => '2000'], 4000, 2000, []];
        yield 'two timeouts kept apart' => [[$logs => '3000', $traces => '10000'], 10000, 3000, []];
        yield 'an invalid traces value does not fall back' => [[$generic => '4000', $traces => '10s'], 10000, 4000, [self::timeoutWarning($traces, '"10s"')]];
        yield 'an invalid logs value does not fall back' => [[$generic => '4000', $logs => '0'], 4000, 10000, [self::zeroTimeoutWarning($logs, '"0"')]];
        yield 'an invalid generic value used by both signals warns once' => [[$generic => '10s'], 10000, 10000, [self::timeoutWarning($generic, '"10s"')]];
        yield 'an invalid generic value used by the logs alone' => [[$generic => '10s', $traces => '2000'], 2000, 10000, [self::timeoutWarning($generic, '"10s"')]];
        yield 'an invalid generic value unread when both signals are set' => [[$generic => '10s', $traces => '2000', $logs => '3000'], 2000, 3000, []];
        yield 'an invalid generic value unread when both signals are invalid' => [[$generic => '10s', $traces => '-1', $logs => '1.5'], 10000, 10000, [self::timeoutWarning($traces, '"-1"'), self::timeoutWarning($logs, '"1.5"')]];
        yield 'the generic warning before the signal one' => [[$generic => 'x', $logs => 'y'], 10000, 10000, [self::timeoutWarning($generic, '"x"'), self::timeoutWarning($logs, '"y"')]];
    }

    /**
     * @param array<string, string> $env
     * @param list<string> $warnings
     */
    #[Test]
    #[DataProvider('timeoutFallbacks')]
    public function aSignalTimeoutFallsBackToTheGenericOneOnlyWhenUnset(array $env, int $traces, int $logs, array $warnings): void
    {
        $configuration = $this->configuration($env);

        $this->assertSame([$traces, $logs], [$configuration->tracesTimeout, $configuration->logsTimeout]);
        $this->assertSame($warnings, $configuration->warnings);
    }

    /** @return iterable<string, array{string, string, Compression, Compression, list<string>}> the variable, its value, the traces and logs compressions, the warnings */
    public static function compressions(): iterable
    {
        $values = [
            'gzip' => ['gzip', Compression::Gzip],
            'none' => ['none', Compression::None],
            'in capitals' => ['GZIP', Compression::Gzip],
            'surrounded by spaces, mixed case' => [' Gzip ', Compression::Gzip],
            'deflate' => ['deflate', null],
            'brotli' => ['brotli', null],
            'a list' => ['gzip,none', null],
            'a line break inside' => ["gz\nip", null],
            'a NUL byte inside' => ["gz\x00ip", null],
        ];
        $variables = [
            'generic' => ['OTEL_EXPORTER_OTLP_COMPRESSION', true, true],
            'traces' => ['OTEL_EXPORTER_OTLP_TRACES_COMPRESSION', true, false],
            'logs' => ['OTEL_EXPORTER_OTLP_LOGS_COMPRESSION', false, true],
        ];
        foreach ($variables as $label => [$variable, $traces, $logs]) {
            foreach ($values as $name => [$value, $compression]) {
                $kept = $compression ?? Compression::None;
                $warnings = $compression === null ? [self::compressionWarning($variable, (string) \json_encode(\trim($value), \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE))] : [];

                yield $label . ', ' . $name => [$variable, $value, $traces ? $kept : Compression::None, $logs ? $kept : Compression::None, $warnings];
            }
        }
    }

    /** @param list<string> $warnings */
    #[Test]
    #[DataProvider('compressions')]
    public function theCompressionIsGzipOrNoneInAnyCase(string $variable, string $value, Compression $traces, Compression $logs, array $warnings): void
    {
        $configuration = $this->configuration([$variable => $value]);

        $this->assertSame([$traces, $logs], [$configuration->tracesCompression, $configuration->logsCompression]);
        $this->assertSame($warnings, $configuration->warnings);
    }

    /** @return iterable<string, array{array<string, string>, Compression, Compression, list<string>}> the variables, the traces and logs compressions, the warnings */
    public static function compressionFallbacks(): iterable
    {
        $generic = 'OTEL_EXPORTER_OTLP_COMPRESSION';
        $traces = 'OTEL_EXPORTER_OTLP_TRACES_COMPRESSION';
        $logs = 'OTEL_EXPORTER_OTLP_LOGS_COMPRESSION';
        $none = Compression::None;
        $gzip = Compression::Gzip;

        yield 'nothing set' => [[], $none, $none, []];
        yield 'empty and blank values are unset' => [[$generic => '', $traces => ' ', $logs => "\t"], $none, $none, []];
        yield 'the generic one for both signals' => [[$generic => 'gzip'], $gzip, $gzip, []];
        yield 'a blank signal value falls back' => [[$generic => 'gzip', $logs => ' '], $gzip, $gzip, []];
        yield 'the traces one wins over the generic one' => [[$generic => 'gzip', $traces => 'none'], $none, $gzip, []];
        yield 'the logs one wins over the generic one' => [[$generic => 'gzip', $logs => 'none'], $gzip, $none, []];
        yield 'an invalid traces value does not fall back' => [[$generic => 'gzip', $traces => 'deflate'], $none, $gzip, [self::compressionWarning($traces, '"deflate"')]];
        yield 'an invalid logs value does not fall back' => [[$generic => 'gzip', $logs => 'brotli'], $gzip, $none, [self::compressionWarning($logs, '"brotli"')]];
        yield 'an invalid generic value used by both signals warns once' => [[$generic => 'zstd'], $none, $none, [self::compressionWarning($generic, '"zstd"')]];
        yield 'an invalid generic value used by the traces alone' => [[$generic => 'zstd', $logs => 'gzip'], $none, $gzip, [self::compressionWarning($generic, '"zstd"')]];
        yield 'an invalid generic value unread when both signals are set' => [[$generic => 'zstd', $traces => 'gzip', $logs => 'none'], $gzip, $none, []];
        yield 'the generic warning before the signal one' => [[$generic => 'x', $traces => 'y'], $none, $none, [self::compressionWarning($generic, '"x"'), self::compressionWarning($traces, '"y"')]];
    }

    /**
     * @param array<string, string> $env
     * @param list<string> $warnings
     */
    #[Test]
    #[DataProvider('compressionFallbacks')]
    public function aSignalCompressionFallsBackToTheGenericOneOnlyWhenUnset(array $env, Compression $traces, Compression $logs, array $warnings): void
    {
        $configuration = $this->configuration($env);

        $this->assertSame([$traces, $logs], [$configuration->tracesCompression, $configuration->logsCompression]);
        $this->assertSame($warnings, $configuration->warnings);
    }

    /** @return iterable<string, array{string, string, int, int, list<string>}> the variable, its value, the traces and logs batch sizes, the warnings */
    public static function batchSizes(): iterable
    {
        $bsp = 'OTEL_BSP_MAX_EXPORT_BATCH_SIZE';
        $blrp = 'OTEL_BLRP_MAX_EXPORT_BATCH_SIZE';
        $both = [
            'one' => ['1', 1],
            'the default' => ['512', 512],
            'the cap' => ['2048', 2048],
            'the cap after leading zeros' => ['0002048', 2048],
            'leading zeros' => ['0100', 100],
            'surrounded by spaces' => [' 64 ', 64],
            'unset when empty' => ['', 512],
            'unset when blank' => ['  ', 512],
            'zero' => ['0', null],
            'zeros' => ['00', null],
            'negative' => ['-1', null],
            'a whole decimal' => ['1.0', null],
            'an exponent' => ['1e3', null],
            'a plus sign' => ['+5', null],
            'hexadecimal' => ['0x10', null], // phpcs:ignore PHPCompatibility.Numbers.RemovedHexadecimalNumericStrings.Found -- a value the parser must refuse
            'a word' => ['abc', null],
            'a space inside' => ['5 12', null],
        ];
        foreach ($both as $name => [$value, $size]) {
            $warnings = static fn (string $variable): array => $size === null ? [self::batchSizeWarning($variable, (string) \json_encode(\trim($value)))] : [];

            yield 'traces, ' . $name => [$bsp, $value, $size ?? 512, 512, $warnings($bsp)];
            yield 'logs, ' . $name => [$blrp, $value, 512, $size ?? 512, $warnings($blrp)];
        }
        // Above 2,048 whatever its length: lowered to the cap, as the SDK lowers a batch size to its queue size. The spans'
        // too: a request the drain merges holds that many spans at most.
        foreach (['one above the cap' => '2049', 'far above the cap' => '5000', 'same length above the cap' => '9999', 'PHP_INT_MAX' => '9223372036854775807', 'past the integer range' => '99999999999999999999999'] as $name => $value) {
            yield 'traces, ' . $name => [$bsp, $value, 2048, 512, [self::tracesBatchSizeCapWarning('"' . $value . '"')]];
            yield 'logs, ' . $name => [$blrp, $value, 512, 2048, [self::logsBatchSizeCapWarning('"' . $value . '"')]];
        }
    }

    /** @param list<string> $warnings */
    #[Test]
    #[DataProvider('batchSizes')]
    public function aBatchSizeIsAPositiveWholeNumberUpToTheQueueSize(string $variable, string $value, int $traces, int $logs, array $warnings): void
    {
        $configuration = $this->configuration([$variable => $value]);

        $this->assertSame([$traces, $logs], [$configuration->tracesMaxExportBatchSize, $configuration->logsMaxExportBatchSize]);
        $this->assertSame($warnings, $configuration->warnings);
    }

    #[Test]
    public function eachBadDeliveryValueIsOneQuotedWarningInReadingOrder(): void
    {
        $configuration = $this->configuration([
            'OTEL_EXPORTER_OTLP_TIMEOUT' => "1\r\n0",
            'OTEL_EXPORTER_OTLP_LOGS_TIMEOUT' => "x\ny",
            'OTEL_EXPORTER_OTLP_TRACES_COMPRESSION' => "gz\nip",
            'OTEL_EXPORTER_OTLP_LOGS_COMPRESSION' => "no\u{2028}ne",
            'OTEL_BSP_MAX_EXPORT_BATCH_SIZE' => "5\n1",
            'OTEL_BLRP_MAX_EXPORT_BATCH_SIZE' => "a\xFFb",
        ]);

        $this->assertSame([
            self::timeoutWarning('OTEL_EXPORTER_OTLP_TIMEOUT', '"1\r\n0"'),
            self::timeoutWarning('OTEL_EXPORTER_OTLP_LOGS_TIMEOUT', '"x\ny"'),
            self::compressionWarning('OTEL_EXPORTER_OTLP_TRACES_COMPRESSION', '"gz\nip"'),
            self::compressionWarning('OTEL_EXPORTER_OTLP_LOGS_COMPRESSION', '"no\u2028ne"'),
            self::batchSizeWarning('OTEL_BSP_MAX_EXPORT_BATCH_SIZE', '"5\n1"'),
            self::batchSizeWarning('OTEL_BLRP_MAX_EXPORT_BATCH_SIZE', '"a\ufffdb"'),
        ], $configuration->warnings);
        foreach ($configuration->warnings as $warning) {
            $this->assertDoesNotMatchRegularExpression('/[\r\n]/', $warning);
        }
    }

    #[Test]
    public function theDeliveryWarningsComeAfterTheExistingOnes(): void
    {
        $configuration = $this->configuration([
            'OTEL_BSP_MAX_EXPORT_BATCH_SIZE' => '0',
            'OTEL_EXPORTER_OTLP_TIMEOUT' => '0',
            'OTEL_EXPORTER_OTLP_COMPRESSION' => 'zstd',
            'OTEL_EXPORTER_OTLP_HEADERS' => 'novalue',
            'OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN' => 'spans',
        ]);

        $this->assertSame([
            'OTEL_EXPORTER_OTLP_HEADERS: pair 1 is not a key=value pair, dropped.',
            'OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN: "spans" is not supported (expected one of logs, logs/dup), using logs/dup.',
            self::zeroTimeoutWarning('OTEL_EXPORTER_OTLP_TIMEOUT', '"0"'),
            self::compressionWarning('OTEL_EXPORTER_OTLP_COMPRESSION', '"zstd"'),
            self::batchSizeWarning('OTEL_BSP_MAX_EXPORT_BATCH_SIZE', '"0"'),
        ], $configuration->warnings);
    }

    #[Test]
    public function aVeryLongValueIsRefusedAndQuotedWhole(): void
    {
        $value = \str_repeat('9', 100000);
        $configuration = $this->configuration(['OTEL_EXPORTER_OTLP_TIMEOUT' => $value, 'OTEL_BLRP_MAX_EXPORT_BATCH_SIZE' => $value]);

        $this->assertSame([10000, 10000, 2048], [$configuration->tracesTimeout, $configuration->logsTimeout, $configuration->logsMaxExportBatchSize]);
        $this->assertSame([
            self::timeoutWarning('OTEL_EXPORTER_OTLP_TIMEOUT', '"' . $value . '"'),
            self::logsBatchSizeCapWarning('"' . $value . '"'),
        ], $configuration->warnings);
    }

    #[Test]
    public function aDisabledSdkReadsNoDeliveryVariable(): void
    {
        $configuration = $this->configuration([
            'OTEL_SDK_DISABLED' => 'true',
            'OTEL_EXPORTER_OTLP_TIMEOUT' => '0',
            'OTEL_EXPORTER_OTLP_TRACES_TIMEOUT' => '10s',
            'OTEL_EXPORTER_OTLP_LOGS_TIMEOUT' => '2000',
            'OTEL_EXPORTER_OTLP_COMPRESSION' => 'zstd',
            'OTEL_EXPORTER_OTLP_TRACES_COMPRESSION' => 'gzip',
            'OTEL_EXPORTER_OTLP_LOGS_COMPRESSION' => 'deflate',
            'OTEL_BSP_MAX_EXPORT_BATCH_SIZE' => '-1',
            'OTEL_BLRP_MAX_EXPORT_BATCH_SIZE' => '5000',
        ]);

        $this->assertTrue($configuration->disabled);
        $this->assertDeliveryDefaults($configuration);
        $this->assertSame([], $configuration->warnings);
    }

    #[Test]
    public function theVariablesTheDesignLeavesUnreadChangeNothing(): void
    {
        $configuration = $this->configuration([
            'OTEL_BSP_SCHEDULE_DELAY' => 'garbage',
            'OTEL_BLRP_SCHEDULE_DELAY' => '-1',
            'OTEL_BSP_EXPORT_TIMEOUT' => '1',
            'OTEL_BLRP_EXPORT_TIMEOUT' => '0',
            'OTEL_BSP_MAX_QUEUE_SIZE' => '1',
            'OTEL_BLRP_MAX_QUEUE_SIZE' => '1',
            'OTEL_EXPORTER_OTLP_PROTOCOL' => 'grpc',
        ]);

        $this->assertEquals($this->configuration([]), $configuration);
    }

    #[Test]
    public function theLogsBatchSizeCapIsTheCountOfRecordsARequestKeeps(): void
    {
        $this->assertSame(LogRecordLimits::RECORD_COUNT_LIMIT, Configuration::DEFAULT_MAX_QUEUE_SIZE);
    }

    #[Test]
    public function theDefaultsAreTheSpecificationOnes(): void
    {
        $this->assertSame(10000, Configuration::DEFAULT_TIMEOUT);
        $this->assertSame(512, Configuration::DEFAULT_MAX_EXPORT_BATCH_SIZE);
    }

    #[Test]
    public function theCompressionValuesAreNoneAndGzip(): void
    {
        $this->assertSame(['none', 'gzip'], \array_column(Compression::cases(), 'value'));
    }

    /** @param array<string, string> $env */
    private function metrics(array $env): Configuration
    {
        return $this->configuration(['OTEL_METRICS_EXPORTER' => 'otlp'] + $env);
    }

    private static function metricsExporterWarning(string $quoted): string
    {
        return \sprintf('OTEL_METRICS_EXPORTER: %s is not supported (expected one of otlp, none), using none.', $quoted);
    }

    private static function cumulativeWarning(string $quoted): string
    {
        return \sprintf('OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE: %s is not supported (a PHP request cannot keep a cumulative total), using delta.', $quoted);
    }

    private static function temporalityWarning(string $quoted): string
    {
        return \sprintf('OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE: %s is not supported (expected one of delta, lowmemory), using delta.', $quoted);
    }

    private static function exponentialHistogramWarning(string $quoted): string
    {
        return \sprintf('OTEL_EXPORTER_OTLP_METRICS_DEFAULT_HISTOGRAM_AGGREGATION: %s is not supported (only explicit buckets are implemented), using explicit_bucket_histogram.', $quoted);
    }

    private static function histogramAggregationWarning(string $quoted): string
    {
        return \sprintf('OTEL_EXPORTER_OTLP_METRICS_DEFAULT_HISTOGRAM_AGGREGATION: %s is not supported (expected one of explicit_bucket_histogram), using explicit_bucket_histogram.', $quoted);
    }

    /** @return iterable<string, array{?string, MetricsExporter, list<string>}> */
    public static function metricsExporters(): iterable
    {
        yield 'unset' => [null, MetricsExporter::None, []];
        yield 'empty' => ['', MetricsExporter::None, []];
        yield 'blank' => [" \t", MetricsExporter::None, []];
        yield 'otlp' => ['otlp', MetricsExporter::Otlp, []];
        yield 'in capitals' => ['OTLP', MetricsExporter::Otlp, []];
        yield 'in another case, with spaces' => [' Otlp ', MetricsExporter::Otlp, []];
        yield 'none' => ['none', MetricsExporter::None, []];
        yield 'prometheus' => ['prometheus', MetricsExporter::None, [self::metricsExporterWarning('"prometheus"')]];
        yield 'console' => ['console', MetricsExporter::None, [self::metricsExporterWarning('"console"')]];
        yield 'logging' => ['logging', MetricsExporter::None, [self::metricsExporterWarning('"logging"')]];
        yield 'a list of another SDK' => ['otlp,console', MetricsExporter::None, [self::metricsExporterWarning('"otlp,console"')]];
        yield 'a line break cannot forge a log line' => ["ot\nlp", MetricsExporter::None, [self::metricsExporterWarning('"ot\nlp"')]];
    }

    /** @param list<string> $warnings */
    #[Test]
    #[DataProvider('metricsExporters')]
    public function metricsAreExportedOnlyWhenOtlpIsWritten(?string $value, MetricsExporter $exporter, array $warnings): void
    {
        $configuration = $this->configuration(['OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://collector:4318'] + ($value === null ? [] : ['OTEL_METRICS_EXPORTER' => $value]));

        $this->assertSame($exporter, $configuration->metricsExporter);
        $this->assertSame($exporter === MetricsExporter::Otlp ? 'http://collector:4318/v1/metrics' : null, $configuration->metricsEndpoint);
        $this->assertSame($warnings, $configuration->warnings);
    }

    /** @return iterable<string, array{array<string, string>, ?string, ?string, ?string, list<string>}> the variables, the traces, logs and metrics endpoints, the variables warned about */
    public static function metricsEndpoints(): iterable
    {
        $metrics = 'OTEL_EXPORTER_OTLP_METRICS_ENDPOINT';
        $traces = 'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT';
        $logs = 'OTEL_EXPORTER_OTLP_LOGS_ENDPOINT';
        $generic = 'OTEL_EXPORTER_OTLP_ENDPOINT';

        yield 'the metrics variable as given' => [[$metrics => 'https://collector.test/custom?k=1'], null, null, 'https://collector.test/custom?k=1', []];
        yield 'the generic one with the metrics path' => [[$generic => 'http://collector:4318'], 'http://collector:4318/v1/traces', 'http://collector:4318/v1/logs', 'http://collector:4318/v1/metrics', []];
        yield 'the generic one with a trailing slash' => [[$generic => 'http://collector:4318/'], 'http://collector:4318/v1/traces', 'http://collector:4318/v1/logs', 'http://collector:4318/v1/metrics', []];
        yield 'the generic one with two trailing slashes' => [[$generic => 'http://collector:4318//'], 'http://collector:4318/v1/traces', 'http://collector:4318/v1/logs', 'http://collector:4318/v1/metrics', []];
        yield 'the generic one under a path' => [[$generic => 'https://in.example.com/otlp/'], 'https://in.example.com/otlp/v1/traces', 'https://in.example.com/otlp/v1/logs', 'https://in.example.com/otlp/v1/metrics', []];
        yield 'the generic one for the metrics alone' => [[$traces => 'https://traces.test/t', $logs => 'https://logs.test/l', $generic => 'http://collector:4318'], 'https://traces.test/t', 'https://logs.test/l', 'http://collector:4318/v1/metrics', []];
        yield 'the metrics variable wins over the generic one' => [[$metrics => 'https://metrics.test/m', $generic => 'https://generic.test'], 'https://generic.test/v1/traces', 'https://generic.test/v1/logs', 'https://metrics.test/m', []];
        yield 'three endpoints, each kept' => [[$metrics => 'https://metrics.test/m', $traces => 'https://traces.test/t', $logs => 'https://logs.test/l'], 'https://traces.test/t', 'https://logs.test/l', 'https://metrics.test/m', []];
        yield 'both unset' => [[], null, null, null, []];
        yield 'a whitespace-only metrics variable is unset' => [[$metrics => ' ', $generic => 'http://collector:4318'], 'http://collector:4318/v1/traces', 'http://collector:4318/v1/logs', 'http://collector:4318/v1/metrics', []];
        yield 'an invalid metrics variable does not fall back to the generic one' => [[$metrics => 'http://u:p@c/v1/metrics', $generic => 'http://collector:4318'], 'http://collector:4318/v1/traces', 'http://collector:4318/v1/logs', null, [$metrics]];
        yield 'a metrics variable that is not http' => [[$metrics => 'ftp://x/y'], null, null, null, [$metrics]];
        yield 'an invalid generic one read for the metrics alone' => [[$traces => 'https://traces.test/t', $logs => 'https://logs.test/l', $generic => 'not a url'], 'https://traces.test/t', 'https://logs.test/l', null, [$generic]];
        yield 'an invalid generic one read for two signals' => [[$traces => 'https://traces.test/t', $generic => 'not a url'], 'https://traces.test/t', null, null, [$generic]];
        yield 'an invalid generic one read for three signals' => [[$generic => 'http://u:p@collector:4318'], null, null, null, [$generic]];
        yield 'an invalid generic one unread when every signal has its own' => [[$metrics => 'https://metrics.test/m', $traces => 'https://traces.test/t', $logs => 'https://logs.test/l', $generic => 'not a url'], 'https://traces.test/t', 'https://logs.test/l', 'https://metrics.test/m', []];
    }

    /**
     * @param array<string, string> $env
     * @param list<string> $variables
     */
    #[Test]
    #[DataProvider('metricsEndpoints')]
    public function theMetricsEndpointFollowsTheRulesOfTheTwoOtherSignals(array $env, ?string $traces, ?string $logs, ?string $metrics, array $variables): void
    {
        $configuration = $this->metrics($env);

        $this->assertSame([$traces, $logs, $metrics], [$configuration->tracesEndpoint, $configuration->logsEndpoint, $configuration->metricsEndpoint]);
        $this->assertCount(\count($variables), $configuration->warnings, 'one warning, whatever the number of signals');
        foreach ($variables as $index => $variable) {
            $this->assertStringStartsWith($variable . ' ', $configuration->warnings[$index]);
        }
        foreach ($env as $value) {
            if (\trim($value) !== '') {
                $this->assertStringNotContainsString($value, \implode("\n", $configuration->warnings));
            }
        }
    }

    /** @return iterable<string, array{array<string, string>, array<string, string>, array<string, string>, array<string, string>, list<string>}> */
    public static function metricsHeaders(): iterable
    {
        $metrics = 'OTEL_EXPORTER_OTLP_METRICS_HEADERS';
        $traces = 'OTEL_EXPORTER_OTLP_TRACES_HEADERS';
        $logs = 'OTEL_EXPORTER_OTLP_LOGS_HEADERS';
        $generic = 'OTEL_EXPORTER_OTLP_HEADERS';
        $malformed = static fn (string $variable): string => $variable . ': pair 1 is not a key=value pair, dropped.';

        yield 'the metrics variable' => [[$metrics => 'm=1'], [], [], ['m' => '1'], []];
        yield 'else the generic one, for three signals' => [[$generic => 'a=1'], ['a' => '1'], ['a' => '1'], ['a' => '1'], []];
        yield 'the generic one for the metrics alone' => [[$traces => 't=1', $logs => 'l=1', $generic => 'a=1'], ['t' => '1'], ['l' => '1'], ['a' => '1'], []];
        yield 'the metrics variable wins over the generic one' => [[$metrics => 'm=1', $generic => 'a=1'], ['a' => '1'], ['a' => '1'], ['m' => '1'], []];
        yield 'both unset' => [[], [], [], [], []];
        yield 'three headers kept apart' => [[$metrics => 'm=1', $traces => 't=1', $logs => 'l=1'], ['t' => '1'], ['l' => '1'], ['m' => '1'], []];
        yield 'the other signals do not leak into the metrics' => [[$traces => 'secret=t', $logs => 'secret=l'], ['secret' => 't'], ['secret' => 'l'], [], []];
        yield 'an invalid metrics pair dropped without falling back' => [[$metrics => 'novalue', $generic => 'a=1'], ['a' => '1'], ['a' => '1'], [], [$malformed($metrics)]];
        yield 'a malformed generic pair read for the metrics alone' => [[$traces => 't=1', $logs => 'l=1', $generic => 'novalue,a=1'], ['t' => '1'], ['l' => '1'], ['a' => '1'], [$malformed($generic)]];
        yield 'a malformed generic pair warned once for two signals' => [[$traces => 't=1', $generic => 'novalue,a=1'], ['t' => '1'], ['a' => '1'], ['a' => '1'], [$malformed($generic)]];
        yield 'a malformed generic pair warned once for three signals' => [[$generic => 'novalue,a=1'], ['a' => '1'], ['a' => '1'], ['a' => '1'], [$malformed($generic)]];
        yield 'a malformed generic pair unread when every signal has its own' => [[$metrics => 'm=1', $traces => 't=1', $logs => 'l=1', $generic => 'novalue'], ['t' => '1'], ['l' => '1'], ['m' => '1'], []];
    }

    /**
     * @param array<string, string> $env
     * @param array<string, string> $traces
     * @param array<string, string> $logs
     * @param array<string, string> $metrics
     * @param list<string> $warnings
     */
    #[Test]
    #[DataProvider('metricsHeaders')]
    public function theMetricsHeadersAreTheirVariableElseTheGenericOne(array $env, array $traces, array $logs, array $metrics, array $warnings): void
    {
        $configuration = $this->metrics($env);

        $this->assertSame([$traces, $logs, $metrics], [$configuration->tracesHeaders, $configuration->logsHeaders, $configuration->metricsHeaders]);
        $this->assertSame($warnings, $configuration->warnings);
    }

    /** @return iterable<string, array{string, string, int, int, int, list<string>}> the variable, its value, the traces, logs and metrics timeouts, the warnings */
    public static function metricsTimeouts(): iterable
    {
        $variables = [
            'generic' => ['OTEL_EXPORTER_OTLP_TIMEOUT', true],
            'metrics' => ['OTEL_EXPORTER_OTLP_METRICS_TIMEOUT', false],
        ];
        foreach ($variables as $label => [$variable, $isGeneric]) {
            foreach (self::timeoutValues() as $name => [$value, $timeout, $zero]) {
                $kept = $timeout ?? 10000;
                $warnings = match (true) {
                    $zero !== null => [self::zeroTimeoutWarning($variable, $zero)],
                    $timeout === null => [self::timeoutWarning($variable, (string) \json_encode(\trim($value), \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE))],
                    default => [],
                };

                yield $label . ', ' . $name => [$variable, $value, $isGeneric ? $kept : 10000, $isGeneric ? $kept : 10000, $kept, $warnings];
            }
        }
    }

    /** @param list<string> $warnings */
    #[Test]
    #[DataProvider('metricsTimeouts')]
    public function theMetricsTimeoutFollowsTheTimeoutRules(string $variable, string $value, int $traces, int $logs, int $metrics, array $warnings): void
    {
        $configuration = $this->metrics([$variable => $value]);

        $this->assertSame([$traces, $logs, $metrics], [$configuration->tracesTimeout, $configuration->logsTimeout, $configuration->metricsTimeout]);
        $this->assertSame($warnings, $configuration->warnings);
    }

    /** @return iterable<string, array{array<string, string>, int, int, int, list<string>}> the variables, the traces, logs and metrics timeouts, the warnings */
    public static function metricsTimeoutFallbacks(): iterable
    {
        $generic = 'OTEL_EXPORTER_OTLP_TIMEOUT';
        $traces = 'OTEL_EXPORTER_OTLP_TRACES_TIMEOUT';
        $logs = 'OTEL_EXPORTER_OTLP_LOGS_TIMEOUT';
        $metrics = 'OTEL_EXPORTER_OTLP_METRICS_TIMEOUT';

        yield 'the metrics variable' => [[$metrics => '500'], 10000, 10000, 500, []];
        yield 'the generic one for three signals' => [[$generic => '4000'], 4000, 4000, 4000, []];
        yield 'the generic one for the metrics alone' => [[$generic => '4000', $traces => '2000', $logs => '3000'], 2000, 3000, 4000, []];
        yield 'the metrics one wins over the generic one' => [[$generic => '4000', $metrics => '500'], 4000, 4000, 500, []];
        yield 'both unset' => [[], 10000, 10000, 10000, []];
        yield 'empty and blank values are unset' => [[$generic => '', $metrics => " \t"], 10000, 10000, 10000, []];
        yield 'three timeouts kept apart' => [[$traces => '1000', $logs => '2000', $metrics => '3000'], 1000, 2000, 3000, []];
        yield 'an invalid metrics value does not fall back' => [[$generic => '4000', $metrics => '10s'], 4000, 4000, 10000, [self::timeoutWarning($metrics, '"10s"')]];
        yield 'a zero metrics value does not fall back' => [[$generic => '4000', $metrics => '0'], 4000, 4000, 10000, [self::zeroTimeoutWarning($metrics, '"0"')]];
        yield 'an invalid generic value used by the metrics alone' => [[$generic => '10s', $traces => '2000', $logs => '3000'], 2000, 3000, 10000, [self::timeoutWarning($generic, '"10s"')]];
        yield 'an invalid generic value used by two signals warns once' => [[$generic => '10s', $traces => '2000'], 2000, 10000, 10000, [self::timeoutWarning($generic, '"10s"')]];
        yield 'an invalid generic value used by three signals warns once' => [[$generic => '10s'], 10000, 10000, 10000, [self::timeoutWarning($generic, '"10s"')]];
        yield 'an invalid generic value unread when every signal is set' => [[$generic => '10s', $traces => '2000', $logs => '3000', $metrics => '500'], 2000, 3000, 500, []];
    }

    /**
     * @param array<string, string> $env
     * @param list<string> $warnings
     */
    #[Test]
    #[DataProvider('metricsTimeoutFallbacks')]
    public function theMetricsTimeoutFallsBackToTheGenericOneOnlyWhenUnset(array $env, int $traces, int $logs, int $metrics, array $warnings): void
    {
        $configuration = $this->metrics($env);

        $this->assertSame([$traces, $logs, $metrics], [$configuration->tracesTimeout, $configuration->logsTimeout, $configuration->metricsTimeout]);
        $this->assertSame($warnings, $configuration->warnings);
    }

    /** @return iterable<string, array{string, string, Compression, Compression, list<string>}> the variable, its value, the logs and metrics compressions, the warnings */
    public static function metricsCompressions(): iterable
    {
        $values = [
            'gzip' => ['gzip', Compression::Gzip],
            'none' => ['none', Compression::None],
            'in capitals' => ['GZIP', Compression::Gzip],
            'surrounded by spaces, mixed case' => [' Gzip ', Compression::Gzip],
            'deflate' => ['deflate', null],
            'a list' => ['gzip,none', null],
            'a line break inside' => ["gz\nip", null],
        ];
        $variables = [
            'generic' => ['OTEL_EXPORTER_OTLP_COMPRESSION', true],
            'metrics' => ['OTEL_EXPORTER_OTLP_METRICS_COMPRESSION', false],
        ];
        foreach ($variables as $label => [$variable, $isGeneric]) {
            foreach ($values as $name => [$value, $compression]) {
                $kept = $compression ?? Compression::None;
                $warnings = $compression === null ? [self::compressionWarning($variable, (string) \json_encode(\trim($value), \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE))] : [];

                yield $label . ', ' . $name => [$variable, $value, $isGeneric ? $kept : Compression::None, $kept, $warnings];
            }
        }
    }

    /** @param list<string> $warnings */
    #[Test]
    #[DataProvider('metricsCompressions')]
    public function theMetricsCompressionIsGzipOrNoneInAnyCase(string $variable, string $value, Compression $logs, Compression $metrics, array $warnings): void
    {
        $configuration = $this->metrics([$variable => $value]);

        $this->assertSame([$logs, $metrics], [$configuration->logsCompression, $configuration->metricsCompression]);
        $this->assertSame($warnings, $configuration->warnings);
    }

    /** @return iterable<string, array{array<string, string>, Compression, Compression, Compression, list<string>}> the variables, the traces, logs and metrics compressions, the warnings */
    public static function metricsCompressionFallbacks(): iterable
    {
        $generic = 'OTEL_EXPORTER_OTLP_COMPRESSION';
        $traces = 'OTEL_EXPORTER_OTLP_TRACES_COMPRESSION';
        $logs = 'OTEL_EXPORTER_OTLP_LOGS_COMPRESSION';
        $metrics = 'OTEL_EXPORTER_OTLP_METRICS_COMPRESSION';
        $none = Compression::None;
        $gzip = Compression::Gzip;

        yield 'the metrics variable' => [[$metrics => 'gzip'], $none, $none, $gzip, []];
        yield 'the generic one for three signals' => [[$generic => 'gzip'], $gzip, $gzip, $gzip, []];
        yield 'the generic one for the metrics alone' => [[$generic => 'gzip', $traces => 'none', $logs => 'none'], $none, $none, $gzip, []];
        yield 'the metrics one wins over the generic one' => [[$generic => 'gzip', $metrics => 'none'], $gzip, $gzip, $none, []];
        yield 'both unset' => [[], $none, $none, $none, []];
        yield 'an invalid metrics value does not fall back' => [[$generic => 'gzip', $metrics => 'zstd'], $gzip, $gzip, $none, [self::compressionWarning($metrics, '"zstd"')]];
        yield 'an invalid generic value used by the metrics alone' => [[$generic => 'zstd', $traces => 'gzip', $logs => 'gzip'], $gzip, $gzip, $none, [self::compressionWarning($generic, '"zstd"')]];
        yield 'an invalid generic value used by two signals warns once' => [[$generic => 'zstd', $traces => 'gzip'], $gzip, $none, $none, [self::compressionWarning($generic, '"zstd"')]];
        yield 'an invalid generic value used by three signals warns once' => [[$generic => 'zstd'], $none, $none, $none, [self::compressionWarning($generic, '"zstd"')]];
        yield 'an invalid generic value unread when every signal is set' => [[$generic => 'zstd', $traces => 'gzip', $logs => 'none', $metrics => 'gzip'], $gzip, $none, $gzip, []];
    }

    /**
     * @param array<string, string> $env
     * @param list<string> $warnings
     */
    #[Test]
    #[DataProvider('metricsCompressionFallbacks')]
    public function theMetricsCompressionFallsBackToTheGenericOneOnlyWhenUnset(array $env, Compression $traces, Compression $logs, Compression $metrics, array $warnings): void
    {
        $configuration = $this->metrics($env);

        $this->assertSame([$traces, $logs, $metrics], [$configuration->tracesCompression, $configuration->logsCompression, $configuration->metricsCompression]);
        $this->assertSame($warnings, $configuration->warnings);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function temporalityPreferences(): iterable
    {
        yield 'empty' => ['', []];
        yield 'blank' => ['  ', []];
        yield 'delta' => ['delta', []];
        yield 'lowmemory' => ['lowmemory', []];
        yield 'delta in capitals' => ['DELTA', []];
        yield 'lowmemory in another case, with spaces' => [' LowMemory ', []];
        yield 'cumulative' => ['cumulative', [self::cumulativeWarning('"cumulative"')]];
        yield 'cumulative in another case, quoted as given' => [' Cumulative ', [self::cumulativeWarning('"Cumulative"')]];
        yield 'another value' => ['deltas', [self::temporalityWarning('"deltas"')]];
        yield 'a list' => ['delta,cumulative', [self::temporalityWarning('"delta,cumulative"')]];
        yield 'a line break cannot forge a log line' => ["del\nta", [self::temporalityWarning('"del\nta"')]];
    }

    /** @param list<string> $warnings */
    #[Test]
    #[DataProvider('temporalityPreferences')]
    public function onlyDeltaIsSentAndCumulativeIsWarned(string $value, array $warnings): void
    {
        $configuration = $this->metrics(['OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE' => $value]);

        $this->assertSame($warnings, $configuration->warnings);
        $this->assertEquals($this->metrics([]), new Configuration(...[...\get_object_vars($configuration), 'warnings' => []]));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function histogramAggregations(): iterable
    {
        yield 'empty' => ['', []];
        yield 'explicit buckets' => ['explicit_bucket_histogram', []];
        yield 'explicit buckets in capitals' => [' EXPLICIT_BUCKET_HISTOGRAM ', []];
        yield 'exponential buckets' => ['base2_exponential_bucket_histogram', [self::exponentialHistogramWarning('"base2_exponential_bucket_histogram"')]];
        yield 'exponential buckets in another case, quoted as given' => ['Base2_Exponential_Bucket_Histogram', [self::exponentialHistogramWarning('"Base2_Exponential_Bucket_Histogram"')]];
        yield 'another value' => ['sum', [self::histogramAggregationWarning('"sum"')]];
    }

    /** @param list<string> $warnings */
    #[Test]
    #[DataProvider('histogramAggregations')]
    public function onlyExplicitBucketsAreSentAndExponentialOnesAreWarned(string $value, array $warnings): void
    {
        $configuration = $this->metrics(['OTEL_EXPORTER_OTLP_METRICS_DEFAULT_HISTOGRAM_AGGREGATION' => $value]);

        $this->assertSame($warnings, $configuration->warnings);
        $this->assertEquals($this->metrics([]), new Configuration(...[...\get_object_vars($configuration), 'warnings' => []]));
    }

    /** @return array<string, string> every metrics variable but the exporter, each invalid */
    private function invalidMetricsVariables(): array
    {
        return [
            'OTEL_EXPORTER_OTLP_METRICS_ENDPOINT' => 'not a url',
            'OTEL_EXPORTER_OTLP_METRICS_HEADERS' => 'novalue',
            'OTEL_EXPORTER_OTLP_METRICS_TIMEOUT' => '0',
            'OTEL_EXPORTER_OTLP_METRICS_COMPRESSION' => 'zstd',
            'OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE' => 'cumulative',
            'OTEL_EXPORTER_OTLP_METRICS_DEFAULT_HISTOGRAM_AGGREGATION' => 'base2_exponential_bucket_histogram',
        ];
    }

    /** @return iterable<string, array{array<string, string>, list<string>}> the exporter variable, its warnings */
    public static function metricsOff(): iterable
    {
        yield 'unset' => [[], []];
        yield 'none' => [['OTEL_METRICS_EXPORTER' => 'none'], []];
        yield 'an unsupported value' => [['OTEL_METRICS_EXPORTER' => 'prometheus'], [self::metricsExporterWarning('"prometheus"')]];
    }

    /**
     * @param array<string, string> $exporter
     * @param list<string> $warnings
     */
    #[Test]
    #[DataProvider('metricsOff')]
    public function withMetricsOffNoOtherMetricsVariableIsRead(array $exporter, array $warnings): void
    {
        $valid = [
            'OTEL_EXPORTER_OTLP_METRICS_ENDPOINT' => 'https://metrics.test/m',
            'OTEL_EXPORTER_OTLP_METRICS_HEADERS' => 'm=1',
            'OTEL_EXPORTER_OTLP_METRICS_TIMEOUT' => '500',
            'OTEL_EXPORTER_OTLP_METRICS_COMPRESSION' => 'gzip',
            'OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE' => 'delta',
            'OTEL_EXPORTER_OTLP_METRICS_DEFAULT_HISTOGRAM_AGGREGATION' => 'explicit_bucket_histogram',
        ];
        $baseline = $this->configuration($exporter);

        foreach ([$valid, $this->invalidMetricsVariables()] as $variables) {
            $configuration = $this->configuration($exporter + $variables);

            $this->assertEquals($baseline, $configuration);
            $this->assertSame(MetricsExporter::None, $configuration->metricsExporter);
            $this->assertSame([null, [], 10000, Compression::None], [$configuration->metricsEndpoint, $configuration->metricsHeaders, $configuration->metricsTimeout, $configuration->metricsCompression]);
            $this->assertSame($warnings, $configuration->warnings);
        }
    }

    /**
     * @param array<string, string> $env
     * @return list<string> the variables read, in order, each time it is read
     */
    private function namesRead(array $env): array
    {
        $names = [];
        Configuration::fromEnvironment(static function (string $name) use ($env, &$names): ?string {
            $names[] = $name;

            return $env[$name] ?? null;
        });

        return $names;
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function environmentsWithMetricsOff(): iterable
    {
        $signals = [
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => 'https://traces.test/t',
            'OTEL_EXPORTER_OTLP_LOGS_ENDPOINT' => 'https://logs.test/l',
            'OTEL_EXPORTER_OTLP_TRACES_HEADERS' => 't=1',
            'OTEL_EXPORTER_OTLP_LOGS_HEADERS' => 'l=1',
            'OTEL_EXPORTER_OTLP_TRACES_TIMEOUT' => '1000',
            'OTEL_EXPORTER_OTLP_LOGS_TIMEOUT' => '2000',
            'OTEL_EXPORTER_OTLP_TRACES_COMPRESSION' => 'gzip',
            'OTEL_EXPORTER_OTLP_LOGS_COMPRESSION' => 'gzip',
        ];

        yield 'nothing set' => [[]];
        yield 'every signal with its own values' => [$signals];
        yield 'every signal with its own values, metrics none' => [$signals + ['OTEL_METRICS_EXPORTER' => 'none']];
        yield 'every signal with its own values, metrics unsupported' => [$signals + ['OTEL_METRICS_EXPORTER' => 'prometheus']];
    }

    /** @param array<string, string> $env */
    #[Test]
    #[DataProvider('environmentsWithMetricsOff')]
    public function withMetricsOffTheGenericVariablesAreReadOnlyForTheTwoOtherSignals(array $env): void
    {
        $names = $this->namesRead($env + $this->invalidMetricsVariables() + ['OTEL_EXPORTER_OTLP_ENDPOINT' => 'not a url']);
        $metricsNames = \array_values(\array_filter($names, static fn (string $name): bool => \str_contains($name, 'METRIC')));
        $genericNames = \array_intersect($names, ['OTEL_EXPORTER_OTLP_ENDPOINT', 'OTEL_EXPORTER_OTLP_HEADERS', 'OTEL_EXPORTER_OTLP_TIMEOUT', 'OTEL_EXPORTER_OTLP_COMPRESSION']);

        $this->assertSame(['OTEL_METRICS_EXPORTER'], $metricsNames);
        $this->assertCount($env === [] ? 4 : 0, $genericNames);
    }

    #[Test]
    public function eachGenericVariableIsReadOnceForThreeSignals(): void
    {
        $names = $this->namesRead(['OTEL_METRICS_EXPORTER' => 'otlp', 'OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://collector:4318', 'OTEL_EXPORTER_OTLP_HEADERS' => 'a=1', 'OTEL_EXPORTER_OTLP_TIMEOUT' => '500', 'OTEL_EXPORTER_OTLP_COMPRESSION' => 'gzip']);
        $counts = \array_count_values($names);

        foreach (['OTEL_EXPORTER_OTLP_ENDPOINT', 'OTEL_EXPORTER_OTLP_HEADERS', 'OTEL_EXPORTER_OTLP_TIMEOUT', 'OTEL_EXPORTER_OTLP_COMPRESSION'] as $name) {
            $this->assertSame(1, $counts[$name] ?? 0, $name);
        }
    }

    #[Test]
    public function theGenericVariablesAreReadForTheMetricsAloneOnlyWhenTheyAreOn(): void
    {
        $own = [
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => 'https://traces.test/t',
            'OTEL_EXPORTER_OTLP_LOGS_ENDPOINT' => 'https://logs.test/l',
            'OTEL_EXPORTER_OTLP_TRACES_HEADERS' => 't=1',
            'OTEL_EXPORTER_OTLP_LOGS_HEADERS' => 'l=1',
            'OTEL_EXPORTER_OTLP_TRACES_TIMEOUT' => '1000',
            'OTEL_EXPORTER_OTLP_LOGS_TIMEOUT' => '2000',
            'OTEL_EXPORTER_OTLP_TRACES_COMPRESSION' => 'gzip',
            'OTEL_EXPORTER_OTLP_LOGS_COMPRESSION' => 'gzip',
        ];
        $generic = ['OTEL_EXPORTER_OTLP_ENDPOINT', 'OTEL_EXPORTER_OTLP_HEADERS', 'OTEL_EXPORTER_OTLP_TIMEOUT', 'OTEL_EXPORTER_OTLP_COMPRESSION'];

        $this->assertSame([], \array_values(\array_intersect($this->namesRead($own), $generic)));
        $this->assertSame($generic, \array_values(\array_intersect($this->namesRead($own + ['OTEL_METRICS_EXPORTER' => 'otlp']), $generic)));
    }

    #[Test]
    public function theMetricsWarningsComeAfterTheExistingOnes(): void
    {
        $configuration = $this->configuration([
            'OTEL_METRICS_EXPORTER' => 'otlp',
            'OTEL_EXPORTER_OTLP_METRICS_HEADERS' => "no\nvalue",
            'OTEL_EXPORTER_OTLP_METRICS_TIMEOUT' => '0',
            'OTEL_EXPORTER_OTLP_METRICS_COMPRESSION' => "zs\ntd",
            'OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE' => "Cumu\nlative",
            'OTEL_EXPORTER_OTLP_METRICS_DEFAULT_HISTOGRAM_AGGREGATION' => 'base2_exponential_bucket_histogram',
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => 'https://traces.test/t',
            'OTEL_EXPORTER_OTLP_LOGS_ENDPOINT' => 'https://logs.test/l',
            'OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://c:4318#f',
            'OTEL_BSP_MAX_EXPORT_BATCH_SIZE' => '0',
            'OTEL_EXPORTER_OTLP_TIMEOUT' => '0',
            'OTEL_EXPORTER_OTLP_HEADERS' => 'novalue',
            'OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN' => 'spans',
        ]);

        $this->assertSame([
            'OTEL_EXPORTER_OTLP_HEADERS: pair 1 is not a key=value pair, dropped.',
            'OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN: "spans" is not supported (expected one of logs, logs/dup), using logs/dup.',
            self::zeroTimeoutWarning('OTEL_EXPORTER_OTLP_TIMEOUT', '"0"'),
            self::batchSizeWarning('OTEL_BSP_MAX_EXPORT_BATCH_SIZE', '"0"'),
            'OTEL_EXPORTER_OTLP_ENDPOINT must not carry a query or a fragment, the signal paths are appended to it; no endpoint is taken from it.',
            'OTEL_EXPORTER_OTLP_METRICS_HEADERS: pair 1 is not a key=value pair, dropped.',
            self::zeroTimeoutWarning('OTEL_EXPORTER_OTLP_METRICS_TIMEOUT', '"0"'),
            self::compressionWarning('OTEL_EXPORTER_OTLP_METRICS_COMPRESSION', '"zs\ntd"'),
            self::temporalityWarning('"Cumu\nlative"'),
            self::exponentialHistogramWarning('"base2_exponential_bucket_histogram"'),
        ], $configuration->warnings);
        foreach ($configuration->warnings as $warning) {
            $this->assertDoesNotMatchRegularExpression('/[\r\n]/', $warning);
        }
    }

    #[Test]
    public function anUnsupportedMetricsExporterIsTheLastWarning(): void
    {
        $env = [
            'OTEL_BLRP_MAX_EXPORT_BATCH_SIZE' => '5000',
            'OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://c:4318#f',
            'OTEL_TRACES_SAMPLER' => 'coin_flip',
        ];
        $before = $this->configuration($env)->warnings;

        $this->assertSame([...$before, self::metricsExporterWarning('"prometheus"')], $this->configuration($env + ['OTEL_METRICS_EXPORTER' => 'prometheus'])->warnings);
        $this->assertCount(3, $before);
    }

    #[Test]
    public function aGenericWarningKeepsItsPlaceWhenTheMetricsFallBackToo(): void
    {
        $env = [
            'OTEL_EXPORTER_OTLP_ENDPOINT' => 'not a url',
            'OTEL_EXPORTER_OTLP_HEADERS' => 'novalue',
            'OTEL_EXPORTER_OTLP_TIMEOUT' => '0',
            'OTEL_EXPORTER_OTLP_COMPRESSION' => 'zstd',
            'OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN' => 'spans',
        ];

        $this->assertSame($this->configuration($env)->warnings, $this->metrics($env)->warnings);
        $this->assertCount(5, $this->metrics($env)->warnings);
    }

    #[Test]
    public function aDisabledSdkReadsNoMetricsVariable(): void
    {
        $configuration = $this->configuration(['OTEL_SDK_DISABLED' => 'true', 'OTEL_METRICS_EXPORTER' => 'otlp', 'OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://collector:4318'] + $this->invalidMetricsVariables());

        $this->assertTrue($configuration->disabled);
        $this->assertSame([MetricsExporter::None, null], [$configuration->metricsExporter, $configuration->metricsEndpoint]);
        $this->assertSame([], $configuration->warnings);
        $this->assertSame(['OTEL_SDK_DISABLED'], $this->namesRead(['OTEL_SDK_DISABLED' => 'true', 'OTEL_METRICS_EXPORTER' => 'otlp']));
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function metricsExporterStates(): iterable
    {
        yield 'metrics off' => [[]];
        yield 'metrics on' => [['OTEL_METRICS_EXPORTER' => 'otlp']];
    }

    /** @param array<string, string> $exporter */
    #[Test]
    #[DataProvider('metricsExporterStates')]
    public function theMetricsVariablesTheDesignLeavesUnreadChangeNothing(array $exporter): void
    {
        $configuration = $this->configuration($exporter + [
            'OTEL_METRIC_EXPORT_INTERVAL' => 'garbage',
            'OTEL_METRIC_EXPORT_TIMEOUT' => '0',
            'OTEL_METRICS_EXEMPLAR_FILTER' => 'nope',
            'OTEL_EXPORTER_PROMETHEUS_HOST' => 'x y',
            'OTEL_EXPORTER_PROMETHEUS_PORT' => '-1',
            'OTEL_EXPORTER_OTLP_METRICS_PROTOCOL' => 'grpc',
            'OTEL_EXPORTER_OTLP_METRICS_CERTIFICATE' => '/nope',
            'OTEL_EXPORTER_OTLP_METRICS_CLIENT_KEY' => '/nope',
            'OTEL_EXPORTER_OTLP_METRICS_CLIENT_CERTIFICATE' => '/nope',
        ]);

        $this->assertEquals($this->configuration($exporter), $configuration);
        $this->assertSame([], $configuration->warnings);
    }

    #[Test]
    public function theMetricsExporterValuesAreOtlpAndNone(): void
    {
        $this->assertSame(['otlp', 'none'], \array_column(MetricsExporter::cases(), 'value'));
    }
}
