<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

use n5s\WpObservability\ErrorHandler\ErrorHandler;

// phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- the handler stacks are what this class reads and restores.

/**
 * PHP's two handler stacks, process-wide like Observability::set(): a test that boots a package with its handlers, or
 * registers an ErrorHandler, removes them in tearDown() through reset(), since the order is random and Infection runs
 * subsets of the suite. The stacks are read the way PHPUnit reads them (TestCase::activeErrorHandlers()): popped, then
 * pushed back, which drops any level mask. After OpenTelemetryState::reset().
 */
final class ErrorHandlerState
{
    /** Removes every registration of a package ErrorHandler from both stacks, wherever it sits; the others keep their order. */
    public static function reset(): void
    {
        self::restore(
            \array_values(\array_filter(self::getErrorHandlers(), static fn (callable $handler): bool => !self::isPackage($handler))),
            \array_values(\array_filter(self::getExceptionHandlers(), static fn (callable $handler): bool => !self::isPackage($handler))),
        );
    }

    /** @return list<callable> the error handlers, the bottom first */
    public static function getErrorHandlers(): array
    {
        $handlers = [];
        while (true) {
            $previous = \set_error_handler(static fn (): bool => false);
            \restore_error_handler();
            if (!\is_callable($previous)) {
                break;
            }
            $handlers[] = $previous;
            \restore_error_handler();
        }
        $handlers = \array_reverse($handlers);
        foreach ($handlers as $handler) {
            \set_error_handler($handler);
        }

        return $handlers;
    }

    /** @return list<callable> the exception handlers, the bottom first */
    public static function getExceptionHandlers(): array
    {
        $handlers = [];
        while (true) {
            $previous = \set_exception_handler(static fn (): null => null);
            \restore_exception_handler();
            if (!\is_callable($previous)) {
                break;
            }
            $handlers[] = $previous;
            \restore_exception_handler();
        }
        $handlers = \array_reverse($handlers);
        foreach ($handlers as $handler) {
            \set_exception_handler($handler);
        }

        return $handlers;
    }

    /**
     * Empties both stacks, then pushes the handlers given, the bottom first.
     *
     * @param list<callable> $errorHandlers
     * @param list<callable> $exceptionHandlers
     */
    public static function restore(array $errorHandlers, array $exceptionHandlers): void
    {
        foreach (self::getErrorHandlers() as $ignored) {
            \restore_error_handler();
        }
        foreach ($errorHandlers as $handler) {
            \set_error_handler($handler);
        }
        foreach (self::getExceptionHandlers() as $ignored) {
            \restore_exception_handler();
        }
        foreach ($exceptionHandlers as $handler) {
            \set_exception_handler($handler);
        }
    }

    /** Whether the handler is a closure an ErrorHandler registered. */
    public static function isPackage(callable $handler): bool
    {
        return $handler instanceof \Closure && (new \ReflectionFunction($handler))->getClosureScopeClass()?->getName() === ErrorHandler::class;
    }
}

// phpcs:enable
