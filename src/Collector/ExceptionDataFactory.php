<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Component\Backtrace;
use n5s\WpObservability\Component\Frame;
use n5s\WpObservability\Trace\ExceptionData;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;

/**
 * The one way to build an ExceptionData: from a throwable, from an error a handler received, from the error
 * error_get_last() holds at shutdown. The message goes through the message rule, the frames through the attribution's
 * path rules, with the directories WordPress knows when the data is built. Of each frame only the function, the class,
 * the call type, the file and the line are read, never an argument. The first frame is where the error was raised: the
 * location the throwable or the handler was given, then the frames outwards, each with the function its call was made
 * in. Every entry takes the number of frames kept; 0 keeps none and reads no directory. After Symfony's
 * FlattenException::createFromThrowable().
 */
final readonly class ExceptionDataFactory
{
    /** The throwables of a chain kept, the outermost first: a chain deeper than that is cut. */
    public const int MAX_DEPTH = 10;

    /**
     * The name of each level's constant, the type of a PHP error (Monolog's ErrorHandler::codeToString()); E_STRICT by
     * its value, the constant being deprecated.
     */
    private const array LEVELS = [
        \E_ERROR => 'E_ERROR',
        \E_WARNING => 'E_WARNING',
        \E_PARSE => 'E_PARSE',
        \E_NOTICE => 'E_NOTICE',
        \E_CORE_ERROR => 'E_CORE_ERROR',
        \E_CORE_WARNING => 'E_CORE_WARNING',
        \E_COMPILE_ERROR => 'E_COMPILE_ERROR',
        \E_COMPILE_WARNING => 'E_COMPILE_WARNING',
        \E_USER_ERROR => 'E_USER_ERROR',
        \E_USER_WARNING => 'E_USER_WARNING',
        \E_USER_NOTICE => 'E_USER_NOTICE',
        2048 => 'E_STRICT',
        \E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
        \E_DEPRECATED => 'E_DEPRECATED',
        \E_USER_DEPRECATED => 'E_USER_DEPRECATED',
    ];

    /** The type of a level PHP does not define: Whoops' Misc::translateErrorCode(). */
    private const string UNKNOWN_LEVEL = 'E_UNKNOWN';

    /**
     * The class PHP names first in an uncaught throwable's text: "Uncaught {class}: {message} in …", or "Uncaught
     * {class} in …" without a message. An anonymous class's name stops at the NUL byte PHP writes after "@anonymous".
     */
    private const string UNCAUGHT_CLASS = '~^Uncaught (\\\\?[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*+(?:\\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*+)*+(?:@anonymous)?)(?=[:\s\x00])~';

    public function __construct(
        private BacktraceFactory $backtraces = new BacktraceFactory(),
        private ExceptionMessageSanitizer $sanitizer = new ExceptionMessageSanitizer(),
    ) {
    }

    /**
     * The throwable's class (an anonymous one cut after "@anonymous"), its message, the frames from getFile(),
     * getLine() and getTrace(), and the previous throwables, MAX_DEPTH in all, each with as many frames.
     *
     * @param int $frameLimit the frames kept for each throwable of the chain; 0 for none
     */
    public function createFromThrowable(\Throwable $throwable, int $frameLimit): ExceptionData
    {
        return $this->chain($throwable, $frameLimit, 1);
    }

    /**
     * An error a handler received: the name of its level's constant, its message, and the frames the handler read with
     * debug_backtrace() (DEBUG_BACKTRACE_IGNORE_ARGS), from which the package's own leading frames are cut. The
     * handler's frame is among them, with the error's location for an error raised in code and with none for one raised
     * inside an internal function: the first frame is the location the handler was given in both cases.
     *
     * @param list<array{function?: string, class?: string, type?: string, file?: string, line?: int}> $frames innermost first, as debug_backtrace() lists them in the handler
     * @param int $frameLimit the frames kept; 0 for none
     */
    public function createFromError(int $level, string $message, string $file, int $line, array $frames, int $frameLimit): ExceptionData
    {
        return new ExceptionData(
            self::LEVELS[$level] ?? self::UNKNOWN_LEVEL,
            $this->sanitizer->sanitize($message),
            $this->frames($file, $line, $this->trimTopFrames($frames), $frameLimit),
        );
    }

    /**
     * The error error_get_last() holds at shutdown: for an uncaught throwable PHP's text, whose class becomes the type
     * (the level's constant when the text does not parse) and which the message rule cuts before its stack trace; for
     * another fatal error its level and its message. One frame, the error's location, then on PHP 8.5 the frames of its
     * trace key (fatal_error_backtraces).
     *
     * @param array{type: int, message: string, file: string, line: int, trace?: array<mixed>} $error
     * @param int $frameLimit the frames kept; 0 for none
     */
    public function createFromLastError(array $error, int $frameLimit): ExceptionData
    {
        $type = \preg_match(self::UNCAUGHT_CLASS, $error['message'], $match) === 1 ? $match[1] : null;

        return new ExceptionData(
            $type ?? self::LEVELS[$error['type']] ?? self::UNKNOWN_LEVEL,
            $this->sanitizer->sanitize($error['message']),
            $this->frames($error['file'], $error['line'], $error['trace'] ?? [], $frameLimit),
        );
    }

    /** The throwable at $depth in its chain, counted from 1, and the ones it wraps up to MAX_DEPTH. */
    private function chain(\Throwable $throwable, int $frameLimit, int $depth): ExceptionData
    {
        $previous = $throwable->getPrevious();

        return new ExceptionData(
            $this->type($throwable::class),
            $this->sanitizer->sanitize($throwable->getMessage()),
            $this->frames($throwable->getFile(), $throwable->getLine(), $throwable->getTrace(), $frameLimit),
            $previous instanceof \Throwable && $depth < self::MAX_DEPTH ? $this->chain($previous, $frameLimit, $depth + 1) : null,
        );
    }

    /**
     * The frames of a backtrace from the first one that is not the package's, $limit at most: the handler and the
     * listener are cut, the error's own frames start there. After Query Monitor's QM_Backtrace::trim_top_frames().
     *
     * @template T of array<mixed>
     * @param list<T> $trace innermost first
     * @param ?int $limit null keeps every frame
     * @return list<T>
     */
    public function trimTopFrames(array $trace, ?int $limit = null): array
    {
        $index = 0;
        while (isset($trace[$index]) && $this->isPackage($trace[$index])) {
            ++$index;
        }

        return \array_slice($trace, $index, $limit);
    }

    /**
     * The frames of a throwable an owner's error handler threw, from the error down: the owner's frames come first,
     * then the package's handler, whose last frame carries the error's location; both are cut.
     *
     * @template T of array<mixed>
     * @param list<T> $trace as getTrace() lists it
     * @return list<T>
     */
    public function trimHandlerFrames(array $trace): array
    {
        $index = 0;
        while (isset($trace[$index]) && !$this->isPackage($trace[$index])) {
            ++$index;
        }

        return $this->trimTopFrames(\array_slice($trace, $index));
    }

    /**
     * The first $limit frames, each reduced to the five keys a frame is read for: never an argument. What a caller
     * keeps of a backtrace until it builds the data, so that no argument stays for the request.
     *
     * @param array<mixed> $trace as getTrace() or debug_backtrace() lists it, innermost first
     * @return list<array{function: string, class?: string, type?: string, file?: string, line?: int}>
     */
    public function flatten(array $trace, int $limit): array
    {
        $frames = [];
        foreach (\array_slice($trace, 0, $limit) as $frame) {
            if (!\is_array($frame)) {
                continue;
            }
            $flat = ['function' => \is_string($frame['function'] ?? null) ? $frame['function'] : ''];
            foreach (['class', 'type', 'file'] as $key) {
                if (\is_string($frame[$key] ?? null)) {
                    $flat[$key] = $frame[$key];
                }
            }
            if (\is_int($frame['line'] ?? null)) {
                $flat['line'] = $frame['line'];
            }
            $frames[] = $flat;
        }

        return $frames;
    }

    /** @param array<mixed> $frame */
    private function isPackage(array $frame): bool
    {
        $class = $frame['class'] ?? null;
        if (!\is_string($class)) {
            return false;
        }
        foreach (Backtrace::PACKAGE_NAMESPACES as $namespace) {
            if (\str_starts_with($class, $namespace)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The location given, then the frames outwards, each reduced to the five keys a frame is read for.
     *
     * @param array<mixed> $trace as getTrace() or debug_backtrace() lists it, innermost first
     * @return list<Frame>
     */
    private function frames(string $file, int $line, array $trace, int $limit): array
    {
        if ($limit <= 0) {
            return [];
        }

        // A frame's function is the one the next frame entered: $limit frames read $limit + 1, the location among them.
        return $this->backtraces->createFromBacktrace([['function' => '', 'file' => $file, 'line' => $line], ...$this->flatten($trace, $limit)])->getFrames($limit);
    }

    /** An anonymous class is cut after "@anonymous": PHP appends a NUL byte, the file, the line and a counter. */
    private function type(string $class): string
    {
        $anonymous = \strpos($class, "@anonymous\0");

        return $anonymous === false ? $class : \substr($class, 0, $anonymous + \strlen('@anonymous'));
    }
}
