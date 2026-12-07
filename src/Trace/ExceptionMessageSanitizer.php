<?php

declare(strict_types=1);

namespace n5s\WpObservability\Trace;

use n5s\WpObservability\Http\UrlRedactor;

/**
 * The one rule for every message the package exports: an exception's or an error's message, an exception.message
 * attribute, the OpenTelemetry bridge's status description. In order: everything from a line that starts with "Stack
 * trace:" is cut (PHP's Uncaught text, and any trace copied into a message, lists the arguments of every frame); HTML
 * tags are stripped (core's doing-it-wrong markup; Query Monitor does the same), NUL bytes with them, and any other "<"
 * is text; the userinfo and the
 * query string of every URL are removed; the text is cut at MAX_TEXT_LENGTH bytes, never inside
 * a UTF-8 sequence. A PCRE failure exports nothing rather than the raw text. A policy, not a proof: any value a message
 * interpolates still passes. Switched off by Bootstrap::withExceptionMessages(false), every message is empty: the type
 * and the location alone. After this codebase's SqlStatementSanitizer.
 */
final readonly class ExceptionMessageSanitizer
{
    /** The bytes of a message exported: the length of every text the package exports, SqlStatementSanitizer's too. */
    public const int MAX_TEXT_LENGTH = 2000;

    /**
     * The bytes of a message read, eight times the bytes exported: what lies past them could only reach the export after
     * the rule removed most of them, and reading a message of megabytes would cost several copies of it.
     */
    public const int MAX_INPUT_LENGTH = 8 * self::MAX_TEXT_LENGTH;

    private const string STACK_TRACE = 'Stack trace:';

    /** The longest UTF-8 sequence, less the byte the cut falls on. */
    private const int MAX_CONTINUATION_BYTES = 3;

    /**
     * An HTML comment, or a start or end tag of an HTML element up to its ">": the element's name, then attributes that
     * each have a name and a value (a quoted value may hold a ">"), then an optional "/". Anything else after a "<" is
     * text (3<5, i<n && n>0, a<b and c>d, array<int, string>), where strip_tags() dropped everything up to the next ">",
     * or to the end. An attribute without a value (<input disabled>) leaves its tag as text.
     */
    private const string TAG = '~<!--.*?-->|</?(?:a|abbr|address|area|article|aside|audio|b|base|bdi|bdo|blockquote|body|br|button|canvas|caption|cite|code|col|colgroup|data|datalist|dd|del|details|dfn|dialog|div|dl|dt|em|embed|fieldset|figcaption|figure|footer|form|h[1-6]|head|header|hgroup|hr|html|i|iframe|img|input|ins|kbd|label|legend|li|link|main|map|mark|menu|meta|meter|nav|noscript|object|ol|optgroup|option|output|p|param|picture|pre|progress|q|rp|rt|ruby|s|samp|script|search|section|select|slot|small|source|span|strong|style|sub|summary|sup|table|tbody|td|template|textarea|tfoot|th|thead|time|title|tr|track|u|ul|var|video|wbr)(?:\s++[a-z_:][-a-z0-9_:.]*+\s*+=\s*+(?:"[^"]*+"|\'[^\']*+\'|[^\s"\'=<>`]++))*+\s*+/?>~is';

    public function __construct(
        private bool $enabled = true,
        private UrlRedactor $redactor = new UrlRedactor(),
    ) {
    }

    public function sanitize(string $message): string
    {
        if (!$this->enabled) {
            return '';
        }
        $read = $this->read($message);
        $stripped = $read === null ? null : \preg_replace(self::TAG, '', \str_replace("\0", '', $this->cut($read)));

        return $stripped === null ? '' : self::truncate($this->redactor->redactMessage($stripped));
    }

    /**
     * At most $length bytes: a cut that falls inside a UTF-8 sequence is moved back to its first byte, never before the
     * text's first byte. Invalid UTF-8 is cut on bytes; the OTLP converters substitute it. The cut of a message, of a log
     * record's body and of a third-party attribute's value; SqlStatementSanitizer cuts a statement its own way, on
     * characters.
     */
    public static function truncate(string $text, int $length = self::MAX_TEXT_LENGTH): string
    {
        if (\strlen($text) <= $length) {
            return $text;
        }
        $end = $length;
        // A continuation byte (10xxxxxx) at the cut belongs to the character that started before it.
        while ($end > $length - self::MAX_CONTINUATION_BYTES && $end > 0 && (\ord($text[$end]) & 0xC0) === 0x80) {
            --$end;
        }

        return \substr($text, 0, $end);
    }

    /**
     * The first MAX_INPUT_LENGTH bytes. When the message goes on, their last word is dropped if it holds a URL ("://")
     * that the byte after them does not end: its credentials or its query string may lie past the bytes read. Null on a
     * PCRE failure.
     */
    private function read(string $message): ?string
    {
        if (\strlen($message) <= self::MAX_INPUT_LENGTH) {
            return $message;
        }
        // One byte more: a word it ends with is cut, a whitespace there ends the last word read.
        $read = \substr($message, 0, self::MAX_INPUT_LENGTH + 1);
        if (\preg_match('~(?<!\S)\S++\z~', $read, $word, \PREG_OFFSET_CAPTURE) === false) {
            return null;
        }
        $end = isset($word[0]) && \str_contains($word[0][0], '://') ? $word[0][1] : self::MAX_INPUT_LENGTH;

        return \substr($read, 0, $end);
    }

    /** The text before the first line that starts with "Stack trace:", without the line break that ends it. */
    private function cut(string $message): string
    {
        $position = \str_starts_with($message, self::STACK_TRACE) ? 0 : \strpos($message, "\n" . self::STACK_TRACE);
        if ($position === false) {
            return $message;
        }

        return \rtrim(\substr($message, 0, $position));
    }
}
