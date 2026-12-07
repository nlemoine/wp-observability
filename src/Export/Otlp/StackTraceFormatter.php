<?php

declare(strict_types=1);

namespace n5s\WpObservability\Export\Otlp;

use n5s\WpObservability\Component\Frame;
use n5s\WpObservability\Trace\ExceptionData;

/**
 * The exception.stacktrace text of a captured error, in PHP's own layout for an uncaught exception, as
 * Throwable::__toString() writes it: "{type}: {message} in {file}:{line}", "Stack trace:", one numbered line per call
 * ("#0 {file}({line}): {class}{type}{function}()", "[internal function]" for a call without a file), "{main}" last; the
 * previous throwables first, each one it caused under "Next". Never an argument: the model holds none. The paths and
 * the message are the model's. A call made from file-scope code (PHP prints include() or require() there) is its
 * location alone: the model keeps no function for file-scope code. After the OTel PHP SDK's
 * StackTraceFormatter::format(), which writes a Java-like text instead.
 */
final class StackTraceFormatter
{
    public static function format(ExceptionData $exception): string
    {
        $blocks = [];
        for ($data = $exception; $data instanceof ExceptionData; $data = $data->previous) {
            $blocks[] = self::block($data);
        }

        return \implode("\n\nNext ", \array_reverse($blocks));
    }

    /**
     * A frame is a location and the function it lies in: PHP's line #n is the location of frame n + 1 and the function
     * of frame n, the one that call entered.
     */
    private static function block(ExceptionData $exception): string
    {
        $frames = $exception->frames;
        $header = $exception->message === '' ? $exception->type : $exception->type . ': ' . $exception->message;
        if ($frames !== []) {
            $header .= ' in ' . ($frames[0]->file === '' ? '[internal function]' : $frames[0]->file . ':' . ($frames[0]->line ?? 0));
        }
        $lines = [];
        $last = \max(\count($frames) - 1, 0);
        for ($index = 0; $index < $last; ++$index) {
            $lines[] = '#' . $index . ' ' . self::call($frames[$index + 1], $frames[$index]);
        }
        $lines[] = '#' . $last . ' {main}';

        return $header . "\nStack trace:\n" . \implode("\n", $lines);
    }

    private static function call(Frame $at, Frame $entered): string
    {
        $location = $at->file === '' ? '[internal function]' : $at->file . '(' . ($at->line ?? 0) . ')';
        if ($entered->function === null) {
            return $location;
        }

        return $location . ': ' . $entered->class . $entered->type . $entered->function . '()';
    }
}
