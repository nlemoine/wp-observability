<?php

declare(strict_types=1);

namespace n5s\WpObservability\Database;

/**
 * The exported form of a SQL query, after OTel Java's SqlStatementSanitizer: literals become "?", comments go,
 * "IN (?, ?)" folds to "IN (?)", so the text keeps the shape of a query and never its values, which WordPress
 * interpolates through $wpdb->prepare() (emails, password hashes, option values, session tokens). The same scan
 * reads the operations and the tables for db.query.summary, the OTel conventions' "operation and target" summary.
 * Quoted strings, backticks and comments are skipped the way Traceway's SqlOperationExtractor (MIT) does.
 */
final class SqlStatementSanitizer
{
    public const int MAX_TEXT_LENGTH = 2000;

    public const int MAX_SUMMARY_LENGTH = 255;

    /**
     * One alternative per token kind, in priority order: comments, literals and backticked names before words, so
     * "x'00'" is a literal and nothing inside a string is read; words before numbers, so the digits of
     * "wp_2_posts" stay in the identifier. Possessive quantifiers keep long strings from exhausting PCRE's stack.
     * An unterminated string or backticked name runs to the end, a trailing backslash included, and is a literal, so
     * nothing after it is kept; X'…' and B'…' are read like strings, to their closing quote. "--" opens a comment
     * before whitespace or a control character, as in MySQL. Executable comments and optimizer hints ("/*!", MariaDB's
     * "/*M!", "/*+") are code on some servers and in some places only, plain comments elsewhere: one holding a quote,
     * a backtick, "#" or "--" before its first end may open a string that swallows that end, so it is a literal that
     * runs to the end of the query, under both readings; any other is removed like a comment, its content with it.
     * A backticked name may be qualified, like a bare one ("`wp`.`wp_posts`").
     */
    private const string TOKEN = <<<'REGEX'
        ~
          (?<comment>/\*(?!(?:[!+]|M!)(?:[^*'"`\#-]++|\*(?!/)|-(?!-))*+(?:['"`\#]|--)).*?(?:\*/|\z)|(?:--(?=[\s\x00-\x1f\x7f]|\z)|\#)[^\n]*)
        | (?<literal>'(?:[^'\\]++|\\.?|'')*+(?:'|\z)|"(?:[^"\\]++|\\.?|"")*+(?:"|\z)|`(?:[^`]++|``)*+\z|\b0(?:x[0-9a-f]+|b[01]+)\b|\b[xb]'(?:[^'\\]++|\\.?|'')*+(?:'|\z)|/\*(?:[!+]|M!).*+)
        | (?<identifier>`(?:[^`]++|``)*+`(?:\.(?:[a-z0-9_$]+|`(?:[^`]++|``)*+`))*+)
        | (?<word>[a-z_$][a-z0-9_$]*(?:\.(?:[a-z0-9_$]+|`(?:[^`]++|``)*+`))*)
        | (?<number>(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?)
        | (?<other>\s+|.)
        ~isx
        REGEX;

    /** Operations kept in the summary wherever they appear (subqueries, INSERT … SELECT); any first word is kept. */
    private const string SELECT = 'SELECT';

    /**
     * Words after which the next name is a table. UPDATE only as the first word, where it opens a table list like
     * FROM's (ON DUPLICATE KEY UPDATE names a column); USING only in a DELETE, where it lists the tables.
     */
    private const array TABLE_KEYWORDS = ['FROM', 'JOIN', 'INTO', 'TABLE'];

    /** Modifiers that may stand between a table keyword and the table. */
    private const array MODIFIERS = ['IF', 'NOT', 'EXISTS', 'IGNORE', 'LOW_PRIORITY', 'DELAYED', 'HIGH_PRIORITY', 'QUICK', 'ONLY'];

    /** Clauses that end a FROM list: after them a comma no longer introduces a table. */
    private const array CLAUSES = ['WHERE', 'ON', 'USING', 'GROUP', 'ORDER', 'LIMIT', 'HAVING', 'SET', 'VALUES', 'UNION', 'FOR', 'WINDOW'];

    /** The brackets whose enclosing state is kept; deeper ones restore "no table expected" when they close. */
    private const int MAX_DEPTH = 32;

    private ?string $operation = null;

    /** The operations and tables in order of appearance, joined by spaces, up to the first one that does not fit. */
    private string $summary = '';

    private bool $isSummaryFull = false;

    /** @var list<string> the tables in the summary, so that each enters it once */
    private array $tables = [];

    /** The first table: the collection name, unless another one follows. */
    private ?string $firstTable = null;

    private bool $hasOtherTables = false;

    private bool $isExpectingTable = false;

    private bool $isInFromList = false;

    /** The open brackets, however deep. */
    private int $depth = 0;

    /**
     * Whether a FROM list was open outside each of the first MAX_DEPTH open brackets, one bit per bracket, the
     * innermost lowest: an int, so that a query of a hundred thousand brackets costs no more memory than one.
     */
    private int $brackets = 0;

    /**
     * One pass: each token is rendered and read as PCRE finds it, never kept, and the summary stops growing once full,
     * so the cost follows the query's length, not its token count (a bulk INSERT has hundreds of thousands, and running
     * out of memory is a fatal error). When PCRE fails, nothing is exported, so no raw value leaks.
     */
    public function sanitize(string $sql): SqlStatementInfo
    {
        $this->reset();
        $text = \preg_replace_callback(self::TOKEN, $this->token(...), $sql, flags: \PREG_UNMATCHED_AS_NULL);
        if ($text === null) {
            $this->reset();
            $text = '';
        }

        return new SqlStatementInfo(
            $this->truncate(\trim($this->fold($text))),
            $this->summary,
            $this->operation,
            $this->collectionName(),
        );
    }

    /** The table the statement reads or writes, when it names a single one. */
    private function collectionName(): ?string
    {
        return $this->hasOtherTables ? null : $this->firstTable;
    }

    private function reset(): void
    {
        $this->operation = null;
        $this->summary = '';
        $this->isSummaryFull = false;
        $this->tables = [];
        $this->firstTable = null;
        $this->hasOtherTables = false;
        $this->isExpectingTable = false;
        $this->isInFromList = false;
        $this->depth = 0;
        $this->brackets = 0;
    }

    /**
     * What the text keeps of a token: nothing for a comment, "?" for a value, the token itself otherwise, read on the
     * way for the summary.
     *
     * @param array<int|string, ?string> $match
     */
    private function token(array $match): string
    {
        if (isset($match['comment'])) {
            return '';
        }
        if (isset($match['literal']) || isset($match['number'])) {
            return '?';
        }
        if (isset($match['word'])) {
            $this->word($match['word']);
        }
        if (isset($match['identifier'])) {
            $this->table($match['identifier']);
        }
        if (isset($match['other'])) {
            $this->symbol(\trim($match['other']));
        }

        return $match[0] ?? '';
    }

    /** Possessive, so a list of tens of thousands of placeholders does not exhaust PCRE's JIT stack. */
    private function fold(string $text): string
    {
        return \preg_replace('~\bIN\s*\(\s*\?(?:\s*,\s*\?)*+\s*\)~i', 'IN (?)', $text) ?? $text;
    }

    /** At most MAX_TEXT_LENGTH characters, never a split UTF-8 sequence; invalid UTF-8 is cut on bytes, the OTLP converter substitutes it. */
    private function truncate(string $text): string
    {
        if (\strlen($text) <= self::MAX_TEXT_LENGTH) {
            return $text;
        }
        if (\preg_match('/\A.{0,' . self::MAX_TEXT_LENGTH . '}/su', $text, $match) === 1) {
            return $match[0];
        }

        return \substr($text, 0, self::MAX_TEXT_LENGTH);
    }

    private function word(string $value): void
    {
        $word = \strtoupper($value);
        if ($this->operation === null) {
            $this->operation = $word;
            $this->addPart($word);
            // "UPDATE wp_posts p, wp_postmeta m SET …": the list runs to SET.
            $this->isExpectingTable = $word === 'UPDATE';
            $this->isInFromList = $this->isExpectingTable;

            return;
        }
        if ($this->isExpectingTable && !\in_array($word, self::MODIFIERS, true)) {
            $this->table($value);

            return;
        }
        if ($word === self::SELECT) {
            $this->addPart($word);

            return;
        }
        // "DELETE FROM t1 USING t1, t2": a join's USING is followed by a bracket, which expects no table.
        $isList = $word === 'FROM' || ($word === 'USING' && $this->operation === 'DELETE');
        if ($isList || \in_array($word, self::TABLE_KEYWORDS, true)) {
            $this->isExpectingTable = true;
            $this->isInFromList = $isList;

            return;
        }
        if (\in_array($word, self::CLAUSES, true)) {
            $this->isInFromList = false;
        }
    }

    /** A name is a table only where one is expected; each table enters the summary once. */
    private function table(string $value): void
    {
        if (!$this->isExpectingTable) {
            return;
        }
        $this->isExpectingTable = false;
        $table = \str_replace('`', '', $value);
        $this->firstTable ??= $table;
        if ($table !== $this->firstTable) {
            $this->hasOtherTables = true;
        }
        if ($this->isSummaryFull || \in_array($table, $this->tables, true)) {
            return;
        }
        $this->tables[] = $table;
        $this->addPart($table);
    }

    private function symbol(string $value): void
    {
        if ($value === ',') {
            $this->isExpectingTable = $this->isInFromList;

            return;
        }
        if ($value === '(') {
            // A derived table, a subquery, a function's arguments or a column list: it takes the place of an expected
            // table, and the FROM list it may open ends with it.
            if ($this->depth < self::MAX_DEPTH) {
                $this->brackets = ($this->brackets << 1) | ($this->isInFromList ? 1 : 0);
            }
            ++$this->depth;
            $this->isExpectingTable = false;
            $this->isInFromList = false;

            return;
        }
        if ($value === ')' && $this->depth > 0) {
            // What follows a bracket is an alias or a clause, never a table; the enclosing FROM list goes on.
            --$this->depth;
            $this->isExpectingTable = false;
            $this->isInFromList = false;
            if ($this->depth < self::MAX_DEPTH) {
                $this->isInFromList = ($this->brackets & 1) === 1;
                $this->brackets >>= 1;
            }
        }
    }

    /** Stops the summary before MAX_SUMMARY_LENGTH on a part boundary: after the first part that does not fit, none is added. */
    private function addPart(string $part): void
    {
        if ($this->isSummaryFull) {
            return;
        }
        $summary = $this->summary === '' ? $part : $this->summary . ' ' . $part;
        if (\strlen($summary) > self::MAX_SUMMARY_LENGTH) {
            $this->isSummaryFull = true;

            return;
        }
        $this->summary = $summary;
    }
}
