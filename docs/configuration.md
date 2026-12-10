# Configuration

## Environment variables

Configuration comes from the standard OpenTelemetry environment variables, read with `getenv()`, then `$_SERVER`. The package adds none of its own.

| Variable | Default | Notes |
|---|---|---|
| `OTEL_SDK_DISABLED` | `false` | `true` turns everything off. Nothing else is read. |
| `OTEL_SERVICE_NAME` | `unknown_service:php` | Wins over `service.name` in `OTEL_RESOURCE_ATTRIBUTES`. |
| `OTEL_RESOURCE_ATTRIBUTES` | empty | `key=value,key2=value2`, values percent-decoded. A non-empty `service.instance.id` here wins over the [identity per PHP worker](metrics.md#one-identity-per-php-worker). |
| `OTEL_TRACES_SAMPLER` | `parentbased_always_on` | Also `parentbased_always_off`, `parentbased_traceidratio`, `always_on`, `always_off`, `traceidratio` ([Sampling](#sampling)). |
| `OTEL_TRACES_SAMPLER_ARG` | `1.0` | Ratio between 0 and 1, for the two `traceidratio` samplers. |
| `OTEL_TRACES_EXPORTER` | `otlp` | `otlp` or `none`. |
| `OTEL_EXPORTER_OTLP_TRACES_ENDPOINT` | none | Full URL of the traces endpoint, used as given. |
| `OTEL_EXPORTER_OTLP_ENDPOINT` | none | Base URL for each signal without its own endpoint ([Endpoint](#endpoint)). |
| `OTEL_EXPORTER_OTLP_TRACES_HEADERS` | empty | `name=value` pairs sent with each traces export, values percent-decoded. |
| `OTEL_EXPORTER_OTLP_HEADERS` | empty | Headers for each signal without its own. |
| `OTEL_LOGS_EXPORTER` | `otlp` | `otlp` or `none`: the [log records](logs.md#export). |
| `OTEL_EXPORTER_OTLP_LOGS_ENDPOINT` | none | Full URL of the logs endpoint, used as given. |
| `OTEL_EXPORTER_OTLP_LOGS_HEADERS` | empty | Headers sent with each logs export. |
| `OTEL_METRICS_EXPORTER` | `none` | `otlp` turns the [metrics](metrics.md) on. Off when unset, unlike OpenTelemetry, since metrics add one HTTP request to every request. Other values: a warning, and `none`. |
| `OTEL_EXPORTER_OTLP_METRICS_ENDPOINT` | the generic one | Full URL of the metrics endpoint, used as given. |
| `OTEL_EXPORTER_OTLP_METRICS_HEADERS` | the generic ones | Headers sent with each metrics export. |
| `OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE` | `delta` | `lowmemory` is `delta`. `cumulative` is a warning and delta is sent: a PHP request keeps no running total. |
| `OTEL_EXPORTER_OTLP_METRICS_DEFAULT_HISTOGRAM_AGGREGATION` | `explicit_bucket_histogram` | `base2_exponential_bucket_histogram` is a warning: only explicit buckets exist. |
| `OTEL_EXPORTER_OTLP_TIMEOUT` | `10000` | Milliseconds the whole [export](end-of-request.md#the-export-timeout) of a request may take, waits included. Default for each signal. |
| `OTEL_EXPORTER_OTLP_TRACES_TIMEOUT`, `OTEL_EXPORTER_OTLP_LOGS_TIMEOUT`, `OTEL_EXPORTER_OTLP_METRICS_TIMEOUT` | the generic one | Each signal's own limit, counted from the same instant. |
| `OTEL_EXPORTER_OTLP_COMPRESSION` | `none` | `gzip` or `none` ([Export](#export)). Default for each signal. |
| `OTEL_EXPORTER_OTLP_TRACES_COMPRESSION`, `OTEL_EXPORTER_OTLP_LOGS_COMPRESSION`, `OTEL_EXPORTER_OTLP_METRICS_COMPRESSION` | the generic one | Each signal's own. |
| `OTEL_BSP_MAX_EXPORT_BATCH_SIZE` | `512` | Most spans per export request, 2,048 at most. |
| `OTEL_BLRP_MAX_EXPORT_BATCH_SIZE` | `512` | Most log records per export request, 2,048 at most. Under [WP-CLI](wp-cli.md#export), also how many records wait before they are sent. |
| `OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN` | both | `logs`: an error is a log record only, with no `exception` event in the trace (ignored with a warning when logs are not exported). Unset or `logs/dup`: both. |
| `OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS` | empty | `servertiming` sends the trace context in a [`Server-Timing` header](browser.md#the-header). `none` or empty: no header. |
| `OTEL_PROPAGATORS` | `tracecontext,baggage` | `tracecontext` reads and writes `traceparent` ([Trace propagation](propagation.md#otel_propagators)); without it, neither. `baggage` changes nothing; other entries are a warning and ignored. |
| `OTEL_INSTRUMENTATION_HTTP_SERVER_CAPTURE_REQUEST_HEADERS` | empty | Request headers to record on the root span (`referer,x-forwarded-for`), with sensitive values redacted ([Who asked](root-span.md#who-asked)). |

An invalid value never stops the boot: it is a warning, and the default is used or the bad item dropped. A bad header, resource pair or endpoint is reported by position or variable name, never by content. The metrics variables are read, and warned about, only when `OTEL_METRICS_EXPORTER` is `otlp`.

## Endpoint

- No endpoint, no export (OpenTelemetry defaults to `http://localhost:4318`): a host without a collector pays for no failed request.
- A signal's own endpoint is used as given. Otherwise the signal's path is appended to the generic endpoint, even if it has a path: `https://in.example.com/otlp` gives `…/otlp/v1/traces`, `…/otlp/v1/logs` and, with metrics on, `…/otlp/v1/metrics`. So the generic endpoint must have no query or fragment.
- An endpoint is an absolute `http` or `https` URL without credentials (put them in the headers). An invalid signal endpoint does not fall back to the generic one.
- A signal without an endpoint is not exported: a traces endpoint alone sends no log record, a logs endpoint alone no span. `none` turns a signal off whatever its endpoint. Metrics need `OTEL_METRICS_EXPORTER=otlp`; a WP-CLI run sends only the [metrics of your own code](metrics.md#metrics-of-your-own-code).
- An endpoint without an HTTP client, or a client without any endpoint, skips the export with one warning. Otherwise, `OTEL_METRICS_EXPORTER=otlp` without a valid metrics endpoint gets a warning of its own ([Metrics](metrics.md#turning-them-on)).
- The export is always OTLP/JSON over HTTP: `OTEL_EXPORTER_OTLP_PROTOCOL` is not read.

## Export

Retries, batches and the timeout work as described in [End of request](end-of-request.md#the-export). Accepted values:

- A timeout is a whole number of milliseconds from 1 to 2147483647, digits only (`10s`, `1.5`, `1e3` are refused). `0` ("no limit" in OpenTelemetry) is refused: a `Retry-After` of an hour would hold a PHP worker for an hour.
- A batch size is a positive whole number. Above 2,048 it is lowered to 2,048 with a warning: OpenTelemetry's default queue size, the most log records a request keeps, and the bound of each [spool](spool.md) drain request.
- An invalid value is a warning and the default (10000, `none`, 512). An invalid signal variable does not fall back to the generic one.
- The metrics of a request leave in one request, whatever the batch size.

Compression gzips each body (`Content-Encoding: gzip`) for well under a millisecond of CPU per request. It divides the bytes sent to a remote backend by about 5 to 15, and saves nothing towards a Collector on the same host: leave it off there. It needs `ext-zlib`; without it the bodies leave uncompressed, with one warning:

```
[wp-observability] OTEL_EXPORTER_OTLP_COMPRESSION=gzip (or a signal's own) is ignored: the zlib extension is not loaded, so the exports leave uncompressed.
```

A receiver that refuses bodies of about 1 MB (it answers 413) needs smaller batches: lower `OTEL_BSP_MAX_EXPORT_BATCH_SIZE` and `OTEL_BLRP_MAX_EXPORT_BATCH_SIZE`.

Not read, since the package exports once at the end of the request: `OTEL_BSP_SCHEDULE_DELAY`, `OTEL_BLRP_SCHEDULE_DELAY`, `OTEL_BSP_EXPORT_TIMEOUT`, `OTEL_BLRP_EXPORT_TIMEOUT`, `OTEL_METRIC_EXPORT_INTERVAL`, `OTEL_METRIC_EXPORT_TIMEOUT`, `OTEL_BSP_MAX_QUEUE_SIZE` and `OTEL_BLRP_MAX_QUEUE_SIZE` ([`withSpansLimit()`](detail-spans.md#spans-limit) and the [log record bounds](logs.md#the-psr-3-logger) apply instead). Also not read: `OTEL_METRICS_EXEMPLAR_FILTER` (no exemplar is sent), `OTEL_EXPORTER_PROMETHEUS_*`, `OTEL_EXPORTER_OTLP_PROTOCOL` and `OTEL_EXPORTER_OTLP_METRICS_PROTOCOL`.

## Sampling

Sampling is decided once per request, at the boot. The parent-based samplers follow the sampled flag of the incoming `traceparent` (the `TRACEPARENT` variable under WP-CLI), so any client can ask for a sampled trace. With `OTEL_PROPAGATORS=none` neither is read, and the parent-based samplers decide as for a request without a parent.

The `traceidratio` samplers draw locally at random, not from the trace id: two services sampling one trace at the same ratio can decide differently. Use a parent-based sampler to follow the caller.

The [SQL detail](detail-spans.md#sql-spans) is drawn among exported traces only, without reading `traceparent`. With `parentbased_traceidratio`, a client sending the sampled flag forces the export, and so enters the SQL draw.

## Builder

The `with*()` methods are fluent and must be called before `boot()`, which builds the pipeline from them. A second `boot()` is refused and logged.

| Method | Default | Effect |
|---|---|---|
| `withLogger(LoggerInterface)` | none | PSR-3 logger for warnings and contained failures. |
| `withHttpClient(ClientInterface, ?RequestFactoryInterface, ?StreamFactoryInterface)` | none | PSR-18 client for the OTLP exporters, with PSR-17 factories when the client is not one. |
| `withServerTiming(?callable $gate)` | off | [`Server-Timing` header](server-timing.md), for `manage_options` by default. |
| `withSqlQueriesSampleRate(float)` | `0.0` | Fraction of exported traces with [SQL spans](detail-spans.md#sql-spans). |
| `withSqlQueriesMetrics(bool)` | off | The [SQL metric](metrics.md#sql-query-durations), on every request served over HTTP. Needs the metrics; defines `SAVEQUERIES`. |
| `withSpansLimit(int)` | `1000` | Most detail spans one trace holds ([Spans limit](detail-spans.md#spans-limit)). |
| `withSpanMinDuration(float $ms, ?string $type)` | `plugin`, `block`, `otel`: 1 ms | [Minimum duration](detail-spans.md#minimum-duration) of detail spans. |
| `withOpenTelemetry(bool)` | off | The [OpenTelemetry bridge](opentelemetry.md). |
| `withServiceInstance(bool)` | on with metrics | `service.instance.id` on every signal's resource: the [identity per PHP worker](metrics.md#one-identity-per-php-worker). Not called, it is on when a request served over HTTP exports metrics, off otherwise (WP-CLI, command-line scripts). |
| `withHostName(bool)` | on | `host.name` on every signal's resource: what `gethostname()` answers ([Resource](root-span.md#resource)). A non-empty `host.name` in `OTEL_RESOURCE_ATTRIBUTES` wins. |
| `withSpool(SpoolInterface)` | none | Requests served over HTTP write their signals to a `FileSpool` or `RedisSpool`, sent later by WP-Cron or `wp observability flush` ([Spool](spool.md)). |
| `withRecording(bool)` | on | Off, the boot records nothing and only keeps the spool's drain: the WP-Cron event and `wp observability flush` ([Draining without recording](spool.md#draining-without-recording)). Without a spool the boot reads, checks, says and registers nothing, as if `boot()` were left out. |
| `withClientAddress(bool)` | off | `client.address` (`REMOTE_ADDR`, personal data) on the root span ([Who asked](root-span.md#who-asked)). |
| `withServiceVersion(string)` | none | `service.version` on every signal's resource: the [release](errors.md#release-and-environment) of your code. Trimmed; empty writes nothing. A non-empty `service.version` in `OTEL_RESOURCE_ATTRIBUTES` wins. |
| `withTracePropagationTargets(?array)` | every host | Hosts whose outgoing calls get [`traceparent`](propagation.md#the-hosts-that-get-it): `null` all, `[]` none, or exact host names. An entry that is not a bare host name (`*.example.com` included) fails the boot. |
| `withTracePropagationMeta(bool)` | off | A [`traceparent` meta](browser.md#the-meta) in the page head. |
| `withTransactionNameMeta(bool)` | off | A [`transaction-name` meta](browser.md#the-transaction-name) in the page head. |
| `withErrorHandler(bool)` | on | The [error and exception handlers](errors.md#what-is-captured-and-when) and the fatal error read at shutdown. |
| `withErrorLevels(int)` | `E_ALL` | The levels captured, among those `error_reporting()` reports. |
| `withErrorsLimit(int)` | `100` | Most [distinct errors](errors.md#one-record-per-distinct-error) one request records. |
| `withErrorLogger(LoggerInterface)` | none | Your PSR-3 logger, which gets [each captured error](logs.md#captured-errors-in-your-own-logger). |
| `withLogChannels(Channel ...)` | none | The [log channels](log-channels.md) turned on, for WordPress failures that raise no PHP error (`Channel::Db`, `Http`, `Mail`, `Cron`, `Rest`, `Update`; `...Channel::cases()` for all). A second call replaces the first; no argument turns them all off. |
| `withLogLevel(string)` | `debug` | Lowest level the [PSR-3 logger](logs.md#the-minimum-level) and the `wp_observability/log` action record. Not the Monolog handler's level. |
| `withExceptionMessages(bool)` | on | Export exception and error messages through the [message rule](errors.md#what-leaves-the-host); off, only the type and location. |
| `withFastcgiFinishRequest(bool)` | on | Send the response before the export. Off, a web visitor waits for the export, which never [retries](end-of-request.md#retries) ([End of request](end-of-request.md)). |
| `withRethrow(bool)` | off | Development only: rethrow contained failures after logging them (not a failed export). |
