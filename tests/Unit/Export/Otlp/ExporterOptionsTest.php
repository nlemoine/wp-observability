<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Export\Otlp;

use n5s\WpObservability\Configuration\Configuration;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Export\Otlp\ExporterOptions;
use n5s\WpObservability\Export\Otlp\PsrTransport;
use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Export\Otlp\TransportFactoryInterface;
use n5s\WpObservability\Export\Otlp\TransportInterface;
use n5s\WpObservability\Export\Otlp\TransportParams;
use n5s\WpObservability\Tests\Support\RecordingTransportFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The rules of what a boot exports, each proven with the facts it reads: which signals have an endpoint and a
 * transport, the half-configured lines, gzip and zlib, the retries, and what each transport is given.
 */
final class ExporterOptionsTest extends TestCase
{
    private const string ENDPOINT = 'http://collector.test:4318';

    private const string ENDPOINT_WITHOUT_CLIENT = 'An OTLP endpoint is set but no HTTP client was given (Bootstrap::withHttpClient()); nothing will be exported.';

    private const string CLIENT_WITHOUT_ENDPOINT = 'An HTTP client was given but no OTLP endpoint is set (OTEL_EXPORTER_OTLP_ENDPOINT, or a signal\'s own); nothing will be exported.';

    private const string SPOOL_WITHOUT_ENDPOINT = 'A spool was given (Bootstrap::withSpool()) but no OTLP endpoint is set (OTEL_EXPORTER_OTLP_ENDPOINT, or a signal\'s own); nothing will be exported.';

    private const string METRICS_WITHOUT_ENDPOINT = 'OTEL_METRICS_EXPORTER=otlp is ignored: no valid metrics endpoint is set (OTEL_EXPORTER_OTLP_METRICS_ENDPOINT, or OTEL_EXPORTER_OTLP_ENDPOINT), so no metric is exported.';

    private const string COMPRESSION_WITHOUT_ZLIB = 'OTEL_EXPORTER_OTLP_COMPRESSION=gzip (or a signal\'s own) is ignored: the zlib extension is not loaded, so the exports leave uncompressed.';

    private const array GENERIC = ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT];

    private const array TRACES = ['OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => self::ENDPOINT . '/v1/traces'];

    private const array LOGS = ['OTEL_EXPORTER_OTLP_LOGS_ENDPOINT' => self::ENDPOINT . '/v1/logs'];

    private const array METRICS = ['OTEL_EXPORTER_OTLP_METRICS_ENDPOINT' => self::ENDPOINT . '/v1/metrics'];

    private const array METRICS_ON = ['OTEL_METRICS_EXPORTER' => 'otlp'];

    private const array OTHERS_OFF = ['OTEL_TRACES_EXPORTER' => 'none', 'OTEL_LOGS_EXPORTER' => 'none'];

    /** @param array<string, string> $variables */
    private function configuration(array $variables): Configuration
    {
        return Configuration::fromEnvironment(static fn (string $name): ?string => $variables[$name] ?? null);
    }

    /**
     * The module over these variables; zlib present unless said otherwise.
     *
     * @param array<string, string> $variables
     */
    private function options(array $variables, bool $hasClient = true, bool $hasSpool = false, bool $hasZlib = true): ExporterOptions
    {
        return new ExporterOptions($this->configuration($variables), $hasClient, $hasSpool, static fn (string $name): bool => $hasZlib && $name === 'gzencode');
    }

    /**
     * What a sender asks the module for, one signal at a time.
     *
     * @return array<string, TransportInterface> the transports given, by signal value, for the signals that have one
     */
    private function transports(ExporterOptions $options, TransportFactoryInterface $factory): array
    {
        $transports = [];
        foreach (Signal::cases() as $signal) {
            $transport = $options->createTransport($signal, $factory);
            if ($transport instanceof TransportInterface) {
                $transports[$signal->value] = $transport;
            }
        }

        return $transports;
    }

    /** @return list<bool> the answer for traces, logs, metrics */
    private function bySignal(\Closure $answer): array
    {
        return \array_map($answer, Signal::cases());
    }

    /**
     * @return iterable<string, array{array<string, string>, list<bool>}> the variables, which of traces, logs and metrics
     *                                                                     are on with an endpoint
     */
    public static function endpoints(): iterable
    {
        yield 'nothing' => [[], [false, false, false]];
        yield 'the generic endpoint' => [self::GENERIC, [true, true, false]];
        yield 'the generic endpoint, metrics on' => [self::GENERIC + self::METRICS_ON, [true, true, true]];
        yield 'a traces endpoint alone' => [self::TRACES, [true, false, false]];
        yield 'a logs endpoint alone' => [self::LOGS, [false, true, false]];
        yield 'an endpoint for each signal' => [self::TRACES + self::LOGS + self::METRICS + self::METRICS_ON, [true, true, true]];
        yield 'the logs exporter off' => [self::GENERIC + ['OTEL_LOGS_EXPORTER' => 'none'], [true, false, false]];
        yield 'the traces exporter off' => [self::GENERIC + ['OTEL_TRACES_EXPORTER' => 'none'], [false, true, false]];
        yield 'both exporters off' => [self::GENERIC + self::OTHERS_OFF, [false, false, false]];
        yield 'both off, without an endpoint' => [self::OTHERS_OFF, [false, false, false]];
        yield 'both off, metrics on with the generic endpoint' => [self::GENERIC + self::OTHERS_OFF + self::METRICS_ON, [false, false, true]];
        yield 'a metrics endpoint alone, metrics on' => [self::METRICS + self::METRICS_ON, [false, false, true]];
        yield 'a metrics endpoint alone, metrics on, the others off' => [self::METRICS + self::METRICS_ON + self::OTHERS_OFF, [false, false, true]];
        yield 'a metrics endpoint alone, metrics off' => [self::METRICS, [false, false, false]];
        yield 'the generic endpoint, metrics off by name' => [self::GENERIC + ['OTEL_METRICS_EXPORTER' => 'none'], [true, true, false]];
        yield 'metrics on, no endpoint' => [self::METRICS_ON, [false, false, false]];
        yield 'metrics on, a traces endpoint only' => [self::TRACES + self::METRICS_ON, [true, false, false]];
        yield 'metrics on, an invalid metrics endpoint next to a traces one' => [self::TRACES + self::METRICS_ON + ['OTEL_EXPORTER_OTLP_METRICS_ENDPOINT' => 'collector:4318'], [true, false, false]];
    }

    /**
     * A signal has an endpoint when it is on and one is set, client or not; a transport when a client was given too.
     *
     * @param array<string, string> $variables
     * @param list<bool> $endpoints
     */
    #[Test]
    #[DataProvider('endpoints')]
    public function aSignalHasATransportWhenItHasAnEndpointAndAClientWasGiven(array $variables, array $endpoints): void
    {
        $withClient = $this->options($variables);
        $withoutClient = $this->options($variables, hasClient: false);

        $this->assertSame($endpoints, $this->bySignal($withClient->hasEndpoint(...)));
        $this->assertSame($endpoints, $this->bySignal($withClient->hasTransport(...)));
        $this->assertSame(\in_array(true, $endpoints, true), $withClient->isEnabled());
        $this->assertSame($endpoints, $this->bySignal($withoutClient->hasEndpoint(...)), 'an endpoint is the configuration\'s');
        $this->assertSame([false, false, false], $this->bySignal($withoutClient->hasTransport(...)));
        $this->assertFalse($withoutClient->isEnabled());
    }

    /**
     * @return iterable<string, array{array<string, string>, bool, bool, list<string>}> the variables, a client, a spool,
     *                                                                                   the lines
     */
    public static function halfConfigured(): iterable
    {
        yield 'an endpoint for both signals, no client' => [self::GENERIC, false, false, [self::ENDPOINT_WITHOUT_CLIENT]];
        yield 'an endpoint for each signal, no client' => [self::TRACES + self::LOGS, false, false, [self::ENDPOINT_WITHOUT_CLIENT]];
        yield 'a logs endpoint alone, no client' => [self::LOGS, false, false, [self::ENDPOINT_WITHOUT_CLIENT]];
        yield 'a client, no endpoint' => [[], true, false, [self::CLIENT_WITHOUT_ENDPOINT]];
        yield 'a client, no endpoint, the traces exporter off' => [['OTEL_TRACES_EXPORTER' => 'none'], true, false, [self::CLIENT_WITHOUT_ENDPOINT]];
        yield 'a client, both signals off' => [self::OTHERS_OFF, true, false, []];
        yield 'a client, both signals off, an endpoint' => [self::GENERIC + self::OTHERS_OFF, true, false, []];
        yield 'neither an endpoint nor a client' => [[], false, false, []];
        yield 'an endpoint and a client' => [self::GENERIC, true, false, []];
        yield 'a signal left without an endpoint next to one that has it' => [self::TRACES, true, false, []];
        yield 'the traces off, the logs with an endpoint' => [self::LOGS + ['OTEL_TRACES_EXPORTER' => 'none'], true, false, []];
        yield 'metrics on, no endpoint, no client' => [self::METRICS_ON, false, false, [self::METRICS_WITHOUT_ENDPOINT]];
        yield 'metrics on, no endpoint, a client' => [self::METRICS_ON, true, false, [self::CLIENT_WITHOUT_ENDPOINT]];
        yield 'metrics on, no endpoint, a client, the others off' => [self::METRICS_ON + self::OTHERS_OFF, true, false, [self::CLIENT_WITHOUT_ENDPOINT]];
        yield 'metrics on, no endpoint, no client, the others off' => [self::METRICS_ON + self::OTHERS_OFF, false, false, [self::METRICS_WITHOUT_ENDPOINT]];
        yield 'metrics on, a traces endpoint only, a client' => [self::METRICS_ON + self::TRACES, true, false, [self::METRICS_WITHOUT_ENDPOINT]];
        yield 'metrics on, a traces endpoint only, no client' => [self::METRICS_ON + self::TRACES, false, false, [self::ENDPOINT_WITHOUT_CLIENT]];
        yield 'metrics on, a metrics endpoint only, no client' => [self::METRICS_ON + self::METRICS, false, false, [self::ENDPOINT_WITHOUT_CLIENT]];
        yield 'metrics on, a metrics endpoint only, no client, the others off' => [self::METRICS_ON + self::OTHERS_OFF + self::METRICS, false, false, [self::ENDPOINT_WITHOUT_CLIENT]];
        yield 'metrics on, an invalid metrics endpoint next to a traces one, a client' => [self::METRICS_ON + self::TRACES + ['OTEL_EXPORTER_OTLP_METRICS_ENDPOINT' => 'collector:4318'], true, false, [self::METRICS_WITHOUT_ENDPOINT]];
        yield 'metrics on, a metrics endpoint alone, a client' => [self::METRICS_ON + self::METRICS, true, false, []];
        yield 'metrics on, a metrics endpoint alone, a client, the others off' => [self::METRICS_ON + self::METRICS + self::OTHERS_OFF, true, false, []];
        // Metrics off: their endpoint is not even read, so it is no endpoint for the client.
        yield 'metrics off, a metrics endpoint only, a client' => [self::METRICS, true, false, [self::CLIENT_WITHOUT_ENDPOINT]];
        yield 'metrics off, a metrics endpoint only, a client, the others off' => [self::OTHERS_OFF + self::METRICS, true, false, []];
        yield 'a spool, neither an endpoint nor a client' => [[], false, true, [self::SPOOL_WITHOUT_ENDPOINT]];
        yield 'a spool, neither, metrics on' => [self::METRICS_ON, false, true, [self::SPOOL_WITHOUT_ENDPOINT, self::METRICS_WITHOUT_ENDPOINT]];
        yield 'a spool, a client and no endpoint' => [[], true, true, [self::CLIENT_WITHOUT_ENDPOINT]];
        yield 'a spool, an endpoint and no client' => [self::GENERIC, false, true, [self::ENDPOINT_WITHOUT_CLIENT]];
        yield 'a spool, every signal off' => [self::OTHERS_OFF, false, true, []];
        yield 'a spool, an endpoint and a client' => [self::GENERIC, true, true, []];
        yield 'a spool, metrics on, a traces endpoint, a client' => [self::METRICS_ON + self::TRACES, true, true, [self::METRICS_WITHOUT_ENDPOINT]];
    }

    /**
     * Each half-configured case said once, in order, whatever the number of signals: an endpoint without a client, a
     * client while no signal that is on has an endpoint, a spool in that case without a client, metrics asked for
     * without an endpoint when neither of the first two lines said it.
     *
     * @param array<string, string> $variables
     * @param list<string> $lines
     */
    #[Test]
    #[DataProvider('halfConfigured')]
    public function eachHalfConfiguredExportIsOneLine(array $variables, bool $hasClient, bool $hasSpool, array $lines): void
    {
        $options = $this->options($variables, $hasClient, $hasSpool);

        $this->assertSame($lines, $options->warnings);
        $this->assertNull($options->compressionWarning);
    }

    /**
     * @return iterable<string, array{array<string, string>, bool, array<string, bool>, bool}> the variables, zlib, the
     *                                                                                          gzip flag by signal
     *                                                                                          that has a transport,
     *                                                                                          whether the zlib line is
     *                                                                                          said
     */
    public static function compressions(): iterable
    {
        yield 'none asked' => [[], true, ['traces' => false, 'logs' => false], false];
        yield 'none, said' => [['OTEL_EXPORTER_OTLP_COMPRESSION' => 'none'], true, ['traces' => false, 'logs' => false], false];
        yield 'the generic variable' => [['OTEL_EXPORTER_OTLP_COMPRESSION' => 'gzip'], true, ['traces' => true, 'logs' => true], false];
        yield 'the traces alone' => [['OTEL_EXPORTER_OTLP_TRACES_COMPRESSION' => 'gzip'], true, ['traces' => true, 'logs' => false], false];
        yield 'the logs alone' => [['OTEL_EXPORTER_OTLP_LOGS_COMPRESSION' => 'gzip'], true, ['traces' => false, 'logs' => true], false];
        yield 'the generic one, the traces turning it off' => [['OTEL_EXPORTER_OTLP_COMPRESSION' => 'gzip', 'OTEL_EXPORTER_OTLP_TRACES_COMPRESSION' => 'none'], true, ['traces' => false, 'logs' => true], false];
        yield 'the metrics alone' => [self::METRICS_ON + ['OTEL_EXPORTER_OTLP_METRICS_COMPRESSION' => 'gzip'], true, ['traces' => false, 'logs' => false, 'metrics' => true], false];
        yield 'the generic variable, metrics on' => [self::METRICS_ON + ['OTEL_EXPORTER_OTLP_COMPRESSION' => 'gzip'], true, ['traces' => true, 'logs' => true, 'metrics' => true], false];
        yield 'the generic one, the metrics turning it off' => [self::METRICS_ON + ['OTEL_EXPORTER_OTLP_COMPRESSION' => 'gzip', 'OTEL_EXPORTER_OTLP_METRICS_COMPRESSION' => 'none'], true, ['traces' => true, 'logs' => true, 'metrics' => false], false];
        yield 'both asked, no zlib' => [['OTEL_EXPORTER_OTLP_LOGS_COMPRESSION' => 'gzip', 'OTEL_EXPORTER_OTLP_TRACES_COMPRESSION' => 'gzip'], false, ['traces' => false, 'logs' => false], true];
        yield 'the logs alone, no zlib' => [['OTEL_EXPORTER_OTLP_LOGS_COMPRESSION' => 'gzip'], false, ['traces' => false, 'logs' => false], true];
        yield 'the metrics alone, no zlib' => [self::METRICS_ON + ['OTEL_EXPORTER_OTLP_METRICS_COMPRESSION' => 'gzip'], false, ['traces' => false, 'logs' => false, 'metrics' => false], true];
        yield 'none asked, no zlib' => [[], false, ['traces' => false, 'logs' => false], false];
        yield 'gzip for the logs, the logs exporter off, no zlib' => [['OTEL_LOGS_EXPORTER' => 'none', 'OTEL_EXPORTER_OTLP_LOGS_COMPRESSION' => 'gzip'], false, ['traces' => false], false];
        yield 'gzip for the traces, the traces exporter off, no zlib' => [['OTEL_TRACES_EXPORTER' => 'none', 'OTEL_EXPORTER_OTLP_TRACES_COMPRESSION' => 'gzip'], false, ['logs' => false], false];
        yield 'gzip for the metrics, metrics off, no zlib' => [['OTEL_EXPORTER_OTLP_METRICS_COMPRESSION' => 'gzip'], false, ['traces' => false, 'logs' => false], false];
    }

    /**
     * Each signal's bodies leave gzipped as its variable asks; without zlib, one line, which names no signal, and no
     * compression for any. Over the generic endpoint and a client.
     *
     * @param array<string, string> $variables
     * @param array<string, bool> $expected
     */
    #[Test]
    #[DataProvider('compressions')]
    public function eachSignalsCompressionReachesItsTransportWhileZlibExists(array $variables, bool $hasZlib, array $expected, bool $isSaid): void
    {
        $factory = new RecordingTransportFactory();
        $options = $this->options($variables + self::GENERIC, hasZlib: $hasZlib);

        $this->transports($options, $factory);

        $this->assertSame($expected, \array_column(\array_map(static fn (array $created): array => [$created['signal']->value, $created['compression']], $factory->created), 1, 0));
        $this->assertSame($isSaid ? self::COMPRESSION_WITHOUT_ZLIB : null, $options->compressionWarning);
        $this->assertSame([], $options->warnings);
    }

    /**
     * @return iterable<string, array{array<string, string>, bool, list<string>}> the variables, a client, the functions
     *                                                                            asked for
     */
    public static function probes(): iterable
    {
        yield 'no compression' => [self::GENERIC, true, []];
        yield 'gzip for the logs, the logs exporter off' => [self::GENERIC + ['OTEL_LOGS_EXPORTER' => 'none', 'OTEL_EXPORTER_OTLP_LOGS_COMPRESSION' => 'gzip'], true, []];
        yield 'gzip for the traces, the traces exporter off' => [self::GENERIC + ['OTEL_TRACES_EXPORTER' => 'none', 'OTEL_EXPORTER_OTLP_TRACES_COMPRESSION' => 'gzip'], true, []];
        yield 'gzip for the logs, which have no endpoint' => [self::TRACES + ['OTEL_EXPORTER_OTLP_LOGS_COMPRESSION' => 'gzip'], true, []];
        yield 'gzip for the metrics, metrics off' => [self::GENERIC + ['OTEL_EXPORTER_OTLP_METRICS_COMPRESSION' => 'gzip'], true, []];
        yield 'gzip for the metrics, which have no endpoint' => [self::TRACES + self::METRICS_ON + ['OTEL_EXPORTER_OTLP_METRICS_COMPRESSION' => 'gzip'], true, []];
        yield 'gzip asked, no client' => [self::GENERIC + ['OTEL_EXPORTER_OTLP_COMPRESSION' => 'gzip'], false, []];
        yield 'gzip for every signal' => [self::GENERIC + self::METRICS_ON + ['OTEL_EXPORTER_OTLP_COMPRESSION' => 'gzip'], true, ['gzencode']];
        yield 'gzip for the metrics alone' => [self::GENERIC + self::METRICS_ON + ['OTEL_EXPORTER_OTLP_METRICS_COMPRESSION' => 'gzip'], true, ['gzencode']];
    }

    /**
     * zlib is looked for only when a signal that has a transport asks for gzip, and then once for every signal; the
     * module asks for nothing else.
     *
     * @param array<string, string> $variables
     * @param list<string> $asked
     */
    #[Test]
    #[DataProvider('probes')]
    public function zlibIsLookedForOnceAndOnlyWhenASignalWithATransportAsksForGzip(array $variables, bool $hasClient, array $asked): void
    {
        $calls = [];

        new ExporterOptions($this->configuration($variables), $hasClient, false, static function (string $name) use (&$calls): bool {
            $calls[] = $name;

            return false;
        });

        $this->assertSame($asked, $calls);
    }

    /** @return iterable<string, array{bool, bool, list<string>, int}> an HTTP request, the finish call, the finish functions, the retries */
    public static function retries(): iterable
    {
        $retries = PsrTransport::DEFAULT_MAX_RETRIES;

        yield 'a web request, PHP-FPM' => [true, true, ['fastcgi_finish_request'], $retries];
        yield 'a web request, LiteSpeed' => [true, true, ['litespeed_finish_request'], $retries];
        yield 'a web request, both functions' => [true, true, ['fastcgi_finish_request', 'litespeed_finish_request'], $retries];
        yield 'a web request, no finish function (mod_php, CGI, the built-in server)' => [true, true, [], 0];
        yield 'a web request, PHP-FPM, the finish call turned off' => [true, false, ['fastcgi_finish_request'], 0];
        yield 'a web request, LiteSpeed, the finish call turned off' => [true, false, ['litespeed_finish_request'], 0];
        yield 'a web request, turned off and no function' => [true, false, [], 0];
        yield 'a script run from a shell or a WP-CLI run' => [false, true, [], $retries];
        yield 'the same, PHP-FPM\'s function defined' => [false, true, ['fastcgi_finish_request'], $retries];
        yield 'the same, LiteSpeed\'s function defined' => [false, true, ['litespeed_finish_request'], $retries];
        yield 'the same, the finish call turned off' => [false, false, [], $retries];
        yield 'the same, turned off, a function defined' => [false, false, ['fastcgi_finish_request'], $retries];
    }

    /**
     * The export retries only where no visitor waits for it: a boot that serves no HTTP request, or a web request whose
     * response is handed over, the finish call on and either finish function there.
     *
     * @param list<string> $functions
     */
    #[Test]
    #[DataProvider('retries')]
    public function theRetriesAreSpentOnlyWhereNoVisitorWaits(bool $isHttpRequest, bool $fastcgiFinishRequest, array $functions, int $retries): void
    {
        $this->assertSame($retries, ExporterOptions::maxRetries($isHttpRequest, $fastcgiFinishRequest, static fn (string $name): bool => \in_array($name, $functions, true)));
    }

    #[Test]
    public function eachTransportGetsItsSignalsOwnSettingsInTheOrderTracesLogsMetrics(): void
    {
        $factory = new RecordingTransportFactory();
        $options = $this->options(self::METRICS_ON + [
            'OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT,
            'OTEL_EXPORTER_OTLP_HEADERS' => 'X-Key=k',
            'OTEL_EXPORTER_OTLP_LOGS_HEADERS' => 'X-Logs=l',
            'OTEL_EXPORTER_OTLP_LOGS_TIMEOUT' => '1',
            'OTEL_EXPORTER_OTLP_TRACES_COMPRESSION' => 'gzip',
            'OTEL_EXPORTER_OTLP_TRACES_TIMEOUT' => '25',
            'OTEL_EXPORTER_OTLP_METRICS_ENDPOINT' => 'http://metrics.test:4318/custom',
            'OTEL_EXPORTER_OTLP_METRICS_HEADERS' => 'X-Metrics=m',
        ]);

        $transports = $this->transports($options, $factory);

        $this->assertSame([
            ['signal' => Signal::Traces, 'endpoint' => self::ENDPOINT . '/v1/traces', 'headers' => ['X-Key' => 'k'], 'compression' => true, 'timeout' => 25],
            ['signal' => Signal::Logs, 'endpoint' => self::ENDPOINT . '/v1/logs', 'headers' => ['X-Logs' => 'l'], 'compression' => false, 'timeout' => 1],
            ['signal' => Signal::Metrics, 'endpoint' => 'http://metrics.test:4318/custom', 'headers' => ['X-Metrics' => 'm'], 'compression' => false, 'timeout' => 10_000],
        ], $factory->created);
        $this->assertSame(['traces' => $factory->transports[0], 'logs' => $factory->transports[1], 'metrics' => $factory->transports[2]], $transports);
    }

    #[Test]
    public function aSignalWithoutAnEndpointGetsNoTransport(): void
    {
        $factory = new RecordingTransportFactory();
        $options = $this->options(self::LOGS + self::METRICS + self::METRICS_ON);

        $this->assertNull($options->createTransport(Signal::Traces, $factory));
        $this->assertSame([], $factory->created, 'the factory is not asked');
        $transports = $this->transports($options, $factory);

        $this->assertSame([Signal::Logs, Signal::Metrics], \array_column($factory->created, 'signal'));
        $this->assertSame(['logs', 'metrics'], \array_keys($transports));
    }

    /**
     * Asked twice, for the request and for the drain: each sender's factory gets the same settings, and the lines,
     * which are data, are unchanged.
     */
    #[Test]
    public function askedTwiceItGivesEachSenderTheSameSettings(): void
    {
        $options = $this->options(self::TRACES + self::METRICS_ON + ['OTEL_EXPORTER_OTLP_COMPRESSION' => 'gzip'], hasSpool: true, hasZlib: false);
        $request = new RecordingTransportFactory();
        $drain = new RecordingTransportFactory();

        $this->transports($options, $request);
        $this->transports($options, $drain);

        $this->assertCount(1, $request->created);
        $this->assertSame($request->created, $drain->created);
        $this->assertSame([self::METRICS_WITHOUT_ENDPOINT], $options->warnings);
        $this->assertSame(self::COMPRESSION_WITHOUT_ZLIB, $options->compressionWarning);
    }

    /** @return iterable<string, array{array<string, string>, bool}> the variables, a client */
    public static function nothingEnabled(): iterable
    {
        yield 'an endpoint, no client' => [self::GENERIC + ['OTEL_EXPORTER_OTLP_COMPRESSION' => 'gzip'], false];
        yield 'a client, no endpoint' => [[], true];
        yield 'a client, every signal off' => [self::GENERIC + self::OTHERS_OFF, true];
        yield 'neither' => [[], false];
    }

    /**
     * Nothing to export: no transport, the factory never asked, and no zlib line, even with gzip asked for and no zlib.
     *
     * @param array<string, string> $variables
     */
    #[Test]
    #[DataProvider('nothingEnabled')]
    public function whenNothingCanBeExportedTheFactoryIsNeverAsked(array $variables, bool $hasClient): void
    {
        $factory = new class implements TransportFactoryInterface {
            public function create(Signal $signal, TransportParams $params): TransportInterface
            {
                throw new InvalidArgumentException('The factory was asked.');
            }
        };
        $options = $this->options($variables, $hasClient, hasZlib: false);

        $this->assertSame([], $this->transports($options, $factory));
        $this->assertFalse($options->isEnabled());
        $this->assertNull($options->compressionWarning);
    }

    #[Test]
    public function aFactorysExceptionGoesThrough(): void
    {
        $failure = new InvalidArgumentException('no factories');
        $factory = new readonly class ($failure) implements TransportFactoryInterface {
            public function __construct(private InvalidArgumentException $failure)
            {
            }

            public function create(Signal $signal, TransportParams $params): TransportInterface
            {
                throw $this->failure;
            }
        };

        try {
            $this->transports($this->options(self::GENERIC), $factory);
            $this->fail('The factory\'s exception was swallowed.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame($failure, $exception);
        }
    }
}
