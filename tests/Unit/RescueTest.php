<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Rescue;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

final class RescueTest extends TestCase
{
    private TestLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new TestLogger();
    }

    #[Test]
    public function runReturnsTheCallbackResult(): void
    {
        $this->assertSame(42, (new Rescue($this->logger))->run(static fn (): int => 42));
    }

    #[Test]
    public function aFailureIsContainedLoggedOnceAndReturnsNull(): void
    {
        $rescue = new Rescue($this->logger);

        $result = $rescue->run(static function (): never {
            throw new \RuntimeException('boom');
        });

        $this->assertNull($result);
        $this->assertCount(1, $this->logger->records);
        $this->assertTrue($this->logger->hasErrorThatContains('boom'));
        $this->assertInstanceOf(\RuntimeException::class, $this->logger->records[0]['context']['exception']);
    }

    #[Test]
    public function laterFailuresAreCountedAndReportedAtTheEnd(): void
    {
        $rescue = new Rescue($this->logger);
        $failing = static function (): never {
            throw new \RuntimeException('again');
        };
        $rescue->run($failing);
        $rescue->run($failing);
        $rescue->run($failing);

        $this->assertCount(1, $this->logger->records);
        $rescue->reportDropped();
        $this->assertCount(2, $this->logger->records);
        $this->assertTrue($this->logger->hasWarning('[wp-observability] 2 further failure(s) dropped in this request.'));
        $this->assertSame(2, $this->logger->records[1]['context']['count']);
        $rescue->reportDropped();
        $this->assertCount(2, $this->logger->records, 'nothing to report twice');
    }

    #[Test]
    public function wrapContainsFailuresAndPassesArguments(): void
    {
        $rescue = new Rescue($this->logger);
        $seen = [];
        $wrapped = $rescue->wrap(static function (int $a, int $b) use (&$seen): never {
            $seen = [$a, $b];
            throw new \LogicException('late');
        });

        $this->assertNull($wrapped(1, 2));
        $this->assertSame([1, 2], $seen);
        $this->assertTrue($this->logger->hasErrorThatContains('late'));
    }

    #[Test]
    public function aWrappedCallbackReturnsWhatTheCallbackReturns(): void
    {
        $rescue = new Rescue($this->logger);

        // A filter's value, and an action's nothing.
        $this->assertSame('v+1', $rescue->wrap(static fn (string $value): string => $value . '+1')('v'));
        $this->assertNull($rescue->wrap(static function (): void {
        })());
        $this->assertSame([], $this->logger->records);
    }

    #[Test]
    public function aWrappedCallbackForwardsNamedArguments(): void
    {
        $wrapped = (new Rescue($this->logger))->wrap(static fn (string $first, string $second = 'default'): string => $first . ':' . $second);

        $this->assertSame('a:b', $wrapped(second: 'b', first: 'a'));
        $this->assertSame('a:default', $wrapped(first: 'a'));
    }

    #[Test]
    public function wrappedFailuresAreLoggedOnceThenCountedWithRunOnes(): void
    {
        $rescue = new Rescue($this->logger);
        $wrapped = $rescue->wrap(static function (): never {
            throw new \RuntimeException('wrapped');
        });

        $this->assertNull($wrapped());
        $this->assertNull($wrapped());
        $this->assertNull($rescue->run(static function (): never {
            throw new \RuntimeException('run');
        }));

        $this->assertCount(1, $this->logger->records);
        $this->assertTrue($this->logger->hasErrorThatContains('wrapped'));
        $rescue->reportDropped();
        $this->assertTrue($this->logger->hasWarning('[wp-observability] 2 further failure(s) dropped in this request.'));
    }

    #[Test]
    public function withRethrowEveryFailureIsRethrownAndOnlyTheFirstLogged(): void
    {
        $rescue = new Rescue($this->logger, rethrow: true);
        $wrapped = $rescue->wrap(static function (string $message): never {
            throw new \RuntimeException($message);
        });

        foreach (['first', 'second'] as $message) {
            try {
                $wrapped($message);
                self::fail('expected the exception to propagate');
            } catch (\RuntimeException $exception) {
                $this->assertSame($message, $exception->getMessage());
            }
        }

        $this->assertCount(1, $this->logger->records);
        $this->assertTrue($this->logger->hasErrorThatContains('first'));
        $rescue->reportDropped();
        $this->assertTrue($this->logger->hasWarning('[wp-observability] 1 further failure(s) dropped in this request.'));
    }

    #[Test]
    public function rethrowLogsThenRethrows(): void
    {
        $rescue = new Rescue($this->logger, rethrow: true);

        try {
            $rescue->run(static function (): never {
                throw new \RuntimeException('surface');
            });
            self::fail('expected the exception to propagate');
        } catch (\RuntimeException $exception) {
            $this->assertSame('surface', $exception->getMessage());
        }
        $this->assertTrue($this->logger->hasErrorThatContains('surface'));
    }

    #[Test]
    public function theDefaultLoggerIsSilent(): void
    {
        $rescue = new Rescue();

        $this->assertNull($rescue->run(static function (): never {
            throw new \RuntimeException('silent');
        }));
    }

    #[Test]
    public function aThrowingLoggerDoesNotEscapeTheBoundary(): void
    {
        $rescue = new Rescue($this->throwingLogger(LogLevel::ERROR));

        $this->assertNull($rescue->run(static function (): never {
            throw new \RuntimeException('contained');
        }));
    }

    #[Test]
    public function withRethrowTheCallbackFailureIsRethrownNotTheLoggerOne(): void
    {
        $rescue = new Rescue($this->throwingLogger(LogLevel::ERROR), rethrow: true);

        try {
            $rescue->run(static function (): never {
                throw new \RuntimeException('original');
            });
            self::fail('expected the exception to propagate');
        } catch (\RuntimeException $exception) {
            $this->assertSame('original', $exception->getMessage());
        }
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function aThrowingLoggerDoesNotEscapeTheDroppedSummary(): void
    {
        $rescue = new Rescue($this->throwingLogger(LogLevel::WARNING));
        $failing = static function (): never {
            throw new \RuntimeException('again');
        };
        $rescue->run($failing);
        $rescue->run($failing);

        $rescue->reportDropped();
    }

    #[Test]
    public function aWarningReachesTheLogger(): void
    {
        (new Rescue($this->logger))->warning('[wp-observability] heads up', ['key' => 'value']);

        $this->assertCount(1, $this->logger->records);
        $this->assertTrue($this->logger->hasWarning('[wp-observability] heads up'));
        $this->assertSame(['key' => 'value'], $this->logger->records[0]['context']);
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function aThrowingLoggerDoesNotEscapeAWarningEvenWithRethrow(): void
    {
        $rescue = new Rescue($this->throwingLogger(LogLevel::WARNING), rethrow: true);

        $rescue->warning('[wp-observability] heads up');
    }

    #[Test]
    public function anErrorReachesTheLoggerAsGiven(): void
    {
        (new Rescue($this->logger))->error('[wp-observability] export failed', ['count' => 3]);

        $this->assertCount(1, $this->logger->records);
        $this->assertSame(LogLevel::ERROR, $this->logger->records[0]['level']);
        $this->assertSame('[wp-observability] export failed', $this->logger->records[0]['message']);
        $this->assertSame(['count' => 3], $this->logger->records[0]['context']);
    }

    #[Test]
    public function anErrorWithoutContextHasAnEmptyOne(): void
    {
        (new Rescue($this->logger))->error('[wp-observability] export failed');

        $this->assertSame([], $this->logger->records[0]['context']);
    }

    #[Test]
    public function everyErrorIsLoggedNotOnlyTheFirst(): void
    {
        $rescue = new Rescue($this->logger);

        $rescue->error('[wp-observability] traces failed');
        $rescue->error('[wp-observability] logs failed');

        $this->assertSame(['[wp-observability] traces failed', '[wp-observability] logs failed'], \array_column($this->logger->records, 'message'));
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function aThrowingLoggerDoesNotEscapeAnErrorEvenWithRethrow(): void
    {
        $rescue = new Rescue($this->throwingLogger(LogLevel::ERROR), rethrow: true);

        $rescue->error('[wp-observability] export failed');
    }

    #[Test]
    public function anErrorLeavesTheFirstFailureToBeLogged(): void
    {
        $rescue = new Rescue($this->logger);
        $rescue->error('[wp-observability] export failed');

        $rescue->run(static function (): never {
            throw new \RuntimeException('first failure');
        });
        $rescue->reportDropped();

        $this->assertCount(2, $this->logger->records, 'the failure is logged, and nothing is counted as dropped');
        $this->assertTrue($this->logger->hasErrorThatContains('first failure'));
    }

    #[Test]
    public function anErrorAfterTheFirstFailureIsNotCountedAsDropped(): void
    {
        $rescue = new Rescue($this->logger);
        $failing = static function (): never {
            throw new \RuntimeException('again');
        };
        $rescue->run($failing);
        $rescue->error('[wp-observability] export failed');
        $rescue->run($failing);

        $rescue->reportDropped();

        $this->assertSame(
            [LogLevel::ERROR, LogLevel::ERROR, LogLevel::WARNING],
            \array_column($this->logger->records, 'level'),
        );
        $this->assertSame('[wp-observability] 1 further failure(s) dropped in this request.', $this->logger->records[2]['message']);
    }

    /** A logger that fails at one level, like Monolog with an unwritable StreamHandler path. */
    private function throwingLogger(string $failingLevel): LoggerInterface
    {
        return new class ($failingLevel) extends AbstractLogger {
            public function __construct(private readonly string $failingLevel)
            {
            }

            /** @param array<mixed> $context */
            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                if ($level === $this->failingLevel) {
                    throw new \UnexpectedValueException('The stream could not be opened.');
                }
            }
        };
    }
}
