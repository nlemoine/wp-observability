<?php

declare(strict_types=1);

namespace n5s\WpObservability;

use n5s\WpObservability\Clock\SystemClock;
use n5s\WpObservability\Collector\Collectors;
use n5s\WpObservability\Collector\ErrorCollector;
use n5s\WpObservability\Configuration\Configuration;
use n5s\WpObservability\Configuration\ResponsePropagator;
use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Export\Otlp\LogRecordExporter;
use n5s\WpObservability\Export\Otlp\MetricExporter;
use n5s\WpObservability\Export\Otlp\SpanExporter;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Logs\Channel;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\Metrics\SpanMetricsProcessor;
use n5s\WpObservability\Propagation\ServerTimingPropagator;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\ServerTiming\ServerTimingProcessor;
use n5s\WpObservability\Spool\CronScheduler;
use n5s\WpObservability\Spool\SpoolInterface;
use n5s\WpObservability\Trace\SpanContext;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\Tracer;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;

/**
 * Entry point, called once from wp-config.php before wp-settings.php:
 *
 *     $tracer = Bootstrap::fromEnvironment()->withLogger($logger)->withHttpClient($client)->boot();
 *
 * Fluent with*() options as in Rector's config builder (mutable builder, not PSR-7 clones). boot()
 * runs inside Rescue and returns null when observability is disabled, records nothing (withRecording()) or failed to
 * start. Every option is read by boot(): a with*() call made after it changes nothing.
 */
final class Bootstrap // phpcs:ignore Syde.Classes.PropertyLimit.TooManyProperties -- a fluent builder: one property per with*() option.
{
    private ?LoggerInterface $logger = null;

    private bool $rethrow = false;

    private bool $serverTiming = false;

    /** @var ?\Closure(): bool */
    private ?\Closure $serverTimingGate = null;

    private ?ClientInterface $httpClient = null;

    private ?RequestFactoryInterface $requestFactory = null;

    private ?StreamFactoryInterface $streamFactory = null;

    private bool $fastcgiFinishRequest = true;

    private ?SpoolInterface $spool = null;

    private bool $recording = true;

    private float $sqlQueriesSampleRate = 0.0;

    private bool $sqlQueriesMetrics = false;

    private int $spansLimit = SpansLimit::DEFAULT_LIMIT;

    /** The minimum given without a type, in milliseconds: every type's, unless the type has its own. */
    private ?float $spanMinDuration = null;

    /** @var array<string, float> the minimums given with a type, in milliseconds, by type */
    private array $spanMinDurations = [];

    private ?Collectors $collectors = null;

    private bool $openTelemetry = false;

    /** withServiceInstance()'s value, null when the site never called it: the identity then follows the metrics */
    private ?bool $serviceInstance = null;

    /** withHostName()'s value, null when the site never called it: the name is then written, and nothing said */
    private ?bool $hostName = null;

    private string $serviceVersion = '';

    private bool $clientAddress = false;

    private bool $tracePropagationMeta = false;

    /** @var ?array<mixed> withTracePropagationTargets()'s list, null for every host; checked by boot() */
    private ?array $tracePropagationTargets = null;

    private bool $transactionNameMeta = false;

    private bool $exceptionMessages = true;

    private bool $errorHandler = true;

    private int $errorLevels = \E_ALL;

    private int $errorsLimit = ErrorCollector::DEFAULT_LIMIT;

    private ?LoggerInterface $errorLogger = null;

    private string $logLevel = LogLevel::DEBUG;

    /** @var array<string, Channel> withLogChannels()'s channels, by value */
    private array $logChannels = [];

    private bool $booted = false;

    /** @var \Closure(): bool */
    private readonly \Closure $headersSent;

    /** @var \Closure(string, bool): void */
    private readonly \Closure $header;

    /** @var \Closure(string): bool */
    private readonly \Closure $functionExists;

    /**
     * @param \Closure(string): mixed $env
     * @param ?\Closure(): bool $headersSent defaults to headers_sent(); with $header, a seam for the tests, which
     *                                     call this private constructor from a bound closure: header() is silent under
     *                                     the CLI
     * @param ?\Closure(string, bool): void $header defaults to header()
     * @param ?\Closure(string): bool $functionExists defaults to function_exists(), asked whether zlib's gzencode() exists
     *                                               when a signal asks for gzip, and whether a finish-request function
     *                                               does: a seam for the tests, which run with zlib and without one
     * @param ?\Closure(): (string|false) $gethostname null for gethostname(), resolved only when the identity of
     *                                              withServiceInstance() is on and function_exists() says it exists,
     *                                              never here: a host may disable it, and a first-class callable of a
     *                                              disabled function throws, before boot() could contain it
     * @param ?\Closure(): (int|false) $getmypid null for getmypid(), resolved as $gethostname is
     * @param ?\Closure(string, bool): mixed $define null for define(), given to the SQL collector, which defines
     *                                              SAVEQUERIES at the boot: a seam for the tests, where a constant
     *                                              defined in the process would stay for every later test
     * @param ?\Closure(string): bool $defined null for defined(), with $constant the reader of the WordPress constants,
     *                                        handed to every collaborator that reads one through a seam:
     *                                        Constants::createFromDefined() at the boot, in the resource and in the cron
     *                                        collector, the phases' guarded boundaries, the bootstrap boundary's
     *                                        WP_CONTENT_URL, the SQL collector's SAVEQUERIES and the directories of
     *                                        BacktraceFactory. A seam for the tests, which cannot define WP_CLI or
     *                                        WP_ENVIRONMENT_TYPE in their process. Still read from the process: the
     *                                        drop-in collector's WP_CONTENT_DIR (its file check), and whatever WordPress
     *                                        itself reads
     * @param ?\Closure(string): mixed $constant null for constant(), read only for a defined constant
     * @param ?\Closure(): (array<mixed>|false) $getrusage null for getrusage(), resolved as $gethostname is, at every
     *                                                   boot: the CPU time of the request on the root
     * @param bool $isThreadSafe ZEND_THREAD_SAFE (PHP_ZTS): a thread-safe PHP reads no CPU time, since getrusage()
     *                           counts every thread of the process; a seam for the tests, which run on one build
     */
    private function __construct(
        private readonly \Closure $env,
        ?\Closure $headersSent = null,
        ?\Closure $header = null,
        ?\Closure $functionExists = null,
        private readonly ?\Closure $gethostname = null,
        private readonly ?\Closure $getmypid = null,
        private readonly ?\Closure $define = null,
        private readonly ?\Closure $defined = null,
        private readonly ?\Closure $constant = null,
        private readonly ?\Closure $getrusage = null,
        private readonly bool $isThreadSafe = \ZEND_THREAD_SAFE,
    ) {

        $this->headersSent = $headersSent ?? \headers_sent(...);
        $this->header = $header ?? \header(...);
        $this->functionExists = $functionExists ?? \function_exists(...);
    }

    /**
     * @param ?callable(string): mixed $env defaults to getenv() then $_SERVER; a non-string result (getenv()'s
     *                                      false) counts as unset, so getenv(...) itself is a valid reader. It
     *                                      answers the OTEL_* variables and, in a WP-CLI run, TRACEPARENT and
     *                                      TRACESTATE: a reader that only knows OTEL_* loses the incoming parent there
     */
    public static function fromEnvironment(?callable $env = null): self
    {
        $env ??= static function (string $name): ?string {
            $value = \getenv($name);
            if (\is_string($value)) {
                return $value;
            }
            $server = $_SERVER[$name] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- environment variables are read verbatim; Configuration and SpanContext::fromTraceparent() validate them.

            return \is_string($server) ? $server : null;
        };

        return new self($env(...));
    }

    public function withLogger(LoggerInterface $logger): self
    {
        $this->logger = $logger;

        return $this;
    }

    /** Development only: failures are logged, then rethrown. Never in production. */
    public function withRethrow(bool $rethrow = true): self
    {
        $this->rethrow = $rethrow;

        return $this;
    }

    /**
     * Pass a closure as the gate, not a function name: wp-config.php runs before WordPress defines its
     * capability functions, so withServerTiming('is_user_logged_in') is a TypeError at that point.
     *
     * @param ?callable(): bool $gate defaults to current_user_can('manage_options')
     */
    public function withServerTiming(?callable $gate = null): self
    {
        $this->serverTiming = true;
        $this->serverTimingGate = $gate === null ? null : $gate(...);

        return $this;
    }

    /**
     * Under PHP-FPM or LiteSpeed the export runs in the worker after the response has been flushed, and the
     * worker stays busy until it returns; elsewhere (mod_php, CGI) the visitor waits for it, so each batch gets one
     * attempt there and no retry. A WP-CLI run or a script run from a shell has no visitor, and retries. The export timeout (OTEL_EXPORTER_OTLP_TIMEOUT, 10 seconds by default) is one
     * budget for every send of the final step, its retries and their waits included, counted from the finish call;
     * it does not interrupt an attempt in flight, which only the client's own timeout bounds. Give the client a short
     * connect and total timeout (about 1 to 2 seconds): the worst case is the export timeout plus one timeout of the
     * client, and a client without one has no bound. The factories default to the client when it implements them
     * (Art4's adapter does). Under WP-CLI the log records also leave while the command runs, each time a batch is
     * full. With OTEL_METRICS_EXPORTER=otlp every web request, sampled or not, sends its metrics last, after its log
     * records and its spans, in one more request within the same budget; a WP-CLI run or a script run from a shell
     * sends the metrics the site's code recorded, if any, in one request at its end.
     */
    public function withHttpClient(ClientInterface $client, ?RequestFactoryInterface $requestFactory = null, ?StreamFactoryInterface $streamFactory = null): self
    {
        $this->httpClient = $client;
        $this->requestFactory = $requestFactory;
        $this->streamFactory = $streamFactory;

        return $this;
    }

    /**
     * On by default: once the trace has ended, fastcgi_finish_request() (PHP-FPM), else
     * litespeed_finish_request() (LiteSpeed), flushes the response before the export, the pair WordPress
     * core calls in wp-cron.php. It runs after the whole shutdown action, so after everything that can
     * still write. The opt-out exists for unusual setups; with it the visitor of a web request waits for the export,
     * the metrics' request included when metrics are on, which then gives each batch one attempt and no retry.
     */
    public function withFastcgiFinishRequest(bool $enabled = true): self
    {
        $this->fastcgiFinishRequest = $enabled;

        return $this;
    }

    /**
     * Off by default. A request served over HTTP writes its log records, spans and metrics to the spool instead of
     * sending them: its final step makes no network call, and a visitor never waits for the endpoint, under mod_php
     * either. A drain sends what the spool holds later, in a few large requests: a WP-Cron event every minute, which
     * needs WordPress's loopback request, and `wp observability flush` for a system cron. Telemetry then reaches the
     * backend one to two minutes late, and the metrics are added up per series and per minute. A WP-CLI run and a script
     * run from a shell keep sending directly. Every OTEL_* variable keeps its meaning, now for the drain's requests (the
     * endpoints, the headers, the timeouts, the compression, the batch sizes), and the drain sends through the client of
     * withHttpClient(); a signal that is off or has no endpoint is not written. When the spool cannot take an entry, it
     * is lost and said, never sent instead. With a spool, withServiceInstance() names the host, not the PHP process: the
     * drain is the one writer of a host's series. A spool implementing PSR-3's LoggerAwareInterface gets the logger of
     * withLogger().
     *
     *     ->withSpool(new FileSpool('/home/site/spool'))
     */
    public function withSpool(SpoolInterface $spool): self
    {
        $this->spool = $spool;

        return $this;
    }

    /**
     * On by default. Off, the boot records nothing: no trace, no log record, no metric, no error handler, no header and
     * no meta, and Observability::get() stays the inert object of a disabled boot. It still reads the configuration,
     * says its lines about the export and, with withSpool(), registers the drain's two triggers: the WP-Cron event and,
     * in a WP-CLI run, `wp observability flush`, which send what the boots that record wrote. For a context that must
     * drain and not be recorded, which leaving boot() out cannot give: the command and the event's callback exist only
     * where a boot registered them. A value and not a callable: wp-config.php runs once per process, and the constants
     * that name a context there are defined before it loads: WP_CLI in a WP-CLI run, DOING_CRON in a wp-cron.php
     * request only (not under ALTERNATE_WP_CRON, nor in `wp cron event run`, which define it later).
     *
     *     ->withRecording(!\defined('WP_CLI'))
     *
     * A WP-CLI run that records nothing neither reads nor writes TRACEPARENT: its child processes inherit the value it
     * received. Without a spool the boot does what leaving boot() out does: it reads no configuration, checks no option,
     * says nothing and registers nothing. OTEL_SDK_DISABLED=true still turns everything off, the drain included. Not an
     * OTEL_* variable: OpenTelemetry has none that keeps a sender while the SDK is off.
     */
    public function withRecording(bool $enabled = true): self
    {
        $this->recording = $enabled;

        return $this;
    }

    /**
     * The fraction of exported traces that also carry one span per SQL query (0 by default). Those requests define
     * SAVEQUERIES at the boot when it is not defined yet, which makes WordPress build a backtrace summary per query and keep
     * every query in memory: pick a small rate in production. With withSqlQueriesMetrics() SAVEQUERIES is already
     * defined on every request served over HTTP, and the spans then cost only their own work. A local draw, made only
     * for an exported trace: it never reads the traceparent, but a sampled one forces the export under a parent-based
     * ratio sampler, and the draw with it (at a rate of 1, SAVEQUERIES on every such request). Not an OTEL_* variable,
     * OpenTelemetry has no name for it; read your own variable here to vary it per environment. Checked by boot(), which
     * fails on a rate outside [0, 1].
     */
    public function withSqlQueriesSampleRate(float $rate): self
    {
        $this->sqlQueriesSampleRate = $rate;

        return $this;
    }

    /**
     * Off by default. Records the duration of every SQL query that reaches wpdb::log_query() into the histogram
     * db.client.operation.duration, on every request served over HTTP, whether its trace is exported or not, with the
     * span's own value when the SQL draw gives the query a span. To time the queries, SAVEQUERIES is defined on each
     * such request, at the boot, when it is not defined yet: WordPress then builds a backtrace summary per query and keeps every
     * query of the request in memory until it ends, so a request that runs tens of thousands of queries can reach
     * memory_limit. Needs the metrics exported (OTEL_METRICS_EXPORTER=otlp, a metrics endpoint and an HTTP client):
     * without them it does nothing, and one warning says so. Nothing in a WP-CLI run or a script run from a shell, which
     * send none of the package's own metrics. A SAVEQUERIES defined as false above the boot call turns it off, with one warning. Off, no such metric is
     * sent, even from a trace that carries SQL spans. Not an OTEL_* variable, OpenTelemetry has no name for it.
     */
    public function withSqlQueriesMetrics(bool $enabled = true): self
    {
        $this->sqlQueriesMetrics = $enabled;

        return $this;
    }

    /**
     * The most detail spans one trace holds (SQL, HTTP, plugin and drop-in loads, the rendering units of a page but its
     * head and footer, dynamic blocks, and the spans third-party code asks for, the custom and otel types), 1,000 by
     * default as Datadog's spans_limit. Phases and work spans never count, nor do the spans shorter than
     * withSpanMinDuration(). The root span carries the number of spans refused, by type, counting those too: a count
     * says how many spans of a type the trace hides, not that it reached the limit. Checked by boot(), which fails on a
     * negative limit.
     */
    public function withSpansLimit(int $limit): self
    {
        $this->spansLimit = $limit;

        return $this;
    }

    /**
     * The duration in milliseconds below which a detail span is not recorded, after Elastic APM's span_min_duration:
     * without a type for every type, with one for that type (db, plugin, theme, block, or custom and otel, the spans
     * third-party code asks for). A type's minimum is its own value whenever one was given, whatever the order of the
     * calls; else the value given without a type; else its default, 1 ms for plugin, block and otel and 0 for the
     * others. A later call for the same type replaces that type's value, and a later call without a type replaces the
     * value without a type, never a type's own. So withSpanMinDuration(0.5) raises the others to 0.5 ms and lowers
     * plugin, block and otel to it. A span exactly at the minimum is kept. A shorter one takes no place in
     * withSpansLimit(), is counted with the refusals on the root span, and the spans it contained go to the span that
     * contains it. Never filtered:
     * phases and sub-phases, work spans, the first head and footer of a trace, drop-in loads (a page-cache hit is the
     * advanced-cache.php span alone), SQL queries whose wall-clock measure is negative, outgoing HTTP calls, which
     * take their place before they end (neither http nor dropin is a type here), a custom or otel span with an error
     * status or an exception event, and failed SQL queries whose error the package reads: mysqli_errno() on the dbh of
     * the global $wpdb. An error it cannot read (a handle that is no mysqli, a dbh that is no declared property, a
     * query on a second wpdb) leaves an ordinary query, which the db minimum can drop. Not an OTEL_* variable,
     * OpenTelemetry has none. Checked by boot(), which fails on another type or a negative, NAN or INF value.
     */
    public function withSpanMinDuration(float $milliseconds, ?string $type = null): self
    {
        if ($type === null) {
            $this->spanMinDuration = $milliseconds;

            return $this;
        }
        $this->spanMinDurations[$type] = $milliseconds;

        return $this;
    }

    /**
     * Off by default. Code written against open-telemetry/api (Object Cache Pro's open-telemetry tracer, a library
     * calling Globals::tracerProvider()) then records its spans into this trace, as otel spans, and
     * Span::getCurrent()->getContext() gives the trace's ids to code that correlates logs. Where metrics are exported,
     * Globals::meterProvider() gives meters whose counters and histograms record into Observability::getMeter()'s, each
     * under its meter's instrumentation scope; the other kinds of instruments do nothing. Needs open-telemetry/api 1.1
     * or later, which the package only suggests: without it, or when its tracing interfaces ask for something the
     * bridge does not implement, boot() logs one warning and installs no bridge; when only its metrics interfaces do,
     * one warning and no meter provider.
     */
    public function withOpenTelemetry(bool $enabled = true): self
    {
        $this->openTelemetry = $enabled;

        return $this;
    }

    /**
     * Writes service.instance.id on the resource of every export: one value per PHP process, the same for every request
     * the process serves (a PHP-FPM worker, an Apache child), different on two hosts. It is the UUID version 5 of the
     * host name and the process id under the semantic conventions' namespace: the process id never leaves the process,
     * the host name only as host.name (withHostName()).
     * Not called, it is on whenever the boot exports metrics (OTEL_METRICS_EXPORTER=otlp, a metrics endpoint and an
     * HTTP client) for a request served over HTTP: workers sharing one identity write the same series, and a reader
     * adding delta points up loses some. A WP-CLI run or a script run from a shell, a new process at each run, would
     * write new series at each run: off there unless asked. False turns it off; true turns it on whatever the metrics, WP-CLI
     * included. Under plain CGI every
     * request is a process of its own, and the threads of a threaded server share their process's value. A non-empty
     * service.instance.id set in OTEL_RESOURCE_ATTRIBUTES wins, with one warning when the site called this with true;
     * when gethostname() or getmypid() is disabled or fails, nothing is written and one warning says so. After the SDK's
     * service_instance detector, which draws a random UUID at each request instead.
     */
    public function withServiceInstance(bool $enabled = true): self
    {
        $this->serviceInstance = $enabled;

        return $this;
    }

    /**
     * On by default. Writes host.name on the resource of every export: what gethostname() answers, the machine or the
     * container that served the request, WP-CLI runs included. The environment cannot say it where every host of a
     * site reads the same file: this is the one resource attribute that differs between them. False writes none. A
     * non-empty host.name set in OTEL_RESOURCE_ATTRIBUTES wins, without a line: the environment decides. When
     * gethostname() is disabled or fails nothing is written, and one warning says so only to a site that called this
     * with true. With no identity (withServiceInstance()), it gives each host its own series. After the SDK's host
     * detector, on by default too.
     */
    public function withHostName(bool $enabled = true): self
    {
        $this->hostName = $enabled;

        return $this;
    }

    /**
     * Writes service.version on the resource of every export: the version of the site's own code, a release number, a
     * tag or a commit, which backends group errors and deployments by. The package finds none by itself: no source of
     * a site's version is reliable. Trimmed, so the content of a file a deployment writes can be given as read; empty,
     * nothing is written. A non-empty service.version set in OTEL_RESOURCE_ATTRIBUTES wins, without a line: the
     * environment decides. Written on the resource directly, never through putenv(), which a host may disable. After
     * Sentry's release option.
     */
    public function withServiceVersion(string $version): self
    {
        $this->serviceVersion = \trim($version);

        return $this;
    }

    /**
     * Off by default. Writes client.address on the root span of a request served over HTTP: REMOTE_ADDR when it is an
     * IP address, the machine that opened the connection to the web server. No forwarded header is read: behind a
     * reverse proxy or a CDN it is the proxy's address, unless the web server or wp-config.php, above this boot, restores
     * the visitor's into REMOTE_ADDR. An address is personal data: on, it leaves with every exported trace, neither
     * hashed nor shortened. Never on a metric or a log record, and nothing under WP-CLI. Sentry PHP's send_default_pii,
     * traceway's record_client_ip.
     */
    public function withClientAddress(bool $enabled = true): self
    {
        $this->clientAddress = $enabled;

        return $this;
    }

    /**
     * Off by default. Prints <meta name="traceparent" content="00-{trace-id}-{root-span-id}-{flags}"> in the page head,
     * before the head scripts, once per head (the front, the login screen, admin screens), for a browser SDK that reads
     * the trace context from the document: today OTel's document-load instrumentation. The flags are the boot's
     * sampling decision, exported or not, and a parent-based SDK follows them: with 00 it records no page load.
     * Independent of OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS, which sends the same value in a Server-Timing header. Keep
     * it off behind a page cache: a cached page serves the meta of the request that filled it, and those readers have
     * nothing else. Nothing in WP-CLI, cron, XML-RPC, admin-ajax and REST requests, which serve no page.
     */
    public function withTracePropagationMeta(bool $enabled = true): self
    {
        $this->tracePropagationMeta = $enabled;

        return $this;
    }

    /**
     * The hosts whose outgoing calls of the WordPress HTTP API (wp_remote_*(), WP_Http) get the trace context headers.
     * Never called or null: every call gets them. An empty list: none does. A list: only the calls whose URL has one of
     * these hosts, compared in lowercase, exactly: no port, path, scheme or pattern, and example.com does not cover
     * api.example.com. A redirect's destination gets the headers of the first request, whatever its host. Leaving the
     * site's own host out stops the link to its requests to itself (the WP-Cron spawn, Site Health's loopback checks).
     * No effect when OTEL_PROPAGATORS leaves tracecontext out. Sentry PHP's trace_propagation_targets. Checked by boot(),
     * which fails on an entry that is not a bare host name ("api.example.com", "localhost", "[::1]").
     *
     * @param ?list<string> $targets
     */
    public function withTracePropagationTargets(?array $targets): self
    {
        $this->tracePropagationTargets = $targets;

        return $this;
    }

    /**
     * Off by default. Prints <meta name="transaction-name" content="single.post"> in the page head, next to the
     * traceparent meta when both are on: the root span's name without its HTTP method, for the site's JavaScript to name
     * the browser's page load after the WordPress request. The namers run when the head prints, so admin and login
     * screens are named there instead of at the end of the request. Nothing while the request has no name yet, and in
     * the contexts withTracePropagationMeta() skips. Printed whether the trace is sampled or not. Unlike the trace
     * context, the name follows the URL: it can stay on behind a page cache.
     */
    public function withTransactionNameMeta(bool $enabled = true): self
    {
        $this->transactionNameMeta = $enabled;

        return $this;
    }

    /**
     * On by default: the message of an exception or an error the package exports (an exception event, its log record,
     * an exception.message attribute third-party code gives, the description of an error status the OpenTelemetry
     * bridge receives) goes through one rule: a stack trace copied into it is cut, tags are stripped, the credentials
     * and the query string of every URL are removed, 2,000 bytes at most. Any other value a message interpolates (an
     * email address, a user name) still leaves the host. Off, every message is left out: the type and the location
     * alone. After New Relic's strip_exception_messages.
     */
    public function withExceptionMessages(bool $enabled = true): self
    {
        $this->exceptionMessages = $enabled;

        return $this;
    }

    /**
     * On by default: an error handler and an exception handler, registered at boot and again on top at the end of
     * muplugins_loaded, plugins_loaded, after_setup_theme, init and wp_loaded, capture the errors a reported level raises
     * and every uncaught throwable, then call the handler they replaced and return its value: PHP's display, the
     * debug.log and core's error page stay what they are without the package. A shutdown function registered at boot,
     * before core's, reads the fatal errors no handler sees. Each captured error becomes an exception event on the span
     * open when it happened (an exported trace only), the error status when it ends the request, and a log record. Off,
     * nothing is registered: Observability::recordException() still records.
     */
    public function withErrorHandler(bool $enabled = true): self
    {
        $this->errorHandler = $enabled;

        return $this;
    }

    /**
     * The levels captured, E_ALL by default, among those error_reporting() reports when the error is raised: an error
     * silenced with @, or a level the site's mask leaves out (notices and deprecations without WP_DEBUG), is never
     * captured. The handler still calls the one it replaced for every level. The $error_levels of set_error_handler().
     */
    public function withErrorLevels(int $levels): self
    {
        $this->errorLevels = $levels;

        return $this;
    }

    /**
     * The distinct errors one request records at most, 100 by default: an error is its level (or its class), file,
     * line and message, and its repeats are counted on its record (log_count). Past the limit an error is counted and
     * dropped; an error that ends the request is always kept. The root span carries php.error.count and
     * php.error.dropped_count. Checked by boot(), which fails on a negative limit.
     */
    public function withErrorsLimit(int $limit): self
    {
        $this->errorsLimit = $limit;

        return $this;
    }

    /**
     * The site's own PSR-3 logger, which gets each captured error when it is captured (a fatal error at the end of the
     * request), at the PSR-3 level of its severity, with its raw message: a throwable under the exception key, a PHP
     * error with code, file and line, Monolog's keys. A repeated error is logged once. Not withLogger(), which receives
     * the package's own failures.
     */
    public function withErrorLogger(LoggerInterface $logger): self
    {
        $this->errorLogger = $logger;

        return $this;
    }

    /**
     * The lowest PSR-3 level, in any case, that a call to the PSR-3 logger of Observability::getLogger() records, debug
     * by default: every call is a record. A call below it costs the level's lookup and one comparison, and an unknown
     * level still throws. The captured errors (withErrorLevels()) and recordException() do not read it. Not an OTEL_*
     * variable, OpenTelemetry has none for a minimum severity: read your own variable here. Checked by boot(), which
     * fails on a level PSR-3 does not define. After the level of a Monolog handler in Symfony's configuration.
     */
    public function withLogLevel(string $level): self
    {
        $this->logLevel = $level;

        return $this;
    }

    /**
     * Off by default. Records, as log records, the failures of WordPress subsystems that raise no PHP error, one channel
     * per subsystem: a mail that wp_mail() could not send (mail), an event wp-cron.php could not reschedule or
     * unschedule (cron), a REST dispatch that answers 500 or more (rest), an automatic update that failed (update). Each
     * record is exported under the channel's name as its instrumentation scope, on every request, sampled or not, with
     * its repeats counted on it (log_count); 100 distinct failures per request at most, every channel together. Never
     * called, or called without a channel, nothing is listened to. A later call replaces the channels of an earlier one;
     * a channel given twice counts once; ...Channel::cases() turns on every channel, those added later included. A REST
     * dispatch that answers 500 or more has the error status on its span whether rest is on or not. Not an OTEL_*
     * variable, OpenTelemetry has none for it. After Wonolog's Configurator::withChannels().
     *
     *     ->withLogChannels(Channel::Mail, Channel::Cron, Channel::Rest)
     */
    public function withLogChannels(Channel ...$channels): self
    {
        $this->logChannels = [];
        foreach ($channels as $channel) {
            $this->logChannels[$channel->value] = $channel;
        }

        return $this;
    }

    /**
     * Also sets the Observability object Observability::get() returns, on the first boot() of this builder only: an
     * inert one before start(), which a successful boot replaces with the wired one. Refused, and logged, once another
     * builder booted successfully in this process (a boot copied into a mu-plugin, a configuration file included twice):
     * a second pipeline would double the export and the Server-Timing fields, and the wired object stays the first's. A
     * boot that records nothing and registered the drain's triggers counts as one: a second would run the drain twice.
     * A disabled or failed boot, or one that records nothing and has no drain, does not block a later builder.
     */
    public function boot(): ?Tracer
    {
        $rescue = new Rescue($this->logger ?? new NullLogger(), $this->rethrow);
        // Before start(), so a disabled or failed boot leaves a registry too: an unattached one, where a
        // late add() queues harmlessly. Only a successful boot replaces it with the attached registry.
        $this->collectors ??= new Collectors($rescue);
        if (!$this->booted) {
            // Only a boot that registered something sets a booted object: the one static says whether one already ran.
            if (Observability::get()->isBooted()) {
                return $rescue->run(static function (): ?Tracer {
                    throw new LogicException('Bootstrap::boot() has already run on another builder: a second boot would build a second pipeline.');
                });
            }
            Observability::set(new Observability($rescue, new SystemClock(), $this->collectors, new WpHookKitHooks($rescue)));
        }

        return $rescue->run(fn (): ?Tracer => $this->start($rescue));
    }

    /**
     * The collector registry, for late registration by integrators and plugins. Usable after any boot():
     * when observability is disabled or failed to start, add() queues the collector and nothing runs.
     */
    public function getCollectors(): Collectors
    {
        return $this->collectors ?? throw new LogicException('Call Bootstrap::boot() before getCollectors().');
    }

    /**
     * The boot, in the order a site, WordPress or a backend can tell: the lines said, the processors added, the
     * collectors attached, the emitters and the drain's triggers registered, the registry exposed, the bridge activated,
     * the final step registered, the accessor set, the header sent. The objects come from the Container, which builds
     * each one the first time it is asked for. The order they are built in shows in one place, the order of the metrics
     * in a body, which follows the order their instruments were created: see the processors below.
     */
    private function start(Rescue $rescue): ?Tracer
    {
        if ($this->booted) {
            throw new LogicException('Bootstrap::boot() has already run: a second boot would build a second pipeline.');
        }
        $this->booted = true;
        // Nothing to record and no drain to register: as a boot() left out, nothing is read, checked or said.
        if (!$this->recording && !$this->spool instanceof SpoolInterface) {
            return null;
        }
        $configuration = Configuration::fromEnvironment($this->env);
        foreach ($configuration->warnings as $warning) {
            $rescue->warning('[wp-observability] ' . $warning);
        }
        if ($configuration->disabled) {
            return null;
        }
        if (!$this->recording) {
            $this->startDrain($rescue, $configuration);

            return null;
        }
        // First, so the request's CPU time counts the boot; what PHP did before it is not counted.
        $getrusage = $this->createGetrusage();
        $usage = $getrusage instanceof \Closure ? $getrusage() : null;
        // A bad option fails the boot here, the first one in the order of the checks of Options.
        $container = new Container($this->createOptions(), $configuration, $rescue, $this->env, $this->functionExists, $this->gethostname, $this->getmypid, $this->define, $this->defined, $this->constant, $getrusage, $usage);
        $tracer = $container->getTracer();

        // What a half-configured site is told, in this order: the identity, then the export.
        $this->sayExport($rescue, $container, $container->getServiceInstanceWarning(), $container->getHostNameWarning(), $container->getExceptionSignalWarning());

        // The processors, in the order they receive a span: the exporter, the request's metrics, then Server-Timing.
        $spanExporter = $container->getSpanExporter();
        if ($spanExporter instanceof SpanExporter) {
            $tracer->addSpanProcessor($spanExporter);
        }
        $logRecordExporter = $container->getLogRecordExporter();
        if ($logRecordExporter instanceof LogRecordExporter) {
            $container->logger->addLogRecordProcessor($logRecordExporter);
        }
        // The metrics' exporter on the meter, and with it the processor that records the request's measurements when
        // the root ends: nothing is recorded when nothing exports them. After the span exporter: the root has started,
        // and its id is the one the processor acts on. Before the collectors are asked for: the meter lists a body's
        // metrics in the order their instruments were created, and the request's own come first.
        $meter = $container->getMeter();
        $metricExporter = $container->getMetricExporter();
        if ($meter instanceof Meter && $metricExporter instanceof MetricExporter) {
            $meter->addMetricExporter($metricExporter);
            $tracer->addSpanProcessor(new SpanMetricsProcessor($meter, $tracer->getRootSpan()->getSpanId()));
        }
        // The drain, with the exporters: it calls the site's spool and constructors that check their arguments, so a
        // drain that cannot be built fails the boot here, before any collector, handler or hook is registered.
        $container->getShipper();
        $warning = $container->getSqlQueriesMetricsWarning();
        if ($warning !== null) {
            $rescue->warning('[wp-observability] ' . $warning);
        }
        $serverTiming = $container->getServerTimingProcessor();
        if ($serverTiming instanceof ServerTimingProcessor) {
            $tracer->addSpanProcessor($serverTiming);
        }

        // The collectors, in the order Container::getCollectors() gives them.
        $collectors = $container->getCollectors();
        $collectors->attach($tracer);
        // The emitters print output and record no span: registered here, after every collector, never through
        // Collectors. The Server-Timing emitter after the PhaseCollector: its admin_init callback and the
        // admin_init:end mark share PHP_INT_MAX, and the header must carry wp.admin.init.
        $container->createServerTimingEmitter()?->register($tracer);
        $container->createMetaEmitter()?->register($tracer);
        // The drain's two triggers, in every context that has a spool: the event may fire in wp-cron.php, under a visitor's
        // request with ALTERNATE_WP_CRON, or in `wp cron event run`.
        $container->createCronScheduler()?->register();
        $container->createFlushCommand()?->register();
        // Exposed only once attach() and the emitters returned: when one throws, the boot fails and integrators keep
        // the unattached registry from boot(), never one attached to a tracer nobody will end.
        $this->collectors = $collectors;

        // The final step, built with every option it reads read now, before the bridge is activated: activated just
        // before the registration, a boot failing earlier leaves nothing in OpenTelemetry's context.
        $handler = $container->createShutdownHandler();
        $container->getConfigurator()?->activate();
        $handler->register();
        Observability::set($container->getObservability());
        // Last: a boot that fails sends no context for a trace nobody will export. Still in wp-config.php, before any
        // output. Its own Rescue: a failing header() (a site error handler throwing on its warning) costs the header
        // only.
        $rescue->run(fn () => $this->sendHeaders($tracer, $container->context, $configuration->responsePropagators));

        return $tracer;
    }

    /**
     * The boot of withRecording(false) with a spool: what the site is told about its export (the endpoint, the client,
     * the compression; not the lines of a resource or of spans this boot does not have), then the drain's two triggers,
     * and nothing else. No tracer is built, so nothing is drawn, read from the request or registered for its end; the
     * options are checked by Options as at any boot, and a drain that cannot be built fails this one too. With a drain,
     * the accessor gets a booted object, still inert, which refuses a second builder; without one (no endpoint, no
     * client) nothing was registered, and the accessor keeps the object of boot().
     */
    private function startDrain(Rescue $rescue, Configuration $configuration): void
    {
        $container = new Container($this->createOptions(), $configuration, $rescue, $this->env, $this->functionExists, $this->gethostname, $this->getmypid, $this->define, $this->defined, $this->constant);
        $this->sayExport($rescue, $container);
        $scheduler = $container->createCronScheduler();
        if (!$scheduler instanceof CronScheduler) {
            return;
        }
        $scheduler->register();
        $container->createFlushCommand()?->register();
        Observability::set(new Observability($rescue, new SystemClock(), $this->getCollectors(), new WpHookKitHooks($rescue), drainOnly: true));
    }

    /**
     * The lines of a half-configured export, after those given, each said once. A client without its factories fails
     * the boot after them and before the compression's line.
     */
    private function sayExport(Rescue $rescue, Container $container, ?string ...$warnings): void
    {
        $exporterOptions = $container->getExporterOptions();
        foreach (\array_filter([...$warnings, ...$exporterOptions->warnings]) as $warning) {
            $rescue->warning('[wp-observability] ' . $warning);
        }
        if (!$container->hasExport()) {
            return;
        }
        $container->getFactories();
        if ($exporterOptions->compressionWarning !== null) {
            $rescue->warning('[wp-observability] ' . $exporterOptions->compressionWarning);
        }
    }

    /** What the site stated, checked: every with*() option but withRethrow(), read once, at the boot. */
    private function createOptions(): Options
    {
        return new Options(
            logger: $this->logger,
            serverTiming: $this->serverTiming,
            serverTimingGate: $this->serverTimingGate,
            httpClient: $this->httpClient,
            requestFactory: $this->requestFactory,
            streamFactory: $this->streamFactory,
            fastcgiFinishRequest: $this->fastcgiFinishRequest,
            spool: $this->spool,
            sqlQueriesSampleRate: $this->sqlQueriesSampleRate,
            sqlQueriesMetrics: $this->sqlQueriesMetrics,
            spansLimit: $this->spansLimit,
            spanMinDuration: $this->spanMinDuration,
            spanMinDurations: $this->spanMinDurations,
            openTelemetry: $this->openTelemetry,
            serviceInstance: $this->serviceInstance,
            hostName: $this->hostName,
            serviceVersion: $this->serviceVersion,
            clientAddress: $this->clientAddress,
            tracePropagationMeta: $this->tracePropagationMeta,
            tracePropagationTargets: $this->tracePropagationTargets,
            transactionNameMeta: $this->transactionNameMeta,
            exceptionMessages: $this->exceptionMessages,
            errorHandler: $this->errorHandler,
            errorLevels: $this->errorLevels,
            errorsLimit: $this->errorsLimit,
            errorLogger: $this->errorLogger,
            logLevel: $this->logLevel,
            logChannels: $this->logChannels,
        );
    }

    /**
     * The Server-Timing field of the root's context, for a RUM SDK to join this trace, sent at the end of a successful
     * boot: no output has started, and it covers every exit the package cannot hook (a page-cache hit, an early exit,
     * a redirect). Added next to any other Server-Timing field, never replacing one. None under WP-CLI, where no
     * header can leave the process.
     *
     * @param list<ResponsePropagator> $propagators
     */
    private function sendHeaders(Tracer $tracer, RequestContext $context, array $propagators): void
    {
        if ($context === RequestContext::WpCli || !\in_array(ResponsePropagator::ServerTiming, $propagators, true) || ($this->headersSent)()) {
            return;
        }
        $root = new SpanContext($tracer->getTraceId(), $tracer->getRootSpan()->getSpanId(), $tracer->isSampled());
        ($this->header)('Server-Timing: ' . ServerTimingPropagator::render($root), false);
    }

    /**
     * The reader of the request's CPU time, null where it would be absent or wrong: getrusage() missing, or listed in
     * disable_functions (asked through function_exists() before the callable is written, which would throw), or a
     * thread-safe PHP, where it counts every thread of the process and PHP offers no per-thread reading.
     *
     * @return ?\Closure(): (array<mixed>|false)
     */
    private function createGetrusage(): ?\Closure
    {
        if ($this->isThreadSafe || !($this->functionExists)('getrusage')) {
            return null;
        }

        return $this->getrusage ?? \getrusage(...);
    }
}
