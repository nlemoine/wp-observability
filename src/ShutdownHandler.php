<?php

declare(strict_types=1);

namespace n5s\WpObservability;

use n5s\WpObservability\Collector\CustomCollector;
use n5s\WpObservability\Collector\DropinCollector;
use n5s\WpObservability\Collector\ErrorCollector;
use n5s\WpObservability\Collector\PhaseCollector;
use n5s\WpObservability\Collector\SqlCollector;
use n5s\WpObservability\ErrorHandler\ErrorHandler;
use n5s\WpObservability\Export\Otlp\Deadline;
use n5s\WpObservability\Export\Otlp\LogRecordExporter;
use n5s\WpObservability\Export\Otlp\MetricExporter;
use n5s\WpObservability\Export\Otlp\SpanExporter;
use n5s\WpObservability\Logs\ChannelLogger;
use n5s\WpObservability\Logs\Logger;
use n5s\WpObservability\Logs\PsrLogger;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\OpenTelemetry\Configurator;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Trace\StatusCode;
use n5s\WpObservability\Trace\StatusData;
use n5s\WpObservability\Trace\Tracer;
use n5s\WpObservability\Transaction\TransactionNamerInterface;

/**
 * The final step of the request: built last by the boot, with everything that step reads, registered once, run at the
 * end of the request after the whole shutdown action and every plugin's shutdown function; a WP-CLI run that
 * WordPress's fatal error handler ends runs it earlier, from the first shutdown function (register()). Every option it
 * reads was read at the boot. After the OpenTelemetry PHP SDK's ShutdownHandler, which registers the same nested way.
 *
 * @internal built and registered by Bootstrap's boot
 */
final readonly class ShutdownHandler
{
    /**
     * The levels WordPress's fatal error handler acts on ($error_types_to_handle in
     * WP_Fatal_Error_Handler::should_handle_error()), and E_CORE_ERROR: the $fatal_error_types of WP-CLI 3's own
     * shutdown handler.
     */
    private const array FATAL_ERROR_TYPES = [\E_ERROR, \E_PARSE, \E_CORE_ERROR, \E_COMPILE_ERROR, \E_USER_ERROR, \E_RECOVERABLE_ERROR];

    /** @var \Closure(): mixed ErrorHandler::raiseMemoryLimit() inside Rescue, built at the boot while memory is free */
    private \Closure $raiseMemoryLimit;

    /**
     * @param list<TransactionNamerInterface> $namers one per context; the request's context decides which one acts, then
     *                                               Observability applies the name the site set, if any
     * @param list<CustomCollector|DropinCollector|PhaseCollector|SqlCollector|ChannelLogger|ErrorCollector> $ends closed
     *        in order: the trace() calls still open, then the rest when the shutdown action never fired, then the failed
     *        queries and the connection, then the channels' failures, then the captured errors
     * @param Logger $logger the boot's, whose processors flush before the tracer's
     * @param PsrLogger $psrLogger the boot's, which reports the records it dropped
     * @param list<LogRecordExporter|SpanExporter|MetricExporter> $exporters the boot's, the log records' first and the
     *                                                                   metrics' last, which report what their exports
     *                                                                   lost
     * @param Deadline $deadline the boot's, started before the first flush: the export timeout counts from there
     * @param ?Meter $meter the boot's when metrics are on, collected once the two other signals have left
     * @param ?ChannelLogger $channelLogger the boot's when a log channel is on, which reports the failures it dropped
     * @param ?Configurator $openTelemetry the bridge, detached once the trace has ended
     * @param ?ErrorHandler $errorHandler the boot's handlers, when withErrorHandler() is on: the fatal read, and the
     *                                    memory raise
     * @param bool $fastcgiFinishRequest withFastcgiFinishRequest()'s value at the boot
     * @param \Closure(): (int|bool) $httpResponseCode http_response_code(): false under the CLI
     */
    public function __construct(
        private Rescue $rescue,
        private Tracer $tracer,
        private array $namers,
        private array $ends,
        private Logger $logger,
        private PsrLogger $psrLogger,
        private array $exporters,
        private Deadline $deadline,
        private ?Meter $meter,
        private ?ChannelLogger $channelLogger,
        private ?Configurator $openTelemetry,
        private ?ErrorHandler $errorHandler,
        private bool $fastcgiFinishRequest,
        private \Closure $httpResponseCode,
    ) {

        // Built now, while memory is free: after an out-of-memory error a closure built at shutdown would take what the
        // reserve gives back. The raise in its own Rescue, ini_set() may be disabled.
        $this->raiseMemoryLimit = $rescue->wrap(static fn () => $errorHandler?->raiseMemoryLimit());
    }

    /**
     * Registered now, run first among PHP's shutdown functions; the nested registration lands after WordPress's
     * shutdown action and every shutdown function plugins add during the request.
     *
     * Not in a WP-CLI run that WordPress's fatal error handler is about to end: the final step runs at once. That
     * handler, a shutdown function that comes next, displays the error through wp_die(), which WP-CLI replaces with
     * WP_CLI::error(): an exit, after which PHP runs no other shutdown function, the nested one included. The test is
     * the handler's own, read right before it: a level it handles, and nothing sent to the output yet or an admin
     * context (WP_Fatal_Error_Handler::handle(): is_admin() || !headers_sent()). When it does not hold, the handler
     * returns, the run goes on to its shutdown action, and the step waits for the end as elsewhere. The context is read
     * now, wpcli being the one that is never corrected; WP_ADMIN is read then, WP-CLI defines it for some commands.
     */
    public function register(): void
    {
        $errorHandler = $this->errorHandler;
        $handleShutdown = $this->handleShutdown(...);
        $isWpCli = RequestContext::fromSpan($this->tracer->getRootSpan()) === RequestContext::WpCli;
        \register_shutdown_function(static function () use ($errorHandler, $handleShutdown, $isWpCli): void {
            // First: the fatal error before core's handlers read it, while the span it happened in is still open.
            $errorHandler?->handleFatalError();
            if (
                $isWpCli
                && \in_array(\error_get_last()['type'] ?? null, self::FATAL_ERROR_TYPES, true)
                && (!\headers_sent() || (\defined('WP_ADMIN') && \constant('WP_ADMIN')))
            ) {
                $handleShutdown();

                return;
            }
            \register_shutdown_function($handleShutdown);
        });
    }

    /**
     * The final step of the request, after the whole shutdown action and every plugin's shutdown function; before
     * WordPress's fatal error handler in a WP-CLI run that handler ends (register()).
     */
    public function handleShutdown(): void
    {
        // First: the rest of the reserve, and room to export after an out-of-memory error.
        ($this->raiseMemoryLimit)();
        // An integrator (or a test) may have ended the tracer, or the root span directly: the root span then takes no
        // attribute, and the final step logs no misuse error of its own.
        if (!$this->tracer->hasEnded() && $this->tracer->getRootSpan()->isRecording()) {
            $this->rescue->run($this->setStatusCode(...));
            // Each namer in its own rescue: a failing one cannot block the one that acts.
            foreach ($this->namers as $namer) {
                $this->rescue->run($namer->nameTransaction(...));
            }
        }
        // The trace() calls still open; then, for a request that exited before the shutdown action (a page-cache hit),
        // its drop-in span and its open phase.
        foreach ($this->ends as $end) {
            $this->rescue->run($end->end(...));
        }
        $this->rescue->run(function (): void {
            $this->tracer->end(); // idempotent
        });
        if ($this->openTelemetry instanceof Configurator) {
            $this->rescue->run($this->openTelemetry->detach(...));
        }
        if ($this->fastcgiFinishRequest) {
            $this->finishRequest();
        }
        // After the response left: the time it takes is not the exports'. The one budget of every send that follows.
        $this->deadline->start();
        // The log records first: the request is small and holds the errors, the one to save when the request is short of
        // memory or time. Then every processor the tracer knows, including those an integrator added late through
        // addSpanProcessor(). Each in its own rescue: not through Logger::forceFlush(), whose first failure would cost
        // the spans their flush.
        foreach ([...$this->logger->getLogRecordProcessors(), ...$this->tracer->getSpanProcessors()] as $processor) {
            $this->rescue->run(static function () use ($processor): void {
                $processor->forceFlush();
            });
        }
        if ($this->meter instanceof Meter) {
            $this->collectMetrics($this->meter);
        }
        // The summaries once every export ran: the records refused, then what each export lost, then the package's own
        // failures counted after the first.
        $this->psrLogger->reportDropped();
        $this->channelLogger?->reportDropped();
        foreach ($this->exporters as $exporter) {
            $exporter->reportDropped();
        }
        $this->rescue->reportDropped();
    }

    /**
     * The request's metrics, last: what a point carries is a request among thousands of its series, the one to lose when
     * the budget runs short. Collected only now, so that the points are stamped right before their send and nothing slow
     * sits between the two. The collection and each export in their own rescue; a failed collection exports nothing. The
     * boot only builds a meter with its exporter, so the check on the exporters is a guard, not a case. After the OTel
     * SDK's ExportingReader::collect(), which collects and exports.
     */
    private function collectMetrics(Meter $meter): void
    {
        $exporters = $meter->getMetricExporters();
        if ($exporters === []) {
            return;
        }
        $metrics = $this->rescue->run($meter->collect(...));
        if ($metrics === null) {
            return;
        }
        foreach ($exporters as $exporter) {
            $this->rescue->run(static function () use ($exporter, $metrics): void {
                $exporter->export($metrics);
            });
        }
    }

    /**
     * http.response.status_code on the root, from what PHP will send, and the Error status for a 5xx. Nothing for a
     * WP-CLI run, which is no HTTP request: http_response_code() returns false under the CLI only until something calls
     * status_header() (wp_redirect() does).
     */
    private function setStatusCode(): void
    {
        $root = $this->tracer->getRootSpan();
        if (RequestContext::fromSpan($root) === RequestContext::WpCli) {
            return;
        }
        $status = ($this->httpResponseCode)(); // false under CLI
        if (!\is_int($status)) {
            return;
        }
        $root->setAttribute('http.response.status_code', $status);
        // An error that ended the request set the status already, with its message as description: kept.
        if ($status >= 500 && $root->getStatus()->code !== StatusCode::Error) {
            $root->setStatus(StatusData::error());
        }
    }

    /**
     * fastcgi_finish_request() only exists under PHP-FPM, litespeed_finish_request() under LiteSpeed; WordPress core tries
     * them in this order (PHPStan treats existence checks as runtime facts).
     */
    private function finishRequest(): void
    {
        if (\function_exists('fastcgi_finish_request')) {
            $this->rescue->run(static fn (): bool => \fastcgi_finish_request());
        } elseif (\function_exists('litespeed_finish_request')) {
            $this->rescue->run(static function (): void {
                \litespeed_finish_request();
            });
        }
    }
}
