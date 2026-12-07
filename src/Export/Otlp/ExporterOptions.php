<?php

declare(strict_types=1);

namespace n5s\WpObservability\Export\Otlp;

use n5s\WpObservability\Configuration\Compression;
use n5s\WpObservability\Configuration\Configuration;
use n5s\WpObservability\Configuration\LogsExporter;
use n5s\WpObservability\Configuration\MetricsExporter;
use n5s\WpObservability\Configuration\TracesExporter;

/**
 * What a boot exports, decided once from the configuration and what the site gave: which signals have a transport,
 * each one's settings (one TransportParams per signal), and the lines that say a half-configured export, held as data
 * the way Configuration holds its warnings, for the caller to say. It builds one signal's transport at a time from the
 * factory and the retries of a sender, and keeps nothing, so it may be asked for the request's and for the drain's.
 * After the OpenTelemetry Symfony bundle's OtlpExporterOptions, a value built from configuration and turned into
 * transport settings. It never throws.
 */
final readonly class ExporterOptions
{
    private const string ENDPOINT_WITHOUT_CLIENT = 'An OTLP endpoint is set but no HTTP client was given (Bootstrap::withHttpClient()); nothing will be exported.';

    private const string CLIENT_WITHOUT_ENDPOINT = 'An HTTP client was given but no OTLP endpoint is set (OTEL_EXPORTER_OTLP_ENDPOINT, or a signal\'s own); nothing will be exported.';

    private const string SPOOL_WITHOUT_ENDPOINT = 'A spool was given (Bootstrap::withSpool()) but no OTLP endpoint is set (OTEL_EXPORTER_OTLP_ENDPOINT, or a signal\'s own); nothing will be exported.';

    private const string METRICS_WITHOUT_ENDPOINT = 'OTEL_METRICS_EXPORTER=otlp is ignored: no valid metrics endpoint is set (OTEL_EXPORTER_OTLP_METRICS_ENDPOINT, or OTEL_EXPORTER_OTLP_ENDPOINT), so no metric is exported.';

    private const string COMPRESSION_WITHOUT_ZLIB = 'OTEL_EXPORTER_OTLP_COMPRESSION=gzip (or a signal\'s own) is ignored: the zlib extension is not loaded, so the exports leave uncompressed.';

    /**
     * @var list<string> each half-configured export, in the order they are said, without the package's prefix: an
     *                   endpoint without a client, or a client while no signal that is on has an endpoint, either alone;
     *                   otherwise a spool given while no signal that is on has an endpoint, then metrics asked for
     *                   without an endpoint, each when it applies
     */
    public array $warnings;

    /**
     * The line of gzip asked for without zlib, null when nothing is to say: a signal that has a transport asks for gzip
     * and gzencode() does not exist. Kept apart from $warnings: it is said once the client's factories are known.
     */
    public ?string $compressionWarning;

    /** The traces' settings when they are on and have an endpoint. */
    private ?TransportParams $traces;

    /** The log records' settings, as the traces'. */
    private ?TransportParams $logs;

    /** The metrics' settings, as the traces'. */
    private ?TransportParams $metrics;

    /** Whether anything can be exported: a signal has an endpoint and a client was given. */
    private bool $isEnabled;

    /**
     * @param bool                   $hasClient      whether withHttpClient() gave a client
     * @param bool                   $hasSpool       whether withSpool() gave a spool
     * @param \Closure(string): bool $functionExists asked for gzencode, once, only when a signal that has a transport
     *                                               asks for gzip
     */
    public function __construct(
        Configuration $configuration,
        bool $hasClient,
        bool $hasSpool,
        \Closure $functionExists,
    ) {

        // A signal that is off has no endpoint.
        $traces = $configuration->tracesExporter === TracesExporter::Otlp ? $configuration->tracesEndpoint : null;
        $logs = $configuration->logsExporter === LogsExporter::Otlp ? $configuration->logsEndpoint : null;
        $metrics = $configuration->metricsExporter === MetricsExporter::Otlp ? $configuration->metricsEndpoint : null;
        $this->isEnabled = $hasClient && ($traces !== null || $logs !== null || $metrics !== null);
        // Only a signal that exports asks for gzip. Configuration only parses: without zlib, gzencode() would be an
        // undefined function at the first send. One line, which names no signal, and no compression for any.
        $isGzipAsked = ($traces !== null && $configuration->tracesCompression === Compression::Gzip)
            || ($logs !== null && $configuration->logsCompression === Compression::Gzip)
            || ($metrics !== null && $configuration->metricsCompression === Compression::Gzip);
        $isGzipIgnored = $this->isEnabled && $isGzipAsked && !$functionExists('gzencode');
        $this->compressionWarning = $isGzipIgnored ? self::COMPRESSION_WITHOUT_ZLIB : null;
        $this->traces = $this->createParams($traces, $configuration->tracesHeaders, $configuration->tracesCompression, $configuration->tracesTimeout, $isGzipIgnored);
        $this->logs = $this->createParams($logs, $configuration->logsHeaders, $configuration->logsCompression, $configuration->logsTimeout, $isGzipIgnored);
        $this->metrics = $this->createParams($metrics, $configuration->metricsHeaders, $configuration->metricsCompression, $configuration->metricsTimeout, $isGzipIgnored);
        $this->warnings = $this->createWarnings($configuration, $hasClient, $hasSpool);
    }

    /**
     * The retries of a sender's transports: the export retries only where no visitor waits for it. A boot that serves no
     * HTTP request (a WP-CLI run, a script run from a shell) has no visitor; a web request has one until the response
     * is handed over, which happens only when the finish-request call is on (withFastcgiFinishRequest()) and
     * fastcgi_finish_request() or litespeed_finish_request() exists. Anywhere else (mod_php, CGI, PHP's built-in server)
     * each batch gets one attempt: a failing endpoint costs the visitor that attempt, never a retry or a wait between
     * attempts. Known at the boot: PHP-FPM and LiteSpeed define their function before any script runs.
     *
     * @param \Closure(string): bool $functionExists
     */
    public static function maxRetries(bool $isHttpRequest, bool $fastcgiFinishRequest, \Closure $functionExists): int
    {
        if (!$isHttpRequest) {
            return PsrTransport::DEFAULT_MAX_RETRIES;
        }
        $isHandedOver = $fastcgiFinishRequest && ($functionExists('fastcgi_finish_request') || $functionExists('litespeed_finish_request'));

        return $isHandedOver ? PsrTransport::DEFAULT_MAX_RETRIES : 0;
    }

    /** Whether the signal is on and has an endpoint, a client given or not. */
    public function hasEndpoint(Signal $signal): bool
    {
        return $this->getParams($signal) instanceof TransportParams;
    }

    /** Whether the signal will have a transport: it has an endpoint, and a client was given. */
    public function hasTransport(Signal $signal): bool
    {
        return $this->isEnabled && $this->hasEndpoint($signal);
    }

    /** Whether some signal has a transport: the client's factories are only needed then. */
    public function isEnabled(): bool
    {
        return $this->isEnabled;
    }

    /**
     * The signal's transport, built by the sender's factory with the signal's settings; null when the signal has no
     * transport. Says nothing, keeps nothing; a factory's exception goes through.
     */
    public function createTransport(Signal $signal, TransportFactoryInterface $transportFactory): ?TransportInterface
    {
        $params = $this->isEnabled ? $this->getParams($signal) : null;

        return $params instanceof TransportParams ? $transportFactory->create($signal, $params) : null;
    }

    /**
     * A signal's settings, none without an endpoint.
     *
     * @param array<string, string> $headers
     */
    private function createParams(?string $endpoint, array $headers, Compression $compression, int $timeout, bool $isGzipIgnored): ?TransportParams
    {
        return $endpoint === null ? null : new TransportParams($endpoint, $headers, !$isGzipIgnored && $compression === Compression::Gzip, $timeout);
    }

    private function getParams(Signal $signal): ?TransportParams
    {
        return match ($signal) {
            Signal::Traces => $this->traces,
            Signal::Logs => $this->logs,
            Signal::Metrics => $this->metrics,
        };
    }

    /**
     * Each half-configured case said once. A signal on by default without an endpoint, next to one that has it, is a
     * choice; metrics are on only when asked for. Neither an endpoint nor a client, which a site exporting nothing
     * writes, but a spool: it asked for an export. Reads the signals' settings, set before it.
     *
     * @return list<string>
     */
    private function createWarnings(Configuration $configuration, bool $hasClient, bool $hasSpool): array
    {
        $hasEndpoint = $this->traces instanceof TransportParams || $this->logs instanceof TransportParams || $this->metrics instanceof TransportParams;
        if ($hasEndpoint && !$hasClient) {
            return [self::ENDPOINT_WITHOUT_CLIENT];
        }
        $isMetricsOn = $configuration->metricsExporter === MetricsExporter::Otlp;
        $isOn = $configuration->tracesExporter === TracesExporter::Otlp || $configuration->logsExporter === LogsExporter::Otlp || $isMetricsOn;
        if (!$hasEndpoint && $isOn && $hasClient) {
            return [self::CLIENT_WITHOUT_ENDPOINT];
        }
        $warnings = [];
        if (!$hasEndpoint && $isOn && $hasSpool) {
            $warnings[] = self::SPOOL_WITHOUT_ENDPOINT;
        }
        if ($isMetricsOn && !$this->metrics instanceof TransportParams) {
            $warnings[] = self::METRICS_WITHOUT_ENDPOINT;
        }

        return $warnings;
    }
}
