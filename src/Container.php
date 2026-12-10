<?php

declare(strict_types=1);

namespace n5s\WpObservability;

use Composer\Autoload\ClassLoader;
use Composer\InstalledVersions;
use n5s\WpObservability\Clock\SystemClock;
use n5s\WpObservability\Collector\AdminCollector;
use n5s\WpObservability\Collector\AjaxCollector;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\BlockCollector;
use n5s\WpObservability\Collector\CollectorInterface;
use n5s\WpObservability\Collector\Collectors;
use n5s\WpObservability\Collector\CoreCollector;
use n5s\WpObservability\Collector\CronCollector;
use n5s\WpObservability\Collector\CustomCollector;
use n5s\WpObservability\Collector\DropinCollector;
use n5s\WpObservability\Collector\ErrorCollector;
use n5s\WpObservability\Collector\ExceptionDataFactory;
use n5s\WpObservability\Collector\HookRegistry;
use n5s\WpObservability\Collector\HttpCollector;
use n5s\WpObservability\Collector\LogCollector;
use n5s\WpObservability\Collector\LoginCollector;
use n5s\WpObservability\Collector\MailCollector;
use n5s\WpObservability\Collector\MetricCollector;
use n5s\WpObservability\Collector\OverviewCollector;
use n5s\WpObservability\Collector\PhaseCollector;
use n5s\WpObservability\Collector\PluginLoadCollector;
use n5s\WpObservability\Collector\RestCollector;
use n5s\WpObservability\Collector\SqlCollector;
use n5s\WpObservability\Collector\StopwatchCollector;
use n5s\WpObservability\Collector\TemplateRequestCollector;
use n5s\WpObservability\Collector\ThemeCollector;
use n5s\WpObservability\Collector\UpdateCollector;
use n5s\WpObservability\Collector\WpCliCollector;
use n5s\WpObservability\Collector\XmlRpcCollector;
use n5s\WpObservability\Configuration\Configuration;
use n5s\WpObservability\Configuration\ExceptionSignal;
use n5s\WpObservability\Configuration\MetricsExporter;
use n5s\WpObservability\Configuration\Propagator;
use n5s\WpObservability\ErrorHandler\ErrorHandler;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Export\Otlp\Deadline;
use n5s\WpObservability\Export\Otlp\ExporterOptions;
use n5s\WpObservability\Export\Otlp\LogRecordExporter;
use n5s\WpObservability\Export\Otlp\LogsConverter;
use n5s\WpObservability\Export\Otlp\MetricConverter;
use n5s\WpObservability\Export\Otlp\MetricExporter;
use n5s\WpObservability\Export\Otlp\PsrTransport;
use n5s\WpObservability\Export\Otlp\PsrTransportFactory;
use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Export\Otlp\SpanConverter;
use n5s\WpObservability\Export\Otlp\SpanExporter;
use n5s\WpObservability\Export\Otlp\TransportFactoryInterface;
use n5s\WpObservability\Export\Otlp\TransportInterface;
use n5s\WpObservability\Hook\WpCliHooks;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Logs\Channel;
use n5s\WpObservability\Logs\ChannelLogger;
use n5s\WpObservability\Logs\Logger;
use n5s\WpObservability\Logs\LogRecordLimits;
use n5s\WpObservability\Logs\PsrLogger;
use n5s\WpObservability\Metrics\CustomMeter;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\OpenTelemetry\Configurator;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Propagation\MetaEmitter;
use n5s\WpObservability\Propagation\TraceContextPropagator;
use n5s\WpObservability\Propagation\TraceparentPresenter;
use n5s\WpObservability\Propagation\TransactionNamePresenter;
use n5s\WpObservability\Request\Constants;
use n5s\WpObservability\Request\Request;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\ServerTiming\ServerTimingEmitter;
use n5s\WpObservability\ServerTiming\ServerTimingProcessor;
use n5s\WpObservability\Spool\CronScheduler;
use n5s\WpObservability\Spool\FlushCommand;
use n5s\WpObservability\Spool\SpoolInterface;
use n5s\WpObservability\Spool\SpoolShipper;
use n5s\WpObservability\Spool\SpoolTransportFactory;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\AttributesFactory;
use n5s\WpObservability\Trace\ExceptionData;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use n5s\WpObservability\Trace\InstrumentationScope;
use n5s\WpObservability\Trace\ResourceInfo;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use n5s\WpObservability\Transaction\TransactionNamerInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;

/**
 * The objects of one boot, built from what the site stated (Options), what the environment states (Configuration) and
 * the process's seams. What every boot has is built by the constructor, in a fixed order, so that the request's facts
 * are read at a place written here. Every other shared object has one get*() method, which builds it the first time it
 * is asked for and returns the same one afterwards; it asks the other methods for what it needs, so the order of the
 * constructions is written nowhere. It shows in one place: the meter lists a body's metrics in the order their
 * instruments were created, and three constructors create instruments (SpanMetricsProcessor, built by
 * Bootstrap::start(), then the HTTP and the SQL collectors), so start() builds the processor before it asks for the
 * collectors, and createDetailCollectors() builds the SQL collector last. An object a boot may not have is a method
 * returning null, decided once; an object registered once and held by nobody here is built by a create*() method at
 * each call. After Wonolog's Factory and the class Symfony's container dumps, one method per shared service; an object
 * with one consumer is built inline where it is used. Not PSR-11: nothing is looked up by name.
 *
 * A method builds and returns. It registers nothing (no hook, no processor, no shutdown function, no static), says
 * nothing and sends nothing: what a site, WordPress or a backend can tell happens in Bootstrap::start(), or in its
 * startDrain() for a boot that records nothing, in an order written there, and a line a boot may have to say is data
 * that Bootstrap says. Four exceptions: getTracer() starts the
 * root span of the tracer it builds; getCollectors() queues the collectors, in their order, in the registry it builds
 * (nothing runs before attach()); getShipper() gives the site's spool the logger of withLogger(); and the read of
 * the host name, for host.name and for the identity, and the identity's read of the process id each run in their own
 * Rescue, as the header does, which logs a failed read where it happens: at the first call of
 * getServiceInstanceWarning(), of getHostNameWarning() for a site that asked for the name, or of an exporter's method,
 * whichever comes first. Any other failure is the boot's: it is thrown to start().
 *
 * @internal built by Bootstrap's boot
 */
final class Container // phpcs:ignore Syde.Classes.PropertyLimit.TooManyProperties -- one slot per object a boot may build.
{
    private readonly SystemClock $clock;

    private readonly Marks $marks;

    private readonly WpHookKitHooks $hooks;

    /** The message rule, on every boot, sampled or not: a captured error and a record the site logs need it. */
    private readonly ExceptionMessageSanitizer $sanitizer;

    private readonly BacktraceFactory $backtraces;

    private readonly AttributesFactory $attributesFactory;

    private readonly ExceptionDataFactory $exceptions;

    public readonly Logger $logger;

    public readonly Request $request;

    private readonly Constants $constants;

    public readonly RequestContext $context;

    private ?string $version = null;

    private ?InstrumentationScope $scope = null;

    private ?LogRecordLimits $logRecordLimits = null;

    private ?SpansLimit $spansLimit = null;

    private TraceContextPropagator|false|null $propagator = null;

    private ?Tracer $tracer = null;

    private ?bool $isHttpRequest = null;

    private ?ExporterOptions $exporterOptions = null;

    private ?Deadline $deadline = null;

    private Meter|false|null $meter = null;

    private CustomMeter|false|null $customMeter = null;

    /** @var ?array{?string, ?string} withServiceInstance()'s id, and the line to say about it */
    private ?array $serviceInstance = null;

    /** @var ?array{?string} the host name read once for the identity and for host.name, null inside when unreadable */
    private ?array $hostName = null;

    /** @var ?\Closure(): ResourceInfo */
    private ?\Closure $resource = null;

    private ?TransportFactoryInterface $transportFactory = null;

    private SpanExporter|false|null $spanExporter = null;

    private LogRecordExporter|false|null $logRecordExporter = null;

    private MetricExporter|false|null $metricExporter = null;

    private SpoolShipper|false|null $shipper = null;

    private ServerTimingProcessor|false|null $serverTimingProcessor = null;

    private ?HookRegistry $hookRegistry = null;

    private ChannelLogger|false|null $channelLogger = null;

    private ?CoreCollector $core = null;

    private ?TemplateRequestCollector $template = null;

    private ?RestCollector $rest = null;

    private ?AdminCollector $admin = null;

    private ?AjaxCollector $ajax = null;

    private ?CronCollector $cron = null;

    private WpCliCollector|false|null $wpCli = null;

    private ?LoginCollector $login = null;

    private ?XmlRpcCollector $xmlrpc = null;

    private ?PhaseCollector $phases = null;

    private CustomCollector|false|null $custom = null;

    private DropinCollector|false|null $dropins = null;

    private HttpCollector|false|null $http = null;

    private SqlCollector|false|null $sql = null;

    private ErrorHandler|false|null $errorHandler = null;

    private ?ErrorCollector $errors = null;

    private ?PsrLogger $psrLogger = null;

    private ?Collectors $collectors = null;

    private ?Observability $observability = null;

    /** @var ?list<TransactionNamerInterface> */
    private ?array $namers = null;

    private Configurator|false|null $configurator = null;

    /**
     * @param \Closure(string): mixed $env the boot's reader of the environment
     * @param \Closure(string): bool $functionExists asked whether zlib, a finish-request function, gethostname() and
     *                                               getmypid() exist
     * @param ?\Closure(): (string|false) $gethostname null for gethostname(), resolved only once function_exists() said
     *                                              it exists: a first-class callable of a disabled function throws
     * @param ?\Closure(): (int|false) $getmypid null for getmypid(), resolved as $gethostname is
     * @param ?\Closure(string, bool): mixed $define null for define(), given to the SQL collector
     * @param ?\Closure(string): bool $defined null for defined(), with $constant the reader of the WordPress constants
     * @param ?\Closure(string): mixed $constant null for constant(), read only for a defined constant
     * @param ?\Closure(): (array<mixed>|false) $getrusage the reader of the request's CPU time, null where there is none
     * @param array<mixed>|false|null $usage what it returned first of all, before the options were checked
     */
    public function __construct(
        private readonly Options $options,
        private readonly Configuration $configuration,
        private readonly Rescue $rescue,
        private readonly \Closure $env,
        private readonly \Closure $functionExists,
        private readonly ?\Closure $gethostname = null,
        private readonly ?\Closure $getmypid = null,
        private readonly ?\Closure $define = null,
        private readonly ?\Closure $defined = null,
        private readonly ?\Closure $constant = null,
        private readonly ?\Closure $getrusage = null,
        private readonly array|false|null $usage = null,
    ) {

        $this->clock = new SystemClock();
        $this->marks = new Marks();
        $this->hooks = new WpHookKitHooks($rescue);
        $this->sanitizer = new ExceptionMessageSanitizer($options->exceptionMessages);
        $this->backtraces = $this->createBacktraceFactory();
        $this->attributesFactory = new AttributesFactory($this->sanitizer);
        $this->exceptions = new ExceptionDataFactory($this->backtraces, $this->sanitizer);
        $this->logger = new Logger();
        $this->request = Request::createFromGlobals(...$configuration->requestCapturedHeaders);
        $this->constants = Constants::createFromDefined($defined, $constant);
        $this->context = RequestContext::determine($this->request, $this->constants);
    }

    /** Shared by the detail collectors and the root counters. A negative withSpansLimit() fails here. */
    public function getSpansLimit(): SpansLimit
    {
        return $this->spansLimit ??= new SpansLimit($this->options->spansLimit, $this->options->minDurations);
    }

    /**
     * The one propagator of every path, none without tracecontext in OTEL_PROPAGATORS: then no parent is read, no
     * TRACEPARENT written, no header added to an outgoing call.
     */
    public function getPropagator(): ?TraceContextPropagator
    {
        $this->propagator ??= \in_array(Propagator::TraceContext, $this->configuration->propagators, true) ? new TraceContextPropagator() : false;

        return $this->propagator ?: null;
    }

    /** The tracer, its root span started: the parent extracted, the sampling decision drawn. */
    public function getTracer(): Tracer
    {
        if ($this->tracer instanceof Tracer) {
            return $this->tracer;
        }
        $parent = $this->getPropagator()?->extract($this->createCarrier());
        $sampled = $this->configuration->sampler->shouldSample($parent?->sampled, $this->configuration->samplingRate, $this->random());
        $tracer = new Tracer($this->clock, $parent->traceId ?? TraceId::generate(), $sampled, $parent?->spanId, $parent?->traceState);
        $this->startRootSpan($tracer);

        return $this->tracer = $tracer;
    }

    /**
     * Whether the boot serves an HTTP request: its root carries http.request.method, which a WP-CLI root never does and
     * a script run from a shell does only when it sets REQUEST_METHOD itself. The one notion of it: the package's own
     * metrics, the identity's default, the retries and the spool all read it.
     */
    public function isHttpRequest(): bool
    {
        return $this->isHttpRequest ??= \is_string($this->getTracer()->getRootSpan()->getAttributes()->get('http.request.method'));
    }

    /** Which signals have a transport, and the lines of a half-configured export. */
    public function getExporterOptions(): ExporterOptions
    {
        return $this->exporterOptions ??= new ExporterOptions($this->configuration, $this->options->httpClient instanceof ClientInterface, $this->options->spool instanceof SpoolInterface, $this->functionExists);
    }

    /**
     * The meter, only when the boot exports metrics: when the metrics will have a transport. Otherwise nothing of metrics
     * is built, the identity that follows them stays off, and a request pays nothing for them.
     */
    public function getMeter(): ?Meter
    {
        $this->meter ??= $this->getExporterOptions()->hasTransport(Signal::Metrics) ? new Meter($this->clock) : false;

        return $this->meter ?: null;
    }

    /**
     * The meter the site's code records through, only where the boot exports metrics: elsewhere
     * Observability::getMeter() builds an inert one at its first call.
     */
    public function getCustomMeter(): ?CustomMeter
    {
        if ($this->customMeter === null) {
            $meter = $this->getMeter();
            $this->customMeter = $meter instanceof Meter ? new CustomMeter($meter, $this->attributesFactory, $this->rescue) : false;
        }

        return $this->customMeter ?: null;
    }

    /** The handlers withErrorHandler() asks for, with the levels of withErrorLevels(); none when it is off. */
    public function getErrorHandler(): ?ErrorHandler
    {
        $this->errorHandler ??= $this->options->errorHandler ? new ErrorHandler($this->options->errorLevels) : false;

        return $this->errorHandler ?: null;
    }

    /**
     * The PSR-3 logger of Observability::getLogger(), on every boot: the attribute rule, and a throwable under
     * "exception" flattened with the frames of an error the request survives (CustomCollector::FRAME_COUNT_LIMIT).
     * It reads the error collector's flag, so a captured error the site's logger sends back to it makes no second
     * record. Its records are cut and budgeted by the limits recordException() shares; its PSR-3 calls below
     * withLogLevel() record nothing.
     */
    public function getPsrLogger(): PsrLogger
    {
        if ($this->psrLogger instanceof PsrLogger) {
            return $this->psrLogger;
        }
        $exceptions = $this->exceptions;

        return $this->psrLogger = new PsrLogger(
            $this->rescue,
            $this->clock,
            $this->attributesFactory->createFromContext(...),
            static fn (\Throwable $throwable): ExceptionData => $exceptions->createFromThrowable($throwable, CustomCollector::FRAME_COUNT_LIMIT),
            $this->logger,
            $this->getTracer(),
            $this->getErrorCollector()->isLogging(...),
            $this->getLogRecordLimits(),
            $this->options->minimumSeverity,
        );
    }

    /**
     * The line of an identity withServiceInstance() cannot give, see serviceInstance(): a site that called it with true
     * and is ignored, or a default identity that cannot be read. Without the package's prefix.
     */
    public function getServiceInstanceWarning(): ?string
    {
        return $this->serviceInstance()[1];
    }

    /**
     * The line of a host name withHostName() cannot give: only for a site that called it with true, when the name
     * cannot be read and the environment sets none. Not called, a host that cannot name itself is told nothing, and
     * the name is not read before a resource needs it. Without the package's prefix.
     */
    public function getHostNameWarning(): ?string
    {
        if ($this->options->hostName !== true || $this->hasResourceAttribute('host.name') || $this->hostName() !== null) {
            return null;
        }

        return 'Bootstrap::withHostName() is ignored: the host name cannot be read (gethostname() is disabled or failed), so no host.name is added.';
    }

    /** The opt-in to the log records, on a boot that exports none, does nothing. Without the package's prefix. */
    public function getExceptionSignalWarning(): ?string
    {
        if (!$this->isLogsSignal() || $this->getExporterOptions()->hasEndpoint(Signal::Logs)) {
            return null;
        }

        return 'OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN=logs is ignored: no log record is exported (no logs endpoint, or OTEL_LOGS_EXPORTER=none), so the exception events stay on the spans.';
    }

    /**
     * withSqlQueriesMetrics() on a boot that was asked for metrics and cannot export them does nothing, and says so
     * once, after the export's own line: this one tells why SAVEQUERIES is not defined. Nothing when metrics are not
     * asked for: a wp-config.php shared by every environment writes the switch once and leaves
     * OTEL_METRICS_EXPORTER to decide. Nothing under WP-CLI either, where no query is measured whatever the export, nor
     * for a root without a method, which has a meter and no metric of its own. Without the package's prefix.
     */
    public function getSqlQueriesMetricsWarning(): ?string
    {
        if (!$this->options->sqlQueriesMetrics || $this->getMeter() instanceof Meter || $this->context === RequestContext::WpCli || $this->configuration->metricsExporter !== MetricsExporter::Otlp) {
            return null;
        }

        return 'Bootstrap::withSqlQueriesMetrics() is ignored: no metric is exported (it needs a metrics endpoint and an HTTP client), so db.client.operation.duration is not sent and SAVEQUERIES is not defined for it.';
    }

    /** Whether some signal has a transport and the client to send through: the condition of every exporter and the drain. */
    public function hasExport(): bool
    {
        return $this->getExporterOptions()->isEnabled() && $this->options->httpClient instanceof ClientInterface;
    }

    /**
     * The PSR-17 factories withHttpClient() was given, else the client itself when it implements them.
     *
     * @return array{RequestFactoryInterface, StreamFactoryInterface}
     * @throws InvalidArgumentException when one is missing
     */
    public function getFactories(): array
    {
        $client = $this->options->httpClient;
        $requestFactory = $this->options->requestFactory ?? ($client instanceof RequestFactoryInterface ? $client : null);
        $streamFactory = $this->options->streamFactory ?? ($client instanceof StreamFactoryInterface ? $client : null);
        if (!$requestFactory instanceof RequestFactoryInterface || !$streamFactory instanceof StreamFactoryInterface) {
            throw new InvalidArgumentException('withHttpClient() needs PSR-17 request and stream factories unless the client implements them.');
        }

        return [$requestFactory, $streamFactory];
    }

    /** The spans' exporter, when the traces have a transport. */
    public function getSpanExporter(): ?SpanExporter
    {
        if ($this->spanExporter === null) {
            $transport = $this->hasExport() ? $this->getExporterOptions()->createTransport(Signal::Traces, $this->getTransportFactory()) : null;
            $hasEvents = !$this->isLogsSignal() || !$this->getExporterOptions()->hasEndpoint(Signal::Logs);
            $this->spanExporter = $transport instanceof TransportInterface
                ? new SpanExporter($transport, new SpanConverter($hasEvents), $this->getResource(), $this->getScope(), $this->getTracer()->isSampled(), $this->configuration->tracesMaxExportBatchSize, $this->rescue)
                : false;
        }

        return $this->spanExporter ?: null;
    }

    /** The log records' exporter, when the logs have a transport. */
    public function getLogRecordExporter(): ?LogRecordExporter
    {
        if ($this->logRecordExporter === null) {
            $transport = $this->hasExport() ? $this->getExporterOptions()->createTransport(Signal::Logs, $this->getTransportFactory()) : null;
            $this->logRecordExporter = $transport instanceof TransportInterface
                ? new LogRecordExporter($transport, new LogsConverter(), $this->getResource(), $this->getScope(), $this->configuration->logsMaxExportBatchSize, $this->rescue, $this->createRequestAttributes())
                : false;
        }

        return $this->logRecordExporter ?: null;
    }

    /** The metrics' exporter, when the boot has a meter and the metrics a transport. */
    public function getMetricExporter(): ?MetricExporter
    {
        if ($this->metricExporter === null) {
            $transport = $this->hasExport() ? $this->getExporterOptions()->createTransport(Signal::Metrics, $this->getTransportFactory()) : null;
            $this->metricExporter = $this->getMeter() instanceof Meter && $transport instanceof TransportInterface
                ? new MetricExporter($transport, new MetricConverter(), $this->getResource(), $this->getScope(), $this->rescue)
                : false;
        }

        return $this->metricExporter ?: null;
    }

    /**
     * The drain of withSpool()'s spool, in every context, when something is exported: it sends through the endpoints'
     * transports with every retry, since no visitor waits for a cron event or a command, and a budget that never
     * starts, so that each request counts its timeout from its own start: a drain sends many requests, one final step's
     * budget would not hold them. The spool gets the logger of withLogger() when it asks for one: what only it knows (it
     * deleted windows to make room, windows pile up) is told there.
     */
    public function getShipper(): ?SpoolShipper
    {
        if ($this->shipper !== null) {
            return $this->shipper ?: null;
        }
        $spool = $this->options->spool;
        $client = $this->options->httpClient;
        if (!$spool instanceof SpoolInterface || !$client instanceof ClientInterface || !$this->hasExport()) {
            $this->shipper = false;

            return null;
        }
        if ($spool instanceof LoggerAwareInterface && $this->options->logger instanceof LoggerInterface) {
            $spool->setLogger($this->options->logger);
        }
        [$requestFactory, $streamFactory] = $this->getFactories();
        $transportFactory = new PsrTransportFactory($client, $requestFactory, $streamFactory, $this->clock, new Deadline($this->clock), PsrTransport::DEFAULT_MAX_RETRIES);
        $options = $this->getExporterOptions();

        return $this->shipper = new SpoolShipper(
            $spool,
            $this->rescue,
            $this->clock,
            $this->configuration->tracesMaxExportBatchSize,
            $this->configuration->logsMaxExportBatchSize,
            $options->createTransport(Signal::Traces, $transportFactory),
            $options->createTransport(Signal::Logs, $transportFactory),
            $options->createTransport(Signal::Metrics, $transportFactory),
        );
    }

    /**
     * The processor of the Server-Timing header, when withServerTiming() asked for it. None in a WP-CLI run: no header
     * can leave it, and a withServerTiming() call in wp-config.php applies to every context, so the processor would keep
     * every span of the run in memory for nothing.
     */
    public function getServerTimingProcessor(): ?ServerTimingProcessor
    {
        $this->serverTimingProcessor ??= $this->options->serverTiming && $this->context !== RequestContext::WpCli ? new ServerTimingProcessor() : false;

        return $this->serverTimingProcessor ?: null;
    }

    /**
     * The registry, holding the boot's collectors in the order they register: where two of them listen to one hook at
     * one priority, or to one mark, the first added runs first. Each line whose place matters says why.
     */
    public function getCollectors(): Collectors
    {
        if ($this->collectors instanceof Collectors) {
            return $this->collectors;
        }
        $hooks = $this->hooks;
        // A collector added after the boot registers inside Rescue: its failure is logged, not thrown at the plugin.
        $collectors = new Collectors($this->rescue);
        // First, ahead of the phases: Marks listeners fire in registration order, so a listener of the collector of the
        // spans third-party code asks for runs before the phase closes on the same mark.
        $custom = $this->getCustomCollector();
        if ($custom instanceof CustomCollector) {
            $collectors->add($custom);
        }
        // On every boot, sampled or not; its handlers are registered when the collectors attach.
        $collectors->add($this->getErrorCollector());
        // On every boot, sampled or not: a record the site logs is exported whatever the trace's sampling decision.
        $collectors->add(new LogCollector($hooks, $this->getPsrLogger()));
        // Only when the boot exports metrics: elsewhere the two actions have no listener.
        $customMeter = $this->getCustomMeter();
        if ($customMeter instanceof CustomMeter) {
            $collectors->add(new MetricCollector($hooks, $customMeter));
        }
        // Before the plugin-load collector: both listen on mu_plugin_loaded and network_plugin_loaded at PHP_INT_MIN,
        // and the first firing fixes the end of wp.bootstrap, where the first load starts. Added after it, the first
        // must-use or network plugin has no load span. Before the core collector too: see PhaseCollector::register().
        $collectors->add($this->getPhaseCollector());
        // Before the template collector: both act on `wp` at PHP_INT_MAX, and the Rest un-guess must run before
        // the template naming.
        $collectors->add($this->getRestCollector());
        $collectors->add($this->getAdminCollector());
        $collectors->add($this->getAjaxCollector());
        $collectors->add($this->getCronCollector());
        // Before the core collector: wp.cli closes on shutdown:start before wp.shutdown opens.
        $wpCli = $this->getWpCliCollector();
        if ($wpCli instanceof WpCliCollector) {
            $collectors->add($wpCli);
        }
        $collectors->add($this->getLoginCollector());
        $collectors->add($this->getXmlRpcCollector());
        $collectors->add($this->getTemplateCollector());
        $collectors->add(new OverviewCollector($hooks, $this->getSpansLimit(), $this->getrusage, $this->usage));
        foreach ($this->createDetailCollectors() as $collector) {
            $collectors->add($collector);
        }
        // After every collector that closes work spans on shutdown:start (REST dispatches, cron events): Marks
        // listeners fire in registration order, and wp.shutdown must not open as a child of a work span.
        $collectors->add($this->getCoreCollector());

        return $this->collectors = $collectors;
    }

    /** The cursor of the phase chain, over the boundaries of the core, template, REST and admin collectors. */
    public function getPhaseCollector(): PhaseCollector
    {
        if ($this->phases instanceof PhaseCollector) {
            return $this->phases;
        }
        $core = $this->getCoreCollector();
        $template = $this->getTemplateCollector();

        // The trunk's first state: the chain starts in wp.bootstrap at the root's start.
        return $this->phases = new PhaseCollector(
            [...$core->boundaries(), ...$template->boundaries(), ...$this->getRestCollector()->boundaries(), ...$this->getAdminCollector()->boundaries()],
            [...$core->subPhases(), ...$template->subPhases()],
            $this->marks,
            $this->clock,
            $this->hooks,
            'wp.bootstrap',
            defined: $this->defined,
        );
    }

    /** The collector of the spans third-party code asks for: on an exported trace only. */
    public function getCustomCollector(): ?CustomCollector
    {
        $this->custom ??= $this->getTracer()->isSampled()
            ? new CustomCollector($this->marks, $this->clock, $this->getSpansLimit(), $this->backtraces, $this->attributesFactory)
            : false;

        return $this->custom ?: null;
    }

    /** The drop-ins' load spans: on an exported trace only. */
    public function getDropinCollector(): ?DropinCollector
    {
        $this->dropins ??= $this->getTracer()->isSampled()
            ? new DropinCollector($this->hooks, $this->marks, $this->clock, $this->getSpansLimit(), $this->getHookRegistry())
            : false;

        return $this->dropins ?: null;
    }

    /**
     * The HTTP collector, with the consumers it has: the spans limit on an exported trace; the meter, which measures
     * every outgoing call when the boot exports metrics; the recorder of the http channel; and the propagator, which
     * writes the trace context into every outgoing call when the boot has targets, so it is built for an unsampled trace
     * too, the default configuration's every boot. None without any. The meter only when the root carries
     * http.request.method, the test SpanMetricsProcessor applies when the root ends: a script run from a shell has a
     * meter and no method, and each run, a new process with its own identity, would send series of its own; so does a
     * WP-CLI run, whose meter records the site's code alone.
     */
    public function getHttpCollector(): ?HttpCollector
    {
        if ($this->http !== null) {
            return $this->http ?: null;
        }
        $isSampled = $this->getTracer()->isSampled();
        $meter = $this->isHttpRequest() ? $this->getMeter() : null;
        $propagator = $this->getPropagator();
        $targets = $this->options->tracePropagationTargets;
        $logger = $this->getChannelLogger(Channel::Http);
        // For the metric, for the http channel, or for the header alone: an unsampled call still carries the trace
        // context, with 00.
        $hasHeader = $propagator instanceof TraceContextPropagator && $targets !== [];
        if (!$isSampled && !$meter instanceof Meter && !$hasHeader && !$logger instanceof ChannelLogger) {
            $this->http = false;

            return null;
        }

        return $this->http = new HttpCollector($this->hooks, $this->clock, $isSampled ? $this->getSpansLimit() : null, $this->backtraces, $meter, $propagator, $targets, logger: $logger, sanitizer: $this->sanitizer);
    }

    /**
     * The SQL collector, with the consumers it has, none when it has none: the spans limit when the SQL draw passed on
     * an exported trace, a second, local draw that never reads the traceparent, so a client that forces the export gets
     * the draw, never more SQL detail than the rate; the meter when withSqlQueriesMetrics() asks for the metric and the
     * root carries http.request.method (see getHttpCollector()); the recorder when the db channel is on. The collector
     * says, through the boot's Rescue, a SAVEQUERIES the site defined as false while the metric is on; for the channel
     * alone it registers no hook and arms nothing.
     */
    public function getSqlCollector(): ?SqlCollector
    {
        if ($this->sql !== null) {
            return $this->sql ?: null;
        }
        // Drawn for every exported trace, whatever the metric: passing it gives the spans and nothing else.
        $limit = $this->getTracer()->isSampled() && $this->random() < $this->options->sqlQueriesSampleRate ? $this->getSpansLimit() : null;
        $meter = $this->options->sqlQueriesMetrics && $this->isHttpRequest() ? $this->getMeter() : null;
        $logger = $this->getChannelLogger(Channel::Db);
        if (!$limit instanceof SpansLimit && !$meter instanceof Meter && !$logger instanceof ChannelLogger) {
            $this->sql = false;

            return null;
        }

        return $this->sql = new SqlCollector($this->hooks, $this->clock, $limit, $this->backtraces, $meter, defined: $this->defined, define: $this->define, constant: $this->constant, rescue: $this->rescue, logger: $logger, messageSanitizer: $this->sanitizer);
    }

    /** The captured errors, on every boot, sampled or not. A negative withErrorsLimit() fails here. */
    public function getErrorCollector(): ErrorCollector
    {
        return $this->errors ??= new ErrorCollector($this->hooks, $this->clock, $this->exceptions, $this->backtraces, $this->logger, $this->rescue, $this->attributesFactory, $this->getErrorHandler(), $this->options->errorsLimit, $this->options->errorLogger, $this->getLogRecordLimits());
    }

    /**
     * WP-CLI's own hooks, in a WP-CLI run only. class_exists('WP_CLI') takes a string so the boot names no WP-CLI
     * symbol; it runs after the context check because it would autoload the class wherever WP-CLI is installed
     * through Composer.
     */
    public function getWpCliCollector(): ?WpCliCollector
    {
        $this->wpCli ??= $this->context === RequestContext::WpCli && \class_exists('WP_CLI')
            ? new WpCliCollector($this->marks, new WpCliHooks($this->rescue), propagator: $this->getPropagator())
            : false;

        return $this->wpCli ?: null;
    }

    /**
     * The recorder of the log channels, when withLogChannels() turned one on, on every such boot, sampled or not: a
     * logger does not sample. Given a channel, the recorder only when that channel is on, null for the others: what a
     * collector of that channel is handed.
     */
    public function getChannelLogger(?Channel $channel = null): ?ChannelLogger
    {
        if ($channel instanceof Channel && !isset($this->options->logChannels[$channel->value])) {
            return null;
        }
        $this->channelLogger ??= $this->options->logChannels === [] ? false : new ChannelLogger($this->rescue, $this->clock, $this->logger, $this->getTracer());

        return $this->channelLogger ?: null;
    }

    /** The emitter of the Server-Timing header, with its processor, which Bootstrap::start() registers once. */
    public function createServerTimingEmitter(): ?ServerTimingEmitter
    {
        $processor = $this->getServerTimingProcessor();

        return $processor instanceof ServerTimingProcessor ? new ServerTimingEmitter($processor, $this->hooks, $this->options->serverTimingGate) : null;
    }

    /**
     * The metas the with*Meta() options asked for, the trace context first, none otherwise; the emitter itself skips the
     * contexts without a page. The name is read once the namers ran, as the final step runs them.
     */
    public function createMetaEmitter(): ?MetaEmitter
    {
        $tracer = $this->getTracer();
        $presenters = [];
        if ($this->options->tracePropagationMeta) {
            $presenters[] = new TraceparentPresenter($tracer);
        }
        if ($this->options->transactionNameMeta) {
            $presenters[] = new TransactionNamePresenter($tracer, function () use ($tracer): string {
                $this->nameTransaction();

                return $tracer->getRootSpan()->getName();
            });
        }

        return $presenters === [] ? null : new MetaEmitter($this->hooks, $presenters);
    }

    /** The WP-Cron trigger of the drain, when there is one. */
    public function createCronScheduler(): ?CronScheduler
    {
        $shipper = $this->getShipper();

        return $shipper instanceof SpoolShipper ? new CronScheduler($this->hooks, $shipper) : null;
    }

    /**
     * The WP-CLI trigger of the drain, in a WP-CLI run that has one. class_exists('WP_CLI') after the context check, as
     * getWpCliCollector() does.
     */
    public function createFlushCommand(): ?FlushCommand
    {
        $shipper = $this->getShipper();
        if (!$shipper instanceof SpoolShipper || $this->context !== RequestContext::WpCli || !\class_exists('WP_CLI')) {
            return null;
        }

        return new FlushCommand(new WpCliHooks($this->rescue), $shipper, $this->rescue);
    }

    /** The wired object Observability::get() returns after a successful boot. */
    public function getObservability(): Observability
    {
        return $this->observability ??= new Observability($this->rescue, $this->clock, $this->getCollectors(), $this->hooks, $this->getTracer(), $this->getCustomCollector(), $this->exceptions, $this->logger, $this->getErrorCollector(), $this->getPsrLogger(), $this->getCustomMeter());
    }

    /**
     * The OpenTelemetry bridge's configurator, when withOpenTelemetry() asked for it, built and not activated: with a
     * tracer provider only for a trace that is exported (one with the collector of third-party spans) and a meter
     * provider only for a boot that exports metrics (one with the site's meter), sampled trace or not.
     */
    public function getConfigurator(): ?Configurator
    {
        $this->configurator ??= $this->options->openTelemetry
            ? new Configurator($this->getTracer(), $this->getCustomCollector(), $this->clock, $this->rescue, $this->options->logger, $this->exceptions, $this->attributesFactory, $this->sanitizer, $this->getCustomMeter())
            : false;

        return $this->configurator ?: null;
    }

    /**
     * Every namer: one per context, the request's context deciding which one acts; then Observability, last, the one
     * namer that overrides the context's, explicitly.
     *
     * @return list<TransactionNamerInterface>
     */
    public function getNamers(): array
    {
        if ($this->namers !== null) {
            return $this->namers;
        }
        $namers = [$this->getTemplateCollector(), $this->getRestCollector(), $this->getAdminCollector(), $this->getAjaxCollector(), $this->getCronCollector(), $this->getLoginCollector(), $this->getXmlRpcCollector()];
        $wpCli = $this->getWpCliCollector();
        if ($wpCli instanceof WpCliCollector) {
            $namers[] = $wpCli;
        }
        $namers[] = $this->getObservability();

        return $this->namers = $namers;
    }

    /**
     * What the final step closes, in order. The trace() calls still open first, whether or not the shutdown action
     * fired, so that the drop-in span or the phase they ran in adopts them; then, for a request that never reached the
     * shutdown action, a page-cache hit's drop-in span, which exits inside advanced-cache.php, so that wp.bootstrap
     * adopts it; then the phases; then the SQL collector, which reads the failed queries and the connection for the db
     * channel; then the failures of the log channels, which an end before them may still record; then the captured
     * errors, last, so that an error the ends before it raise is still captured.
     *
     * @return list<CustomCollector|DropinCollector|PhaseCollector|SqlCollector|ChannelLogger|ErrorCollector>
     */
    public function getEnds(): array
    {
        return \array_values(\array_filter([$this->getCustomCollector(), $this->getDropinCollector(), $this->getPhaseCollector(), $this->getSqlCollector(), $this->getChannelLogger(), $this->getErrorCollector()]));
    }

    /**
     * The final step, with every option it reads read now: the exporters the log records' first and the metrics' last,
     * whose losses it reports; Bootstrap::start() registers it once.
     */
    public function createShutdownHandler(): ShutdownHandler
    {
        return new ShutdownHandler(
            $this->rescue,
            $this->getTracer(),
            $this->getNamers(),
            $this->getEnds(),
            $this->logger,
            $this->getPsrLogger(),
            \array_values(\array_filter([$this->getLogRecordExporter(), $this->getSpanExporter(), $this->getMetricExporter()])),
            $this->getDeadline(),
            $this->getMeter(),
            $this->getChannelLogger(),
            $this->getConfigurator(),
            $this->getErrorHandler(),
            $this->options->fastcgiFinishRequest,
            \http_response_code(...),
        );
    }

    /**
     * The vendor directories of the Composer autoloaders registered at boot: never a component, even under ABSPATH.
     * ClassLoader is whichever autoloader declared it first (WP-CLI's phar, an auto_prepend_file) and may predate
     * getRegisteredLoaders(): checked as Composer's InstalledVersions::getInstalled() does. Built on every boot: the
     * frames of a captured error are attributed whatever the sampling decision.
     */
    private function createBacktraceFactory(): BacktraceFactory
    {
        // @phpstan-ignore function.alreadyNarrowedType (PHPStan sees the installed ClassLoader; at runtime it may be an older one)
        $vendorDirs = \method_exists(ClassLoader::class, 'getRegisteredLoaders') ? \array_keys(ClassLoader::getRegisteredLoaders()) : [];

        if (!$this->defined instanceof \Closure && !$this->constant instanceof \Closure) {
            return new BacktraceFactory($vendorDirs);
        }
        $defined = $this->defined ?? \defined(...);
        $constant = $this->constant ?? \constant(...);

        return new BacktraceFactory($vendorDirs, static fn (string $name): mixed => $defined($name) ? $constant($name) : null);
    }

    /**
     * The detail collectors of an exported trace; for an unsampled trace the two that have other consumers, when they
     * have one. Then the collectors born with a channel, built only when it is on: mail and automatic updates have no
     * collector otherwise; the other channels are consumers of their subsystem's collector (REST, cron, HTTP, SQL).
     * Each is built here, the first time it is asked for, in the order of the list: the SQL collector last, since the
     * meter lists a body's metrics in the order their instruments were created, and its histogram is the last metric.
     *
     * @return list<CollectorInterface>
     */
    private function createDetailCollectors(): array
    {
        $hooks = $this->hooks;
        $custom = $this->getCustomCollector();
        $collectors = $custom instanceof CustomCollector
            ? [
                $this->getDropinCollector(),
                $this->getHttpCollector(),
                new PluginLoadCollector($hooks, $this->marks, $this->clock, $this->getSpansLimit()),
                new ThemeCollector($hooks, $this->clock, $this->getSpansLimit(), $this->backtraces),
                new BlockCollector($hooks, $this->clock, $this->getSpansLimit(), $this->backtraces),
                new StopwatchCollector($hooks, $this->clock, $custom),
                $this->getSqlCollector(),
            ]
            : [$this->getHttpCollector(), $this->getSqlCollector()];
        $mail = $this->getChannelLogger(Channel::Mail);
        if ($mail instanceof ChannelLogger) {
            $collectors[] = new MailCollector($hooks, $mail, $this->backtraces, $this->sanitizer);
        }
        $update = $this->getChannelLogger(Channel::Update);
        if ($update instanceof ChannelLogger) {
            $collectors[] = new UpdateCollector($hooks, $update, $this->sanitizer);
        }

        return \array_values(\array_filter($collectors));
    }

    /**
     * Whether OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN asks for log records alone: they then stand for the exception events,
     * but only when they are exported.
     */
    private function isLogsSignal(): bool
    {
        return $this->configuration->exceptionSignal === ExceptionSignal::Logs;
    }

    private function getVersion(): string
    {
        // getPrettyVersion() throws for a package Composer does not know (code copied outside Composer).
        return $this->version ??= (InstalledVersions::isInstalled(ResourceInfo::PACKAGE) ? InstalledVersions::getPrettyVersion(ResourceInfo::PACKAGE) : null) ?? 'dev';
    }

    /** The package's scope, read by the exporters only. */
    private function getScope(): InstrumentationScope
    {
        return $this->scope ??= new InstrumentationScope(ResourceInfo::PACKAGE, $this->getVersion());
    }

    /**
     * One budget for the records built from the site's input: the PSR-3 logger's and recordException()'s. In a WP-CLI
     * run it bounds what waits for the next send instead of what the process keeps: a batch of the logs batch size, or
     * the size limit, sends what waits through the logger's processors, the exporter among them. Every other context
     * keeps its records for the final step: a visitor never waits for the endpoint.
     */
    private function getLogRecordLimits(): LogRecordLimits
    {
        if ($this->logRecordLimits instanceof LogRecordLimits) {
            return $this->logRecordLimits;
        }

        return $this->logRecordLimits = $this->context === RequestContext::WpCli
            ? new LogRecordLimits($this->configuration->logsMaxExportBatchSize, LogRecordLimits::SIZE_LIMIT, flushOnOverflow: $this->logger->forceFlush(...))
            : new LogRecordLimits();
    }

    /** One per boot, exporter or not: the final step starts it, and every send it makes counts from that instant. */
    private function getDeadline(): Deadline
    {
        return $this->deadline ??= new Deadline($this->clock);
    }

    /**
     * The spool the request's exporters write to: withSpool()'s, for a boot that serves an HTTP request; null otherwise.
     * A WP-CLI run and a script run from a shell send directly: no visitor waits for them, a long command would pile its
     * records up in files, and the command line often runs as another user than the web server.
     */
    private function getSpool(): ?SpoolInterface
    {
        return $this->isHttpRequest() ? $this->options->spool : null;
    }

    /**
     * The transports' factory, asked for only when hasExport(): a request that spools writes its bodies and never sends,
     * no sending factory to build, no retry to decide; another one sends, with the retries its visitor allows.
     */
    private function getTransportFactory(): TransportFactoryInterface
    {
        if ($this->transportFactory instanceof TransportFactoryInterface) {
            return $this->transportFactory;
        }
        $spool = $this->getSpool();
        if ($spool instanceof SpoolInterface) {
            return $this->transportFactory = new SpoolTransportFactory($spool);
        }
        $client = $this->options->httpClient ?? throw new LogicException('The transports are asked for without an HTTP client.');
        [$requestFactory, $streamFactory] = $this->getFactories();

        return $this->transportFactory = new PsrTransportFactory($client, $requestFactory, $streamFactory, $this->clock, $this->getDeadline(), ExporterOptions::maxRetries($this->isHttpRequest(), $this->options->fastcgiFinishRequest, $this->functionExists));
    }

    /** The markers' listeners run outside any hook callback: Rescue contains them. */
    private function getHookRegistry(): HookRegistry
    {
        return $this->hookRegistry ??= new HookRegistry($this->rescue);
    }

    private function getCoreCollector(): CoreCollector
    {
        return $this->core ??= new CoreCollector($this->marks, $this->hooks, $this->clock, $this->getHookRegistry(), $this->defined);
    }

    private function getTemplateCollector(): TemplateRequestCollector
    {
        return $this->template ??= new TemplateRequestCollector($this->hooks);
    }

    /**
     * The status of each dispatch is read on every boot, the channel on or off: a trace does not change with a logs
     * option.
     */
    private function getRestCollector(): RestCollector
    {
        return $this->rest ??= new RestCollector($this->marks, $this->hooks, $this->getChannelLogger(Channel::Rest), $this->sanitizer);
    }

    private function getAdminCollector(): AdminCollector
    {
        return $this->admin ??= new AdminCollector($this->constants, $this->request, $this->hooks);
    }

    private function getAjaxCollector(): AjaxCollector
    {
        return $this->ajax ??= new AjaxCollector();
    }

    private function getCronCollector(): CronCollector
    {
        if ($this->cron instanceof CronCollector) {
            return $this->cron;
        }
        $defined = $this->defined;
        $constant = $this->constant;

        return $this->cron = new CronCollector($this->marks, $this->hooks, static fn (): Constants => Constants::createFromDefined($defined, $constant), $this->getChannelLogger(Channel::Cron), $this->sanitizer);
    }

    private function getLoginCollector(): LoginCollector
    {
        return $this->login ??= new LoginCollector($this->hooks);
    }

    private function getXmlRpcCollector(): XmlRpcCollector
    {
        return $this->xmlrpc ??= new XmlRpcCollector();
    }

    /**
     * Every namer, in order, each in its own rescue: a failing one cannot block the one that acts. For the
     * transaction-name meta and for the sends of a WP-CLI run; the final step runs them itself.
     */
    private function nameTransaction(): void
    {
        foreach ($this->getNamers() as $namer) {
            $this->rescue->run($namer->nameTransaction(...));
        }
    }

    /**
     * What every log record says of its request, read from the root when the records are exported: the name the namers
     * gave it then, the context, and those of the method, the path, the route and the WP-CLI command the root carries;
     * the exporter leaves the method, the path and the route off a record that has an HTTP method of its own. A span's
     * name and attributes stay readable after its end. In a WP-CLI run, whose records leave while the command runs, the
     * namers run first while the trace is open, as the transaction-name meta does, so that a name the site gave wins at
     * every send as it does at the end. Elsewhere the records leave once the final step named the root.
     *
     * @return \Closure(): Attributes
     */
    private function createRequestAttributes(): \Closure
    {
        $tracer = $this->getTracer();
        $nameTransaction = $this->context === RequestContext::WpCli ? $this->nameTransaction(...) : null;

        return static function () use ($tracer, $nameTransaction): Attributes {
            if ($nameTransaction instanceof \Closure && !$tracer->hasEnded()) {
                $nameTransaction();
            }
            $root = $tracer->getRootSpan();
            $attributes = ['wp.transaction.name' => $root->getName()];
            foreach ([RequestContext::ATTRIBUTE, ...\array_keys(LogRecordExporter::HTTP_REQUEST_KEYS), 'wp.cli.command'] as $key) {
                $value = $root->getAttributes()->get($key);
                if ($value !== null) {
                    $attributes[$key] = $value;
                }
            }

            return Attributes::create($attributes);
        };
    }

    /** A draw in [0, 1): 2**53 is the largest power of two whose quotients are exactly representable as floats. */
    private function random(): float
    {
        return \random_int(0, (1 << 53) - 1) / (float) (1 << 53);
    }

    /**
     * The incoming trace context, the propagator's carrier: the request's traceparent and tracestate headers, or under
     * WP-CLI the TRACEPARENT and TRACESTATE environment variables only (a CI job or a parent process sets them).
     *
     * @return array<string, ?string>
     */
    private function createCarrier(): array
    {
        if ($this->context !== RequestContext::WpCli) {
            return [TraceContextPropagator::TRACEPARENT => $this->request->traceparent, TraceContextPropagator::TRACESTATE => $this->request->tracestate];
        }
        $traceparent = ($this->env)(WpCliCollector::TRACEPARENT);
        $tracestate = ($this->env)(WpCliCollector::TRACESTATE);

        return [
            TraceContextPropagator::TRACEPARENT => \is_string($traceparent) ? $traceparent : null,
            TraceContextPropagator::TRACESTATE => \is_string($tracestate) ? $tracestate : null,
        ];
    }

    /**
     * The root span, started at REQUEST_TIME_FLOAT. A WP-CLI run follows the OTel CLI convention: kind INTERNAL,
     * named "wp" until WpCliCollector names it. Otherwise the server span: REQUEST_METHOD is client-controlled,
     * semconv bounds its cardinality with _OTHER and names the span HTTP, and a known method sent in another case
     * is canonicalised; method_original carries what the client sent whenever the reported value differs.
     * Without a method (another CLI process) the span is named after the request context. Who asked, only for a
     * request served over HTTP, at the span's creation as the conventions ask: user_agent.original always,
     * client.address with withClientAddress(), the headers OTEL_INSTRUMENTATION_HTTP_SERVER_CAPTURE_REQUEST_HEADERS
     * lists. A script run from a shell has no request: its $_SERVER holds the environment, where HTTP_PROXY is no header.
     */
    private function startRootSpan(Tracer $tracer): void
    {
        $request = $this->request;
        $requestTime = $_SERVER['REQUEST_TIME_FLOAT'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- a float set by PHP itself, checked with is_float() below.
        $start = \is_float($requestTime) ? (int) \round($requestTime * 1e9) : $this->clock->now();
        if ($this->context === RequestContext::WpCli) {
            $tracer->startSpan('wp', SpanKind::Internal, $start, Attributes::create($this->wpCliAttributes()));

            return;
        }
        $attributes = [
            'url.path' => $request->path,
            'url.scheme' => $request->scheme,
            RequestContext::ATTRIBUTE => $this->context->value,
        ];
        $name = $this->context->value;
        $headers = [];
        if ($request->method !== null) {
            $isKnown = \in_array($request->method, Request::KNOWN_METHODS, true);
            $method = $isKnown ? $request->method : '_OTHER';
            $attributes['http.request.method'] = $method;
            $name = $isKnown ? $request->method : 'HTTP';
            $original = $request->methodOriginal ?? $request->method;
            if ($original !== $method) {
                $attributes['http.request.method_original'] = $original;
            }
            $attributes += $this->clientAttributes();
            $headers = $request->headers;
        }
        if ($request->host !== '') {
            $attributes['server.address'] = $request->host;
        }
        if ($request->port !== null) {
            $attributes['server.port'] = $request->port;
        }
        $root = Attributes::create($attributes);
        // Nothing to merge on the usual request, which lists no header.
        $tracer->startSpan($name, SpanKind::Server, $start, $headers === [] ? $root : $root->merge($this->attributesFactory->createFromHeaders($headers)));
    }

    /**
     * client.address when withClientAddress() is on, user_agent.original cut as every value the package takes from the
     * request.
     *
     * @return array<string, string>
     */
    private function clientAttributes(): array
    {
        $attributes = [];
        if ($this->options->clientAddress && $this->request->clientAddress !== null) {
            $attributes['client.address'] = $this->request->clientAddress;
        }
        if ($this->request->userAgent !== null) {
            $attributes['user_agent.original'] = ExceptionMessageSanitizer::truncate($this->request->userAgent, AttributesFactory::ATTRIBUTE_VALUE_LENGTH_LIMIT);
        }

        return $attributes;
    }

    /**
     * The root attributes of a WP-CLI run: the context, process.pid and the host --url targets. Nothing of the HTTP
     * request WP-CLI fakes: REQUEST_METHOD is always GET, and SERVER_PORT is 80 for any --url without a port.
     * process.pid only when getmypid() exists and answers, read through the seams withServiceInstance() reads: a host
     * may list it in disable_functions, and calling a disabled function is an Error that would fail the boot.
     *
     * @return array<string, int|string>
     */
    private function wpCliAttributes(): array
    {
        $attributes = [RequestContext::ATTRIBUTE => RequestContext::WpCli->value];
        $pid = ($this->functionExists)('getmypid') ? ($this->getmypid ?? \getmypid(...))() : false;
        if (\is_int($pid)) {
            $attributes['process.pid'] = $pid;
        }
        if ($this->request->host !== '') {
            $attributes['server.address'] = $this->request->host;
        }

        return $attributes;
    }

    /**
     * The resource, built when an exporter flushes: wp-config.php may define WP_ENVIRONMENT_TYPE after the boot, and the
     * final step is the one time every wp-config.php has finished. deployment.environment.name from the site's
     * environment type, read as wp_get_environment_type() reads it (the constant when it is set and not empty, else the
     * environment variable) and kept only when it is one of core's types; OTEL_RESOURCE_ATTRIBUTES wins.
     *
     * @return \Closure(): ResourceInfo
     */
    private function getResource(): \Closure
    {
        if ($this->resource instanceof \Closure) {
            return $this->resource;
        }
        $configuration = $this->configuration;
        $version = $this->getVersion();
        $serviceInstanceId = $this->serviceInstance()[0];
        $attributes = $configuration->resourceAttributes;
        if ($serviceInstanceId !== null) {
            $attributes = $attributes->with('service.instance.id', $serviceInstanceId);
        }
        // withServiceVersion()'s, as the identity: given only where the site's variable sets none, or an empty one.
        $given = $this->options->serviceVersion;
        $serviceVersion = $given !== '' && \in_array($attributes->get('service.version'), [null, ''], true) ? $given : null;
        if ($serviceVersion !== null) {
            $attributes = $attributes->with('service.version', $serviceVersion);
        }
        // withHostName()'s, as the version: the host's own name wherever the site's variable sets none, or an empty one.
        $hostName = $this->options->hostName !== false && !$this->hasResourceAttribute('host.name') ? $this->hostName() : null;
        if ($hostName !== null) {
            $attributes = $attributes->with('host.name', $hostName);
        }
        $defined = $this->defined;
        $constant = $this->constant;
        $env = $this->env;

        return $this->resource = static function () use ($configuration, $version, $serviceInstanceId, $serviceVersion, $hostName, $attributes, $defined, $constant, $env): ResourceInfo {
            $environment = Constants::createFromDefined($defined, $constant)->environmentType;
            if (\in_array($environment, [null, '', '0'], true)) {
                $environment = $env('WP_ENVIRONMENT_TYPE');
            }

            return ResourceInfo::defaultResource($configuration->serviceName, $version, \is_string($environment) ? $environment : null, $serviceInstanceId, $serviceVersion, $hostName)->merge($attributes);
        };
    }

    /**
     * withServiceInstance()'s value, and the line to say about it. The value is null when the identity is off, when the
     * site set its own in OTEL_RESOURCE_ATTRIBUTES (whose value no line repeats), or when the host name or the process
     * id cannot be read. An empty value there (a template whose variable is unset) counts as none: an identity that is
     * on replaces it. Not called, the option follows the metrics of HTTP requests: on when the boot built a meter, which
     * it does only when it exports metrics, for a root carrying http.request.method. A WP-CLI run or a script run from a
     * shell, each a new process, would write new series at each run. Only a site that called it with true is told that
     * its call is ignored; a default identity that cannot be read is told in words of its own, which name no method the
     * site never called. Neither the host name nor the process id appears in a line. A boot that spools names its host
     * alone, under the same switches: its requests' metrics are added up by the host's drain, their one writer, and a
     * process id would multiply its series.
     *
     * @return array{?string, ?string} the id, and the line without the package's prefix
     */
    private function serviceInstance(): array
    {
        if ($this->serviceInstance !== null) {
            return $this->serviceInstance;
        }
        $asked = $this->options->serviceInstance;
        if (!($asked ?? ($this->getMeter() instanceof Meter && $this->isHttpRequest()))) {
            return $this->serviceInstance = [null, null];
        }
        if ($this->hasResourceAttribute('service.instance.id')) {
            return $this->serviceInstance = [null, $asked === true ? 'Bootstrap::withServiceInstance() is ignored: service.instance.id is set in OTEL_RESOURCE_ATTRIBUTES, which wins.' : null];
        }
        $isHost = $this->getSpool() instanceof SpoolInterface;
        $host = $this->hostName();
        $id = $host === null ? null : $this->rescue->run(fn (): ?string => $this->createServiceInstanceId($host, $isHost));
        if ($id !== null) {
            return $this->serviceInstance = [$id, null];
        }
        $unreadable = $isHost ? 'the host name cannot be read (gethostname() is disabled or failed)' : 'the host name or the process id cannot be read (gethostname() or getmypid() is disabled or failed)';

        return $this->serviceInstance = [null, $asked === true
            ? \sprintf('Bootstrap::withServiceInstance() is ignored: %s, so no service.instance.id is added.', $unreadable)
            : \sprintf('No service.instance.id could be added to the resource: %s, so %s share one series.', $unreadable, $isHost ? 'the spooled metrics of several hosts' : 'the metrics of concurrent PHP workers'),];
    }

    /**
     * Whether the site's OTEL_RESOURCE_ATTRIBUTES sets this attribute. An empty value there (a template whose variable
     * is unset) counts as none.
     */
    private function hasResourceAttribute(string $key): bool
    {
        return !\in_array($this->configuration->resourceAttributes->get($key), [null, ''], true);
    }

    /**
     * The host's name, read once through the seams for the identity and for host.name; null when gethostname() is
     * missing, disabled or failed, or answered an empty name. Its own Rescue, as the header's: gethostname() warns when
     * it fails, and a site's handler may throw on it.
     */
    private function hostName(): ?string
    {
        if ($this->hostName !== null) {
            return $this->hostName[0];
        }
        $host = $this->rescue->run(function (): ?string {
            if (!($this->functionExists)('gethostname')) {
                return null;
            }
            $host = ($this->gethostname ?? \gethostname(...))();

            return \is_string($host) && $host !== '' ? $host : null;
        });
        $this->hostName = [$host];

        return $host;
    }

    /**
     * The id of this PHP process, or of its host alone; null when the process id it needs cannot be read through the
     * seams. The process id is not asked for when the host's id is.
     */
    private function createServiceInstanceId(string $host, bool $isHost): ?string
    {
        if ($isHost) {
            return ResourceInfo::createServiceInstanceId($host);
        }
        if (!($this->functionExists)('getmypid')) {
            return null;
        }
        $pid = ($this->getmypid ?? \getmypid(...))();

        return \is_int($pid) ? ResourceInfo::createServiceInstanceId($host, $pid) : null;
    }
}
