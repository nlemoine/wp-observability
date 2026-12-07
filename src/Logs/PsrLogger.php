<?php

declare(strict_types=1);

namespace n5s\WpObservability\Logs;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Exception\InvalidLogLevelException;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\ExceptionData;
use n5s\WpObservability\Trace\Tracer;
use Psr\Log\LoggerInterface;
use Psr\Log\LoggerTrait;

/**
 * The PSR-3 logger, one of the places a log record comes from: each call is one record, with the severity of its
 * level, the level as severity text, the message as body as written (no {placeholder} is interpolated: the context
 * travels as attributes, and a template groups better than its renderings), the context through the attribute rule, a
 * throwable under "exception" flattened, the trace context of the moment, no event name. An unknown level throws
 * InvalidLogLevelException first, as PSR-3 requires, on every instance; then a level below the minimum severity does
 * nothing; everything after it is contained by Rescue. Inert without a Logger (a disabled site, the time before a
 * boot); no record is built while the Logger has no processor, while the loop guard answers true (the package logging
 * into the site's logger), or from inside a processor of this record.
 *
 * Every record the site gives goes through emit(), the one bounded entry, whichever place it came from (this logger,
 * the Monolog handler, the wp_observability/log action), so the guards and the bounds hold for all of them. Bounded
 * before the Logger, so that every processor, the exporter and a site's own, receives the same records: each string
 * value and each list come cut from the attribute rule, and the boot's LogRecordLimits, shared with recordException(),
 * cuts the body and drops a record past the request's record count or size budget (before anything is built once no
 * record can fit: the count is reached, or a record was refused for its size), the count logged once by
 * reportDropped(). In a WP-CLI run the limits send what waits instead (LogRecordLimits' flushOnOverflow): such a send
 * started from here runs inside the record that made it, so a record given meanwhile, through any place, is neither
 * kept nor counted. The captured errors are no records of this logger: they keep their own limit. After PsrTransport,
 * the package's other PSR implementation.
 */
final class PsrLogger implements LoggerInterface // phpcs:ignore Syde.Classes.PropertyLimit.TooManyProperties -- the dependencies and the guard.
{
    use LoggerTrait;

    /** True while a record of this logger is emitted: a processor that logs here is not called back. */
    private bool $isEmitting = false;

    /** Whether reportDropped() logged its count already. */
    private bool $hasReported = false;

    /**
     * @param \Closure(array<mixed>): Attributes $attributes the context rule and its cuts (AttributesFactory::createFromContext())
     * @param \Closure(\Throwable): ExceptionData $exceptions the flattening of a throwable, with the frame limit of an error the request survives
     * @param ?Logger $logger the boot's emitter of log records, null for the inert logger
     * @param ?Tracer $tracer the trace a record is correlated with, null for none
     * @param ?\Closure(): bool $isLogging true while the package logs into the site's logger: a record coming back is dropped
     * @param LogRecordLimits $limits the body's cut and the request's budget, the boot's one, shared with recordException()
     * @param Severity $minimumSeverity the lowest severity a PSR-3 call records (Bootstrap::withLogLevel()); emit() reads none
     */
    public function __construct(
        private readonly Rescue $rescue,
        private readonly ClockInterface $clock,
        private readonly \Closure $attributes,
        private readonly \Closure $exceptions,
        private readonly ?Logger $logger = null,
        private readonly ?Tracer $tracer = null,
        private readonly ?\Closure $isLogging = null,
        private readonly LogRecordLimits $limits = new LogRecordLimits(),
        private readonly Severity $minimumSeverity = Severity::Debug,
    ) {
    }

    /**
     * @param mixed $level one of the eight PSR-3 levels, in any case
     * @param array<mixed> $context
     * @throws InvalidLogLevelException for any other level, whatever the logger's state
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        // Outside Rescue: PSR-3 requires the exception, and under no rethrow Rescue would swallow it.
        $severity = Severity::fromPsr3($level);
        if ($severity->value < $this->minimumSeverity->value) {
            return;
        }
        $throwable = $context['exception'] ?? null;
        $exception = $throwable instanceof \Throwable ? $throwable : null;
        if ($exception instanceof \Throwable) {
            // The record's exception, no attribute. The context is copied for these records only.
            unset($context['exception']);
        }
        $this->emit($severity, $severity->toPsr3(), $message, $context, $exception);
    }

    /**
     * Whether a record given now can reach a processor: a Logger with at least one. False on the inert logger (before a
     * boot, a disabled site) and while nothing consumes the records. Still true once the request's final step flushed
     * them: a record given then is taken and never sent. The OTel API's LoggerInterface::isEnabled().
     */
    public function isEnabled(): bool
    {
        return ($this->logger?->getLogRecordProcessors() ?? []) !== [];
    }

    /**
     * The one entry of every record the site gives, whichever place it came from: in order, nothing when not enabled or
     * from inside a record of this logger (its processors, and the code of the site its building runs: the cast of a
     * body, the encoding of a context value); then, inside Rescue, nothing while the loop guard answers true, the record
     * dropped and counted when the limits are full, before anything is built; then the record (the body cast and cut,
     * the context through the attribute rule, the exception flattened, the trace context of the moment, no event name),
     * dropped when its size passes the budget, else emitted. No minimum severity is read here, and the context is taken
     * as given: a throwable left in it is an ordinary entry.
     *
     * @internal log(), the Monolog handler and the wp_observability/log action (through log()) call it; nothing is
     *           promised to other callers
     * @param array<mixed> $context
     * @param ?int $epochNanos the time of the record, Unix nanoseconds; the clock's now when null or negative
     * @param ?string $scopeName the instrumentation scope, a Monolog channel; the exporter's when null or empty
     */
    public function emit(Severity $severity, string $severityText, string|\Stringable $body, array $context = [], ?\Throwable $exception = null, ?int $epochNanos = null, ?string $scopeName = null): void
    {
        if ($this->isEmitting || !$this->isEnabled()) {
            return;
        }
        $this->rescue->run(function () use ($severity, $severityText, $body, $context, $exception, $epochNanos, $scopeName): void {
            if ($this->isLogging instanceof \Closure && ($this->isLogging)()) {
                return;
            }
            if ($this->limits->isFull()) {
                $this->limits->drop();

                return;
            }
            // Raised before the record is built: the cast of the body and the encoding of a context value run code of the
            // site, and one that logged a new object of its class from there would never end.
            $this->isEmitting = true;
            try {
                $record = $this->createLogRecord($severity, $severityText, (string) $body, $context, $exception, $epochNanos, $scopeName);
                if (!$this->limits->consume($this->limits->size($record->body, $record->attributes, $record->exception, $record->scopeName))) {
                    return;
                }
                $this->logger?->emit($record);
            } finally {
                $this->isEmitting = false;
            }
        });
    }

    /**
     * Logs once, through Rescue, how many records the limits refused, this logger's and recordException()'s, if any:
     * called by the final step of the request, next to Rescue::reportDropped(). A web request names the limits it was
     * given; a WP-CLI run, whose limits send what waits instead of refusing it, says why a record was refused or lost there.
     */
    public function reportDropped(): void
    {
        $dropped = $this->limits->getDroppedCount();
        if ($dropped === 0 || $this->hasReported) {
            return;
        }
        $this->hasReported = true;
        $message = $this->limits->hasFlushOnOverflow()
            ? \sprintf('[wp-observability] %d log record(s) dropped in this run: larger than %d bytes, logged as a batch was being sent, or lost with a send that failed.', $dropped, $this->limits->getSizeLimit())
            : \sprintf('[wp-observability] %d log record(s) past the limit of %d records or %d bytes dropped in this request.', $dropped, $this->limits->getRecordCountLimit(), $this->limits->getSizeLimit());
        $this->rescue->warning($message, ['count' => $dropped]);
    }

    /** @param array<mixed> $context */
    private function createLogRecord(Severity $severity, string $severityText, string $body, array $context, ?\Throwable $exception, ?int $epochNanos, ?string $scopeName): LogRecord
    {
        $spanContext = $this->tracer?->getSpanContext();

        return new LogRecord(
            $epochNanos !== null && $epochNanos >= 0 ? $epochNanos : $this->clock->now(),
            $severity,
            $severityText,
            $this->limits->cut($body),
            ($this->attributes)($context),
            $spanContext?->traceId,
            $spanContext?->spanId,
            $spanContext->sampled ?? false,
            null,
            $exception instanceof \Throwable ? ($this->exceptions)($exception) : null,
            $scopeName === '' ? null : $scopeName,
        );
    }
}
