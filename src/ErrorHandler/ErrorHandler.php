<?php

declare(strict_types=1);

namespace n5s\WpObservability\ErrorHandler;

/**
 * The package's error and exception handlers, of the link family: each captures, then calls the handler it replaced
 * and returns its value (false without one), so the site's behaviour does not change. The error handler never throws
 * for an error and never renders; the exception handler hands the throwable on, or rethrows the same object without a
 * previous handler, so that PHP does what it does without the package. Fatal errors reach no handler: the shutdown
 * function Bootstrap registers at boot calls handleFatalError(), which reads error_get_last() and leaves it as it is.
 * What a captured error becomes is the listeners' job (ErrorCollector): each is called inside a try that swallows, so a
 * failure of the package never reaches the code that raised the error. Pure PHP, no WordPress symbol.
 *
 * register() may be called again: each call pushes one closure per stack, bound to the handler it replaced, unless one
 * of this object's closures is still on top. Three guards keep an error from being captured twice: a flag set while a
 * registration calls the handler it replaced (a link in the middle, Monolog or Query Monitor, calling the registration
 * below it), a set of the throwables captured already, by identity (an owner's ErrorException thrown for an error just
 * captured, a throwable recordException() recorded; a throwable reaching the exception handler again is given to no
 * listener), and the fatal read skipping what the handlers saw. A reserve of
 * memory, in two halves, lets the fatal read and the final step run after an out-of-memory error. Named after the
 * ErrorHandler of Symfony, Monolog and Sentry, which share register() and the handle*() methods; the listeners after
 * Sentry's.
 *
 * @phpstan-type Error array{type: int, message: string, file: string, line: int}
 */
final class ErrorHandler // phpcs:ignore Syde.Classes.PropertyLimit.TooManyProperties -- the state of two stacks, three guards and the reserve.
{
    /**
     * The two halves of the reserve, in bytes, sized from what each step measurably needs on a heap filled to its last
     * page and bin, with a margin of more than twice that: the first, freed by the fatal read, for the read and the
     * registration of the final step (7 pages of 4 KiB on PHP 8.3 and 8.4, 6 on 8.5), and what it leaves is core's
     * handler's; the second, freed by raiseMemoryLimit(), for raising the limit (1 page), Sentry's whole reserve.
     * Measured on macOS and on Linux, arm64 and amd64: with a full heap, the first half passes from 13 pages on macOS,
     * 12 on Linux (one less on PHP 8.5), the stand-in for core's handler included.
     */
    public const array RESERVED_MEMORY_SIZES = [64 * 1024, 16 * 1024];

    /** What the final step adds to memory_limit after an out-of-memory error: Sentry's default. */
    public const int MEMORY_LIMIT_INCREASE = 5 * 1024 * 1024;

    /** The fatal errors no handler sees: error_get_last() is the one place they can be read. */
    private const array FATAL_LEVELS = [\E_ERROR, \E_PARSE, \E_CORE_ERROR, \E_COMPILE_ERROR];

    /** The fatal errors the error handler sees first: they end the script when the chain returns false. */
    private const array HANDLED_FATAL_LEVELS = [\E_USER_ERROR, \E_RECOVERABLE_ERROR];

    /** The start of an out-of-memory message: Sentry's pattern. */
    private const string OUT_OF_MEMORY = 'Allowed memory size of';

    /** What a php.ini quantity may have around its digits and its unit: \s in PCRE. */
    private const string WHITESPACE = " \t\n\r\v\f";

    /** The longest message a key keeps as it is; a longer one is hashed. */
    private const int MAX_KEY_MESSAGE_LENGTH = 2000;

    /** The start of PHP's text for a throwable no exception handler swallowed. */
    private const string UNCAUGHT = 'Uncaught ';

    /** @var list<\Closure(int, string, string, int): mixed> */
    private array $errorListeners = [];

    /** @var list<\Closure(\Throwable, bool, ?Error): mixed> */
    private array $exceptionListeners = [];

    /** @var list<\Closure(array{type: int, message: string, file: string, line: int, trace?: array<mixed>}, bool): mixed> */
    private array $fatalErrorListeners = [];

    /** @var \WeakMap<\Closure, true> this object's error handler closures, one per registration */
    private \WeakMap $errorHandlers;

    /** @var \WeakMap<\Closure, true> this object's exception handler closures, one per registration */
    private \WeakMap $exceptionHandlers;

    /**
     * @var \WeakMap<\Throwable, Error|true> the throwables captured already: the error a previous handler threw one for,
     *                                        true for one marked as captured
     */
    private \WeakMap $captured;

    /**
     * @var \WeakMap<\Throwable, true> the throwables the exception listeners were given: one that arrives again (a site
     *                                  handler kept it, a shutdown function throws it) is handed on without them
     */
    private \WeakMap $received;

    /**
     * Set while a registration calls the error handler it replaced: a registration reached then captures nothing. One
     * flag per stack: an error raised while a previous exception handler renders is an error of its own.
     */
    private bool $isCallingErrorHandler = false;

    /** Set while a registration calls the exception handler it replaced. */
    private bool $isCallingExceptionHandler = false;

    /**
     * The fatal error the fatal read handed on: an owner's shutdown function (Symfony's, Whoops') hands the same failure
     * to the exception handlers as a throwable of its own, with the error's file, line and message.
     *
     * @var ?array{type: int, message: string, file: string, line: int, trace?: array<mixed>}
     */
    private ?array $fatalError = null;

    /** Whether the exception handler ran: PHP's Uncaught text read at shutdown is then the same throwable. */
    private bool $hasHandedOn = false;

    /**
     * The message, file and line of the last throwable the exception handler received: PHP reports an uncaught
     * ParseError as a parse error of its own, without the Uncaught text.
     */
    private ?string $lastThrowable = null;

    /** The type, message, file and line of the last E_USER_ERROR or E_RECOVERABLE_ERROR captured. */
    private ?string $lastFatalError = null;

    private bool $isOutOfMemory = false;

    private bool $isMemoryLimitRaised = false;

    /** @var array<int, string> the reserve, freed in two halves */
    private array $reservedMemory;

    /** @param int $levels the levels captured, among those error_reporting() reports when they are raised */
    public function __construct(private readonly int $levels = \E_ALL)
    {
        $this->errorHandlers = new \WeakMap();
        $this->exceptionHandlers = new \WeakMap();
        $this->captured = new \WeakMap();
        $this->received = new \WeakMap();
        $this->reservedMemory = \array_map(static fn (int $size): string => \str_repeat(' ', $size), self::RESERVED_MEMORY_SIZES);
    }

    /**
     * Pushes an error handler and an exception handler, each bound to the handler it replaced, unless one of this
     * object's is on top already: then the stack is left as it was (one push, one read, one pop). Nothing of a third
     * party is ever popped. No get_error_handler(): the same code runs from PHP 8.3.
     */
    public function register(): void
    {
        $this->registerErrorHandler();
        $this->registerExceptionHandler();
    }

    /**
     * Called with the level, the message, the file and the line of each error captured, before the previous handler.
     *
     * @param callable(int, string, string, int): mixed $listener
     */
    public function addErrorHandlerListener(callable $listener): void
    {
        $this->errorListeners[] = $listener(...);
    }

    /**
     * Called with each throwable the exception handler receives, whether it was captured already (recorded, or thrown by
     * an owner for an error just captured), and the error an owner threw it for, as error_get_last() would hold it (null
     * otherwise), before it is handed on: the listener can tell whether it kept that error.
     *
     * @param callable(\Throwable, bool, ?Error): mixed $listener
     */
    public function addExceptionHandlerListener(callable $listener): void
    {
        $this->exceptionListeners[] = $listener(...);
    }

    /**
     * Called with each fatal error the fatal read keeps, as error_get_last() holds it, and whether the error handler
     * captured it already (an E_USER_ERROR or E_RECOVERABLE_ERROR that ended the script).
     *
     * @param callable(array{type: int, message: string, file: string, line: int, trace?: array<mixed>}, bool): mixed $listener
     */
    public function addFatalErrorHandlerListener(callable $listener): void
    {
        $this->fatalErrorListeners[] = $listener(...);
    }

    /**
     * A throwable captured elsewhere (recorded by the site): when it arrives uncaught, the exception listeners are told
     * it was captured already. After Laravel's DatabaseNotification::markAsRead().
     */
    public function markAsCaptured(\Throwable $throwable): void
    {
        $this->captured[$throwable] = true;
    }

    /**
     * The fatal read, first statement of a shutdown function: frees the first half of the reserve, then hands to the
     * fatal listeners a fatal error the handlers did not see. Skipped: anything but a fatal level, and, once the
     * exception handler handed a throwable on, PHP's Uncaught text (Sentry's rule) and the parse error PHP reports for
     * an uncaught ParseError, which has the throwable's message, file and line. An E_USER_ERROR or E_RECOVERABLE_ERROR
     * equal to the last one the error handler captured is handed on as captured. Prints nothing, exits nothing and
     * leaves error_get_last() as it is. Remembers an out-of-memory error, for raiseMemoryLimit(), and the fatal error it
     * handed on, so that the same failure handed to the exception handler later is not captured again. Puts both flags
     * down: no handler runs any more once the shutdown functions do, and one that called exit left its flag up.
     *
     * @param ?array{type: int, message: string, file: string, line: int, trace?: array<mixed>} $error error_get_last() when null
     */
    public function handleFatalError(?array $error = null): void
    {
        unset($this->reservedMemory[0]);
        $this->isCallingErrorHandler = false;
        $this->isCallingExceptionHandler = false;
        $error ??= \error_get_last();
        if ($error === null) {
            return;
        }
        $isHandled = \in_array($error['type'], self::HANDLED_FATAL_LEVELS, true);
        if (!$isHandled && !\in_array($error['type'], self::FATAL_LEVELS, true)) {
            return;
        }
        if ($this->hasHandedOn && (\str_starts_with($error['message'], self::UNCAUGHT) || $this->lastThrowable === $this->key(0, $error['message'], $error['file'], $error['line']))) {
            return;
        }
        if (\str_starts_with($error['message'], self::OUT_OF_MEMORY)) {
            $this->isOutOfMemory = true;
        }
        $isCaptured = $isHandled && $this->lastFatalError === $this->key($error['type'], $error['message'], $error['file'], $error['line']);
        $this->fatalError = $error;
        foreach ($this->fatalErrorListeners as $listener) {
            try {
                $listener($error, $isCaptured);
            } catch (\Throwable) {
                // The listener reports its own failures (Rescue): nothing may reach a dying request.
            }
        }
    }

    /**
     * First statement of the final step: frees the second half of the reserve, then, after an out-of-memory error only
     * and once, raises memory_limit by MEMORY_LIMIT_INCREASE, so that the export does not die of a second fatal. Core's
     * handlers ran before, but in a WP-CLI run core's handler ends: the step then runs first, and that handler gets
     * what the export leaves.
     */
    public function raiseMemoryLimit(): void
    {
        $this->reservedMemory = [];
        if (!$this->isOutOfMemory || $this->isMemoryLimitRaised) {
            return;
        }
        $this->isMemoryLimitRaised = true;
        $limit = self::resolveMemoryLimit(\ini_get('memory_limit'), \memory_get_usage(true));
        if ($limit !== null) {
            \ini_set('memory_limit', (string) $limit); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_ini_set -- WordPress's own wp_raise_memory_limit() does it; after an out-of-memory error, so the export can run.
        }
    }

    /**
     * The memory limit raiseMemoryLimit() sets, in bytes: the limit given (bytes, or the K, M and G forms of php.ini)
     * plus MEMORY_LIMIT_INCREASE. Null when nothing is raised: no limit (-1), a value that does not parse, a raise that
     * would overflow or stay at or under the memory in use. No regular expression: compiling one on a full heap would take
     * the pages the reserve gave back.
     */
    public static function resolveMemoryLimit(string $memoryLimit, int $usage): ?int
    {
        $value = \trim($memoryLimit, self::WHITESPACE);
        $multiplier = match (\strtolower(\substr($value, -1))) {
            'k' => 1024,
            'm' => 1024 ** 2,
            'g' => 1024 ** 3,
            default => 1,
        };
        $digits = $multiplier === 1 ? $value : \rtrim(\substr($value, 0, -1), self::WHITESPACE);
        // Digits only; a string of digits past the int range is a float: refused, as a product past it.
        $bytes = \strspn($digits, '0123456789') === \strlen($digits) ? \filter_var($digits, \FILTER_VALIDATE_INT) : false;
        if (!\is_int($bytes) || $bytes > \intdiv(\PHP_INT_MAX - self::MEMORY_LIMIT_INCREASE, $multiplier)) {
            return null;
        }
        $limit = $bytes * $multiplier + self::MEMORY_LIMIT_INCREASE;

        return $limit > $usage ? $limit : null;
    }

    private function registerErrorHandler(): void
    {
        $previous = null;
        $handler = function (int $level, string $message, string $file = '', int $line = 0) use (&$previous): bool {
            return $this->handleError($previous, $level, $message, $file, $line);
        };
        $previous = \set_error_handler($handler); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- the package's capture, a link that calls the handler it replaced.
        if ($previous instanceof \Closure && isset($this->errorHandlers[$previous])) {
            \restore_error_handler();

            return;
        }
        $this->errorHandlers[$handler] = true;
    }

    private function registerExceptionHandler(): void
    {
        $previous = null;
        $handler = function (\Throwable $throwable) use (&$previous): void {
            $this->handleException($previous, $throwable);
        };
        $previous = \set_exception_handler($handler);
        if ($previous instanceof \Closure && isset($this->exceptionHandlers[$previous])) {
            \restore_exception_handler();

            return;
        }
        $this->exceptionHandlers[$handler] = true;
    }

    /**
     * Captures a reported error unless a registration is calling the handler it replaced, then calls that handler and
     * returns false !== its value; false without one, so that PHP handles the error. An exception the previous handler
     * throws for an error just captured (an owner's ErrorException) joins the captured throwables, and reaches the code
     * that raised the error.
     */
    private function handleError(mixed $previous, int $level, string $message, string $file, int $line): bool
    {
        // error_reporting() is the site's mask, or 4437 under @: one test for both.
        $isCaptured = !$this->isCallingErrorHandler && ($this->levels & $level) !== 0 && (\error_reporting() & $level) !== 0; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- read, never changed.
        if ($isCaptured) {
            $this->capture($level, $message, $file, $line);
        }
        if (!\is_callable($previous)) {
            return false;
        }
        $isCalling = $this->isCallingErrorHandler;
        $this->isCallingErrorHandler = true;
        try {
            return $previous($level, $message, $file, $line) !== false;
        } catch (\Throwable $throwable) {
            if ($isCaptured) {
                $this->captured[$throwable] = ['type' => $level, 'message' => $message, 'file' => $file, 'line' => $line];
            }

            throw $throwable;
        } finally {
            $this->isCallingErrorHandler = $isCalling;
        }
    }

    private function capture(int $level, string $message, string $file, int $line): void
    {
        if (\in_array($level, self::HANDLED_FATAL_LEVELS, true)) {
            $this->lastFatalError = $this->key($level, $message, $file, $line);
        }
        foreach ($this->errorListeners as $listener) {
            try {
                $listener($level, $message, $file, $line);
            } catch (\Throwable) {
                // The listener reports its own failures (Rescue): a throw here would turn the site's warning into an
                // exception, whatever withRethrow() says.
            }
        }
    }

    /**
     * Captures the throwable unless a registration is calling the handler it replaced, the listeners were given this
     * object already, or it stands for the fatal error the fatal read handed on, then hands it to that handler; without
     * one, rethrows the same object, so that PHP logs it and ends the script as without the package. An exception the
     * previous handler throws is not caught.
     */
    private function handleException(mixed $previous, \Throwable $throwable): void
    {
        if (!$this->isCallingExceptionHandler && !isset($this->received[$throwable]) && !$this->isFatalError($throwable)) {
            $this->received[$throwable] = true;
            $captured = $this->captured[$throwable] ?? null;
            $this->captured[$throwable] = $captured ?? true;
            $this->hasHandedOn = true;
            $this->lastThrowable = $this->key(0, $throwable->getMessage(), $throwable->getFile(), $throwable->getLine());
            foreach ($this->exceptionListeners as $listener) {
                try {
                    $listener($throwable, $captured !== null, \is_array($captured) ? $captured : null);
                } catch (\Throwable) {
                    // The listener reports its own failures (Rescue): the throwable is handed on whatever happens.
                }
            }
        }
        if (!\is_callable($previous)) {
            throw $throwable;
        }
        $isCalling = $this->isCallingExceptionHandler;
        $this->isCallingExceptionHandler = true;
        try {
            $previous($throwable);
        } finally {
            $this->isCallingExceptionHandler = $isCalling;
        }
    }

    /**
     * Whether the throwable stands for the fatal error the fatal read handed on: the same file and line, and a message
     * that ends with the error's (Symfony prefixes the level's label).
     */
    private function isFatalError(\Throwable $throwable): bool
    {
        $error = $this->fatalError;

        return $error !== null
            && $throwable->getLine() === $error['line']
            && $throwable->getFile() === $error['file']
            && \str_ends_with($throwable->getMessage(), $error['message']);
    }

    /** A long message is hashed: the key is kept until shutdown. */
    private function key(int $level, string $message, string $file, int $line): string
    {
        if (\strlen($message) > self::MAX_KEY_MESSAGE_LENGTH) {
            $message = \hash('xxh128', $message);
        }

        return $level . "\0" . $file . "\0" . $line . "\0" . $message;
    }
}
