<?php

declare(strict_types=1);

namespace n5s\WpObservability;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Clock\SystemClock;
use n5s\WpObservability\Collector\Collectors;
use n5s\WpObservability\Collector\CustomCollector;
use n5s\WpObservability\Collector\ErrorCollector;
use n5s\WpObservability\Collector\ExceptionDataFactory;
use n5s\WpObservability\Hook\HooksInterface;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Logs\Logger;
use n5s\WpObservability\Logs\LogRecordProcessorInterface;
use n5s\WpObservability\Logs\PsrLogger;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Metrics\CustomMeter;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\ExceptionData;
use n5s\WpObservability\Trace\SpanContext;
use n5s\WpObservability\Trace\SpanEvent;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\StatusData;
use n5s\WpObservability\Trace\Tracer;
use n5s\WpObservability\Transaction\TransactionNamerInterface;

/**
 * The package's API for the code of the site: spans around its own code, the transaction's name, the collector registry,
 * the hook seam, the consumers of the log records, a PSR-3 logger, a meter and the span context of the moment, reached
 * through get() from anywhere. One object per boot, built by Bootstrap::boot() whatever
 * happens. Without a tracer when observability is disabled, the boot failed or it records nothing
 * (Bootstrap::withRecording()): every method then does nothing, and the callback of trace() still runs. With a tracer
 * but without the collector of third-party spans for a trace nobody
 * receives: trace() and recordSpan() record nothing, while setTransactionName() and safe() still act on the root. A
 * failure of the package is logged through Rescue and never reaches the caller, unless withRethrow() asks for it. The
 * spans asked for here are detail spans of the custom type: recorded when they end, placed by their window, counted in
 * the spans limit and attributed to the code that asked for them. Named after the package; get() and set() after
 * OpenTracing's GlobalTracer.
 */
final class Observability implements TransactionNamerInterface
{
    private static ?self $instance = null;

    /** The name setTransactionName() was given last, applied again by nameTransaction(). */
    private ?string $transactionName = null;

    private ?string $route = null;

    private readonly PsrLogger $psrLogger;

    /**
     * @internal built by Bootstrap::boot(), and by tests
     * @param ?Tracer $tracer null when nothing is recorded: observability disabled, a failed boot,
     *                        Bootstrap::withRecording(false)
     * @param ?CustomCollector $collector the collector of third-party spans, null when the trace is not exported
     * @param ExceptionDataFactory $exceptions what the exception event of trace() is built with
     * @param ?Logger $logger the boot's emitter of log records, null when nothing is recorded
     * @param ?ErrorCollector $errors what a recorded throwable becomes, null when nothing is recorded
     * @param ?PsrLogger $psrLogger what getLogger() returns; an inert one when null
     * @param ?CustomMeter $meter what getMeter() returns, when the boot exports metrics; an inert one, built at the
     *                           first call, when null
     * @param bool $drainOnly whether a boot that records nothing registered the drain's triggers: booted without a
     *                        tracer. False for a boot that records, with a drain or not
     */
    public function __construct(
        private readonly Rescue $rescue,
        private readonly ClockInterface $clock,
        private readonly Collectors $collectors,
        private readonly HooksInterface $hooks,
        private readonly ?Tracer $tracer = null,
        private readonly ?CustomCollector $collector = null,
        private readonly ExceptionDataFactory $exceptions = new ExceptionDataFactory(),
        private readonly ?Logger $logger = null,
        private readonly ?ErrorCollector $errors = null,
        ?PsrLogger $psrLogger = null,
        private ?CustomMeter $meter = null,
        private readonly bool $drainOnly = false,
    ) {

        // Without a Logger it builds nothing: its closures are never called.
        $this->psrLogger = $psrLogger ?? new PsrLogger(
            $rescue,
            $clock,
            Attributes::create(...),
            static fn (\Throwable $throwable): ExceptionData => new ExceptionData($throwable::class),
        );
    }

    /**
     * The object of the Bootstrap that booted successfully, else of the last one that booted; before any boot, a new
     * inert one, which is not kept: a collector added to its registry never runs.
     */
    public static function get(): self
    {
        if (self::$instance instanceof self) {
            return self::$instance;
        }
        $rescue = new Rescue();

        return new self($rescue, new SystemClock(), new Collectors($rescue), new WpHookKitHooks($rescue));
    }

    /**
     * @internal Bootstrap::boot() sets the object of its first boot; tests reset it with null. The package's one static
     *           state.
     */
    public static function set(?self $observability): void
    {
        self::$instance = $observability;
    }

    /**
     * @internal Whether a boot registered something in this process, which a second builder must not register again: a
     *           pipeline, or the drain's triggers alone under Bootstrap::withRecording(false).
     */
    public function isBooted(): bool
    {
        return $this->tracer instanceof Tracer || $this->drainOnly;
    }

    /**
     * Runs the callback and records a custom span around it, from the call to its return. The callback runs exactly
     * once, whatever happens to the package: nothing of it can throw before the callback, and its return value and its
     * exception pass through untouched; under withRethrow() a failure of the package is thrown after the callback ran,
     * in place of them. A callback that throws gives the span an error status without a description, error.type and an
     * exception event carrying the throwable's type and its message as the message rule leaves it, without a frame (the
     * exception may be caught further up; one that is not is recorded by the error handler). A callback that exits (a redirect, wp_send_json(), wp_die()) still
     * gets its span: the calls still open when the shutdown action starts end there, and
     * ShutdownHandler::handleShutdown() records those still open then. The callback takes no argument: the span does not exist while it runs, so the attributes
     * are given here, and a live span started inside it (a REST dispatch) does not nest in it. A call crossing a phase
     * boundary goes to the open span it started in, the root between phases. Two limits: a generator callback returns
     * at once, so the span covers the generator's creation only; and a fiber suspended inside trace() leaves its call
     * open while others start and end, so the calls an exit leaves open are then not nested innermost first.
     *
     * @template T
     * @param callable(): T $callback
     * @param array<mixed> $attributes kept when the model supports them (a string key, a scalar or a list of one scalar
     *                                 type), the first 128; an entry it refuses is dropped alone, and so is what
     *                                 third-party code may not export; texts and lists are cut
     *                                 (AttributesFactory::create()), and the span counts in the trace's size limit
     * @return T
     */
    public function trace(string $name, callable $callback, array $attributes = [], SpanKind $kind = SpanKind::Internal): mixed
    {
        $collector = $this->collector;
        $key = null;
        $failure = null;
        if ($collector instanceof CustomCollector) {
            try {
                // Two frames: the call, then the function it was made in. Read here, so an exit keeps them.
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- the frames are the data: the caller's attribution.
                $frames = \debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 2);
                $key = $collector->start($name, $this->clock->now(), $kind, $attributes, $frames);
            } catch (\Throwable $throwable) {
                $failure = $throwable;
            }
        }
        $thrown = null;
        try {
            return $callback();
        } catch (\Throwable $throwable) {
            $thrown = $throwable;

            throw $throwable;
        } finally {
            if ($collector instanceof CustomCollector) {
                $this->rescue->run(function () use ($collector, $key, $failure, $thrown): void {
                    if ($failure instanceof \Throwable) {
                        throw $failure;
                    }
                    if ($key !== null) {
                        $this->stop($collector, $key, $thrown);
                    }
                });
            }
        }
    }

    /**
     * Records a custom span from two timestamps of getClock(), for a start and an end read in two places. Called when the
     * span ends: recorded later, it lands under whatever is still open then. A status given here is exported as written,
     * its description included: it is the site's own code, as its attributes are (but what no entry exports, see
     * AttributesFactory::create()).
     *
     * @param array<mixed> $attributes as for trace()
     */
    public function recordSpan(string $name, int $startEpochNanos, int $endEpochNanos, array $attributes = [], SpanKind $kind = SpanKind::Internal, ?StatusData $status = null): void
    {
        $collector = $this->collector;
        if (!$collector instanceof CustomCollector) {
            return;
        }
        // The frames are read by record(), only for a span it keeps: this method and Rescue are package frames.
        $this->rescue->run(static function () use ($collector, $name, $startEpochNanos, $endEpochNanos, $attributes, $kind, $status): void {
            $collector->record('custom', $name, $startEpochNanos, $endEpochNanos, $kind, $attributes, $status);
        });
    }

    /**
     * Names the root span, and writes http.route when a route is given: now, and again at the end of the request, after
     * the built-in namers, which write http.route too. The last call wins; a route given by an earlier call stays when a
     * later call gives none, since the model removes no attribute. An empty name or an empty route is refused without a
     * log, as an empty span name is. Give a route template, never a URL: the name of a transaction is meant to group
     * requests. A root already ended keeps the name it has.
     */
    public function setTransactionName(string $name, ?string $route = null): void
    {
        if ($name === '' || $route === '') {
            return;
        }
        $this->transactionName = $name;
        $this->route = $route ?? $this->route;
        $this->rescue->run($this->nameTransaction(...));
    }

    /**
     * Applies the name setTransactionName() was given last; nothing until it was called.
     * ShutdownHandler::handleShutdown() calls it after the built-in namers: the one exception to the rule of
     * TransactionNamerInterface.
     */
    public function nameTransaction(): void
    {
        $tracer = $this->tracer;
        if ($this->transactionName === null || !$tracer instanceof Tracer || $tracer->hasEnded()) {
            return;
        }
        $root = $tracer->getRootSpan();
        if (!$root->isRecording()) {
            return;
        }
        $root->updateName($this->transactionName);
        if ($this->route !== null) {
            $root->setAttribute('http.route', $this->route);
        }
    }

    /**
     * Calls the callback with the tracer inside Rescue, only when there is a tracer that has not ended: the contained
     * way to the model (a root attribute, an event). After wp_sentry_safe().
     *
     * @template T
     * @param callable(Tracer): T $callback
     * @return ?T null without a tracer, once it has ended, and when the callback failed
     */
    public function safe(callable $callback): mixed
    {
        $tracer = $this->tracer;
        if (!$tracer instanceof Tracer || $tracer->hasEnded()) {
            return null;
        }

        return $this->rescue->run(static fn (): mixed => $callback($tracer));
    }

    /**
     * The tracer of this boot, null when nothing is recorded. The model throws on misuse by design: safe() contains it.
     * A span started on it and left open captures everything after it.
     */
    public function getTracer(): ?Tracer
    {
        return $this->tracer;
    }

    /** The clock the spans are stamped with: the timestamps recordSpan() takes. */
    public function getClock(): ClockInterface
    {
        return $this->clock;
    }

    /**
     * The collector registry: a collector added after the boot is registered at once, inside Rescue. On a disabled site
     * it queues the collector, which never runs.
     */
    public function getCollectors(): Collectors
    {
        return $this->collectors;
    }

    /** The hook seam the built-in collectors use: callbacks contained, *Last() and side-effect filters available. */
    public function getHooks(): HooksInterface
    {
        return $this->hooks;
    }

    /**
     * Adds a consumer of the log records this request emits, sampled trace or not: it receives each record emitted from
     * now on, and is flushed at the end of the request, once the response has gone, before the span processors. The
     * log records' counterpart of Tracer::addSpanProcessor(). Nothing without a tracer. After the OTel SDK's
     * LoggerProviderBuilder::addLogRecordProcessor().
     */
    public function addLogRecordProcessor(LogRecordProcessorInterface $processor): void
    {
        $this->logger?->addLogRecordProcessor($processor);
    }

    /** @return list<LogRecordProcessorInterface> every consumer of the log records added so far, in order; none without a tracer */
    public function getLogRecordProcessors(): array
    {
        return $this->logger?->getLogRecordProcessors() ?? [];
    }

    /**
     * The PSR-3 logger of this boot, the same object at each call: each call at or above withLogLevel() is one log
     * record, correlated with the span open at the moment, exported whatever the trace's sampling decision. Inert before
     * a boot and on a disabled site, where an unknown level still throws. Typed as the package's class, a
     * Psr\Log\LoggerInterface, so that the package's other faces reach its internal entry through here. PSR-3's own
     * word.
     */
    public function getLogger(): PsrLogger
    {
        return $this->psrLogger;
    }

    /**
     * The meter of this boot, the same object at each call: counters and histograms of the site's own code (orders
     * placed, mails sent, the duration of an import), recorded on every request, sampled or not, and sent with the
     * request's metrics at its end; a WP-CLI run or a script run from a shell sends them in one request at its end.
     * Created by name at the first call and found again after, so a call may be chained:
     * getMeter()->createCounter('orders.placed')->add(1). Inert where metrics are not exported (OTEL_METRICS_EXPORTER=otlp, a metrics endpoint and an HTTP client), before a boot and on a disabled
     * site: every call then does nothing, mistakes included. A refused name or amount is logged, never thrown at the
     * caller unless withRethrow() asks for it. The OpenTelemetry API's MeterProviderInterface::getMeter(), without its
     * arguments: one meter for the site.
     */
    public function getMeter(): CustomMeter
    {
        return $this->meter ??= new CustomMeter();
    }

    /**
     * What a record written now is correlated with: the trace id, the id of the innermost open span (the root's when
     * none is open, once the tracer has ended included) and the sampled flag; null without a tracer. For a site that
     * writes the trace context into its own logs under other field names. After the OTel JS API's
     * trace.getSpanContext().
     */
    public function getSpanContext(): ?SpanContext
    {
        $tracer = $this->tracer;
        if (!$tracer instanceof Tracer) {
            return null;
        }

        return $this->rescue->run($tracer->getSpanContext(...));
    }

    /**
     * Keeps a throwable the site handled: one log record (event name exception, the severity given, Error by default,
     * the frames, the attributes under the rule of AttributesFactory::create()) and the exception event of the span open
     * now, without a status: the caller handled it. Counted with the captured errors (withErrorsLimit(), the repeats).
     * The same object arriving uncaught later marks the request as failed and makes no second record. For an owner's
     * output too: a Whoops handler passes Severity::Fatal. Sent to withErrorLogger()'s logger as a captured error is.
     * Nothing before a boot or on a disabled site; a failure of the package is logged, never thrown at the caller unless
     * withRethrow() asks for it. The OTel API's SpanInterface::recordException().
     *
     * @param array<mixed> $attributes kept when the model supports them, the first 128 (AttributesFactory::create())
     */
    public function recordException(\Throwable $exception, array $attributes = [], Severity $severity = Severity::Error): void
    {
        $errors = $this->errors;
        if (!$errors instanceof ErrorCollector) {
            return;
        }
        $this->rescue->run(static function () use ($errors, $exception, $attributes, $severity): void {
            $errors->recordException($exception, $attributes, $severity);
        });
    }

    /**
     * The end of a trace() call: its error status, error.type ahead of the caller's attributes and the exception event
     * when the callback threw.
     */
    private function stop(CustomCollector $collector, int $key, ?\Throwable $thrown): void
    {
        $end = $this->clock->now();
        if (!$thrown instanceof \Throwable) {
            $collector->stop($key, $end);

            return;
        }
        $exception = $this->exceptions->createFromThrowable($thrown, 0);
        $event = new SpanEvent(SpanEvent::EXCEPTION_EVENT_NAME, $end, Attributes::create(), $exception);
        $collector->stop($key, $end, ['error.type' => $exception->type], StatusData::error(), [$event]);
    }
}
