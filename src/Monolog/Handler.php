<?php

declare(strict_types=1);

namespace n5s\WpObservability\Monolog;

use Monolog\Handler\AbstractHandler;
use Monolog\Handler\ProcessableHandlerInterface;
use Monolog\Handler\ProcessableHandlerTrait;
use Monolog\LogRecord;
use n5s\WpObservability\Logs\PsrLogger;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Observability;
use Psr\Log\LogLevel;

/**
 * The Monolog handler: each record a Monolog logger gives it becomes one of the package's log records, exported with
 * the request's other records whatever the trace's sampling decision. The site pushes it on its logger; the package
 * never builds one. It registers nothing with PHP and captures no error: the package's error handlers do that.
 *
 * One class for Monolog 2 and 3, which read the same keys through array access, an array under 2 and a LogRecord under
 * 3: the record is read that way, every read with its default, so the mapping calls no code of the site and cannot
 * throw. The level name gives the severity (PSR-3's table) and is the severity text as Monolog writes it (WARNING); the
 * raw message is the body, no placeholder replaced; the channel is the instrumentation scope's name; the datetime is the
 * time; a throwable under the context's "exception" is the record's exception, and no attribute; the context's other
 * entries are the attributes, unprefixed, then those of extra whose key the context does not hold (the context wins),
 * without the trace_id, span_id and trace_flags TraceContextProcessor writes there: the record carries the ids of the
 * moment natively. No event name. Everything after the mapping is PsrLogger::emit(): its guards, the request's bounds
 * shared with the PSR-3 logger, failures contained by Rescue.
 *
 * Level and bubble are Monolog's: the level is given the Monolog way (constructor, setLevel()), and withLogLevel() does
 * not apply here. A record it does not handle (below its level, nothing receiving it: before a boot, a disabled site, no
 * exporter; and, in a record built by hand, a level name none of PSR-3's eight or a message that is neither a string nor
 * a Stringable, the rule of the wp_observability/log action) goes on to the Monolog handlers below whatever bubble says;
 * one it handles stops them under bubble false, one the bounds dropped included. No formatter: a processor pushed on it
 * runs first, the Monolog way to replace placeholders or to mask a value for this transport only. It asks
 * Observability::get() at each record, so one pushed before the boot works after it; an Observability given replaces the
 * accessor. After Monolog's PsrHandler, sentry-php's Sentry\Monolog\Handler and the OpenTelemetry contrib's Monolog
 * handler.
 */
final class Handler extends AbstractHandler implements ProcessableHandlerInterface
{
    use ProcessableHandlerTrait;

    /**
     * @param int|string|\UnitEnum $level the lowest level handled: a Monolog level, its name or a PSR-3 level under both
     *                                    majors, a Level under Monolog 3; untyped, since Monolog 2 has no Level
     * @param ?Observability $observability replaces Observability::get()
     */
    public function __construct(
        $level = LogLevel::DEBUG,
        bool $bubble = true,
        private readonly ?Observability $observability = null,
    ) {
        // @phpstan-ignore argument.type (the parent takes what its major accepts, a Level included under Monolog 3; PHPStan reads Monolog 2)
        parent::__construct($level, $bubble);
    }

    /**
     * The parent's level test, then whether a record given now can reach a consumer: under Monolog 2 a record nobody
     * handles is then never built.
     *
     * @param array<mixed>|LogRecord $record a Monolog 2 array (only its level when the logger asks), a Monolog 3 LogRecord
     */
    public function isHandling(array|LogRecord $record): bool
    {
        // @phpstan-ignore argument.type (a LogRecord only reaches here under Monolog 3, whose parent takes it; PHPStan reads Monolog 2)
        return parent::isHandling($record) && $this->getLogger()->isEnabled();
    }

    /**
     * @param array<mixed>|LogRecord $record a Monolog 2 array, a Monolog 3 LogRecord
     * @return bool false for a record it did not handle, whatever bubble says; else whether bubble is false
     */
    public function handle(array|LogRecord $record): bool
    {
        // The level first: Monolog 3 calls handle() for a record below it when its logger has no processor. Not
        // isHandling(), so that the accessor is asked once per record.
        // @phpstan-ignore argument.type (as in isHandling())
        if (!parent::isHandling($record)) {
            return false;
        }
        $logger = $this->getLogger();
        if (!$logger->isEnabled()) {
            return false;
        }
        if ($this->processors !== []) {
            // @phpstan-ignore argument.type (the trait takes a LogRecord under Monolog 3; PHPStan reads Monolog 2)
            $record = $this->processRecord($record);
        }
        $levelName = $record['level_name'] ?? null;
        $message = $record['message'] ?? null;
        if (!\is_string($levelName) || (!\is_string($message) && !$message instanceof \Stringable)) {
            return false;
        }
        $severity = Severity::tryFromPsr3($levelName);
        if (!$severity instanceof Severity) {
            return false;
        }
        $context = $record['context'] ?? [];
        $context = \is_array($context) ? $context : [];
        $exception = $context['exception'] ?? null;
        $exception = $exception instanceof \Throwable ? $exception : null;
        $channel = $record['channel'] ?? null;
        $logger->emit(
            $severity,
            $levelName,
            $message,
            $this->createContext($context, $record['extra'] ?? [], $exception instanceof \Throwable),
            $exception,
            $this->resolveEpochNanos($record['datetime'] ?? null),
            \is_string($channel) ? $channel : null,
        );

        return $this->bubble === false;
    }

    /** The parent's, then the processors', as Monolog's AbstractProcessingHandler does. */
    public function reset(): void
    {
        parent::reset();
        $this->resetProcessors();
    }

    private function getLogger(): PsrLogger
    {
        return ($this->observability ?? Observability::get())->getLogger();
    }

    /**
     * The context's entries, then those of extra whose key the context does not hold: an array union with the context
     * on the left, so that the context wins on a shared key and its entries come first, in the 128 kept. The throwable
     * leaves after the union: an "exception" of extra stays behind the context's.
     *
     * @param array<mixed> $context
     * @return array<mixed>
     */
    private function createContext(array $context, mixed $extra, bool $hasException): array
    {
        if (\is_array($extra) && $extra !== []) {
            unset($extra['trace_id'], $extra['span_id'], $extra['trace_flags']);
            $context += $extra;
        }
        if ($hasException) {
            unset($context['exception']);
        }

        return $context;
    }

    /**
     * The record's time in Unix nanoseconds, in whole numbers from its seconds and microseconds; null, the clock's now,
     * for anything but a \DateTimeInterface, a time before the epoch, one past the last nanosecond an int holds (2262),
     * and a subclass whose methods throw or return what no date holds (seconds that are no int, microseconds outside
     * 0 to 999,999): such a subclass, declared without the tentative return types, may return anything. After
     * ErrorHandler::resolveMemoryLimit().
     */
    private function resolveEpochNanos(mixed $datetime): ?int
    {
        if (!$datetime instanceof \DateTimeInterface) {
            return null;
        }
        try {
            $seconds = $datetime->getTimestamp();
            $text = $datetime->format('u');
        } catch (\Throwable) {
            return null;
        }
        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType (the tentative return types bind no subclass that drops them)
        $microseconds = \is_int($seconds) && \is_string($text) ? (int) $text : -1;
        if ($microseconds < 0 || $microseconds > 999_999 || $seconds < 0 || $seconds > \intdiv(\PHP_INT_MAX - $microseconds * 1_000, 1_000_000_000)) {
            return null;
        }

        return $seconds * 1_000_000_000 + $microseconds * 1_000;
    }
}
