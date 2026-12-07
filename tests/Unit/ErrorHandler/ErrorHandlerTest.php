<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\ErrorHandler;

use ColinODell\PsrTestLogger\TestLogger;
use Monolog\ErrorHandler as MonologErrorHandler;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use n5s\WpObservability\ErrorHandler\ErrorHandler;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\ErrorHandlerState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\Error\FatalError;

// phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler, WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting, WordPress.PHP.DevelopmentFunctions.error_log_trigger_error -- the handler stacks, the mask and the errors raised are what these tests drive.

/**
 * Errors are given the way PHP gives them: through the handler on top of the stack, called directly or reached by
 * trigger_error() (#[WithoutErrorHandler], above a bottom handler of the test that returns true, so nothing reaches PHP's
 * own output or PHPUnit's handler). Both stacks are put back as they were after each test.
 */
final class ErrorHandlerTest extends TestCase
{
    /** @var list<callable> */
    private array $errorHandlers = [];

    /** @var list<callable> */
    private array $exceptionHandlers = [];

    /** @var list<array{int, string, string, int}> what the error listener received */
    private array $errors = [];

    /** @var list<array{\Throwable, bool}> */
    private array $exceptions = [];

    /** @var list<?array<string, mixed>> the error each throwable the exception listener received was thrown for */
    private array $exceptionErrors = [];

    /** @var list<array{array<string, mixed>, bool}> */
    private array $fatalErrors = [];

    private int $errorReporting;

    private string $memoryLimit;

    protected function setUp(): void
    {
        $this->errorHandlers = ErrorHandlerState::getErrorHandlers();
        $this->exceptionHandlers = ErrorHandlerState::getExceptionHandlers();
        // Whatever the php.ini of the binary running the suite reports: a production one leaves E_DEPRECATED out.
        $this->errorReporting = \error_reporting(\E_ALL);
        $this->memoryLimit = \ini_get('memory_limit');
    }

    protected function tearDown(): void
    {
        ErrorHandlerState::restore($this->errorHandlers, $this->exceptionHandlers);
        \error_reporting($this->errorReporting);
        \ini_set('memory_limit', $this->memoryLimit); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- restores what a test raised.
    }

    private function handler(int $levels = \E_ALL): ErrorHandler
    {
        $handler = new ErrorHandler($levels);
        $handler->addErrorHandlerListener(function (int $level, string $message, string $file, int $line): void {
            $this->errors[] = [$level, $message, $file, $line];
        });
        $handler->addExceptionHandlerListener(function (\Throwable $throwable, bool $isCaptured, ?array $error = null): void {
            $this->exceptions[] = [$throwable, $isCaptured];
            $this->exceptionErrors[] = $error;
        });
        $handler->addFatalErrorHandlerListener(function (array $error, bool $isCaptured): void {
            $this->fatalErrors[] = [$error, $isCaptured];
        });

        return $handler;
    }

    /** The error handler on top of the stack, read without changing it. */
    private function topErrorHandler(): callable
    {
        $top = \set_error_handler(static fn (): bool => false);
        \restore_error_handler();
        $this->assertIsCallable($top);

        return $top;
    }

    private function topExceptionHandler(): callable
    {
        $top = \set_exception_handler(static fn (): null => null);
        \restore_exception_handler();
        $this->assertIsCallable($top);

        return $top;
    }

    /** A bottom handler of the test's own that swallows everything: PHP prints nothing and PHPUnit's handler is never reached. */
    private function pushSilentHandler(): void
    {
        \set_error_handler(static fn (): bool => true);
    }

    /**
     * A link of the test's own (Monolog's shape): calls $onCall, then the handler it replaced, and returns its value.
     *
     * @param callable(): void $onCall
     */
    private function pushLink(callable $onCall): void
    {
        $previous = null;
        $previous = \set_error_handler(static function (mixed ...$arguments) use ($onCall, &$previous): bool {
            $onCall();

            return \is_callable($previous) && $previous(...$arguments) !== false;
        });
    }

    /** @return iterable<string, array{mixed, bool}> */
    public static function previousReturnValues(): iterable
    {
        yield 'true' => [true, true];
        yield 'false' => [false, false];
        yield 'null' => [null, true];
        yield 'an integer' => [0, true];
    }

    #[Test]
    #[WithoutErrorHandler]
    public function withoutAPreviousHandlerTheErrorIsLeftToPhp(): void
    {
        ErrorHandlerState::restore([], []);
        $this->handler()->register();

        $this->assertFalse($this->topErrorHandler()(\E_USER_WARNING, 'message', '/srv/file.php', 12));
        $this->assertSame([[\E_USER_WARNING, 'message', '/srv/file.php', 12]], $this->errors);
    }

    #[Test]
    #[WithoutErrorHandler]
    #[DataProvider('previousReturnValues')]
    public function theReturnValueIsWhetherThePreviousHandlerReturnedSomethingButFalse(mixed $returned, bool $expected): void
    {
        $received = [];
        \set_error_handler(static function (mixed ...$arguments) use ($returned, &$received): mixed {
            $received = $arguments;

            return $returned;
        });
        $this->handler()->register();

        $this->assertSame($expected, $this->topErrorHandler()(\E_USER_NOTICE, 'message', '/srv/file.php', 12));
        $this->assertSame([\E_USER_NOTICE, 'message', '/srv/file.php', 12], $received);
    }

    #[Test]
    #[WithoutErrorHandler]
    public function aSilencedErrorIsNotCapturedAndStillReachesThePreviousHandler(): void
    {
        $calls = 0;
        \set_error_handler(static function () use (&$calls): bool {
            ++$calls;

            return true;
        });
        $this->handler()->register();

        @\trigger_error('silenced', \E_USER_WARNING); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the case under test.

        $this->assertSame([], $this->errors);
        $this->assertSame(1, $calls);
    }

    #[Test]
    #[WithoutErrorHandler]
    public function aLevelErrorReportingExcludesIsNotCaptured(): void
    {
        $this->pushSilentHandler();
        $this->handler()->register();
        \error_reporting(\E_ALL & ~\E_USER_NOTICE);

        \trigger_error('unreported', \E_USER_NOTICE);
        \trigger_error('reported', \E_USER_WARNING);

        $this->assertSame(['reported'], \array_column($this->errors, 1));
    }

    #[Test]
    #[WithoutErrorHandler]
    public function aLevelOutsideTheOptionIsNotCapturedAndStillReachesThePreviousHandler(): void
    {
        $levels = [];
        \set_error_handler(static function (int $level) use (&$levels): bool {
            $levels[] = $level;

            return true;
        });
        $this->handler(\E_ALL & ~\E_USER_DEPRECATED)->register();

        \trigger_error('deprecated', \E_USER_DEPRECATED);
        \trigger_error('warning', \E_USER_WARNING);

        $this->assertSame(['warning'], \array_column($this->errors, 1));
        $this->assertSame([\E_USER_DEPRECATED, \E_USER_WARNING], $levels);
    }

    /** @return iterable<string, array{int}> the levels an error handler is ever given */
    public static function handlerLevels(): iterable
    {
        foreach ([\E_WARNING, \E_NOTICE, \E_USER_ERROR, \E_USER_WARNING, \E_USER_NOTICE, \E_RECOVERABLE_ERROR, \E_DEPRECATED, \E_USER_DEPRECATED, \E_CORE_WARNING, \E_COMPILE_WARNING] as $level) {
            yield (string) $level => [$level];
        }
    }

    #[Test]
    #[WithoutErrorHandler]
    #[DataProvider('handlerLevels')]
    public function everyReportedLevelIsCapturedByDefault(int $level): void
    {
        $this->pushSilentHandler();
        $this->handler()->register();

        $this->topErrorHandler()($level, 'message', '/srv/file.php', 7);

        $this->assertSame([[$level, 'message', '/srv/file.php', 7]], $this->errors);
    }

    #[Test]
    #[WithoutErrorHandler]
    public function aRealMonologLinkBetweenTwoRegistrationsGivesOneCapture(): void
    {
        $this->pushSilentHandler();
        $handler = $this->handler();
        $handler->register();
        $monolog = new TestHandler();
        (new MonologErrorHandler(new Logger('site', [$monolog])))->registerErrorHandler();
        $handler->register();

        \trigger_error('once', \E_USER_WARNING);

        $this->assertCount(1, $this->errors);
        $this->assertCount(1, $monolog->getRecords());
    }

    #[Test]
    #[WithoutErrorHandler]
    public function threeRegistrationsAndTwoLinksGiveOneCaptureAndCallEachLinkOnce(): void
    {
        $this->pushSilentHandler();
        $handler = $this->handler();
        $calls = ['first' => 0, 'second' => 0];
        $handler->register();
        foreach (\array_keys($calls) as $name) {
            $this->pushLink(static function () use ($name, &$calls): void {
                ++$calls[$name];
            });
            $handler->register();
        }

        \trigger_error('once', \E_USER_NOTICE);

        $this->assertCount(1, $this->errors);
        $this->assertSame(['first' => 1, 'second' => 1], $calls);
    }

    #[Test]
    #[WithoutErrorHandler]
    public function anErrorRaisedByThePreviousHandlerReachesNoListener(): void
    {
        $inner = [];
        \set_error_handler(static function (int $level, string $message) use (&$inner): bool {
            $inner[] = $message;

            return true;
        });
        \set_error_handler(static function (int $level, string $message): bool {
            // Raised while a handler runs: PHP handles it itself, no user handler is called.
            @\trigger_error('raised by the previous handler', \E_USER_NOTICE); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the case under test; silenced so that PHP prints nothing.

            return true;
        });
        $handler = $this->handler();
        $handler->addErrorHandlerListener(static function (): void {
            @\trigger_error('raised by a listener', \E_USER_NOTICE); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the case under test.
        });
        $handler->register();

        \trigger_error('original', \E_USER_WARNING);

        $this->assertSame(['original'], \array_column($this->errors, 1));
        $this->assertSame([], $inner);
    }

    #[Test]
    #[WithoutErrorHandler]
    public function anOwnersExceptionReachesTheCodeAndIsCapturedOnceUncaught(): void
    {
        \set_error_handler(static function (int $level, string $message, string $file, int $line): never {
            throw new \ErrorException($message, 0, $level, $file, $line);
        });
        $handler = $this->handler();
        $handler->register();
        $thrown = null;

        try {
            \trigger_error('turned into an exception', \E_USER_WARNING);
        } catch (\ErrorException $exception) {
            $thrown = $exception;
        }

        $this->assertInstanceOf(\ErrorException::class, $thrown);
        $this->assertSame('turned into an exception', $thrown->getMessage());
        $this->assertCount(1, $this->errors);
    }

    #[Test]
    #[WithoutErrorHandler]
    public function anOwnersExceptionIsToldCapturedAndAnEqualOneIsNew(): void
    {
        \set_error_handler(static function (int $level, string $message, string $file, int $line): never {
            throw new \ErrorException($message, 0, $level, $file, $line);
        });
        $handler = $this->handler();
        $handler->register();
        \set_exception_handler(static fn (): null => null);
        $handler->register();
        $line = __LINE__ + 2;
        try {
            \trigger_error('turned into an exception', \E_USER_WARNING);
        } catch (\ErrorException $exception) {
            $this->topExceptionHandler()($exception);
            $this->topExceptionHandler()(new \ErrorException('turned into an exception'));
        }

        $this->assertSame([true, false], \array_column($this->exceptions, 1));
        // The error it was thrown for, as error_get_last() would hold it: the listener can tell whether it kept it.
        $this->assertSame([['type' => \E_USER_WARNING, 'message' => 'turned into an exception', 'file' => __FILE__, 'line' => $line], null], $this->exceptionErrors);
    }

    #[Test]
    #[WithoutErrorHandler]
    public function anExceptionThrownForAnErrorNotCapturedIsNotMarked(): void
    {
        \set_error_handler(static function (int $level, string $message): never {
            throw new \ErrorException($message);
        });
        $handler = $this->handler(\E_USER_WARNING);
        $handler->register();
        \set_exception_handler(static fn (): null => null);
        $handler->register();

        try {
            \trigger_error('outside the levels', \E_USER_NOTICE);
        } catch (\ErrorException $exception) {
            $this->topExceptionHandler()($exception);
        }

        $this->assertSame([], $this->errors);
        $this->assertSame([false], \array_column($this->exceptions, 1));
    }

    #[Test]
    public function aThrowableMarkedAsCapturedIsToldCapturedWhenUncaught(): void
    {
        \set_exception_handler(static fn (): null => null);
        $handler = $this->handler();
        $handler->register();
        $recorded = new \RuntimeException('recorded');
        $handler->markAsCaptured($recorded);

        $this->topExceptionHandler()($recorded);
        $this->topExceptionHandler()(new \RuntimeException('recorded'));

        $this->assertSame([[$recorded, true]], \array_slice($this->exceptions, 0, 1));
        $this->assertFalse($this->exceptions[1][1]);
        // Marked, not thrown for an error.
        $this->assertSame([null, null], $this->exceptionErrors);
    }

    /** A site handler keeps the throwable, a shutdown function throws it again: the same object arrives twice. */
    #[Test]
    public function aThrowableTheExceptionHandlerReceivesAgainReachesNoListenerAndIsHandedOn(): void
    {
        $received = [];
        \set_exception_handler(static function (\Throwable $throwable) use (&$received): void {
            $received[] = $throwable;
        });
        $this->handler()->register();
        $exception = new \RuntimeException('thrown twice');

        $this->topExceptionHandler()($exception);
        $this->topExceptionHandler()($exception);
        $this->topExceptionHandler()(new \RuntimeException('thrown twice'));

        $this->assertSame([$exception, $exception], \array_slice($received, 0, 2));
        $this->assertSame([false, false], \array_column($this->exceptions, 1));
        $this->assertSame($exception, $this->exceptions[0][0]);
        $this->assertNotSame($exception, $this->exceptions[1][0]);
    }

    #[Test]
    public function aMarkedThrowableReceivedTwiceIsToldCapturedOnce(): void
    {
        \set_exception_handler(static fn (): null => null);
        $handler = $this->handler();
        $handler->register();
        $recorded = new \RuntimeException('recorded');
        $handler->markAsCaptured($recorded);

        $this->topExceptionHandler()($recorded);
        $this->topExceptionHandler()($recorded);

        $this->assertSame([[$recorded, true]], $this->exceptions);
    }

    #[Test]
    public function withoutAPreviousExceptionHandlerTheSameObjectIsRethrown(): void
    {
        ErrorHandlerState::restore($this->errorHandlers, []);
        $this->handler()->register();
        $exception = new \LogicException('uncaught');

        try {
            $this->topExceptionHandler()($exception);
            $this->fail('Nothing was rethrown.');
        } catch (\LogicException $rethrown) {
            $this->assertSame($exception, $rethrown);
        }
        $this->assertSame([[$exception, false]], $this->exceptions);
    }

    #[Test]
    public function aPreviousExceptionHandlerThatReturnsEndsTheHandling(): void
    {
        $received = [];
        \set_exception_handler(static function (\Throwable $throwable) use (&$received): void {
            $received[] = $throwable;
        });
        $this->handler()->register();
        $error = new \TypeError('an Error, not an Exception');

        $this->topExceptionHandler()($error);

        $this->assertSame([$error], $received);
        $this->assertSame([[$error, false]], $this->exceptions);
    }

    #[Test]
    #[WithoutErrorHandler]
    public function anExceptionThePreviousHandlerThrowsIsNotCaught(): void
    {
        \set_exception_handler(static function (): never {
            throw new \DomainException('rendering failed');
        });
        $handler = $this->handler();
        $handler->register();

        try {
            $this->topExceptionHandler()(new \RuntimeException('uncaught'));
            $this->fail('The previous handler\'s exception was caught.');
        } catch (\DomainException) {
            // Not caught by the package.
        }
        // And the flags are down again: the next error and the next throwable are captured.
        $this->pushSilentHandler();
        $handler->register();
        $this->topErrorHandler()(\E_USER_NOTICE, 'after', '/srv/file.php', 1);
        $this->assertCount(1, $this->errors);
        try {
            $this->topExceptionHandler()(new \LogicException('next'));
        } catch (\DomainException) {
            // The previous handler throws again.
        }
        $this->assertSame(['uncaught', 'next'], \array_map(static fn (array $exception): string => $exception[0]->getMessage(), $this->exceptions));
    }

    #[Test]
    public function aFailingListenerIsSwallowedAndTheThrowableStillHandedOn(): void
    {
        $received = null;
        \set_exception_handler(static function (\Throwable $throwable) use (&$received): void {
            $received = $throwable;
        });
        $handler = new ErrorHandler();
        $handler->addExceptionHandlerListener(static function (): never {
            throw new \RuntimeException('listener failure');
        });
        $handler->addExceptionHandlerListener(function (\Throwable $throwable): void {
            $this->exceptions[] = [$throwable, false];
        });
        $handler->register();
        $exception = new \RuntimeException('uncaught');

        $this->topExceptionHandler()($exception);

        $this->assertSame($exception, $received);
        $this->assertCount(1, $this->exceptions);
    }

    #[Test]
    public function aLinkInTheMiddleCallingTheBottomExceptionRegistrationGivesOneCapture(): void
    {
        \set_exception_handler(static fn (): null => null);
        $handler = $this->handler();
        $handler->register();
        $previous = null;
        $previous = \set_exception_handler(static function (\Throwable $throwable) use (&$previous): void {
            if (\is_callable($previous)) {
                $previous($throwable);
            }
        });
        $handler->register();

        $this->topExceptionHandler()(new \RuntimeException('once'));

        $this->assertCount(1, $this->exceptions);
    }

    /** A link that hands its previous handler the level and the message alone: no location, the defaults of PHP's. */
    #[Test]
    public function anErrorGivenWithoutALocationIsCapturedWithAnEmptyFileAndLineZero(): void
    {
        // PHPUnit narrows the mask while a test runs; tearDown() puts it back.
        \error_reporting(\E_ALL);
        $this->pushSilentHandler();
        $this->handler()->register();

        $this->topErrorHandler()(\E_USER_NOTICE, 'no location');

        $this->assertSame([[\E_USER_NOTICE, 'no location', '', 0]], $this->errors);
    }

    /**
     * What the guards keep until shutdown, the key of the last E_USER_ERROR and of the last throwable handed on, holds a
     * hash of a message of megabytes, not the message.
     */
    #[Test]
    public function theGuardsKeepNoLongMessageWhole(): void
    {
        \set_exception_handler(static fn (): null => null);
        $this->pushSilentHandler();
        $handler = new ErrorHandler();
        $handler->register();
        $before = \memory_get_usage();

        $this->topErrorHandler()(\E_USER_ERROR, \str_repeat('e', 4 << 20), '/srv/file.php', 1);
        $this->topExceptionHandler()(new \RuntimeException(\str_repeat('t', 4 << 20)));

        $this->assertLessThan(1 << 20, \memory_get_usage() - $before);
        unset($handler);
    }

    #[Test]
    #[WithoutErrorHandler]
    public function anErrorRaisedWhileAPreviousExceptionHandlerRendersIsCaptured(): void
    {
        $this->pushSilentHandler();
        \set_exception_handler(static function (): void {
            \trigger_error('raised while rendering', \E_USER_WARNING);
        });
        $this->handler()->register();

        $this->topExceptionHandler()(new \RuntimeException('uncaught'));

        $this->assertSame(['raised while rendering'], \array_column($this->errors, 1));
        $this->assertCount(1, $this->exceptions);
    }

    /**
     * A previous handler that calls exit leaves the flag of its registration set: no finally runs. The fatal read is the
     * first shutdown function, when no handler is running any more: it puts both flags down.
     */
    #[Test]
    #[WithoutErrorHandler]
    public function theFatalReadPutsDownTheFlagsAPreviousHandlerThatExitedLeftUp(): void
    {
        $handler = $this->handler();
        $this->pushSilentHandler();
        $calls = 0;
        // Stands for the exit: while this handler runs, its registration's flags are up, as an exit would leave them.
        \set_exception_handler(function () use ($handler, &$calls): void {
            if (++$calls > 1) {
                return;
            }
            $handler->handleFatalError(['type' => \E_USER_WARNING, 'message' => 'no fatal', 'file' => '/srv/file.php', 'line' => 1]);
            $this->topExceptionHandler()(new \LogicException('in shutdown'));
            $this->topErrorHandler()(\E_USER_NOTICE, 'in shutdown', '/srv/file.php', 2);
        });
        $handler->register();

        $this->topExceptionHandler()(new \RuntimeException('uncaught'));

        $this->assertSame(['uncaught', 'in shutdown'], \array_map(static fn (array $exception): string => $exception[0]->getMessage(), $this->exceptions));
        $this->assertSame(['in shutdown'], \array_column($this->errors, 1));
    }

    /** @return iterable<string, array{\Throwable}> */
    public static function throwablesOfTheFatalHandedOn(): iterable
    {
        $error = ['type' => \E_ERROR, 'message' => 'Maximum execution time of 30 seconds exceeded', 'file' => '/srv/www/slow.php', 'line' => 4];
        // Symfony's ErrorHandler, and Laravel's (Acorn) through it, hand their shutdown function's FatalError on.
        yield 'Symfony\'s FatalError' => [new FatalError('Fatal Error: ' . $error['message'], 0, $error)];
        // Whoops builds an ErrorException from error_get_last().
        yield 'Whoops\' ErrorException' => [new \ErrorException($error['message'], $error['type'], $error['type'], $error['file'], $error['line'])];
    }

    /**
     * An owner's shutdown function hands the fatal error the fatal read kept to the exception handlers, the package's
     * among them, as a throwable of its own: the same failure, recorded once, and the root keeps the error's type.
     */
    #[Test]
    #[DataProvider('throwablesOfTheFatalHandedOn')]
    public function aThrowableForTheFatalTheReadHandedOnIsNotCapturedAgain(\Throwable $throwable): void
    {
        $received = [];
        \set_exception_handler(static function (\Throwable $throwable) use (&$received): void {
            $received[] = $throwable;
        });
        $handler = $this->handler();
        $handler->register();
        $handler->handleFatalError(['type' => \E_ERROR, 'message' => 'Maximum execution time of 30 seconds exceeded', 'file' => '/srv/www/slow.php', 'line' => 4]);

        $this->topExceptionHandler()($throwable);

        $this->assertCount(1, $this->fatalErrors);
        $this->assertSame([], $this->exceptions);
        $this->assertSame([$throwable], $received, 'still handed on');
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function throwablesOfAnotherFailure(): iterable
    {
        yield 'another message' => ['Fatal Error: Maximum execution time of 60 seconds exceeded', '/srv/www/slow.php', 4];
        yield 'another file' => ['Maximum execution time of 30 seconds exceeded', '/srv/www/other.php', 4];
        yield 'another line' => ['Maximum execution time of 30 seconds exceeded', '/srv/www/slow.php', 5];
    }

    #[Test]
    #[DataProvider('throwablesOfAnotherFailure')]
    public function aThrowableOfAnotherFailureAfterTheFatalReadIsCaptured(string $message, string $file, int $line): void
    {
        \set_exception_handler(static fn (): null => null);
        $handler = $this->handler();
        $handler->register();
        $handler->handleFatalError(['type' => \E_ERROR, 'message' => 'Maximum execution time of 30 seconds exceeded', 'file' => '/srv/www/slow.php', 'line' => 4]);

        $this->topExceptionHandler()(new \ErrorException($message, 0, \E_ERROR, $file, $line));

        $this->assertCount(1, $this->exceptions);
    }

    #[Test]
    public function withoutAFatalHandedOnAThrowableWithItsLocationIsCaptured(): void
    {
        \set_exception_handler(static fn (): null => null);
        $handler = $this->handler();
        $handler->register();
        // A warning: not a fatal, nothing is handed on.
        $handler->handleFatalError(['type' => \E_WARNING, 'message' => 'Maximum execution time of 30 seconds exceeded', 'file' => '/srv/www/slow.php', 'line' => 4]);

        $this->topExceptionHandler()(new \ErrorException('Maximum execution time of 30 seconds exceeded', 0, \E_ERROR, '/srv/www/slow.php', 4));

        $this->assertCount(1, $this->exceptions);
    }

    #[Test]
    public function theFirstRegistrationPushesOneHandlerOnEachStack(): void
    {
        $errors = \count($this->errorHandlers);
        $exceptions = \count($this->exceptionHandlers);

        (new ErrorHandler())->register();

        $this->assertCount($errors + 1, ErrorHandlerState::getErrorHandlers());
        $this->assertCount($exceptions + 1, ErrorHandlerState::getExceptionHandlers());
        $this->assertTrue(ErrorHandlerState::isPackage($this->topErrorHandler()));
        $this->assertTrue(ErrorHandlerState::isPackage($this->topExceptionHandler()));
    }

    #[Test]
    public function registeringAgainWhileOnTopLeavesBothStacksAsTheyWere(): void
    {
        $handler = new ErrorHandler();
        $handler->register();
        $errors = ErrorHandlerState::getErrorHandlers();
        $exceptions = ErrorHandlerState::getExceptionHandlers();

        $handler->register();

        $this->assertSame($errors, ErrorHandlerState::getErrorHandlers());
        $this->assertSame($exceptions, ErrorHandlerState::getExceptionHandlers());
        // Popped once, the stacks are back where they were before the first registration.
        \restore_error_handler();
        \restore_exception_handler();
        $this->assertSame($this->errorHandlers, ErrorHandlerState::getErrorHandlers());
        $this->assertSame($this->exceptionHandlers, ErrorHandlerState::getExceptionHandlers());
    }

    #[Test]
    #[WithoutErrorHandler]
    public function registeringAgainUnderAnotherHandlerPushesARegistrationBoundToIt(): void
    {
        $this->pushSilentHandler();
        $handler = $this->handler();
        $handler->register();
        $calls = 0;
        $link = static function () use (&$calls): bool {
            ++$calls;

            return true;
        };
        \set_error_handler($link);
        \set_exception_handler(static fn (): null => null);

        $handler->register();

        $handlers = ErrorHandlerState::getErrorHandlers();
        $this->assertSame($link, $handlers[\count($handlers) - 2]);
        $this->assertTrue(ErrorHandlerState::isPackage($this->topErrorHandler()));
        $this->assertTrue(ErrorHandlerState::isPackage($this->topExceptionHandler()));
        $this->assertTrue($this->topErrorHandler()(\E_USER_NOTICE, 'message', '/srv/file.php', 1));
        $this->assertSame(1, $calls);
        $this->assertCount(1, $this->errors);
    }

    #[Test]
    #[WithoutErrorHandler]
    public function afterAThirdPartyPoppedTheTopTheNextCheckPushesAgainAndTheMiddleLinkIsCalledOnce(): void
    {
        $this->pushSilentHandler();
        $handler = $this->handler();
        $handler->register();
        $calls = 0;
        $this->pushLink(static function () use (&$calls): void {
            ++$calls;
        });
        $handler->register();
        // Query Monitor's teardown: the top popped blindly.
        \restore_error_handler();
        \restore_exception_handler();

        $handler->register();
        \trigger_error('once', \E_USER_WARNING);

        $this->assertTrue(ErrorHandlerState::isPackage($this->topErrorHandler()));
        $this->assertSame(1, $calls);
        $this->assertCount(1, $this->errors);
    }

    #[Test]
    #[WithoutErrorHandler]
    public function aThirdPartyHandlerIsNeverPopped(): void
    {
        $handler = new ErrorHandler();
        $handler->register();
        $thirdParty = static fn (): bool => true;
        \set_error_handler($thirdParty);
        $handler->register();
        $handler->register();
        $handlers = ErrorHandlerState::getErrorHandlers();

        $this->assertContains($thirdParty, $handlers);
        $this->assertCount(\count($this->errorHandlers) + 3, $handlers);
    }

    #[Test]
    #[WithoutErrorHandler]
    public function aMaskedHandlerAboveHidesThePackageForTheLevelsOutsideItsMask(): void
    {
        $this->pushSilentHandler();
        $handler = $this->handler();
        $handler->register();
        $masked = [];
        // Wonolog's shape: a mask, the previous handler kept for nothing.
        \set_error_handler(static function (int $level) use (&$masked): bool {
            $masked[] = $level;

            return false;
        }, \E_USER_WARNING);

        @\trigger_error('outside the mask', \E_USER_NOTICE); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- silenced: the mask sends it to PHP itself, which would print it.

        $this->assertSame([], $this->errors);
        $this->assertSame([], $masked);
    }

    #[Test]
    #[WithoutErrorHandler]
    public function onceAboveAMaskedHandlerThePackageCallsItForEveryReportedLevel(): void
    {
        $masked = [];
        \set_error_handler(static function (int $level) use (&$masked): bool {
            $masked[] = $level;

            return true;
        }, \E_USER_WARNING);
        $this->handler()->register();

        \trigger_error('outside the mask', \E_USER_NOTICE);

        // A limit of the design (§16): PHP gives no way to read the mask.
        $this->assertSame([\E_USER_NOTICE], $masked);
        $this->assertCount(1, $this->errors);
    }

    #[Test]
    #[WithoutErrorHandler]
    public function aListenerFailingUnderRethrowReachesNeitherTheCodeNorThePreviousHandlersResult(): void
    {
        $logger = new TestLogger();
        $rescue = new Rescue($logger, true);
        $calls = 0;
        \set_error_handler(static function () use (&$calls): bool {
            ++$calls;

            return true;
        });
        $handler = new ErrorHandler();
        $handler->addErrorHandlerListener($rescue->wrap(static function (): never {
            throw new \RuntimeException('package failure');
        }));
        $handler->register();

        \trigger_error('first', \E_USER_WARNING);
        $result = $this->topErrorHandler()(\E_USER_WARNING, 'second', '/srv/file.php', 1);

        $this->assertTrue($result);
        $this->assertSame(2, $calls);
        $this->assertCount(1, $logger->records);
        $this->assertTrue($logger->hasErrorThatContains('package failure'));
    }

    /** @return iterable<string, array{int}> */
    public static function fatalLevels(): iterable
    {
        yield 'E_ERROR' => [\E_ERROR];
        yield 'E_PARSE' => [\E_PARSE];
        yield 'E_CORE_ERROR' => [\E_CORE_ERROR];
        yield 'E_COMPILE_ERROR' => [\E_COMPILE_ERROR];
        yield 'E_USER_ERROR, not captured' => [\E_USER_ERROR];
        yield 'E_RECOVERABLE_ERROR, not captured' => [\E_RECOVERABLE_ERROR];
    }

    #[Test]
    #[DataProvider('fatalLevels')]
    public function aFatalErrorIsHandedToTheFatalListeners(int $level): void
    {
        $error = ['type' => $level, 'message' => 'fatal', 'file' => '/srv/file.php', 'line' => 3];

        $this->handler()->handleFatalError($error);

        $this->assertSame([[$error, false]], $this->fatalErrors);
    }

    /** @return iterable<string, array{?array{type: int, message: string, file: string, line: int}}> */
    public static function notFatal(): iterable
    {
        yield 'a warning' => [['type' => \E_WARNING, 'message' => 'warning', 'file' => '/srv/file.php', 'line' => 3]];
        yield 'a notice' => [['type' => \E_NOTICE, 'message' => 'notice', 'file' => '/srv/file.php', 'line' => 3]];
        yield 'a deprecation' => [['type' => \E_DEPRECATED, 'message' => 'deprecated', 'file' => '/srv/file.php', 'line' => 3]];
    }

    /** @param array{type: int, message: string, file: string, line: int} $error */
    #[Test]
    #[DataProvider('notFatal')]
    public function anErrorThatIsNoFatalIsLeftAlone(array $error): void
    {
        $this->handler()->handleFatalError($error);

        $this->assertSame([], $this->fatalErrors);
    }

    #[Test]
    public function withoutAnErrorNothingIsHandedOn(): void
    {
        \error_clear_last();

        $this->handler()->handleFatalError();

        $this->assertSame([], $this->fatalErrors);
    }

    #[Test]
    #[WithoutErrorHandler]
    public function withoutAnArgumentTheLastErrorIsRead(): void
    {
        ErrorHandlerState::restore([], $this->exceptionHandlers);
        $handler = $this->handler();
        // An error PHP handled itself: the one error_get_last() keeps.
        @\trigger_error('the last one', \E_USER_WARNING); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the case under test.
        $last = \error_get_last();
        $this->assertIsArray($last);

        $handler->handleFatalError();
        $handler->handleFatalError(['type' => \E_ERROR] + $last);

        // A warning is no fatal: only the error given with a fatal level is handed on.
        $this->assertCount(1, $this->fatalErrors);
        $this->assertSame('the last one', $this->fatalErrors[0][0]['message']);
        \error_clear_last();
    }

    /** @return iterable<string, array{int}> */
    public static function handledFatalLevels(): iterable
    {
        yield 'E_USER_ERROR' => [\E_USER_ERROR];
        yield 'E_RECOVERABLE_ERROR' => [\E_RECOVERABLE_ERROR];
    }

    #[Test]
    #[WithoutErrorHandler]
    #[DataProvider('handledFatalLevels')]
    public function aFatalLevelTheErrorHandlerCapturedIsToldCapturedAndAnotherLineIsNew(int $level): void
    {
        $this->pushSilentHandler();
        $handler = $this->handler();
        $handler->register();
        $this->topErrorHandler()($level, 'ended the script', '/srv/file.php', 9);

        $handler->handleFatalError(['type' => $level, 'message' => 'ended the script', 'file' => '/srv/file.php', 'line' => 9]);
        $handler->handleFatalError(['type' => $level, 'message' => 'ended the script', 'file' => '/srv/file.php', 'line' => 10]);
        $handler->handleFatalError(['type' => $level, 'message' => 'another message', 'file' => '/srv/file.php', 'line' => 9]);
        $handler->handleFatalError(['type' => $level, 'message' => 'ended the script', 'file' => '/srv/other.php', 'line' => 9]);
        $handler->handleFatalError(['type' => \E_ERROR, 'message' => 'ended the script', 'file' => '/srv/file.php', 'line' => 9]);
        // The other level the handler sees, with the same message, file and line.
        $handler->handleFatalError(['type' => $level === \E_USER_ERROR ? \E_RECOVERABLE_ERROR : \E_USER_ERROR, 'message' => 'ended the script', 'file' => '/srv/file.php', 'line' => 9]);

        $this->assertSame([true, false, false, false, false, false], \array_column($this->fatalErrors, 1));
    }

    #[Test]
    #[WithoutErrorHandler]
    public function aLongMessageIsComparedToTheEnd(): void
    {
        $this->pushSilentHandler();
        $handler = $this->handler();
        $handler->register();
        $long = \str_repeat('x', 3000);
        $this->topErrorHandler()(\E_USER_ERROR, $long . 'a', '/srv/file.php', 9);

        $handler->handleFatalError(['type' => \E_USER_ERROR, 'message' => $long . 'a', 'file' => '/srv/file.php', 'line' => 9]);
        $handler->handleFatalError(['type' => \E_USER_ERROR, 'message' => $long . 'b', 'file' => '/srv/file.php', 'line' => 9]);

        $this->assertSame([true, false], \array_column($this->fatalErrors, 1));
    }

    #[Test]
    #[WithoutErrorHandler]
    public function partsThatWouldRunTogetherStayApartInTheKey(): void
    {
        $this->pushSilentHandler();
        $handler = $this->handler();
        $handler->register();
        $this->topErrorHandler()(\E_USER_ERROR, 'm', '/f1', 12);

        // Without the separators each would read as the error captured.
        $handler->handleFatalError(['type' => \E_USER_ERROR, 'message' => 'm', 'file' => '/f11', 'line' => 2]);
        $handler->handleFatalError(['type' => \E_USER_ERROR, 'message' => '2m', 'file' => '/f1', 'line' => 1]);
        $handler->handleFatalError(['type' => \E_USER_ERROR, 'message' => 'm', 'file' => '/f1', 'line' => 12]);

        $this->assertSame([false, false, true], \array_column($this->fatalErrors, 1));
    }

    #[Test]
    public function anUncaughtTextIsSkippedOnceTheExceptionHandlerHandedAThrowableOn(): void
    {
        $handler = $this->handler();
        $uncaught = ['type' => \E_ERROR, 'message' => "Uncaught RuntimeException: boom in /srv/file.php:3\nStack trace:\n#0 {main}", 'file' => '/srv/file.php', 'line' => 3];
        $handler->handleFatalError($uncaught);
        $this->assertCount(1, $this->fatalErrors);

        \set_exception_handler(static fn (): null => null);
        $handler->register();
        $this->topExceptionHandler()(new \RuntimeException('boom'));
        $handler->handleFatalError($uncaught);
        // Any other fatal is still kept.
        $handler->handleFatalError(['type' => \E_ERROR, 'message' => 'Maximum execution time of 1 second exceeded', 'file' => '/srv/file.php', 'line' => 3]);

        $this->assertCount(2, $this->fatalErrors);
        $this->assertSame('Maximum execution time of 1 second exceeded', $this->fatalErrors[1][0]['message']);
    }

    #[Test]
    public function theParseErrorOfAnUncaughtParseErrorIsSkippedAndAnotherOneKept(): void
    {
        \set_exception_handler(static fn (): null => null);
        $handler = $this->handler();
        $handler->register();
        $parseError = new \ParseError('Unclosed \'(\' on line 3');
        $this->topExceptionHandler()($parseError);

        $handler->handleFatalError(['type' => \E_PARSE, 'message' => $parseError->getMessage(), 'file' => $parseError->getFile(), 'line' => $parseError->getLine()]);
        $handler->handleFatalError(['type' => \E_PARSE, 'message' => $parseError->getMessage(), 'file' => $parseError->getFile(), 'line' => $parseError->getLine() + 1]);
        $handler->handleFatalError(['type' => \E_PARSE, 'message' => 'another one', 'file' => $parseError->getFile(), 'line' => $parseError->getLine()]);
        $handler->handleFatalError(['type' => \E_PARSE, 'message' => $parseError->getMessage(), 'file' => '/srv/www/other.php', 'line' => $parseError->getLine()]);

        $this->assertCount(3, $this->fatalErrors);
    }

    #[Test]
    public function withoutAThrowableHandedOnAnEqualParseErrorIsKept(): void
    {
        $parseError = new \ParseError('Unclosed');
        $handler = $this->handler();

        $handler->handleFatalError(['type' => \E_PARSE, 'message' => $parseError->getMessage(), 'file' => $parseError->getFile(), 'line' => $parseError->getLine()]);

        $this->assertCount(1, $this->fatalErrors);
    }

    #[Test]
    public function theReserveHoldsSixtyFourThenSixteenKibibytes(): void
    {
        $this->assertCount(2, ErrorHandler::RESERVED_MEMORY_SIZES);
        $this->assertSame(64 * 1024, ErrorHandler::RESERVED_MEMORY_SIZES[0]);
        $this->assertSame(16 * 1024, ErrorHandler::RESERVED_MEMORY_SIZES[1]);
        $before = \memory_get_usage();

        $handler = new ErrorHandler();

        $this->assertGreaterThanOrEqual(80 * 1024, \memory_get_usage() - $before);
        unset($handler);
    }

    #[Test]
    public function theFatalReadFreesTheFirstHalfOfTheReserveInEveryCase(): void
    {
        $handler = new ErrorHandler();
        $before = \memory_get_usage();

        $handler->handleFatalError(['type' => \E_WARNING, 'message' => 'no fatal', 'file' => '/srv/file.php', 'line' => 3]);

        $freed = $before - \memory_get_usage();
        $this->assertGreaterThanOrEqual(64 * 1024, $freed);
        $this->assertLessThan(80 * 1024, $freed, 'the second half stays');
    }

    #[Test]
    public function raisingTheMemoryLimitFreesTheSecondHalfInEveryCase(): void
    {
        $handler = new ErrorHandler();
        $handler->handleFatalError(['type' => \E_WARNING, 'message' => 'no fatal', 'file' => '/srv/file.php', 'line' => 3]);
        $before = \memory_get_usage();

        $handler->raiseMemoryLimit();

        $this->assertGreaterThanOrEqual(16 * 1024, $before - \memory_get_usage());
        $this->assertSame($this->memoryLimit, \ini_get('memory_limit'));
    }

    #[Test]
    public function theMemoryLimitIsRaisedOnceAfterAnOutOfMemoryErrorOnly(): void
    {
        $limit = 4 * 1024 ** 3;
        \ini_set('memory_limit', (string) $limit); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- tearDown() restores it.
        $handler = $this->handler();
        $handler->raiseMemoryLimit();
        $this->assertSame((string) $limit, \ini_get('memory_limit'));

        $handler->handleFatalError(['type' => \E_ERROR, 'message' => 'Allowed memory size of 134217728 bytes exhausted (tried to allocate 20480 bytes)', 'file' => '/srv/file.php', 'line' => 3]);
        $handler->raiseMemoryLimit();
        $handler->raiseMemoryLimit();

        $this->assertSame((string) ($limit + ErrorHandler::MEMORY_LIMIT_INCREASE), \ini_get('memory_limit'));
        $this->assertCount(1, $this->fatalErrors);
    }

    #[Test]
    public function anotherFatalRaisesNoLimit(): void
    {
        $limit = 4 * 1024 ** 3;
        \ini_set('memory_limit', (string) $limit); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- tearDown() restores it.
        $handler = new ErrorHandler();

        $handler->handleFatalError(['type' => \E_ERROR, 'message' => 'Maximum execution time of 30 seconds exceeded', 'file' => '/srv/file.php', 'line' => 3]);
        $handler->raiseMemoryLimit();

        $this->assertSame((string) $limit, \ini_get('memory_limit'));
    }

    /** @return iterable<string, array{string, int, ?int}> */
    public static function memoryLimits(): iterable
    {
        // Pinned: 5 MiB, Sentry's raise.
        $increase = 5 * 1024 * 1024;
        yield 'bytes' => ['134217728', 0, 134217728 + $increase];
        yield 'K' => ['2048K', 0, 2048 * 1024 + $increase];
        yield 'k, lowercase' => ['2048k', 0, 2048 * 1024 + $increase];
        yield 'M' => ['128M', 0, 128 * 1024 ** 2 + $increase];
        yield 'G' => ['2G', 0, 2 * 1024 ** 3 + $increase];
        yield 'spaces around' => [' 64M ', 0, 64 * 1024 ** 2 + $increase];
        yield 'whitespace around and before the unit' => ["\t64 M\n", 0, 64 * 1024 ** 2 + $increase];
        yield 'a sign' => ['+64M', 0, null];
        yield 'a unit alone' => ['M', 0, null];
        yield 'a unit before the digits' => ['M64', 0, null];
        yield 'two units' => ['64MM', 0, null];
        yield 'a decimal' => ['1.5G', 0, null];
        yield 'no limit' => ['-1', 0, null];
        yield 'another negative value' => ['-5M', 0, null];
        yield 'not a quantity' => ['lots', 0, null];
        yield 'empty' => ['', 0, null];
        yield 'an unknown unit' => ['128T', 0, null];
        yield 'past the int range' => ['99999999999999999999', 0, null];
        yield 'the largest limit that can be raised' => [(string) (\PHP_INT_MAX - $increase), 0, \PHP_INT_MAX];
        yield 'one byte more' => [(string) (\PHP_INT_MAX - $increase + 1), 0, null];
        yield 'a product past the int range' => ['9999999999999G', 0, null];
        yield 'raised above the usage' => ['128M', 128 * 1024 ** 2, 128 * 1024 ** 2 + $increase];
        yield 'raised exactly to the usage' => ['128M', 128 * 1024 ** 2 + $increase, null];
        yield 'still under the usage' => ['128M', 256 * 1024 ** 2, null];
    }

    #[Test]
    #[DataProvider('memoryLimits')]
    public function theRaisedLimitIsTheLimitGivenPlusTheIncreaseWhenItExceedsTheUsage(string $memoryLimit, int $usage, ?int $expected): void
    {
        $this->assertSame($expected, ErrorHandler::resolveMemoryLimit($memoryLimit, $usage));
    }
}

// phpcs:enable
