<?php

declare(strict_types=1);

namespace n5s\WpObservability\Configuration;

use n5s\WpObservability\Trace\Attributes;

/**
 * Package configuration read from OpenTelemetry environment variables. No package-specific
 * variable exists. A bad value never fails: as the OTel environment-variable rule
 * says, it is reported in $warnings and the default is used (or the offending item dropped),
 * because a site may share its OTEL_* variables with another SDK.
 */
final readonly class Configuration
{
    public const string DEFAULT_SERVICE_NAME = 'unknown_service:php';

    /** Milliseconds, the specification's default of OTEL_EXPORTER_OTLP_TIMEOUT. */
    public const int DEFAULT_TIMEOUT = 10000;

    public const int DEFAULT_MAX_EXPORT_BATCH_SIZE = 512;

    /**
     * The batch processors' default queue size (OTEL_BSP_MAX_QUEUE_SIZE, OTEL_BLRP_MAX_QUEUE_SIZE), which a batch size
     * may not pass, and the most log records a request keeps (LogRecordLimits::RECORD_COUNT_LIMIT, which this namespace
     * may not read): both batch sizes are lowered to it, as the SDK lowers a batch size to its queue size.
     */
    public const int DEFAULT_MAX_QUEUE_SIZE = 2048;

    /** The largest timeout: the specification's 32-bit range. */
    private const int MAX_TIMEOUT = 2147483647;

    public Attributes $resourceAttributes;

    /**
     * @param array<string, string> $tracesHeaders
     * @param array<string, string> $logsHeaders
     * @param list<ResponsePropagator> $responsePropagators
     * @param list<Propagator> $propagators
     * @param array<string, string> $metricsHeaders
     * @param list<string> $warnings
     * @param list<string> $requestCapturedHeaders the request headers the root span carries, lower-case names
     */
    public function __construct(
        public bool $disabled = false,
        public string $serviceName = self::DEFAULT_SERVICE_NAME,
        ?Attributes $resourceAttributes = null,
        public Sampler $sampler = Sampler::ParentBasedAlwaysOn,
        public float $samplingRate = 1.0,
        public TracesExporter $tracesExporter = TracesExporter::Otlp,
        public ?string $tracesEndpoint = null,
        public array $tracesHeaders = [],
        public LogsExporter $logsExporter = LogsExporter::Otlp,
        public ?string $logsEndpoint = null,
        public array $logsHeaders = [],
        public ExceptionSignal $exceptionSignal = ExceptionSignal::LogsDup,
        public array $responsePropagators = [],
        public array $propagators = [Propagator::TraceContext, Propagator::Baggage],
        public int $tracesTimeout = self::DEFAULT_TIMEOUT,
        public int $logsTimeout = self::DEFAULT_TIMEOUT,
        public Compression $tracesCompression = Compression::None,
        public Compression $logsCompression = Compression::None,
        public int $tracesMaxExportBatchSize = self::DEFAULT_MAX_EXPORT_BATCH_SIZE,
        public int $logsMaxExportBatchSize = self::DEFAULT_MAX_EXPORT_BATCH_SIZE,
        public MetricsExporter $metricsExporter = MetricsExporter::None,
        public ?string $metricsEndpoint = null,
        public array $metricsHeaders = [],
        public int $metricsTimeout = self::DEFAULT_TIMEOUT,
        public Compression $metricsCompression = Compression::None,
        public array $warnings = [],
        public array $requestCapturedHeaders = [],
    ) {

        $this->resourceAttributes = $resourceAttributes ?? Attributes::create();
    }

    /** @param callable(string): mixed $env any non-string result (getenv()'s false) counts as unset */
    public static function fromEnvironment(callable $env): self
    {
        $read = static function (string $name) use ($env): ?string {
            $value = $env($name);

            return \is_string($value) && \trim($value) !== '' ? \trim($value) : null;
        };

        // Read first: a disabled SDK parses nothing else, hence reports nothing.
        if (\strtolower((string) $read('OTEL_SDK_DISABLED')) === 'true') {
            return new self(disabled: true);
        }

        $warnings = [];
        $resource = \array_column(self::pairs($read('OTEL_RESOURCE_ATTRIBUTES'), 'OTEL_RESOURCE_ATTRIBUTES', $warnings), 1, 0);
        $resourceServiceName = $resource['service.name'] ?? '';
        // Removed so that merging the resource attributes cannot undo the precedence of OTEL_SERVICE_NAME.
        unset($resource['service.name']);
        $sampler = self::enum(Sampler::class, $read('OTEL_TRACES_SAMPLER'), Sampler::ParentBasedAlwaysOn, 'OTEL_TRACES_SAMPLER', $warnings);
        $samplingRate = $sampler->isRatioBased() ? self::rate($read('OTEL_TRACES_SAMPLER_ARG'), $warnings) : 1.0;
        $tracesExporter = self::enum(TracesExporter::class, $read('OTEL_TRACES_EXPORTER'), TracesExporter::Otlp, 'OTEL_TRACES_EXPORTER', $warnings);
        $logsExporter = self::enum(LogsExporter::class, $read('OTEL_LOGS_EXPORTER'), LogsExporter::Otlp, 'OTEL_LOGS_EXPORTER', $warnings);
        $generic = self::generic($read, $warnings);
        [$tracesEndpoint, $logsEndpoint] = self::endpoints($read, $generic['endpoint'], $warnings);
        [$tracesHeaders, $logsHeaders] = self::headers($read, $generic['headers'], $warnings);
        $exceptionSignal = self::enum(ExceptionSignal::class, $read('OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN'), ExceptionSignal::LogsDup, 'OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN', $warnings);
        $responsePropagators = self::propagators(ResponsePropagator::class, $read('OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS'), [], 'OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS', $warnings);
        // The specification's default, "tracecontext,baggage", also for an empty value.
        $propagators = self::propagators(Propagator::class, $read('OTEL_PROPAGATORS'), [Propagator::TraceContext, Propagator::Baggage], 'OTEL_PROPAGATORS', $warnings);
        $requestCapturedHeaders = self::headerNames($read('OTEL_INSTRUMENTATION_HTTP_SERVER_CAPTURE_REQUEST_HEADERS'), 'OTEL_INSTRUMENTATION_HTTP_SERVER_CAPTURE_REQUEST_HEADERS', $warnings);
        [$tracesTimeout, $logsTimeout] = self::timeouts($read, $generic['timeout'], $warnings);
        [$tracesCompression, $logsCompression] = self::compressions($read, $generic['compression'], $warnings);
        $tracesMaxExportBatchSize = self::batchSize($read('OTEL_BSP_MAX_EXPORT_BATCH_SIZE'), 'OTEL_BSP_MAX_EXPORT_BATCH_SIZE', 'the batch span processor\'s default queue size', $warnings);
        $logsMaxExportBatchSize = self::batchSize($read('OTEL_BLRP_MAX_EXPORT_BATCH_SIZE'), 'OTEL_BLRP_MAX_EXPORT_BATCH_SIZE', 'the most log records a request keeps', $warnings);
        // Read last, so that every warning metrics add comes after the warnings of the two other signals.
        $metrics = self::metrics($read, $generic, $warnings);

        return new self(
            serviceName: $read('OTEL_SERVICE_NAME') ?? ($resourceServiceName !== '' ? $resourceServiceName : self::DEFAULT_SERVICE_NAME),
            resourceAttributes: Attributes::create($resource),
            sampler: $sampler,
            samplingRate: $samplingRate,
            tracesExporter: $tracesExporter,
            tracesEndpoint: $tracesEndpoint,
            tracesHeaders: $tracesHeaders,
            logsExporter: $logsExporter,
            logsEndpoint: $logsEndpoint,
            logsHeaders: $logsHeaders,
            exceptionSignal: $exceptionSignal,
            responsePropagators: $responsePropagators,
            propagators: $propagators,
            tracesTimeout: $tracesTimeout,
            logsTimeout: $logsTimeout,
            tracesCompression: $tracesCompression,
            logsCompression: $logsCompression,
            tracesMaxExportBatchSize: $tracesMaxExportBatchSize,
            logsMaxExportBatchSize: $logsMaxExportBatchSize,
            metricsExporter: $metrics['exporter'],
            metricsEndpoint: $metrics['endpoint'],
            metricsHeaders: $metrics['headers'],
            metricsTimeout: $metrics['timeout'],
            metricsCompression: $metrics['compression'],
            warnings: $warnings,
            requestCapturedHeaders: $requestCapturedHeaders,
        );
    }

    /**
     * The OTel PHP SDK's list of request headers to capture, comma-separated: entries trimmed and lowercased, empty ones
     * and duplicates skipped. A name is letters, digits and hyphens (PHP reads "_" as "-" anyway); any other entry is
     * dropped with a warning that gives its 1-based position, never its content.
     *
     * @param list<string> $warnings
     * @return list<string>
     */
    private static function headerNames(?string $value, string $variable, array &$warnings): array
    {
        if ($value === null) {
            return [];
        }
        $names = [];
        foreach (\explode(',', $value) as $index => $entry) {
            $name = \strtolower(\trim($entry));
            if ($name === '') {
                continue;
            }
            if (\preg_match('/^[a-z0-9-]+\z/', $name) !== 1) {
                $warnings[] = \sprintf('%s: entry %d is not a header name (letters, digits and hyphens), dropped.', $variable, $index + 1);

                continue;
            }
            $names[$name] = $name;
        }

        return \array_values($names);
    }

    /**
     * The generic endpoint, headers, timeout and compression, each read and checked the first time a signal falls back
     * to it and kept for the next: one warning, whatever the number of signals, at the place of the first.
     *
     * @param \Closure(string): ?string $read
     * @param list<string> $warnings
     * @return array{endpoint: \Closure(): ?string, headers: \Closure(): array<string, string>, timeout: \Closure(): int, compression: \Closure(): Compression}
     */
    private static function generic(\Closure $read, array &$warnings): array
    {
        return [
            'endpoint' => self::once(static function () use ($read, &$warnings): ?string {
                $endpoint = $read('OTEL_EXPORTER_OTLP_ENDPOINT');
                $endpoint = $endpoint === null ? null : self::checkEndpoint($endpoint, 'OTEL_EXPORTER_OTLP_ENDPOINT', true, $warnings);

                return $endpoint === null ? null : \rtrim($endpoint, '/');
            }),
            // Closures, not arrow functions: an arrow function would capture a copy of the warnings.
            'headers' => self::once(static function () use ($read, &$warnings): array {
                return self::checkHeaders(self::pairs($read('OTEL_EXPORTER_OTLP_HEADERS'), 'OTEL_EXPORTER_OTLP_HEADERS', $warnings), 'OTEL_EXPORTER_OTLP_HEADERS', $warnings);
            }),
            'timeout' => self::once(static function () use ($read, &$warnings): int {
                return self::timeout($read('OTEL_EXPORTER_OTLP_TIMEOUT'), 'OTEL_EXPORTER_OTLP_TIMEOUT', $warnings);
            }),
            'compression' => self::once(static function () use ($read, &$warnings): Compression {
                return self::enum(Compression::class, $read('OTEL_EXPORTER_OTLP_COMPRESSION'), Compression::None, 'OTEL_EXPORTER_OTLP_COMPRESSION', $warnings);
            }),
        ];
    }

    /**
     * $callback called the first time the result is called, its value returned then and after (Laravel's once()).
     *
     * @template T
     * @param \Closure(): T $callback
     * @return \Closure(): T
     */
    private static function once(\Closure $callback): \Closure
    {
        $values = [];

        return static function () use ($callback, &$values): mixed {
            if ($values === []) {
                $values = [$callback()];
            }

            return $values[0];
        };
    }

    /**
     * Metrics are exported only when OTEL_METRICS_EXPORTER=otlp is written. Otherwise no other metrics variable is
     * read, and no generic one for their sake. The temporality and the histogram aggregation are read only to warn:
     * a request sends delta sums and explicit buckets whatever they say.
     *
     * @param \Closure(string): ?string $read
     * @param array{endpoint: \Closure(): ?string, headers: \Closure(): array<string, string>, timeout: \Closure(): int, compression: \Closure(): Compression} $generic
     * @param list<string> $warnings
     * @return array{exporter: MetricsExporter, endpoint: ?string, headers: array<string, string>, timeout: int, compression: Compression}
     */
    private static function metrics(\Closure $read, array $generic, array &$warnings): array
    {
        $exporter = self::enum(MetricsExporter::class, $read('OTEL_METRICS_EXPORTER'), MetricsExporter::None, 'OTEL_METRICS_EXPORTER', $warnings);
        if ($exporter !== MetricsExporter::Otlp) {
            return ['exporter' => $exporter, 'endpoint' => null, 'headers' => [], 'timeout' => self::DEFAULT_TIMEOUT, 'compression' => Compression::None];
        }
        $endpoint = $read('OTEL_EXPORTER_OTLP_METRICS_ENDPOINT');
        $endpoint = $endpoint === null ? self::append($generic['endpoint'](), '/v1/metrics') : self::checkEndpoint($endpoint, 'OTEL_EXPORTER_OTLP_METRICS_ENDPOINT', false, $warnings);
        $headers = $read('OTEL_EXPORTER_OTLP_METRICS_HEADERS');
        $headers = $headers === null ? $generic['headers']() : self::checkHeaders(self::pairs($headers, 'OTEL_EXPORTER_OTLP_METRICS_HEADERS', $warnings), 'OTEL_EXPORTER_OTLP_METRICS_HEADERS', $warnings);
        $timeout = $read('OTEL_EXPORTER_OTLP_METRICS_TIMEOUT');
        $timeout = $timeout === null ? $generic['timeout']() : self::timeout($timeout, 'OTEL_EXPORTER_OTLP_METRICS_TIMEOUT', $warnings);
        $compression = $read('OTEL_EXPORTER_OTLP_METRICS_COMPRESSION');
        $compression = $compression === null ? $generic['compression']() : self::enum(Compression::class, $compression, Compression::None, 'OTEL_EXPORTER_OTLP_METRICS_COMPRESSION', $warnings);
        self::checkValue($read('OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE'), 'OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE', ['delta', 'lowmemory'], ['cumulative' => 'a PHP request cannot keep a cumulative total'], $warnings);
        self::checkValue($read('OTEL_EXPORTER_OTLP_METRICS_DEFAULT_HISTOGRAM_AGGREGATION'), 'OTEL_EXPORTER_OTLP_METRICS_DEFAULT_HISTOGRAM_AGGREGATION', ['explicit_bucket_histogram'], ['base2_exponential_bucket_histogram' => 'only explicit buckets are implemented'], $warnings);

        return ['exporter' => $exporter, 'endpoint' => $endpoint, 'headers' => $headers, 'timeout' => $timeout, 'compression' => $compression];
    }

    /**
     * A value compared in any case with the ones the package honours (the first is the default); a value it knows and
     * refuses is a warning with its reason, any other the enum form of warning. Nothing is kept.
     *
     * @param non-empty-list<string> $accepted
     * @param array<string, string> $refused value => reason
     * @param list<string> $warnings
     */
    private static function checkValue(?string $value, string $variable, array $accepted, array $refused, array &$warnings): void
    {
        $name = \strtolower((string) $value);
        if ($value === null || \in_array($name, $accepted, true)) {
            return;
        }
        $reason = $refused[$name] ?? 'expected one of ' . \implode(', ', $accepted);
        $warnings[] = \sprintf('%s: %s is not supported (%s), using %s.', $variable, self::quote($value), $reason, $accepted[0]);
    }

    /**
     * @template T of \BackedEnum
     * @param class-string<T> $enum
     * @param T $default
     * @param list<string> $warnings
     * @return T
     */
    private static function enum(string $enum, ?string $value, \BackedEnum $default, string $variable, array &$warnings): \BackedEnum
    {
        if ($value === null) {
            return $default;
        }
        $case = $enum::tryFrom(\strtolower($value));
        if ($case === null) {
            $allowed = \implode(', ', \array_map(static fn (\BackedEnum $c): string => (string) $c->value, $enum::cases()));
            $warnings[] = \sprintf('%s: %s is not supported (expected one of %s), using %s.', $variable, self::quote($value), $allowed, (string) $default->value);

            return $default;
        }

        return $case;
    }

    /**
     * The OTel list form of OTEL_PROPAGATORS, read for it and for OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS: entries
     * trimmed and lowercased, empty ones and duplicates skipped. An unknown entry is a warning and is ignored. none
     * alone means no propagator; next to a known entry it is ignored with a warning, as a configuration that asks for
     * both cannot mean "none". A value without any entry (unset, or commas and spaces only) is the default.
     *
     * @template T of \BackedEnum
     * @param class-string<T> $enum
     * @param list<T> $default
     * @param list<string> $warnings
     * @return list<T>
     */
    private static function propagators(string $enum, ?string $value, array $default, string $variable, array &$warnings): array
    {
        $propagators = [];
        $seen = [];
        $none = false;
        $isEmpty = true;
        foreach (\explode(',', (string) $value) as $entry) {
            $entry = \trim($entry);
            if ($entry === '') {
                continue;
            }
            $isEmpty = false;
            $name = \strtolower($entry);
            // Deduplicated before anything is said, so that a repeated unknown entry warns once.
            if (isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;
            if ($name === 'none') {
                $none = true;

                continue;
            }
            $propagator = $enum::tryFrom($name);
            if ($propagator instanceof \BackedEnum) {
                $propagators[$name] = $propagator;

                continue;
            }
            $allowed = \implode(', ', \array_map(static fn (\BackedEnum $case): string => (string) $case->value, $enum::cases()));
            $warnings[] = \sprintf('%s: %s is not supported (expected one of %s, none), ignored.', $variable, self::quote($entry), $allowed);
        }
        if ($isEmpty) {
            return $default;
        }
        if ($none && $propagators !== []) {
            $warnings[] = $variable . ': none is ignored next to another propagator.';
        }

        return \array_values($propagators);
    }

    /** @param list<string> $warnings */
    private static function rate(?string $value, array &$warnings): float
    {
        if ($value === null) {
            return 1.0;
        }
        if (!\is_numeric($value) || (float) $value < 0.0 || (float) $value > 1.0) {
            $warnings[] = \sprintf('OTEL_TRACES_SAMPLER_ARG: %s is not a number between 0 and 1, using 1.0.', self::quote($value));

            return 1.0;
        }

        return (float) $value;
    }

    /**
     * Each signal's timeout as given, else the generic one, read and checked once and only when a signal falls back to
     * it. An invalid signal value is the default, without falling back.
     *
     * @param \Closure(string): ?string $read
     * @param \Closure(): int $genericTimeout
     * @param list<string> $warnings
     * @return array{int, int} the traces timeout, the logs timeout
     */
    private static function timeouts(\Closure $read, \Closure $genericTimeout, array &$warnings): array
    {
        $traces = $read('OTEL_EXPORTER_OTLP_TRACES_TIMEOUT');
        $logs = $read('OTEL_EXPORTER_OTLP_LOGS_TIMEOUT');
        // Read before the signal values, so that its warning comes first.
        $generic = $traces === null || $logs === null ? $genericTimeout() : self::DEFAULT_TIMEOUT;

        return [
            $traces === null ? $generic : self::timeout($traces, 'OTEL_EXPORTER_OTLP_TRACES_TIMEOUT', $warnings),
            $logs === null ? $generic : self::timeout($logs, 'OTEL_EXPORTER_OTLP_LOGS_TIMEOUT', $warnings),
        ];
    }

    /**
     * Whole milliseconds from 1 to the 32-bit maximum. Zero, which the specification reads as no limit, is refused: a
     * Retry-After of an hour would then hold the worker for an hour.
     *
     * @param list<string> $warnings
     */
    private static function timeout(?string $value, string $variable, array &$warnings): int
    {
        if ($value === null) {
            return self::DEFAULT_TIMEOUT;
        }
        $digits = self::digits($value);
        if ($digits === '0') {
            $warnings[] = \sprintf('%s: %s is refused (zero would mean no limit), using %d.', $variable, self::quote($value), self::DEFAULT_TIMEOUT);

            return self::DEFAULT_TIMEOUT;
        }
        if ($digits === null || self::isAbove($digits, self::MAX_TIMEOUT)) {
            $warnings[] = \sprintf('%s: %s is not a whole number of milliseconds from 1 to %d, using %d.', $variable, self::quote($value), self::MAX_TIMEOUT, self::DEFAULT_TIMEOUT);

            return self::DEFAULT_TIMEOUT;
        }

        return (int) $digits;
    }

    /**
     * Each signal's compression as given, else the generic one, read and checked once and only when a signal falls back
     * to it. An invalid signal value is none, without falling back.
     *
     * @param \Closure(string): ?string $read
     * @param \Closure(): Compression $genericCompression
     * @param list<string> $warnings
     * @return array{Compression, Compression} the traces compression, the logs compression
     */
    private static function compressions(\Closure $read, \Closure $genericCompression, array &$warnings): array
    {
        $traces = $read('OTEL_EXPORTER_OTLP_TRACES_COMPRESSION');
        $logs = $read('OTEL_EXPORTER_OTLP_LOGS_COMPRESSION');
        // Read before the signal values, so that its warning comes first.
        $generic = $traces === null || $logs === null ? $genericCompression() : Compression::None;

        return [
            $traces === null ? $generic : self::enum(Compression::class, $traces, Compression::None, 'OTEL_EXPORTER_OTLP_TRACES_COMPRESSION', $warnings),
            $logs === null ? $generic : self::enum(Compression::class, $logs, Compression::None, 'OTEL_EXPORTER_OTLP_LOGS_COMPRESSION', $warnings),
        ];
    }

    /**
     * A positive whole number. One above DEFAULT_MAX_QUEUE_SIZE is lowered to it, whatever its length, with a warning
     * that gives $reason: no batch, and no request the spool's drain merges, holds more items.
     *
     * @param list<string> $warnings
     */
    private static function batchSize(?string $value, string $variable, string $reason, array &$warnings): int
    {
        if ($value === null) {
            return self::DEFAULT_MAX_EXPORT_BATCH_SIZE;
        }
        $digits = self::digits($value);
        if ($digits !== null && self::isAbove($digits, self::DEFAULT_MAX_QUEUE_SIZE)) {
            $warnings[] = \sprintf('%s: %s is above %d, %s, using %d.', $variable, self::quote($value), self::DEFAULT_MAX_QUEUE_SIZE, $reason, self::DEFAULT_MAX_QUEUE_SIZE);

            return self::DEFAULT_MAX_QUEUE_SIZE;
        }
        if ($digits === null || $digits === '0') {
            $warnings[] = \sprintf('%s: %s is not a positive whole number, using %d.', $variable, self::quote($value), self::DEFAULT_MAX_EXPORT_BATCH_SIZE);

            return self::DEFAULT_MAX_EXPORT_BATCH_SIZE;
        }

        return (int) $digits;
    }

    /**
     * A whole number written in ASCII digits only (no sign, point, exponent, prefix or separator), without its leading
     * zeros ("0" for zero); null for anything else. Never cast: it may be longer than any integer.
     */
    private static function digits(string $value): ?string
    {
        if (\preg_match('/^[0-9]+\z/', $value) !== 1) {
            return null;
        }
        $digits = \ltrim($value, '0');

        return $digits === '' ? '0' : $digits;
    }

    /** Whether digits without leading zeros are above $bound, compared as strings so that no cast can overflow. */
    private static function isAbove(string $digits, int $bound): bool
    {
        $max = (string) $bound;

        return \strlen($digits) > \strlen($max) || (\strlen($digits) === \strlen($max) && \strcmp($digits, $max) > 0);
    }

    /** A value quoted for a warning: JSON-escaped, so a line break in it cannot forge a log line. */
    private static function quote(string $value): string
    {
        $quoted = \json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE);

        return $quoted === false ? '"?"' : $quoted;
    }

    /**
     * Each signal's variable as given, else the generic one with the signal's path appended. The generic one is read and
     * checked once, and only when a signal falls back to it: one warning, whatever the number of signals. An invalid
     * signal variable does not fall back.
     *
     * @param \Closure(string): ?string $read
     * @param \Closure(): ?string $genericEndpoint the generic endpoint without its trailing slashes
     * @param list<string> $warnings
     * @return array{?string, ?string} the traces endpoint, the logs endpoint
     */
    private static function endpoints(\Closure $read, \Closure $genericEndpoint, array &$warnings): array
    {
        $traces = $read('OTEL_EXPORTER_OTLP_TRACES_ENDPOINT');
        $logs = $read('OTEL_EXPORTER_OTLP_LOGS_ENDPOINT');
        // Read before the signal values, so that its warning comes first.
        $base = $traces === null || $logs === null ? $genericEndpoint() : null;

        return [
            $traces === null ? self::append($base, '/v1/traces') : self::checkEndpoint($traces, 'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT', false, $warnings),
            $logs === null ? self::append($base, '/v1/logs') : self::checkEndpoint($logs, 'OTEL_EXPORTER_OTLP_LOGS_ENDPOINT', false, $warnings),
        ];
    }

    private static function append(?string $base, string $path): ?string
    {
        return $base === null ? null : $base . $path;
    }

    /**
     * Each signal's variable, else the generic one, parsed once whatever the number of signals that fall back to it.
     *
     * @param \Closure(string): ?string $read
     * @param \Closure(): array<string, string> $genericHeaders
     * @param list<string> $warnings
     * @return array{array<string, string>, array<string, string>} the traces headers, the logs headers
     */
    private static function headers(\Closure $read, \Closure $genericHeaders, array &$warnings): array
    {
        $parse = static function (string $variable) use ($read, $genericHeaders, &$warnings): array {
            $value = $read($variable);

            return $value === null ? $genericHeaders() : self::checkHeaders(self::pairs($value, $variable, $warnings), $variable, $warnings);
        };

        return [$parse('OTEL_EXPORTER_OTLP_TRACES_HEADERS'), $parse('OTEL_EXPORTER_OTLP_LOGS_HEADERS')];
    }

    /**
     * An absolute http(s) URL with a host and without userinfo, kept as given; null with a warning
     * otherwise. Whitespace and control characters are refused before parse_url(), which silently
     * replaces them with "_". The generic endpoint also refuses a query or fragment, which the
     * appended path would end up behind. The warning never quotes the URL: it may carry a key.
     *
     * @param list<string> $warnings
     */
    private static function checkEndpoint(string $endpoint, string $variable, bool $generic, array &$warnings): ?string
    {
        $parts = \parse_url($endpoint);
        $problem = null;
        if (\preg_match('/[\x00-\x20\x7F]/', $endpoint) === 1) {
            $problem = 'contains whitespace or control characters';
        } elseif ($parts === false || !\in_array(\strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
            $problem = 'is not an absolute http or https URL with a host';
        } elseif (isset($parts['user']) || isset($parts['pass'])) {
            $problem = 'must not carry credentials; put them in OTEL_EXPORTER_OTLP_HEADERS';
        } elseif ($generic && (isset($parts['query']) || isset($parts['fragment']))) {
            $problem = 'must not carry a query or a fragment, the signal paths are appended to it';
        }
        if ($problem === null) {
            return $endpoint;
        }
        $warnings[] = \sprintf('%s %s; no endpoint is taken from it.', $variable, $problem);

        return null;
    }

    /**
     * Parses the OTel "key=value,key2=value2" list form; values are percent-decoded. A malformed item is
     * dropped with a warning that gives its 1-based position in the list, never its content.
     *
     * @param list<string> $warnings
     * @return array<int, array{string, string}> position => [key, value]
     */
    private static function pairs(?string $value, string $variable, array &$warnings): array
    {
        if ($value === null) {
            return [];
        }
        $pairs = [];
        foreach (\explode(',', $value) as $index => $pair) {
            $position = $index + 1;
            $pair = \trim($pair);
            if ($pair === '') {
                continue;
            }
            if (!\str_contains($pair, '=')) {
                $warnings[] = \sprintf('%s: pair %d is not a key=value pair, dropped.', $variable, $position);

                continue;
            }
            [$key, $raw] = \explode('=', $pair, 2);
            $key = \trim($key);
            // An integer-like key would become an int array key, which no attribute or header name can be.
            if ($key === '' || \preg_match('/^-?\d+\z/', $key) === 1) {
                $warnings[] = \sprintf('%s: pair %d has an empty or integer-like key, dropped.', $variable, $position);

                continue;
            }
            $pairs[$position] = [$key, \rawurldecode(\trim($raw))]; // percent-decoding only, as the OTel spec says ("+" stays "+")
        }

        return $pairs;
    }

    /**
     * HTTP header names must be tokens (RFC 9110) and values field-values (RFC 7230: no control
     * character but tab); a header that is neither is dropped with a positional warning, so the
     * transport never meets a malformed header from the environment.
     *
     * @param array<int, array{string, string}> $pairs position => [name, value]
     * @param list<string> $warnings
     * @return array<string, string>
     */
    private static function checkHeaders(array $pairs, string $variable, array &$warnings): array
    {
        $headers = [];
        foreach ($pairs as $position => [$name, $value]) {
            // Same regex as ServerTimingHeader::TOKEN, kept separate so the root namespace does not depend on ServerTiming.
            if (\preg_match('/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+\z/', $name) !== 1) {
                $warnings[] = \sprintf('%s: pair %d has a name that is not an HTTP token, dropped.', $variable, $position);

                continue;
            }
            if (\preg_match('/^[\x20\x09\x21-\x7E\x80-\xFF]*\z/', $value) !== 1) {
                $warnings[] = \sprintf('%s: pair %d has a value that is not a valid HTTP field value, dropped.', $variable, $position);

                continue;
            }
            $headers[$name] = $value;
        }

        return $headers;
    }
}
