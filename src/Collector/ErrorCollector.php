<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Component\Component;
use n5s\WpObservability\ErrorHandler\ErrorHandler;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Hook\HooksInterface;
use n5s\WpObservability\Logs\Logger;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\LogRecordLimits;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\AttributesFactory;
use n5s\WpObservability\Trace\ExceptionData;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use n5s\WpObservability\Trace\Span;
use n5s\WpObservability\Trace\SpanEvent;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\StatusData;
use n5s\WpObservability\Trace\Tracer;
use Psr\Log\LoggerInterface;

/**
 * What a captured error becomes, on every request, sampled or not: the exception event of the span open when it
 * happened, the error status when it ends the request, the site's own logger when one was given, and a log record built
 * at the end of the request. Fed by the ErrorHandler's listeners, each inside the Rescue it is given, and by
 * recordException(); without a handler it registers no hook and no handler, and only recordException() reaches
 * it.
 *
 * One rule of repeats and limit for everything it records: an error is its level (or its class), file, line and raw
 * message; a repeat is counted and gets no second event, record or log line; past the limit an error is counted and
 * dropped; an error that ends the request is never refused nor taken for a repeat. A PHP error is kept raw (its level,
 * message, location, time, span and frames, read without arguments) and built in end(), after the response, with the
 * directories WordPress knows then; a throwable is flattened when it is captured. The root carries php.error.count (every
 * reported error, repeats and dropped ones included) and php.error.dropped_count, written by end(). After Query
 * Monitor's QM_Collector_PHP_Errors.
 *
 * @phpstan-type Frames list<array{function: string, class?: string, type?: string, file?: string, line?: int}>
 * @phpstan-type Captured array{kind: 'error'|'uncaught'|'fatal'|'recorded', severity: Severity, level: int, message: string, file: string, line: int, frames: Frames, exception: ?ExceptionData, time: int, spanId: ?SpanId, count: int, attributes: Attributes}
 * @phpstan-type LastError array{type: int, message: string, file: string, line: int, trace?: array<mixed>}
 */
final class ErrorCollector implements CollectorInterface // phpcs:ignore Syde.Classes.PropertyLimit.TooManyProperties -- the captured errors, their counts and the request's state.
{
    /** The distinct errors one request records at most: withErrorsLimit()'s default. */
    public const int DEFAULT_LIMIT = 100;

    /** The frames kept of an error the request survives: CustomCollector::FRAME_COUNT_LIMIT. */
    public const int FRAME_COUNT_LIMIT = CustomCollector::FRAME_COUNT_LIMIT;

    /** The frames kept of an error that ends the request. */
    public const int FATAL_FRAME_COUNT_LIMIT = 50;

    /** After each, a mu-plugin, a plugin or a theme may have registered its own handlers: the package registers again. */
    public const array HOOKS = ['muplugins_loaded', 'plugins_loaded', 'after_setup_theme', 'init', 'wp_loaded'];

    /** The package's frames above an error in the listener (the listener, Rescue, the handler and its closure), read past the limit and cut. */
    private const int OWN_FRAME_COUNT = 8;

    /** The start of an out-of-memory message, as ErrorHandler reads it. */
    private const string OUT_OF_MEMORY = 'Allowed memory size of';

    private ?Tracer $tracer = null;

    /** @var list<Captured> the errors kept, in the order they were captured */
    private array $errors = [];

    /** @var array<string, int> the index in $errors of each repeatable error, by its key */
    private array $keys = [];

    /** Every reported error seen, repeats and dropped ones included. */
    private int $count = 0;

    private int $dropped = 0;

    /** @var ?LastError an out-of-memory error, kept as it is until end() */
    private ?array $outOfMemory = null;

    private bool $isLogging = false;

    private bool $hasEnded = false;

    /**
     * @param Rescue $rescue contains a listener, which runs outside any hook callback
     * @param ?ErrorHandler $handler null when withErrorHandler(false): only recordException() reaches the collector
     * @param int $limit the distinct errors recorded, withErrorsLimit()
     * @param ?LoggerInterface $errorLogger the site's own logger, withErrorLogger()
     * @param LogRecordLimits $limits the budget of the records built from the site's input, shared with the PSR-3
     *                                logger: recordException() goes through it, captured errors never
     * @throws InvalidArgumentException for a negative limit
     */
    public function __construct(
        private readonly HooksInterface $hooks,
        private readonly ClockInterface $clock,
        private readonly ExceptionDataFactory $exceptions,
        private readonly BacktraceFactory $backtraces,
        private readonly Logger $logger,
        private readonly Rescue $rescue,
        private readonly AttributesFactory $attributesFactory = new AttributesFactory(),
        private readonly ?ErrorHandler $handler = null,
        private readonly int $limit = self::DEFAULT_LIMIT,
        private readonly ?LoggerInterface $errorLogger = null,
        private readonly LogRecordLimits $limits = new LogRecordLimits(),
    ) {

        if ($limit < 0) {
            throw new InvalidArgumentException(\sprintf('withErrorsLimit() takes 0 or more errors, %d given.', $limit));
        }
    }

    /**
     * With a handler: its three listeners, each contained, its registration now, and again at the end of each of HOOKS,
     * where it pushes only when another handler is on top. A boot after a hook fired registers now, and at the hooks
     * still to fire.
     */
    public function register(Tracer $tracer): void
    {
        $this->tracer = $tracer;
        $handler = $this->handler;
        if (!$handler instanceof ErrorHandler) {
            return;
        }
        // The three ignores below have one reason: Rescue::wrap() forwards every argument the wrapped callback is
        // called with, and its callable(mixed ...) reads as one that may be called without them.
        $handler->addErrorHandlerListener($this->rescue->wrap($this->captureError(...))); // @phpstan-ignore argument.type (see above)
        $handler->addExceptionHandlerListener($this->rescue->wrap($this->captureException(...))); // @phpstan-ignore argument.type (see above)
        $handler->addFatalErrorHandlerListener($this->rescue->wrap($this->captureFatalError(...))); // @phpstan-ignore argument.type (see above)
        $handler->register();
        foreach (self::HOOKS as $hook) {
            $this->hooks->addActionLast($hook, $handler->register(...), 0);
        }
    }

    /**
     * A throwable the site handled and wants kept: one record with the severity given, the exception event on the open
     * span and no status, counted in the limit and the repeats like any captured error; a repeat raises the record's
     * severity to its own, never lowers it. The same object arriving uncaught later marks the request as failed and makes
     * no second record. Called by the site's logger while the collector logs a captured error into it, it does nothing:
     * that error has its record. Its attributes are cut as a PSR-3 record's are, and the record goes through the
     * request's budget of log records: refused, it is dropped and counted as the limit's are, and kept when the same
     * object ends the request. Once that budget is spent, it is refused before anything of it is built.
     *
     * @param array<mixed> $attributes through AttributesFactory::create(), which cuts them; they win over the package's on
     *                                 the record
     */
    public function recordException(\Throwable $exception, array $attributes = [], Severity $severity = Severity::Error): void
    {
        if ($this->isLogging) {
            return;
        }
        $this->handler?->markAsCaptured($exception);
        $key = $this->key($exception::class, $exception->getFile(), $exception->getLine(), $exception->getMessage());
        if (!$this->isNew($key)) {
            $index = $this->keys[$key] ?? null;
            if ($index !== null && $severity->value > $this->errors[$index]['severity']->value) {
                $this->errors[$index]['severity'] = $severity;
            }

            return;
        }
        if ($this->limits->isFull()) {
            // Refused as below, before its attributes are cut and its frames read.
            $this->limits->drop();
            ++$this->dropped;

            return;
        }
        $kept = $this->attributesFactory->create($attributes);
        $data = $this->exceptions->createFromThrowable($exception, self::FRAME_COUNT_LIMIT);
        // What it holds until end(): the raw message as createCaptured() keeps it, the attributes, the frames.
        $message = \substr($exception->getMessage(), 0, ExceptionMessageSanitizer::MAX_INPUT_LENGTH + 1);
        if (!$this->limits->consume($this->limits->size($message, $kept, $data))) {
            ++$this->dropped;

            return;
        }
        $time = $this->clock->now();
        $span = $this->getCurrentSpan();
        $this->recordEvent($span, $this->exceptions->createFromThrowable($exception, 0), $time);
        $this->keys[$key] = \count($this->errors);
        $this->errors[] = $this->createCaptured('recorded', $severity, 0, $exception->getMessage(), $exception->getFile(), $exception->getLine(), $this->exceptions->flatten($exception->getTrace(), self::FRAME_COUNT_LIMIT), $data, $time, $span, $kept);
        $this->log($severity, $exception->getMessage(), ['exception' => $exception]);
    }

    /**
     * Set while the site's logger is called with a captured error: a record that comes back through the package's own
     * PSR-3 logger is then dropped. After Symfony's ErrorHandler::$isRecursive.
     */
    public function isLogging(): bool
    {
        return $this->isLogging;
    }

    /**
     * Called last among the ends of ShutdownHandler::handleShutdown(), before the tracer ends, after
     * raiseMemoryLimit(): an out-of-memory error gets its event on the root; a fatal read at shutdown goes to the site's
     * logger (an error that logger raises is captured within the limit); the two counters go on the root; then a record
     * per error, unless the Logger has no processor. Once: the errors captured after it are not exported.
     */
    public function end(): void
    {
        if ($this->hasEnded) {
            return;
        }
        if ($this->outOfMemory !== null) {
            $this->keepFatalError($this->outOfMemory, $this->getRoot());
            $this->outOfMemory = null;
        }
        foreach ($this->errors as $error) {
            if ($error['kind'] === 'fatal') {
                $this->logContained($error['severity'], $error['message'], ['code' => $error['level'], 'file' => $error['file'], 'line' => $error['line']]);
            }
        }
        $this->hasEnded = true;
        $this->writeCounters();
        if ($this->logger->getLogRecordProcessors() === []) {
            return;
        }
        $this->emit();
    }

    /** The error handler's listener: one PHP error, kept raw. */
    private function captureError(int $level, string $message, string $file, int $line): void
    {
        $key = $this->key((string) $level, $file, $line, $message);
        if (!$this->isNew($key)) {
            return;
        }
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- the frames are the data: the error's stack trace, read without arguments.
        $trace = \debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, self::FRAME_COUNT_LIMIT + self::OWN_FRAME_COUNT);
        $time = $this->clock->now();
        $span = $this->getCurrentSpan();
        if ($span instanceof Span && $this->tracer?->isSampled() === true) {
            $span->recordException($this->exceptions->createFromError($level, $message, $file, $line, [], 0), $time);
        }
        $this->keys[$key] = \count($this->errors);
        $this->errors[] = $this->createCaptured('error', Severity::fromError($level), $level, $message, $file, $line, $this->exceptions->trimTopFrames($trace, self::FRAME_COUNT_LIMIT), null, $time, $span);
        $this->log(Severity::fromError($level), $message, ['code' => $level, 'file' => $file, 'line' => $line]);
    }

    /**
     * The exception handler's listener: a throwable no code caught, which ends the request. One captured already (an
     * owner's ErrorException for an error just captured, a throwable recorded) only marks the request as failed when it
     * was kept. When the limit refused it, it is kept now, never refused twice: an error that ends the request is always
     * recorded. It was counted then, and is no longer among the dropped; an owner's exception keeps the record of the
     * error it was thrown for.
     *
     * @param ?LastError $error the error an owner threw the throwable for
     */
    private function captureException(\Throwable $throwable, bool $isCaptured, ?array $error = null): void
    {
        if ($this->hasEnded) {
            return;
        }
        if ($isCaptured) {
            $key = $error === null
                ? $this->key($throwable::class, $throwable->getFile(), $throwable->getLine(), $throwable->getMessage())
                : $this->key((string) $error['type'], $error['file'], $error['line'], $error['message']);
            if (isset($this->keys[$key])) {
                $this->fail(null, $this->exceptions->createFromThrowable($throwable, 0));

                return;
            }
            // Counted when it was captured, and no longer among the dropped.
            --$this->count;
            --$this->dropped;
        }
        ++$this->count;
        $time = $this->clock->now();
        $span = $this->getCurrentSpan();
        if ($error !== null) {
            $this->keepRefusedError($throwable, $error, $time, $span);

            return;
        }
        $exception = $this->exceptions->createFromThrowable($throwable, self::FATAL_FRAME_COUNT_LIMIT);
        $this->recordEvent($span, $exception, $time);
        $this->fail($span, $exception);
        $this->errors[] = $this->createCaptured('uncaught', Severity::Fatal, 0, $throwable->getMessage(), $throwable->getFile(), $throwable->getLine(), $this->exceptions->flatten($throwable->getTrace(), self::FATAL_FRAME_COUNT_LIMIT), $exception, $time, $span);
        $this->log(Severity::Fatal, $throwable->getMessage(), ['exception' => $throwable]);
    }

    /**
     * The error an owner turned into the throwable that ended the request, refused by the limit when it was captured:
     * its record, with its severity, and its frames from the throwable's trace below the owner's and the package's. The
     * root is marked as for a kept one, with the throwable's type. The site's logger, which got nothing past the limit,
     * gets the error now.
     *
     * @param LastError $error
     */
    private function keepRefusedError(\Throwable $throwable, array $error, int $time, ?Span $span): void
    {
        $frames = $this->exceptions->flatten($this->exceptions->trimHandlerFrames($throwable->getTrace()), self::FATAL_FRAME_COUNT_LIMIT);
        $exception = $this->exceptions->createFromError($error['type'], $error['message'], $error['file'], $error['line'], $frames, self::FATAL_FRAME_COUNT_LIMIT);
        $this->recordEvent($span, $exception, $time);
        $this->fail($span, $this->exceptions->createFromThrowable($throwable, 0));
        $severity = Severity::fromError($error['type']);
        $this->errors[] = $this->createCaptured('error', $severity, $error['type'], $error['message'], $error['file'], $error['line'], $frames, $exception, $time, $span);
        $this->log($severity, $error['message'], ['code' => $error['type'], 'file' => $error['file'], 'line' => $error['line']]);
    }

    /**
     * The fatal read's listener, at shutdown before the shutdown action: the event goes to the span still open. An
     * out-of-memory error is only kept, for end(): nothing is allocated here. An E_USER_ERROR or E_RECOVERABLE_ERROR the
     * error handler captured and recorded only marks the request as failed.
     *
     * @param LastError $error
     */
    private function captureFatalError(array $error, bool $isCaptured): void
    {
        if (\str_starts_with($error['message'], self::OUT_OF_MEMORY)) {
            $this->outOfMemory = $error;

            return;
        }
        if ($this->hasEnded) {
            return;
        }
        // Captured and recorded by the error handler; one it dropped past the limit is kept below, as an error that
        // ends the request, counted when it was captured and no longer among the dropped.
        if ($isCaptured) {
            if (isset($this->keys[$this->key((string) $error['type'], $error['file'], $error['line'], $error['message'])])) {
                $this->fail(null, $this->exceptions->createFromLastError($error, 0));

                return;
            }
            --$this->dropped;
        }
        $this->keepFatalError($error, $this->getCurrentSpan(), !$isCaptured);
    }

    /**
     * @param LastError $error
     * @param bool $isNew false for an error counted when the error handler captured it
     */
    private function keepFatalError(array $error, ?Span $span, bool $isNew = true): void
    {
        if ($isNew) {
            ++$this->count;
        }
        $time = $this->clock->now();
        $exception = $this->exceptions->createFromLastError($error, self::FATAL_FRAME_COUNT_LIMIT);
        $this->recordEvent($span, $exception, $time);
        $this->fail($span, $exception);
        $trace = $error['trace'] ?? [];
        $this->errors[] = $this->createCaptured('fatal', Severity::fromError($error['type']), $error['type'], $error['message'], $error['file'], $error['line'], $this->exceptions->flatten($trace, self::FATAL_FRAME_COUNT_LIMIT), $exception, $time, $span);
    }

    /**
     * What makes an error the same error: its level or its class, file, line and raw message. A message longer than the
     * longest one exported is hashed, so that a key never keeps megabytes for the request.
     */
    private function key(string $type, string $file, int $line, string $message): string
    {
        if (\strlen($message) > ExceptionMessageSanitizer::MAX_TEXT_LENGTH) {
            $message = \hash('xxh128', $message);
        }

        return $type . "\0" . $file . "\0" . $line . "\0" . $message;
    }

    /** Counts the error, then whether it is a new one with a place under the limit; a repeat adds to its count. */
    private function isNew(string $key): bool
    {
        if ($this->hasEnded) {
            return false;
        }
        ++$this->count;
        if (isset($this->keys[$key])) {
            ++$this->errors[$this->keys[$key]]['count'];

            return false;
        }
        if (\count($this->keys) >= $this->limit) {
            ++$this->dropped;

            return false;
        }

        return true;
    }

    /**
     * @param 'error'|'uncaught'|'fatal'|'recorded' $kind
     * @param Frames $frames
     * @return Captured
     */
    private function createCaptured(string $kind, Severity $severity, int $level, string $message, string $file, int $line, array $frames, ?ExceptionData $exception, int $time, ?Span $span, ?Attributes $attributes = null): array
    {
        return [
            'kind' => $kind,
            'severity' => $severity,
            'level' => $level,
            // No more than the message rule reads, and its one byte more that tells the message goes on: a hundred
            // messages of megabytes must not stay for the request. A fatal error's is kept whole for the site's logger,
            // which gets it at the end; there is one per request.
            'message' => $kind === 'fatal' ? $message : \substr($message, 0, ExceptionMessageSanitizer::MAX_INPUT_LENGTH + 1),
            'file' => $file,
            'line' => $line,
            'frames' => $frames,
            'exception' => $exception,
            'time' => $time,
            'spanId' => $span?->getSpanId() ?? $this->tracer?->getRootSpan()->getSpanId(),
            'count' => 1,
            'attributes' => $attributes ?? Attributes::create(),
        ];
    }

    /**
     * The innermost live span, a work span or the root; null once the tracer or the root has ended, where an error gets
     * no event and its record carries the root's id.
     */
    private function getCurrentSpan(): ?Span
    {
        $root = $this->getRoot();

        return $root instanceof Span ? $this->tracer?->getCurrentSpan() : null;
    }

    /** The root, null once it or the tracer has ended. */
    private function getRoot(): ?Span
    {
        $tracer = $this->tracer;
        if (!$tracer instanceof Tracer || $tracer->hasEnded()) {
            return null;
        }
        $root = $tracer->getRootSpan();

        return $root->isRecording() ? $root : null;
    }

    /** The exception event, on a trace that is exported. */
    private function recordEvent(?Span $span, ExceptionData $exception, int $time): void
    {
        if ($span instanceof Span && $this->tracer?->isSampled() === true) {
            $span->recordException($exception, $time);
        }
    }

    /**
     * An error that ends the request: status Error, error.type and the message as description, on the span that got
     * the event and on the root. Never http.response.status_code, which stays what PHP reports.
     */
    private function fail(?Span $span, ExceptionData $exception): void
    {
        $root = $this->getRoot();
        if (!$root instanceof Span) {
            return;
        }
        $status = StatusData::error($exception->message);
        foreach ($span instanceof Span && $span !== $root ? [$span, $root] : [$root] as $failed) {
            $failed->setStatus($status);
            $failed->setAttribute('error.type', $exception->type);
        }
    }

    /**
     * The site's logger, at the PSR-3 level of the severity, with the raw message: that logger is the site's own
     * pipeline. A failure goes to the caller's Rescue.
     *
     * @param array<string, mixed> $context
     */
    private function log(Severity $severity, string $message, array $context): void
    {
        $logger = $this->errorLogger;
        if (!$logger instanceof LoggerInterface) {
            return;
        }
        // A logger that records a throwable from its own call: the outer call is still logging when the inner one ends.
        $isLogging = $this->isLogging;
        $this->isLogging = true;
        try {
            $logger->log($severity->toPsr3(), $message, $context);
        } finally {
            $this->isLogging = $isLogging;
        }
    }

    /**
     * log() reported through Rescue, and never thrown: the records come next.
     *
     * @param array<string, mixed> $context
     */
    private function logContained(Severity $severity, string $message, array $context): void
    {
        try {
            $this->rescue->wrap(function () use ($severity, $message, $context): void {
                $this->log($severity, $message, $context);
            })();
        } catch (\Throwable) {
            // Rethrown by Rescue under withRethrow(), logged already: the records of the request matter more.
        }
    }

    private function writeCounters(): void
    {
        $root = $this->getRoot();
        if (!$root instanceof Span) {
            return;
        }
        if ($this->count > 0) {
            $root->setAttribute('php.error.count', $this->count);
        }
        if ($this->dropped > 0) {
            $root->setAttribute('php.error.dropped_count', $this->dropped);
        }
    }

    /** One record per error, each built and emitted in its own try; the first failure rethrown after the last. */
    private function emit(): void
    {
        $failure = null;
        foreach ($this->errors as $error) {
            try {
                $this->logger->emit($this->createLogRecord($error));
            } catch (\Throwable $throwable) {
                $failure ??= $throwable;
            }
        }
        if ($failure instanceof \Throwable) {
            throw $failure;
        }
    }

    /** @param Captured $error */
    private function createLogRecord(array $error): LogRecord
    {
        $exception = $error['exception'] ?? $this->exceptions->createFromError($error['level'], $error['message'], $error['file'], $error['line'], $error['frames'], self::FRAME_COUNT_LIMIT);
        $attributes = $this->createAttributes($exception, $this->getComponent($error));
        if ($error['count'] > 1) {
            $attributes['log_count'] = $error['count'];
        }
        $tracer = $this->tracer;

        return new LogRecord(
            $error['time'],
            $error['severity'],
            // A recorded throwable has no PHP level: its text is the severity's PSR-3 level, as the PSR-3 logger writes it.
            $error['kind'] === 'recorded' ? $error['severity']->toPsr3() : $error['severity']->getErrorLabel(),
            $this->createBody($error, $exception),
            Attributes::create($attributes)->merge($error['attributes']),
            $tracer?->getTraceId(),
            $error['spanId'],
            $tracer?->isSampled() ?? false,
            SpanEvent::EXCEPTION_EVENT_NAME,
            $exception,
        );
    }

    /**
     * The component of the walk (the innermost plugin frame wins), over the frames as they were read: the location
     * first.
     *
     * @param Captured $error
     */
    private function getComponent(array $error): ?Component
    {
        return $this->backtraces->createFromBacktrace([['function' => '', 'file' => $error['file'], 'line' => $error['line']], ...$error['frames']])->getComponent();
    }

    /**
     * code.* from the first frame, where the error was raised; wp.component.* from the walk. Not
     * Backtrace::getAttributes(), whose code.* is the component's frame.
     *
     * @return array<string, int|string>
     */
    private function createAttributes(ExceptionData $exception, ?Component $component): array
    {
        $attributes = [];
        $frame = $exception->frames[0] ?? null;
        if ($frame !== null) {
            if ($frame->function !== null) {
                $attributes['code.function.name'] = $frame->class === null ? $frame->function : $frame->class . $frame->type . $frame->function;
            }
            $attributes['code.file.path'] = $frame->file;
            if ($frame->line !== null) {
                $attributes['code.line.number'] = $frame->line;
            }
        }
        if ($component instanceof Component) {
            $attributes['wp.component.type'] = $component->type->value;
            if ($component->name !== null) {
                $attributes['wp.component.name'] = $component->name;
            }
        }

        return $attributes;
    }

    /**
     * The display line: "Warning: {message}" for a PHP error and a fatal (PHP's label), "Uncaught {type}: {message}"
     * for an uncaught throwable, "{type}: {message}" for a recorded one; without the message when messages are off.
     *
     * @param Captured $error
     */
    private function createBody(array $error, ExceptionData $exception): string
    {
        $prefix = match ($error['kind']) {
            'uncaught' => 'Uncaught ' . $exception->type,
            'recorded' => $exception->type,
            default => $error['severity']->getErrorLabel(),
        };

        return $exception->message === '' ? $prefix : $prefix . ': ' . $exception->message;
    }
}
