<?php

declare(strict_types=1);

namespace n5s\WpObservability\Logs;

use n5s\WpObservability\Exception\InvalidLogLevelException;
use Psr\Log\LogLevel;

/**
 * The severity of a log record, with the OTLP numbers (SeverityNumber). A PHP error maps by its level (fromError()), a
 * PSR-3 level after the OTel API's table (fromPsr3(), toPsr3()), so that a PHP notice and a PSR-3 notice share a
 * number. Deprecations sit one step below notices: the high-volume class, which a backend can leave out by severity.
 * An error that ends the request is Fatal, whatever ended it. After the OTel PHP API's Severity enum, the cases in this
 * codebase's form.
 */
enum Severity: int
{
    case Trace = 1;
    case Trace2 = 2;
    case Trace3 = 3;
    case Trace4 = 4;
    case Debug = 5;
    case Debug2 = 6;
    case Debug3 = 7;
    case Debug4 = 8;
    case Info = 9;
    case Info2 = 10;
    case Info3 = 11;
    case Info4 = 12;
    case Warn = 13;
    case Warn2 = 14;
    case Warn3 = 15;
    case Warn4 = 16;
    case Error = 17;
    case Error2 = 18;
    case Error3 = 19;
    case Error4 = 20;
    case Fatal = 21;
    case Fatal2 = 22;
    case Fatal3 = 23;
    case Fatal4 = 24;

    /**
     * The severity of a PHP error by its level: deprecations Info, notices (2048, E_STRICT, included) Info2, warnings
     * Warn, the errors a handler sees (E_USER_ERROR, E_RECOVERABLE_ERROR) Error, the errors only a shutdown function
     * reads (E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR) Fatal, an unknown level Error. After Sentry's
     * Severity::fromError().
     */
    public static function fromError(int $level): self
    {
        return match ($level) {
            \E_DEPRECATED, \E_USER_DEPRECATED => self::Info,
            \E_NOTICE, \E_USER_NOTICE, 2048 => self::Info2,
            \E_WARNING, \E_USER_WARNING, \E_CORE_WARNING, \E_COMPILE_WARNING => self::Warn,
            \E_ERROR, \E_PARSE, \E_CORE_ERROR, \E_COMPILE_ERROR => self::Fatal,
            default => self::Error,
        };
    }

    /**
     * The severity of a PSR-3 level, in any case, a Stringable included: the OTel API's table. LoggerInterface::log()
     * takes any value as its level, so this does.
     *
     * @throws InvalidLogLevelException for anything but one of the eight levels PSR-3 defines
     */
    public static function fromPsr3(mixed $level): self
    {
        return self::tryFromPsr3($level) ?? throw new InvalidLogLevelException(\sprintf(
            'The log level %s is not one of PSR-3\'s.',
            \is_string($level) || $level instanceof \Stringable ? '"' . \strtolower((string) $level) . '"' : \get_debug_type($level),
        ));
    }

    /**
     * As fromPsr3(), null for anything but one of the eight levels: for input that is not the caller's to fix (a
     * Monolog record built by hand, the arguments of an action). After BackedEnum::tryFrom().
     */
    public static function tryFromPsr3(mixed $level): ?self
    {
        $name = \is_string($level) || $level instanceof \Stringable ? \strtolower((string) $level) : null;

        return match ($name) {
            LogLevel::DEBUG => self::Debug,
            LogLevel::INFO => self::Info,
            LogLevel::NOTICE => self::Info2,
            LogLevel::WARNING => self::Warn,
            LogLevel::ERROR => self::Error,
            LogLevel::CRITICAL => self::Error2,
            LogLevel::ALERT => self::Error3,
            LogLevel::EMERGENCY => self::Fatal,
            default => null,
        };
    }

    /**
     * The PSR-3 level of this severity, the inverse of fromPsr3(): a case the table pins maps to its level, any other
     * to the nearest pinned case below it, so that the result never says more than the severity, but the Trace cases,
     * below every PSR-3 level, which map to debug (the OTel API's toPsr3()).
     *
     * @return LogLevel::*
     */
    public function toPsr3(): string
    {
        return match ($this) {
            self::Trace, self::Trace2, self::Trace3, self::Trace4, self::Debug, self::Debug2, self::Debug3, self::Debug4 => LogLevel::DEBUG,
            self::Info => LogLevel::INFO,
            self::Info2, self::Info3, self::Info4 => LogLevel::NOTICE,
            self::Warn, self::Warn2, self::Warn3, self::Warn4 => LogLevel::WARNING,
            self::Error => LogLevel::ERROR,
            self::Error2 => LogLevel::CRITICAL,
            self::Error3, self::Error4 => LogLevel::ALERT,
            self::Fatal, self::Fatal2, self::Fatal3, self::Fatal4 => LogLevel::EMERGENCY,
        };
    }

    /**
     * The label PHP prints for an error of this severity, the severity text of a captured error's record: Deprecated,
     * Notice, Warning, Error, Fatal error. A case no PHP level maps to takes the label of the nearest one below it, the
     * lowest ones Deprecated's. Not the text of a record the site logged, which is its PSR-3 level. After Filament's
     * HasLabel::getLabel(), for PHP's errors.
     */
    public function getErrorLabel(): string
    {
        return match ($this) {
            self::Trace, self::Trace2, self::Trace3, self::Trace4, self::Debug, self::Debug2, self::Debug3, self::Debug4, self::Info => 'Deprecated',
            self::Info2, self::Info3, self::Info4 => 'Notice',
            self::Warn, self::Warn2, self::Warn3, self::Warn4 => 'Warning',
            self::Error, self::Error2, self::Error3, self::Error4 => 'Error',
            self::Fatal, self::Fatal2, self::Fatal3, self::Fatal4 => 'Fatal error',
        };
    }
}
