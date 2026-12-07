<?php

declare(strict_types=1);

namespace n5s\WpObservability\Http;

/**
 * URL redaction for exported telemetry. redact() follows the OTel url.full rule for credentials
 * (REDACTED:REDACTED) and goes further on the query string: every value becomes REDACTED, the names stay, so the
 * shape of a call survives and an API key does not (OTel Python's redact_url() only redacts a list of signature
 * parameters). A component without "=", or whose only "=" signs end it, is redacted whole: a bare token or a padded
 * base64 value would otherwise pass for a name. It fails closed on what PHP cannot parse: a URL parse_url() rejects or
 * finds no host in becomes REDACTED as a whole, since WordPress makes no network call for it. redactMessage() removes
 * the userinfo, the query string and the fragment of every URL, whatever its scheme, in a free text, and fails closed
 * where the text cannot tell where they end.
 */
final class UrlRedactor
{
    public const string REDACTED = 'REDACTED';

    /**
     * The start of a URL in a text, up to its host: a scheme, starting where a run of scheme characters starts, or none
     * (a URL whose scheme was cut off), then ":" and two slashes or more; or two slashes or more before a host, after no
     * ":" or "/" (a scheme-relative URL, glued to a word or not). Possessive, and each lookbehind one byte: no
     * backtracking, with or without JIT.
     */
    private const string URL_START = '~(?<![a-z0-9+.\-])[a-z0-9+.\-]*+:/{2,}+|(?<![:/])/{2,}+(?=[^\s/])~i';

    /** What ends the URL in the message PHP writes for a function given one: "{function}({url}): {text}". */
    private const string CALL_END = '): ';

    /** What ends a word in a free text. */
    private const string WHITESPACE = " \t\r\n\f\v";

    /** What ends a URL's authority outside a call: a "/" or whitespace. */
    private const string WORD_END = "/ \t\r\n\f\v";

    /**
     * A relative URL's query or fragment: a "?" or "#" followed by text in a word that holds a "/" or a ".", or one
     * followed by a name and "=". Possessive: each word is read once from its start, with or without JIT.
     */
    private const string RELATIVE_QUERY = '~[/.][^\s?#/.]*+[?#](?=\S)|[?#](?=[^\s=&?#]++=)~';

    /**
     * What PHP's stream layer writes after "): " for a URL it could not open, "Failed to open stream" since PHP 8,
     * "failed to open stream" before.
     */
    private const string CALL_TEXT = 'failed to open stream';

    /** The bytes before a URL read for the function's name. */
    private const int MAX_CALL_LENGTH = 128;

    public function redact(string $url): string
    {
        $parts = \parse_url($url);
        if ($parts === false || ($parts['host'] ?? '') === '') {
            return self::REDACTED;
        }
        // The scheme is optional (a scheme-relative URL); greedy up to the last "@" of the authority: a password
        // may itself contain "@".
        $url = \preg_replace('~^((?:[a-z][a-z0-9+.\-]*:)?//)[^/?#]*@~i', '$1' . self::REDACTED . ':' . self::REDACTED . '@', $url, 1, $count);
        // parse_url() also finds userinfo the pattern does not reach: a scheme starting with a digit, "+", "-" or
        // ".", or a host and port without "//" (TOKEN@host:443). What PHP reads as credentials must not survive.
        if ($url === null || ($count === 0 && (isset($parts['user']) || isset($parts['pass'])))) {
            return self::REDACTED;
        }
        $query = \strpos($url, '?');
        $fragment = \strpos($url, '#');
        if ($query === false || ($fragment !== false && $fragment < $query)) {
            return $url;
        }
        $end = $fragment === false ? \strlen($url) : $fragment;
        $pairs = \explode('&', \substr($url, $query + 1, $end - $query - 1));

        return \substr($url, 0, $query + 1) . \implode('&', \array_map($this->redactPair(...), $pairs)) . \substr($url, $end);
    }

    /**
     * Exception and WP_Error messages copy URLs verbatim, unencoded: a space or a line break may sit inside a query,
     * and nothing in a free text tells where a URL ends. So it fails closed: from the first "?" or "#" after a URL's
     * host, everything is removed to the end of the message, the query and the fragment with whatever text follows.
     * Inside the message PHP writes for a function given a URL it could not open ("file_get_contents({url}): Failed to
     * open stream: …"), the URL ends at the "): " that follows it, and PHP's text after it stays, when that shape is
     * unambiguous: exactly one "): " follows the URL's host, and PHP's own words follow it. A second one may sit in its
     * query or in a later URL's, and any other text after either may be a value.
     *
     * The userinfo goes up to the last "@" of the URL's first word (to whitespace, or to the end of PHP's call), across
     * a "/" (a password or a token may hold one) and a "?" or "#" (then the whole URL after its scheme goes); part of a
     * path holding an "@" may go with it. Outside a call a password may hold spaces: when the authority holds a ":"
     * that no port's digits follow and its word no "@", the userinfo goes up to the last "@" before the next URL, text
     * between included. A scheme is what parse_url() accepts and starts where a run of scheme characters starts; "//" before a
     * host is a scheme-relative URL. A "?" or "#" is a URL's when no other URL starts between its host and it.
     *
     * A relative URL's query and fragment go too: from a "?" or "#" followed by text, in a word holding a "/" or a "."
     * ("GET /wp-json/x?key=…", "index.php#token=…"), or followed by a name and "=" ("?key=…"), the rest of the message
     * is removed. Each URL is read once and the scan goes on after it: the cost stays linear in the message, with or
     * without PCRE JIT. A PCRE failure leaves nothing.
     */
    public function redactMessage(string $message): string
    {
        $length = \strlen($message);
        [$call, $previousCall] = $this->findCall($message);
        $query = -1;
        $at = -1;
        $redacted = '';
        $offset = 0;
        $url = $this->findUrl($message, 0);
        while (\is_array($url)) {
            [$start, $host] = $url;
            $next = $this->findUrl($message, $host);
            if ($next === false) {
                return '';
            }
            // The next "?" or "#" and the next "@", each read once for the URLs before it.
            $query = $query < $host ? $host + \strcspn($message, '?#', $host) : $query;
            $at = $at < $host ? $host + \strcspn($message, '@', $host) : $at;
            $isCall = $this->isCall($message, $start, $host, $call, $previousCall, $at);
            $end = $isCall ? (int) $call : $length;
            // What follows the host is this URL's up to the next one, or up to the end of PHP's call.
            $limit = \min($end, $next[0] ?? $length);
            $from = $this->findHost($message, $host, $limit, $isCall);
            $redacted .= \substr($message, $offset, $host - $offset);
            // No query: what follows the userinfo stays, up to the next URL.
            if ($query >= $limit) {
                $offset = $from;
                $url = $next;
                continue;
            }
            // A "?" or "#" before the userinfo's "@" is the password's, or a query's holding "@": all of it goes.
            $redacted .= \substr($message, $from, \max(0, $query - $from));
            $offset = $end;
            $url = $this->findUrl($message, $end);
        }

        return $url === false ? '' : $this->redactRelativeUrls($redacted . \substr($message, $offset));
    }

    /**
     * The message's last "): " when PHP's words for a URL it could not open follow it, and the "): " before it: false
     * for none.
     *
     * @return array{int|false, int|false}
     */
    private function findCall(string $message): array
    {
        $call = \strrpos($message, self::CALL_END);
        // Any other text after "): " may be a query's.
        if ($call === false || \strncasecmp(\substr($message, $call + \strlen(self::CALL_END), \strlen(self::CALL_TEXT)), self::CALL_TEXT, \strlen(self::CALL_TEXT)) !== 0) {
            return [false, false];
        }

        return [$call, $call === 0 ? false : \strrpos($message, self::CALL_END, $call - \strlen($message) - 1)];
    }

    /** Everything from a relative URL's query or fragment removed; nothing on a PCRE failure. */
    private function redactRelativeUrls(string $message): string
    {
        $found = \preg_match(self::RELATIVE_QUERY, $message, $match, \PREG_OFFSET_CAPTURE);
        if ($found === false) {
            return '';
        }

        // The match ends with the "?" or "#".
        return $found === 1 ? \substr($message, 0, $match[0][1] + \strlen($match[0][0]) - 1) : $message;
    }

    /**
     * Where the host starts once the userinfo is skipped: after the last "@" of the URL's first word, up to $limit; or,
     * outside a call, when the authority holds a password's ":" (no port's digits after its last ":") and that word no
     * "@", after the last "@" before $limit, whatever words lie between. $host when there is no userinfo.
     */
    private function findHost(string $message, int $host, int $limit, bool $isCall): int
    {
        $word = $host + \strcspn($message, $isCall ? '' : self::WHITESPACE, $host, $limit - $host);
        $at = \strrpos(\substr($message, $host, $word - $host), '@');
        if ($at !== false) {
            return $host + $at + 1;
        }
        if ($isCall || !$this->hasPassword($message, $host, $limit)) {
            return $host;
        }
        $at = \strrpos(\substr($message, $word, $limit - $word), '@');

        return $at === false ? $host : $word + $at + 1;
    }

    /**
     * Whether the authority from $host (up to a "/", whitespace, "?" or "#") holds a password's ":": one that more than
     * a port's digits follow, an IPv6 address's brackets left out.
     */
    private function hasPassword(string $message, int $host, int $limit): bool
    {
        $authority = \substr($message, $host, \strcspn($message, self::WORD_END . '?#', $host, $limit - $host));
        if (\str_starts_with($authority, '[')) {
            $authority = \substr($authority, \strcspn($authority, ']'));
        }
        $colon = \strpos($authority, ':');

        return $colon !== false && \strspn($authority, '0123456789', $colon + 1) !== \strlen($authority) - $colon - 1;
    }

    /**
     * The next URL from $position: where it starts and where its host does; null for none, false on a PCRE failure.
     *
     * @return array{int, int}|false|null
     */
    private function findUrl(string $message, int $position): array|false|null
    {
        $found = \preg_match(self::URL_START, $message, $match, \PREG_OFFSET_CAPTURE, $position);
        if ($found !== 1) {
            return $found === false ? false : null;
        }

        return [$match[0][1], $match[0][1] + \strlen($match[0][0])];
    }

    /**
     * Whether the URL at $start is the argument of the message PHP writes for a function, "{function}({url}): …", or
     * "{class}::{method}({url}): …", which the message's last "): " ($call) ends after its host: no other "): " follows
     * the host ($previousCall is before it), and a password's ":" has its "@" ($at, the next one) before the call's
     * end, or the "): " may be the password's.
     */
    private function isCall(string $message, int $start, int $host, int|false $call, int|false $previousCall, int $at): bool
    {
        if ($call === false || $call < $host || ($previousCall !== false && $previousCall >= $host)) {
            return false;
        }
        $before = \substr($message, \max(0, $start - self::MAX_CALL_LENGTH), \min($start, self::MAX_CALL_LENGTH));

        return \preg_match('~(?<![\w\\\\])[a-z_\\\\][\w\\\\]*+(?:::[a-z_]\w*+)?\(\z~i', $before) === 1
            && ($at < $call || !$this->hasPassword($message, $host, $call));
    }

    private function redactPair(string $pair): string
    {
        if ($pair === '') {
            return '';
        }
        $equals = \strpos($pair, '=');
        // Without "=", or with only trailing ones (base64 padding, "dXNl…=="), the whole pair is the value.
        if ($equals === false || \rtrim($pair, '=') === \substr($pair, 0, $equals)) {
            return self::REDACTED;
        }

        return \substr($pair, 0, $equals) . '=' . self::REDACTED;
    }
}
