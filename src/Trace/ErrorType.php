<?php

declare(strict_types=1);

namespace n5s\WpObservability\Trace;

/**
 * error.type from an error's code (a WP_Error's, which a plugin's route may build from any text): the code as it is
 * when it has the shape of an identifier, else the conventions' fallback _OTHER. Bounded by construction, after the
 * OpenTelemetry instrument name (Metrics\Instrument): ASCII letters, digits, "_", "." and "-", MAX_LENGTH characters at
 * most, a digit allowed first so that an integer code keeps its digits, and no "/", which no WordPress code uses and
 * which would let a path through. An empty code, a sentence, a URL, control bytes, a code too long or of any other
 * type is _OTHER: error.type stays low-cardinality, and nothing of a message leaves through it, whatever
 * withExceptionMessages() says. Since a record's body and its key are built from it, they keep the same bound.
 */
final class ErrorType
{
    /** The longest code kept, the instrument name's limit. */
    public const int MAX_LENGTH = 255;

    /** The conventions' value for an error that has no identifier the package can keep. */
    public const string OTHER = '_OTHER';

    private const string PATTERN = '/\A[A-Za-z0-9_.-]{1,' . self::MAX_LENGTH . '}\z/';

    public static function fromCode(mixed $code): string
    {
        if (\is_int($code)) {
            return (string) $code;
        }

        return \is_string($code) && \preg_match(self::PATTERN, $code) === 1 ? $code : self::OTHER;
    }
}
