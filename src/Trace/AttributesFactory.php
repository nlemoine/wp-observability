<?php

declare(strict_types=1);

namespace n5s\WpObservability\Trace;

use n5s\WpObservability\Http\UrlRedactor;

/**
 * The one rule for what third-party code may export, whoever gives the attributes: the custom spans and their events,
 * the OpenTelemetry bridge, the site's log records, recordException(). A caller's plain array becomes Attributes of its first
 * ATTRIBUTE_COUNT_LIMIT entries the model supports; an entry it refuses (an empty or an integer key, null, an object, a
 * nested or a mixed list) is dropped alone and takes no place among them: an attribute mistake must not cost the span or
 * the record. Each string value is then cut at ATTRIBUTE_VALUE_LENGTH_LIMIT bytes, each list at its first
 * ATTRIBUTE_LIST_LENGTH_LIMIT items and their strings the same way; keys are never cut, the budget of what keeps them
 * counts their bytes (SpansLimit, Logs\LogRecordLimits). The context of a site's log record takes createFromContext()
 * instead, which keeps a refused value as its JSON text; recordException() and every span stay on create(). Built by
 * Bootstrap whatever the sampling decision. After this codebase's BacktraceFactory and the OTel SDK's AttributesFactory,
 * whose limits these are.
 */
final readonly class AttributesFactory
{
    /** What a caller gives one span, event or record at most, the OTel SDK's default limit: the first ones are kept. */
    public const int ATTRIBUTE_COUNT_LIMIT = 128;

    /**
     * The bytes kept of each string value, a list's included: the bytes the message rule keeps of a message, as many as
     * the characters SqlStatementSanitizer keeps of a statement. The OTel SDK's attributeValueLengthLimit, which it
     * leaves unlimited by default.
     */
    public const int ATTRIBUTE_VALUE_LENGTH_LIMIT = ExceptionMessageSanitizer::MAX_TEXT_LENGTH;

    /** The items kept of a list, the first ones: as many as the attributes a caller gives at most. */
    public const int ATTRIBUTE_LIST_LENGTH_LIMIT = 128;

    /**
     * Never exported, and taking no place. A stack trace the caller rendered (getTraceAsString() holds the arguments of
     * every frame). Statements and the keys that carry their values: the package's sanitizer assumes MySQL through
     * wpdb, with backslash escapes and a safe charset, which SqlCollector establishes and nothing establishes for a
     * Redis command, a PostgreSQL dollar quote or another client's charset, so they are dropped rather than sanitized.
     * The query string a URL carries, outside url.full (redacted instead), and the credential headers.
     */
    private const array DROPPED_KEYS = [
        'exception.stacktrace' => true,
        'db.query.text' => true,
        'db.statement' => true,
        'db.redis.args' => true,
        'db.connection_string' => true,
        'url.query' => true,
        'http.target' => true,
        'http.request.header.authorization' => true,
        'http.request.header.proxy-authorization' => true,
        'http.request.header.cookie' => true,
        'http.response.header.set-cookie' => true,
    ];

    /**
     * A request header whose lower-case name contains one of these is exported as REDACTED, whatever the site lists:
     * Sentry PHP's 19 sensitive terms (KeyValueDataFilter), "cookie", which Sentry removes by name, and "nonce", for
     * X-WP-Nonce, WordPress's name for what Sentry calls csrf. Substrings, as Sentry matches them: "sid" inside another
     * word redacts too, the safe side.
     */
    public const array SENSITIVE_HEADERS = [
        'auth', 'token', 'secret', 'password', 'passwd', 'pwd', 'key', 'jwt', 'bearer', 'sso', 'saml', 'csrf', 'xsrf',
        'credentials', 'session', 'sid', 'identity', 'remember', 'signature', 'cookie', 'nonce',
    ];

    /** The key prefix of a captured request header, the semantic conventions' http.request.header.<key>. */
    private const string HEADER_PREFIX = 'http.request.header.';

    /** The keys of a statement's parameters, one per parameter, dropped with the statement. */
    private const array DROPPED_PREFIXES = ['db.query.parameter.', 'db.operation.parameter.'];

    /**
     * Redacted as HttpCollector writes url.full: the credentials and the query-string values; a value the redactor
     * cannot parse becomes REDACTED, one that is no string is dropped.
     */
    private const array URL_KEYS = ['url.full' => true, 'url.original' => true, 'http.url' => true];

    /**
     * Through the message rule, as the package's own messages: dropped when it leaves nothing (messages off) or when
     * the value is no string.
     */
    private const array MESSAGE_KEYS = ['exception.message' => true];

    /**
     * How createFromContext() encodes a value the model refuses: Monolog's Utils::DEFAULT_JSON_FLAGS, written out since
     * the PSR-3 logger has no Monolog. Partial output: what the encoder cannot write takes its own place (0, null) and
     * leaves the rest. Invalid UTF-8 substituted, as the package's converters do, where cboxdk's flags write null for a
     * string with one bad byte; characters and slashes unescaped, so the cut keeps text rather than escapes.
     */
    private const int DEFAULT_JSON_FLAGS = \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PARTIAL_OUTPUT_ON_ERROR;

    public function __construct(
        private ExceptionMessageSanitizer $sanitizer = new ExceptionMessageSanitizer(),
        private UrlRedactor $redactor = new UrlRedactor(),
    ) {
    }

    /** @param array<mixed> $values */
    public function create(array $values): Attributes
    {
        $supported = [];
        $original = null;
        $cut = '';
        foreach ($values as $key => $value) {
            if (isset(self::DROPPED_KEYS[$key]) || !Attributes::supports($key, $value) || $this->hasDroppedPrefix($key)) {
                continue;
            }
            $value = $this->sanitize($key, $value);
            if ($value === null) {
                continue;
            }
            // Inline: a scalar or a short string, the usual value, costs no call.
            if (\is_string($value) && \strlen($value) > self::ATTRIBUTE_VALUE_LENGTH_LIMIT) {
                $value = $this->truncate($value, $original, $cut);
            } elseif (\is_array($value)) {
                $value = $this->cut($value, $original, $cut);
            }
            $supported[$key] = $value;
            if (\count($supported) === self::ATTRIBUTE_COUNT_LIMIT) {
                break;
            }
        }

        return Attributes::create($supported);
    }

    /**
     * The context of a log record the site gives, whichever place it came from (the PSR-3 logger, the Monolog handler,
     * the wp_observability/log action): create()'s rule, except that a value the model refuses under a key it takes is
     * kept as its JSON text, the rule of cboxdk's Monolog handler. Per entry, in order: a dropped or refused key, or
     * null, is skipped and nothing of the value runs; a value the model supports is kept as create() keeps it; anything
     * else (a map, a nested or mixed list, an object, a resource) is encoded with Monolog's flags, partial output
     * included, then goes through the key rules (a JSON text under a URL key is REDACTED) and the cut like any text.
     * Nothing is encoded past the ATTRIBUTE_COUNT_LIMIT-th entry kept. Nothing is redacted inside a nested value: an
     * object writes its public properties, a nested array is written whole within the cut.
     *
     * @param array<mixed> $context
     */
    public function createFromContext(array $context): Attributes
    {
        $supported = [];
        $original = null;
        $cut = '';
        foreach ($context as $key => $value) {
            $isSupported = Attributes::supports($key, $value);
            // For a refused value, its key alone, before anything of the value runs: true is a value the model takes.
            if (isset(self::DROPPED_KEYS[$key]) || $value === null || (!$isSupported && !Attributes::supports($key, true)) || $this->hasDroppedPrefix($key)) {
                continue;
            }
            $value = $this->sanitize($key, $isSupported ? $value : $this->toJson($value));
            if ($value === null) {
                continue;
            }
            if (\is_string($value) && \strlen($value) > self::ATTRIBUTE_VALUE_LENGTH_LIMIT) {
                $value = $this->truncate($value, $original, $cut);
            } elseif (\is_array($value)) {
                $value = $this->cut($value, $original, $cut);
            }
            $supported[$key] = $value;
            if (\count($supported) === self::ATTRIBUTE_COUNT_LIMIT) {
                break;
            }
        }

        return Attributes::create($supported);
    }

    /**
     * The request headers the site lists, as the root span carries them: http.request.header.<name>, the name in lower
     * case with its hyphens, the value a list of one string, what PHP received (a header sent twice arrives as one).
     * A name holding a SENSITIVE_HEADERS term gives ["REDACTED"], whatever its value: the header was there and nothing
     * else leaves. Referer is a URL and goes through UrlRedactor::redact(), as url.full does, without its fragment and
     * only up to ExceptionMessageSanitizer::MAX_INPUT_LENGTH bytes (REDACTED past them). Every other value leaves as
     * received, cut at ATTRIBUTE_VALUE_LENGTH_LIMIT bytes on a character boundary; invalid UTF-8 is the converters' to
     * substitute. An empty name, an empty value or one that is no string writes nothing; the first ATTRIBUTE_COUNT_LIMIT
     * headers written are kept.
     *
     * @param array<mixed> $headers name => value
     */
    public function createFromHeaders(array $headers): Attributes
    {
        $attributes = [];
        foreach ($headers as $name => $value) {
            // An all-digit name ("123", a valid header name) is an int key of PHP's array.
            $name = \strtolower((string) $name);
            if ($name === '' || !\is_string($value) || $value === '') {
                continue;
            }
            $attributes[self::HEADER_PREFIX . $name] = [$this->sanitizeHeader($name, $value)];
            if (\count($attributes) === self::ATTRIBUTE_COUNT_LIMIT) {
                break;
            }
        }

        return Attributes::create($attributes);
    }

    private function sanitizeHeader(string $name, string $value): string
    {
        foreach (self::SENSITIVE_HEADERS as $term) {
            if (\str_contains($name, $term)) {
                return UrlRedactor::REDACTED;
            }
        }
        if ($name === 'referer') {
            $value = $this->redactReferer($value);
        }

        return ExceptionMessageSanitizer::truncate($value, self::ATTRIBUTE_VALUE_LENGTH_LIMIT);
    }

    /**
     * Any visitor writes the Referer: one longer than the bytes the message rule reads is REDACTED unread, so the redactor
     * never parses a megabyte, and never a cut one either (cut before its "@", "https://user:12345" reads as a host and a
     * port). A fragment, which no browser sends, is cut at its first "#" before the rest is redacted, as
     * UrlRedactor::redactMessage() drops it.
     */
    private function redactReferer(string $value): string
    {
        if (\strlen($value) > ExceptionMessageSanitizer::MAX_INPUT_LENGTH) {
            return UrlRedactor::REDACTED;
        }

        return $this->redactor->redact(\explode('#', $value, 2)[0]);
    }

    /**
     * A value as JSON text: json_encode() with Monolog's flags, the whole value, before any cut. The code of the site it
     * may run (a jsonSerialize(), on PHP 8.4 and later a property's get hook or a lazy object's initializer) is caught
     * here, whatever it throws: the entry is then the type of the value given (a class, "array" for a thrower inside an
     * array), and nothing is logged. A false from json_encode() gives the type too, as cboxdk's line does; with partial
     * output no value probed returns one (a unit enum is 0, a resource null). After Monolog's NormalizerFormatter::toJson().
     */
    private function toJson(mixed $value): string
    {
        try {
            $json = \json_encode($value, self::DEFAULT_JSON_FLAGS);
        } catch (\Throwable) { // @phpstan-ignore catch.neverThrown (json_encode() runs the value's own code, which may throw: jsonSerialize(), a get hook, a lazy initializer)
            return \get_debug_type($value);
        }

        return $json === false ? \get_debug_type($value) : $json;
    }

    private function hasDroppedPrefix(string $key): bool
    {
        foreach (self::DROPPED_PREFIXES as $prefix) {
            if (\str_starts_with($key, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The value as it may leave the host, null when it may not.
     *
     * @template T of string|int|float|bool|list<string>|list<int>|list<float>|list<bool>
     * @param T $value
     * @return T|string|null
     */
    private function sanitize(string $key, string|int|float|bool|array $value): string|int|float|bool|array|null
    {
        if (isset(self::URL_KEYS[$key])) {
            return \is_string($value) ? $this->redactor->redact($value) : null;
        }
        if (isset(self::MESSAGE_KEYS[$key])) {
            $message = \is_string($value) ? $this->sanitizer->sanitize($value) : '';

            return $message === '' ? null : $message;
        }

        return $value;
    }

    /**
     * The list within the length limits, its first items and their strings cut; the list itself, not a copy, when
     * nothing is cut. Lists of other values than strings are only shortened.
     *
     * @param list<string>|list<int>|list<float>|list<bool> $value
     * @return array<int, string|int|float|bool>
     */
    private function cut(array $value, ?string &$original, string &$cut): array
    {
        if (\count($value) > self::ATTRIBUTE_LIST_LENGTH_LIMIT) {
            $value = \array_slice($value, 0, self::ATTRIBUTE_LIST_LENGTH_LIMIT);
        }
        foreach ($value as $index => $item) {
            if (\is_string($item) && \strlen($item) > self::ATTRIBUTE_VALUE_LENGTH_LIMIT) {
                $value[$index] = $this->truncate($item, $original, $cut);
            }
        }

        return $value;
    }

    /**
     * A string longer than ATTRIBUTE_VALUE_LENGTH_LIMIT bytes, cut through ExceptionMessageSanitizer::truncate(). The
     * last string this call of create() cut, and its cut, are kept: the same string given again, under the next key or in
     * the next item of a list, gets that cut back, so a list whose slots hold one long string keeps one copy, as the
     * caller's array did, not 128. The comparison is the same string's identity, read in constant time; only two
     * distinct strings of one length read their common start.
     *
     * @param ?string $original the last string cut, null before the first
     * @param-out string $original
     */
    private function truncate(string $value, ?string &$original, string &$cut): string
    {
        if ($value !== $original) {
            $original = $value;
            $cut = ExceptionMessageSanitizer::truncate($value, self::ATTRIBUTE_VALUE_LENGTH_LIMIT);
        }

        return $cut;
    }
}
