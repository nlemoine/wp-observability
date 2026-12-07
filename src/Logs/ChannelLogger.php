<?php

declare(strict_types=1);

namespace n5s\WpObservability\Logs;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\AttributesFactory;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\Tracer;

/**
 * The recorder of the log channels (Bootstrap::withLogChannels()): the collector of each subsystem hands it the
 * failures it sees, which raise no PHP error, and it emits one log record per distinct failure in the final step of
 * the request. One per boot, built when a channel is on.
 *
 * The rule of repeats and limit is the captured errors' (ErrorCollector), with a limit of its own so that neither
 * family starves the other: a failure is its channel and the key its collector gives; the first occurrence is kept
 * with its time, its span and its attributes; a repeat only adds to its count, which the record carries as log_count;
 * past RECORD_COUNT_LIMIT distinct failures, every channel together, a new one is counted and dropped. A record is
 * exported under the channel's name as its instrumentation scope, with the PSR-3 level of its severity as text and no
 * event name, whatever the trace's sampling decision. Nothing is emitted before end(), which runs once: a failure
 * logged after it (a mail a processor sends from the final step) is ignored. Not the site's PSR-3 logger: what it
 * records is the package's reading of WordPress, so it spends none of the site's budget of records.
 *
 * @phpstan-type Failure array{channel: Channel, severity: Severity, body: string, attributes: Attributes, time: int, spanId: SpanId, count: int}
 */
final class ChannelLogger
{
    /** The distinct failures one request records at most, every channel together: ErrorCollector::DEFAULT_LIMIT's value. */
    public const int RECORD_COUNT_LIMIT = 100;

    /** @var array<string, Failure> the failures kept, by channel and key, in the order they came */
    private array $failures = [];

    private int $dropped = 0;

    private bool $hasEnded = false;

    private bool $hasReported = false;

    /**
     * @param Logger $logger the boot's emitter of log records
     * @param Tracer $tracer the trace the records are correlated with
     */
    public function __construct(
        private readonly Rescue $rescue,
        private readonly ClockInterface $clock,
        private readonly Logger $logger,
        private readonly Tracer $tracer,
    ) {
    }

    /**
     * One failure of a channel. A key longer than the longest text the package exports is hashed, as ErrorCollector
     * hashes a long message. Nothing once end() ran.
     *
     * @param string $body the record's body, cut at 2,000 bytes; any message in it has gone through the message rule
     * @param Attributes $attributes each string value cut at 2,000 bytes, as a third-party attribute is (a host, a cron
     *                               hook or a component name has no bound of its own)
     * @param string $key what makes two failures of the channel the same one
     * @param ?SpanId $spanId the span of the operation that failed; the innermost open span, read now, when null
     */
    public function log(Channel $channel, Severity $severity, string $body, Attributes $attributes, string $key, ?SpanId $spanId = null): void
    {
        if ($this->increment($channel, $key) || $this->hasEnded) {
            return;
        }
        $key = $this->key($channel, $key);
        if (\count($this->failures) >= self::RECORD_COUNT_LIMIT) {
            ++$this->dropped;

            return;
        }
        $this->failures[$key] = [
            'channel' => $channel,
            'severity' => $severity,
            'body' => ExceptionMessageSanitizer::truncate($body),
            'attributes' => $this->truncate($attributes),
            'time' => $this->clock->now(),
            'spanId' => $spanId ?? $this->tracer->getSpanContext()->spanId,
            'count' => 1,
        ];
    }

    /**
     * One more occurrence of a failure already kept, for a collector whose record is costly to build (a backtrace): a
     * repeat then costs one key lookup. False when the channel and key name no kept failure, and once end() ran: the
     * caller builds the record and calls log(). After wp_cache_incr() and Memcached::increment(), false for a key that
     * does not exist.
     */
    public function increment(Channel $channel, string $key): bool
    {
        $key = $this->key($channel, $key);
        if ($this->hasEnded || !isset($this->failures[$key])) {
            return false;
        }
        ++$this->failures[$key]['count'];

        return true;
    }

    /**
     * Failures a collector counted without reading them (the entries of a global past what it reads): dropped, and
     * said by reportDropped(). Nothing once end() ran, or for a count below 1.
     */
    public function drop(int $count = 1): void
    {
        if ($this->hasEnded || $count < 1) {
            return;
        }
        $this->dropped += $count;
    }

    /**
     * Called among the ends of ShutdownHandler::handleShutdown(), before the captured errors': one record per kept
     * failure, unless the Logger has no processor. Once. Each record built and emitted in its own try; the first failure is rethrown
     * after the last.
     */
    public function end(): void
    {
        if ($this->hasEnded) {
            return;
        }
        $this->hasEnded = true;
        if ($this->logger->getLogRecordProcessors() === []) {
            return;
        }
        $failure = null;
        foreach ($this->failures as $kept) {
            try {
                $this->logger->emit($this->createLogRecord($kept));
            } catch (\Throwable $throwable) {
                $failure ??= $throwable;
            }
        }
        if ($failure instanceof \Throwable) {
            throw $failure;
        }
    }

    /**
     * Logs once, through Rescue, how many failures past the limit were not recorded, if any: called by the final step
     * of the request or of the WP-CLI run with the other summaries, as PsrLogger::reportDropped(). The line names the log
     * channels, so that it is not taken for Rescue's own count of the package's failures; its count is of occurrences,
     * a repeat of a failure that was not kept and every entry of $EZSQL_ERROR left unread included.
     */
    public function reportDropped(): void
    {
        if ($this->dropped === 0 || $this->hasReported) {
            return;
        }
        $this->hasReported = true;
        $this->rescue->warning(
            \sprintf('[wp-observability] Log channels: %d failure(s) not recorded, repeats included, once %d distinct failures were kept.', $this->dropped, self::RECORD_COUNT_LIMIT),
            ['count' => $this->dropped],
        );
    }

    /** The key of a failure among every channel's: a key longer than the longest exported text is hashed. */
    private function key(Channel $channel, string $key): string
    {
        if (\strlen($key) > ExceptionMessageSanitizer::MAX_TEXT_LENGTH) {
            $key = \hash('xxh128', $key);
        }

        return $channel->value . "\0" . $key;
    }

    /** Each string value cut at AttributesFactory's bound, never inside a UTF-8 sequence. */
    private function truncate(Attributes $attributes): Attributes
    {
        foreach ($attributes->toArray() as $key => $value) {
            if (\is_string($value) && \strlen($value) > AttributesFactory::ATTRIBUTE_VALUE_LENGTH_LIMIT) {
                $attributes = $attributes->with($key, ExceptionMessageSanitizer::truncate($value, AttributesFactory::ATTRIBUTE_VALUE_LENGTH_LIMIT));
            }
        }

        return $attributes;
    }

    /** @param Failure $failure */
    private function createLogRecord(array $failure): LogRecord
    {
        $attributes = $failure['attributes'];
        if ($failure['count'] > 1) {
            $attributes = $attributes->with('log_count', $failure['count']);
        }

        return new LogRecord(
            $failure['time'],
            $failure['severity'],
            $failure['severity']->toPsr3(),
            $failure['body'],
            $attributes,
            $this->tracer->getTraceId(),
            $failure['spanId'],
            $this->tracer->isSampled(),
            null,
            null,
            $failure['channel']->value,
        );
    }
}
