<?php

declare(strict_types=1);

namespace n5s\WpObservability\Export\Otlp;

use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Http\UrlRedactor;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;

/**
 * What a receiver's answer to an export says: the items it rejected, at most those sent, and its message. Read in
 * either spelling of OTLP/JSON (lowerCamelCase and the protobuf names); anything that is not such an answer is a full
 * success. The message is kept redacted and cut, never raw, so no reader can log what the receiver wrote. After OTLP's
 * Export*PartialSuccess messages.
 */
final readonly class PartialSuccess
{
    /** Just above the depth of an OTLP answer: {"partialSuccess":{"rejectedSpans":…}} needs 3. */
    private const int MAX_RESPONSE_DEPTH = 4;

    /** The bytes of a receiver's message a line keeps, as the transport keeps them. */
    private const int MAX_MESSAGE_LENGTH = 200;

    /**
     * @param ?string $message redacted and cut; null when the receiver wrote none
     */
    private function __construct(
        public int $rejectedCount,
        public ?string $message,
    ) {
    }

    /**
     * @param string $field the signal's field in lowerCamelCase: rejectedSpans, rejectedLogRecords, rejectedDataPoints
     * @param int $count the items the request carried
     */
    public static function createFromResponse(?string $response, string $field, int $count): self
    {
        if ($field === '') {
            throw new InvalidArgumentException('The field of the rejected count is not empty.');
        }
        if ($count < 0) {
            throw new InvalidArgumentException(\sprintf('The number of items sent cannot be negative, %d given.', $count));
        }
        // A bad byte in the message does not hide the count, and the message is valid UTF-8 from here on.
        $answer = $response === null ? null : \json_decode($response, true, self::MAX_RESPONSE_DEPTH, \JSON_INVALID_UTF8_SUBSTITUTE);
        $partialSuccess = \is_array($answer) ? $answer['partialSuccess'] ?? $answer['partial_success'] ?? null : null;
        $partialSuccess = \is_array($partialSuccess) ? $partialSuccess : [];
        $message = $partialSuccess['errorMessage'] ?? $partialSuccess['error_message'] ?? null;

        return new self(
            self::readCount($partialSuccess[$field] ?? $partialSuccess[self::toProtobufName($field)] ?? null, $count),
            \is_string($message) && $message !== '' ? self::redact($message) : null,
        );
    }

    /** The message as a line carries it, JSON-quoted so that a line break cannot forge a line; null without one. */
    public function getQuotedMessage(): ?string
    {
        if ($this->message === null) {
            return null;
        }

        // Configuration::quote()'s rule; the message is valid UTF-8 already, so nothing is left to substitute.
        return \json_encode($this->message, \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);
    }

    /** The protobuf spelling of a lowerCamelCase field: rejectedDataPoints is rejected_data_points. */
    private static function toProtobufName(string $field): string
    {
        return \strtolower((string) \preg_replace('/[A-Z]/', '_$0', $field));
    }

    /**
     * A count as OTLP/JSON writes an int64, a string of digits, or as a number. Larger than the batch is the batch: the
     * receiver rejected something, and no more than it was sent. Anything else (negative, fractional, not a number) is
     * no count.
     */
    private static function readCount(mixed $value, int $count): int
    {
        if (\is_string($value) && $value !== '' && \strspn($value, '0123456789') === \strlen($value)) {
            $digits = \ltrim($value, '0');

            // By length first: a string of digits may be larger than any integer.
            return \strlen($digits) > \strlen((string) $count) ? $count : \min((int) $digits, $count);
        }
        if (\is_int($value) || (\is_float($value) && $value === \floor($value))) {
            // Bounded before the cast: a float past the integer range has no integer.
            return (int) \max(0, \min($value, $count));
        }

        return 0;
    }

    /**
     * Redacted first (a cut inside a URL's userinfo would hide the "@" the redaction looks for), then cut on a character
     * boundary. A redaction that fails leaves an empty message, still a message.
     */
    private static function redact(string $message): string
    {
        return ExceptionMessageSanitizer::truncate((new UrlRedactor())->redactMessage($message), self::MAX_MESSAGE_LENGTH);
    }
}
