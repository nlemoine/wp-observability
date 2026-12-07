<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Logs;

use n5s\WpObservability\Exception\ExceptionInterface;
use n5s\WpObservability\Exception\InvalidLogLevelException;
use n5s\WpObservability\Logs\Severity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\InvalidArgumentException;
use Psr\Log\LogLevel;

final class SeverityTest extends TestCase
{
    /** @return iterable<string, array{int, Severity, int, string}> a PHP level, its severity, its number and its label: the table of the design, row by row */
    public static function errorLevels(): iterable
    {
        yield 'E_DEPRECATED' => [\E_DEPRECATED, Severity::Info, 9, 'Deprecated'];
        yield 'E_USER_DEPRECATED' => [\E_USER_DEPRECATED, Severity::Info, 9, 'Deprecated'];
        yield 'E_NOTICE' => [\E_NOTICE, Severity::Info2, 10, 'Notice'];
        yield 'E_USER_NOTICE' => [\E_USER_NOTICE, Severity::Info2, 10, 'Notice'];
        // E_STRICT, deprecated since PHP 8.4: its value.
        yield '2048' => [2048, Severity::Info2, 10, 'Notice'];
        yield 'E_WARNING' => [\E_WARNING, Severity::Warn, 13, 'Warning'];
        yield 'E_USER_WARNING' => [\E_USER_WARNING, Severity::Warn, 13, 'Warning'];
        yield 'E_CORE_WARNING' => [\E_CORE_WARNING, Severity::Warn, 13, 'Warning'];
        yield 'E_COMPILE_WARNING' => [\E_COMPILE_WARNING, Severity::Warn, 13, 'Warning'];
        yield 'E_USER_ERROR' => [\E_USER_ERROR, Severity::Error, 17, 'Error'];
        yield 'E_RECOVERABLE_ERROR' => [\E_RECOVERABLE_ERROR, Severity::Error, 17, 'Error'];
        yield 'E_ERROR' => [\E_ERROR, Severity::Fatal, 21, 'Fatal error'];
        yield 'E_PARSE' => [\E_PARSE, Severity::Fatal, 21, 'Fatal error'];
        yield 'E_CORE_ERROR' => [\E_CORE_ERROR, Severity::Fatal, 21, 'Fatal error'];
        yield 'E_COMPILE_ERROR' => [\E_COMPILE_ERROR, Severity::Fatal, 21, 'Fatal error'];
        yield 'an unknown level' => [3, Severity::Error, 17, 'Error'];
        yield 'no level' => [0, Severity::Error, 17, 'Error'];
        yield 'every level' => [\E_ALL, Severity::Error, 17, 'Error'];
    }

    #[Test]
    #[DataProvider('errorLevels')]
    public function aPhpErrorMapsByItsLevelAndCarriesPhpsLabel(int $level, Severity $severity, int $number, string $label): void
    {
        $this->assertSame($severity, Severity::fromError($level));
        $this->assertSame($number, Severity::fromError($level)->value);
        $this->assertSame($label, Severity::fromError($level)->getErrorLabel());
    }

    /** @return iterable<string, array{string, Severity, int}> a PSR-3 level, its severity and its number: the OTel API's table */
    public static function psr3Levels(): iterable
    {
        yield 'debug' => [LogLevel::DEBUG, Severity::Debug, 5];
        yield 'info' => [LogLevel::INFO, Severity::Info, 9];
        yield 'notice' => [LogLevel::NOTICE, Severity::Info2, 10];
        yield 'warning' => [LogLevel::WARNING, Severity::Warn, 13];
        yield 'error' => [LogLevel::ERROR, Severity::Error, 17];
        yield 'critical' => [LogLevel::CRITICAL, Severity::Error2, 18];
        yield 'alert' => [LogLevel::ALERT, Severity::Error3, 19];
        yield 'emergency' => [LogLevel::EMERGENCY, Severity::Fatal, 21];
    }

    #[Test]
    #[DataProvider('psr3Levels')]
    public function aPsr3LevelMapsBothWays(string $level, Severity $severity, int $number): void
    {
        $this->assertSame($severity, Severity::fromPsr3($level));
        $this->assertSame($number, $severity->value);
        $this->assertSame($level, $severity->toPsr3());
        $this->assertSame($severity, Severity::fromPsr3(\strtoupper($level)), 'in any case, as Monolog writes its level names');
        $this->assertSame($severity, Severity::fromPsr3(new readonly class ($level) implements \Stringable {
            public function __construct(private string $level)
            {
            }

            public function __toString(): string
            {
                return $this->level;
            }
        }));
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function unknownLevels(): iterable
    {
        yield 'another name' => ['fatal', 'The log level "fatal" is not one of PSR-3\'s.'];
        yield 'an empty one' => ['', 'The log level "" is not one of PSR-3\'s.'];
        yield 'another name in another case' => ['Fatal', 'The log level "fatal" is not one of PSR-3\'s.'];
        yield 'a padded one' => [' error', 'The log level " error" is not one of PSR-3\'s.'];
        yield "Monolog's number" => [400, 'The log level int is not one of PSR-3\'s.'];
        yield 'null' => [null, 'The log level null is not one of PSR-3\'s.'];
        yield 'a severity' => [Severity::Error, 'The log level n5s\WpObservability\Logs\Severity is not one of PSR-3\'s.'];
    }

    #[Test]
    #[DataProvider('unknownLevels')]
    public function anUnknownLevelThrowsTheExceptionPsr3AsksFor(mixed $level, string $message): void
    {
        try {
            Severity::fromPsr3($level);
            $this->fail('An unknown level must throw.');
        } catch (InvalidLogLevelException $exception) {
            $this->assertInstanceOf(InvalidArgumentException::class, $exception);
            $this->assertInstanceOf(ExceptionInterface::class, $exception);
            $this->assertSame($message, $exception->getMessage());
        }
    }

    #[Test]
    #[DataProvider('psr3Levels')]
    public function tryFromPsr3GivesTheSeverityOfALevelInAnyCase(string $level, Severity $severity, int $number): void
    {
        $this->assertSame($severity, Severity::tryFromPsr3($level));
        $this->assertSame($number, Severity::tryFromPsr3($level)?->value);
        $this->assertSame($severity, Severity::tryFromPsr3(\strtoupper($level)));
        $this->assertSame($severity, Severity::tryFromPsr3(\ucfirst($level)));
        $this->assertSame($severity, Severity::tryFromPsr3(new readonly class ($level) implements \Stringable {
            public function __construct(private string $level)
            {
            }

            public function __toString(): string
            {
                return \strtoupper($this->level);
            }
        }));
    }

    /** @return iterable<string, array{mixed}> */
    public static function nonLevels(): iterable
    {
        foreach (self::unknownLevels() as $name => [$level]) {
            yield $name => [$level];
        }
        yield 'an array' => [[LogLevel::ERROR]];
        yield 'a float' => [3.0];
        yield 'true' => [true];
        yield 'an object that is no Stringable' => [new \stdClass()];
        yield 'a Stringable naming no level' => [new class implements \Stringable {
            public function __toString(): string
            {
                return 'verbose';
            }
        },];
    }

    #[Test]
    #[DataProvider('nonLevels')]
    public function tryFromPsr3GivesNullWhereFromPsr3Throws(mixed $level): void
    {
        $this->assertNull(Severity::tryFromPsr3($level));
        $this->expectException(InvalidLogLevelException::class);
        Severity::fromPsr3($level);
    }

    /** @return iterable<string, array{Severity, string, string}> every case, its PSR-3 level and its label */
    public static function cases(): iterable
    {
        $expected = [
            'Trace' => [LogLevel::DEBUG, 'Deprecated'],
            'Trace2' => [LogLevel::DEBUG, 'Deprecated'],
            'Trace3' => [LogLevel::DEBUG, 'Deprecated'],
            'Trace4' => [LogLevel::DEBUG, 'Deprecated'],
            'Debug' => [LogLevel::DEBUG, 'Deprecated'],
            'Debug2' => [LogLevel::DEBUG, 'Deprecated'],
            'Debug3' => [LogLevel::DEBUG, 'Deprecated'],
            'Debug4' => [LogLevel::DEBUG, 'Deprecated'],
            'Info' => [LogLevel::INFO, 'Deprecated'],
            'Info2' => [LogLevel::NOTICE, 'Notice'],
            'Info3' => [LogLevel::NOTICE, 'Notice'],
            'Info4' => [LogLevel::NOTICE, 'Notice'],
            'Warn' => [LogLevel::WARNING, 'Warning'],
            'Warn2' => [LogLevel::WARNING, 'Warning'],
            'Warn3' => [LogLevel::WARNING, 'Warning'],
            'Warn4' => [LogLevel::WARNING, 'Warning'],
            'Error' => [LogLevel::ERROR, 'Error'],
            'Error2' => [LogLevel::CRITICAL, 'Error'],
            'Error3' => [LogLevel::ALERT, 'Error'],
            'Error4' => [LogLevel::ALERT, 'Error'],
            'Fatal' => [LogLevel::EMERGENCY, 'Fatal error'],
            'Fatal2' => [LogLevel::EMERGENCY, 'Fatal error'],
            'Fatal3' => [LogLevel::EMERGENCY, 'Fatal error'],
            'Fatal4' => [LogLevel::EMERGENCY, 'Fatal error'],
        ];
        foreach (Severity::cases() as $case) {
            yield $case->name => [$case, ...$expected[$case->name]];
        }
    }

    #[Test]
    #[DataProvider('cases')]
    public function everyCaseHasAPsr3LevelNeverAboveItAndAPhpLabel(Severity $severity, string $level, string $label): void
    {
        $this->assertSame($level, $severity->toPsr3());
        // The Trace cases lie below every PSR-3 level: debug, the lowest.
        $this->assertLessThanOrEqual(\max($severity->value, Severity::Debug->value), Severity::fromPsr3($level)->value, 'the level never says more than the severity');
        $this->assertSame($label, $severity->getErrorLabel());
    }

    #[Test]
    public function theNumbersAreOtlps(): void
    {
        $this->assertSame(\range(1, 24), \array_map(static fn (Severity $severity): int => $severity->value, Severity::cases()));
    }
}
