<?php

declare(strict_types=1);

namespace n5s\WpObservability\Trace;

/**
 * A W3C tracestate value, the vendors' entries that travel beside traceparent: read from an incoming value and
 * forwarded (W3C Trace Context §3.5), never written to by the package. Validated as the OTel API's
 * TraceState parses it: a comma-separated list of key=value members under the W3C grammar, blank members and the
 * spaces and tabs around a member skipped, the first of a duplicated key kept, 32 distinct keys at most, and the whole
 * value dropped when one member is malformed. Then, and only then, the members are truncated to MAX_COMBINED_LENGTH
 * characters, so what a client sends cannot grow every outgoing call of its request. Tolerant like SpanContext:
 * anything unusable yields null, never an exception, because the value comes from the network. The grammar admits
 * printable ASCII only, so a kept value cannot carry a line break into an outgoing header.
 */
final readonly class TraceState
{
    /** W3C's limit on list members, the OTel API's MAX_LIST_MEMBERS. */
    public const int MAX_LIST_MEMBERS = 32;

    /** W3C's length a vendor propagates at least, the OTel API's MAX_COMBINED_LENGTH: the value forwarded is cut to it. */
    public const int MAX_COMBINED_LENGTH = 512;

    private const string KEY_CHARACTERS = '[_0-9a-z\-*\/]';

    // \z, not $: PCRE's $ also matches before a final line break, which the API's patterns let through.
    private const string KEY_PATTERN = '/^(?:[a-z]' . self::KEY_CHARACTERS . '{0,255}|[a-z0-9]' . self::KEY_CHARACTERS . '{0,240}@[a-z]' . self::KEY_CHARACTERS . '{0,13})\z/';

    private const string VALUE_PATTERN = '/^[ -+\--<>-~]{0,255}[!-+\--<>-~]\z/';

    private function __construct(private string $value)
    {
    }

    /** Null when the value holds no member, or when one member is malformed. */
    public static function fromString(string $value): ?self
    {
        $members = [];
        foreach (\explode(',', $value) as $member) {
            $member = \trim($member, " \t");
            if ($member === '') {
                continue;
            }
            // A member without "=", or with a second one, which the value's grammar refuses.
            $pair = \explode('=', $member);
            if (\count($pair) !== 2) {
                return null;
            }
            [$key, $memberValue] = $pair;
            if (isset($members[$key])) {
                // The first of a duplicated key is kept, its later values still have to be valid.
                if (\preg_match(self::VALUE_PATTERN, $memberValue) !== 1) {
                    return null;
                }

                continue;
            }
            if (\count($members) >= self::MAX_LIST_MEMBERS || \preg_match(self::KEY_PATTERN, $key) !== 1 || \preg_match(self::VALUE_PATTERN, $memberValue) !== 1) {
                return null;
            }
            $members[$key] = $key . '=' . $memberValue;
        }
        $members = self::truncate($members);

        return $members === [] ? null : new self(\implode(',', $members));
    }

    /**
     * W3C Trace Context §3.3.1.5, as the OTel API's toString($limit) applies it: while the joined members hold more
     * than MAX_COMBINED_LENGTH characters, whole members are removed, those over 128 characters first, then any,
     * each time starting from the end. The members left keep their order.
     *
     * @param array<string, string> $members key => "key=value"
     *
     * @return array<string, string>
     */
    private static function truncate(array $members): array
    {
        $length = \strlen(\implode(',', $members));
        if ($length <= self::MAX_COMBINED_LENGTH) {
            return $members;
        }
        foreach ([128, 0] as $threshold) {
            foreach (\array_reverse(\array_keys($members)) as $key) {
                $memberLength = \strlen($members[$key]);
                if ($memberLength <= $threshold) {
                    continue;
                }
                unset($members[$key]);
                // The member and one comma; the last member has none, an overcount only once nothing is left.
                $length -= $memberLength + 1;
                if ($length <= self::MAX_COMBINED_LENGTH) {
                    return $members;
                }
            }
        }

        return $members;
    }

    /** The members kept, in order, joined by commas without spaces: the OTel API's toString(). */
    public function toString(): string
    {
        return $this->value;
    }
}
