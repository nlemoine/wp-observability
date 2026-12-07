<?php

declare(strict_types=1);

namespace n5s\WpObservability\Transaction;

/**
 * http.route from the rewrite rule WordPress matched: each capture group is replaced in the request
 * path by {query variable}, the variable being read from the rule's target ("$matches[N]"), not from
 * the order of matched_query (wp-sentry's unverified assumption).
 *
 * Bounded by construction: the text left between the placeholders must come from the rule itself and
 * hold only the characters [A-Za-z0-9._~%/-].
 * WordPress builds attachment rules with the permalink captures stripped ("[^/]+/attachment/([^/]+)/?$"),
 * so matched text outside a group can be chosen by the client; such a route is null, never a new value.
 *
 * fromRestRoute() does the same for a registered REST route, whose named groups become placeholders.
 */
final class HttpRoute
{
    /**
     * The rule is compiled as "#^{$matchedRule}#", exactly like WP::parse_request(), so a rule WordPress
     * matched always compiles here. Any other invalid pattern makes preg_match() emit a warning and the
     * result is null; this pure function does not validate patterns.
     *
     * @param string $requestPath $wp->request, which WordPress trims of its slashes
     * @param string $matchedRule $wp->matched_rule
     * @param string $target the rule's target, $wp_rewrite->wp_rewrite_rules()[$matchedRule]
     */
    public static function fromMatchedRule(string $requestPath, string $matchedRule, string $target): ?string
    {
        if (\preg_match('#^' . $matchedRule . '#', $requestPath, $matches, \PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $variables = self::variablesByGroup($target);
        // Groups that took part in the match and map to a query variable, as [offset, length, variable].
        // A group mapped to no variable stays literal and goes through the same check as any other text.
        $groups = [];
        foreach ($matches as $group => [$value, $offset]) {
            if ($group > 0 && $offset >= 0 && isset($variables[$group])) {
                $groups[] = [$offset, \strlen($value), $variables[$group]];
            }
        }
        // By offset, not by group number: a lookahead can capture to the right of a later group.
        \usort($groups, static fn (array $left, array $right): int => [$left[0], $left[1]] <=> [$right[0], $right[1]]);

        // The rule read without its escapes and group brackets (the brackets the way WordPress strips them
        // from attachment rules), so a group mapped to no variable but spelled out in the rule,
        // "(robots)\.txt$", still passes.
        $rule = \str_replace(['\\', '(', ')'], '', $matchedRule);
        $route = '';
        $position = 0;
        foreach ($groups as [$offset, $length, $variable]) {
            // Nested or overlapping groups have no single place in the route.
            if ($offset < $position) {
                return null;
            }
            $literal = \substr($requestPath, $position, $offset - $position);
            if (!self::isLiteral($literal, $rule)) {
                return null;
            }
            $route .= $literal . '{' . $variable . '}';
            $position = $offset + $length;
        }
        $literal = \substr($requestPath, $position);
        if (!self::isLiteral($literal, $rule)) {
            return null;
        }

        return '/' . $route . $literal;
    }

    /**
     * http.route from a registered REST route (WP_REST_Response::get_matched_route(), the $route argument of
     * rest_dispatch_request): each top-level named group "(?P<name>…)" or "(?<name>…)" becomes "{name}",
     * nested groups included; everything else is copied as it is, so an unnamed group keeps its regex text
     * (rare, and bounded by the registration). Bounded by construction: the client's path never enters it.
     * For a non-empty route; callers skip the empty route of an unmatched request.
     */
    public static function fromRestRoute(string $route): string
    {
        $result = '';
        $length = \strlen($route);
        $i = 0;
        while ($i < $length) {
            $token = self::token($route, $i);
            $name = null;
            if ($token === '(') {
                $end = self::groupEnd($route, $i);
                if ($end === null) {
                    return $result . \substr($route, $i); // an unclosed group is copied as it is
                }
                $token = \substr($route, $i, $end - $i + 1); // the whole top-level group, nested groups included
                $name = self::groupName($route, $i);
            }
            $result .= $name === null ? $token : '{' . $name . '}';
            $i += \strlen($token);
        }

        return $result;
    }

    /**
     * Text the route can keep as it is: spelled out in the rule and made of path characters only. A
     * substring of the rule alone is not enough: "+/" and "]+/" are substrings of "[^/]+/", the regex
     * fragment of every rule with stripped captures, and a client can send them as a path segment.
     */
    private static function isLiteral(string $text, string $rule): bool
    {
        return \str_contains($rule, $text) && \preg_match('#^[A-Za-z0-9._~%/-]*\z#', $text) === 1;
    }

    /** @return array<int, string> group number => query variable */
    private static function variablesByGroup(string $target): array
    {
        \preg_match_all('/([a-zA-Z0-9_-]+)=\$matches\[(\d+)\]/', $target, $pairs, \PREG_SET_ORDER);
        $variables = [];
        foreach ($pairs as [, $variable, $group]) {
            $variables[(int) $group] = $variable;
        }

        return $variables;
    }

    /** The regex unit at $offset: an escaped character with its backslash, a whole character class, or one character. */
    private static function token(string $route, int $offset): string
    {
        $char = $route[$offset];
        if ($char === '\\') {
            return \substr($route, $offset, 2);
        }
        if ($char === '[') {
            return \substr($route, $offset, self::classEnd($route, $offset) - $offset + 1);
        }

        return $char;
    }

    /** The offset of the ")" closing the group opened at $open, read by token; null when it never closes. */
    private static function groupEnd(string $route, int $open): ?int
    {
        $length = \strlen($route);
        $depth = 0;
        $i = $open;
        while ($i < $length) {
            $token = self::token($route, $i);
            $depth += match ($token) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };
            if ($depth === 0) {
                return $i;
            }
            $i += \strlen($token);
        }

        return null;
    }

    /** The offset of the "]" closing the character class opened at $open; the last offset when it never closes. */
    private static function classEnd(string $route, int $open): int
    {
        $length = \strlen($route);
        $i = $open + 1;
        if ($i < $length && $route[$i] === '^') {
            ++$i;
        }
        if ($i < $length && $route[$i] === ']') {
            ++$i; // a "]" right after the opening is a literal member of the class
        }
        for (; $i < $length; ++$i) {
            if ($route[$i] === '\\') {
                ++$i;
                continue;
            }
            if ($route[$i] === ']') {
                return $i;
            }
        }

        return $length - 1;
    }

    private static function groupName(string $route, int $open): ?string
    {
        return \preg_match('/\G\(\?P?<([A-Za-z_][A-Za-z0-9_]*)>/', $route, $matches, 0, $open) === 1 ? $matches[1] : null;
    }
}
