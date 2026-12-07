<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Database;

use n5s\WpObservability\Database\SqlStatementInfo;
use n5s\WpObservability\Database\SqlStatementSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SqlStatementSanitizerTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, ?string, ?string}> SQL, text, summary, operation, single table */
    public static function queries(): iterable
    {
        yield 'an option' => [
            "SELECT option_value FROM wp_options WHERE option_name = 'siteurl' LIMIT 1",
            'SELECT option_value FROM wp_options WHERE option_name = ? LIMIT ?',
            'SELECT wp_options', 'SELECT', 'wp_options',
        ];
        yield 'alloptions, IN folded' => [
            "SELECT option_name, option_value FROM wp_options WHERE autoload IN ( 'yes', 'on', 'auto-on', 'auto' )",
            'SELECT option_name, option_value FROM wp_options WHERE autoload IN (?)',
            'SELECT wp_options', 'SELECT', 'wp_options',
        ];
        yield 'the main WP_Query, every table in order' => [
            "SELECT SQL_CALC_FOUND_ROWS  wp_posts.ID FROM wp_posts  LEFT JOIN wp_postmeta ON ( wp_posts.ID = wp_postmeta.post_id AND wp_postmeta.meta_key = '_thumbnail_id' ) WHERE 1=1  AND ((wp_posts.post_type = 'post' AND (wp_posts.post_status = 'publish'))) ORDER BY wp_posts.post_date DESC LIMIT 0, 10",
            'SELECT SQL_CALC_FOUND_ROWS  wp_posts.ID FROM wp_posts  LEFT JOIN wp_postmeta ON ( wp_posts.ID = wp_postmeta.post_id AND wp_postmeta.meta_key = ? ) WHERE ?=?  AND ((wp_posts.post_type = ? AND (wp_posts.post_status = ?))) ORDER BY wp_posts.post_date DESC LIMIT ?, ?',
            'SELECT wp_posts wp_postmeta', 'SELECT', null,
        ];
        yield 'escapes, and an UPDATE that names a column' => [
            "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('a\\'b', 'it''s', 'on') ON DUPLICATE KEY UPDATE option_name = VALUES(option_name)",
            'INSERT INTO wp_options (option_name, option_value, autoload) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE option_name = VALUES(option_name)',
            'INSERT wp_options', 'INSERT', 'wp_options',
        ];
        yield 'comments removed' => [
            'SELECT /* secret 42 */ ID FROM wp_posts WHERE ID = 7 # note',
            'SELECT  ID FROM wp_posts WHERE ID = ?',
            'SELECT wp_posts', 'SELECT', 'wp_posts',
        ];
        yield 'digits in identifiers, hexadecimal and exponents' => [
            "SELECT * FROM wp_2_posts t1 WHERE t1.post_parent = 0x1F AND t1.guid = X'00ff' AND t1.menu_order = -3.5e2",
            'SELECT * FROM wp_2_posts t1 WHERE t1.post_parent = ? AND t1.guid = ? AND t1.menu_order = -?',
            'SELECT wp_2_posts', 'SELECT', 'wp_2_posts',
        ];
        yield 'backticks and a double-quoted string' => [
            'SELECT `option_value` FROM `wp_options` WHERE `option_name` = "siteurl"',
            'SELECT `option_value` FROM `wp_options` WHERE `option_name` = ?',
            'SELECT wp_options', 'SELECT', 'wp_options',
        ];
        yield 'a subquery' => [
            'SELECT ID FROM wp_posts WHERE ID NOT IN (SELECT object_id FROM wp_term_relationships WHERE term_taxonomy_id IN (3, 4))',
            'SELECT ID FROM wp_posts WHERE ID NOT IN (SELECT object_id FROM wp_term_relationships WHERE term_taxonomy_id IN (?))',
            'SELECT wp_posts SELECT wp_term_relationships', 'SELECT', null,
        ];
        yield 'a comma FROM list' => [
            "SELECT * FROM wp_users u, wp_usermeta m WHERE u.ID = m.user_id AND m.meta_value = 'x'",
            'SELECT * FROM wp_users u, wp_usermeta m WHERE u.ID = m.user_id AND m.meta_value = ?',
            'SELECT wp_users wp_usermeta', 'SELECT', null,
        ];
        yield 'a self join is one table' => [
            'SELECT m1.meta_value FROM wp_postmeta m1 JOIN wp_postmeta m2 ON m1.post_id = m2.post_id',
            'SELECT m1.meta_value FROM wp_postmeta m1 JOIN wp_postmeta m2 ON m1.post_id = m2.post_id',
            'SELECT wp_postmeta', 'SELECT', 'wp_postmeta',
        ];
        yield 'an UPDATE' => [
            "UPDATE wp_options SET option_value = 'sk_live_51H' WHERE option_name = 'stripe'",
            'UPDATE wp_options SET option_value = ? WHERE option_name = ?',
            'UPDATE wp_options', 'UPDATE', 'wp_options',
        ];
        yield 'a DELETE' => [
            'DELETE FROM wp_postmeta WHERE post_id = 12',
            'DELETE FROM wp_postmeta WHERE post_id = ?',
            'DELETE wp_postmeta', 'DELETE', 'wp_postmeta',
        ];
        yield 'a SHOW' => [
            'SHOW FULL COLUMNS FROM wp_posts',
            'SHOW FULL COLUMNS FROM wp_posts',
            'SHOW wp_posts', 'SHOW', 'wp_posts',
        ];
        yield 'a SET' => [
            "SET NAMES 'utf8mb4'",
            'SET NAMES ?',
            'SET', 'SET', null,
        ];
        yield 'an unterminated string' => [
            "SELECT 'abc",
            'SELECT ?',
            'SELECT', 'SELECT', null,
        ];
        yield 'an unterminated backtick, read to the end like a string' => [
            "SELECT `abc FROM wp_options WHERE option_name = 'secret' AND autoload = 1",
            'SELECT ?',
            'SELECT', 'SELECT', null,
        ];
        yield 'an unterminated string ending in a backslash' => [
            "UPDATE wp_options SET option_value = 'sent from host\\",
            'UPDATE wp_options SET option_value = ?',
            'UPDATE wp_options', 'UPDATE', 'wp_options',
        ];
        yield 'an unterminated double-quoted string ending in a backslash' => [
            'SELECT * FROM wp_users WHERE user_pass = "$P$Bx1\\',
            'SELECT * FROM wp_users WHERE user_pass = ?',
            'SELECT wp_users', 'SELECT', 'wp_users',
        ];
        yield 'a hexadecimal literal read to its closing quote' => [
            "SELECT * FROM wp_posts WHERE guid = X'zz 1234'",
            'SELECT * FROM wp_posts WHERE guid = ?',
            'SELECT wp_posts', 'SELECT', 'wp_posts',
        ];
        yield 'a bit-value literal read to its closing quote' => [
            "SELECT * FROM wp_posts WHERE guid = B'token'",
            'SELECT * FROM wp_posts WHERE guid = ?',
            'SELECT wp_posts', 'SELECT', 'wp_posts',
        ];
        yield 'an unterminated hexadecimal literal' => [
            "SELECT * FROM wp_posts WHERE guid = X'00ff token",
            'SELECT * FROM wp_posts WHERE guid = ?',
            'SELECT wp_posts', 'SELECT', 'wp_posts',
        ];
        yield 'a hexadecimal literal holding an escaped quote' => [
            "SELECT * FROM wp_posts WHERE guid = x'it\\'s token'",
            'SELECT * FROM wp_posts WHERE guid = ?',
            'SELECT wp_posts', 'SELECT', 'wp_posts',
        ];
        yield 'a bit-value literal holding escaped and doubled quotes' => [
            "SELECT * FROM wp_posts WHERE guid = b'\\'''token'",
            'SELECT * FROM wp_posts WHERE guid = ?',
            'SELECT wp_posts', 'SELECT', 'wp_posts',
        ];
        yield 'a bit-value literal whose escaped quote is not its end' => [
            "SELECT * FROM wp_posts WHERE guid = B'a\\' OR token'",
            'SELECT * FROM wp_posts WHERE guid = ?',
            'SELECT wp_posts', 'SELECT', 'wp_posts',
        ];
        yield 'a -- comment opened by a control character' => [
            "SELECT ID FROM wp_posts --\x01token",
            'SELECT ID FROM wp_posts',
            'SELECT wp_posts', 'SELECT', 'wp_posts',
        ];
        yield 'binary literals' => [
            "SELECT ID FROM wp_posts WHERE menu_order = 0b1010 OR menu_order = b'01'",
            'SELECT ID FROM wp_posts WHERE menu_order = ? OR menu_order = ?',
            'SELECT wp_posts', 'SELECT', 'wp_posts',
        ];
        yield 'lowercase keywords' => [
            "select option_value from wp_options where option_name = 'home'",
            'select option_value from wp_options where option_name = ?',
            'SELECT wp_options', 'SELECT', 'wp_options',
        ];
        yield 'a name before any keyword is no table' => [
            '`wp_options` = 1',
            '`wp_options` = ?',
            '', null, null,
        ];
        yield 'a table named like a clause keyword, in a comma FROM list' => [
            'SELECT * FROM window, wp_posts WHERE 1',
            'SELECT * FROM window, wp_posts WHERE ?',
            'SELECT window wp_posts', 'SELECT', null,
        ];
        yield 'a subquery whose FROM list ends with its bracket' => [
            "SELECT * FROM wp_posts WHERE ID NOT IN (SELECT post_id FROM wp_x) AND s IN ('a','b') ORDER BY post_date, ID",
            'SELECT * FROM wp_posts WHERE ID NOT IN (SELECT post_id FROM wp_x) AND s IN (?) ORDER BY post_date, ID',
            'SELECT wp_posts SELECT wp_x', 'SELECT', null,
        ];
        yield 'a scalar subquery on the same table, then a list' => [
            "SELECT * FROM wp_options WHERE option_id > (SELECT MIN(option_id) FROM wp_options) AND autoload IN ('yes', 'on') ORDER BY option_id",
            'SELECT * FROM wp_options WHERE option_id > (SELECT MIN(option_id) FROM wp_options) AND autoload IN (?) ORDER BY option_id',
            'SELECT wp_options SELECT', 'SELECT', 'wp_options',
        ];
        yield 'a subquery among the arguments of a function' => [
            'SELECT COALESCE((SELECT MAX(a) FROM t2), b) FROM t1',
            'SELECT COALESCE((SELECT MAX(a) FROM t2), b) FROM t1',
            'SELECT SELECT t2 t1', 'SELECT', null,
        ];
        yield 'a closing bracket without an opening one leaves the FROM list as it was' => [
            'SELECT * FROM t1), t2',
            'SELECT * FROM t1), t2',
            'SELECT t1 t2', 'SELECT', null,
        ];
        yield 'a table listed after a derived table whose subquery has a clause' => [
            'SELECT * FROM (SELECT a FROM t1 WHERE x = 1) d, t2',
            'SELECT * FROM (SELECT a FROM t1 WHERE x = ?) d, t2',
            'SELECT SELECT t1 t2', 'SELECT', null,
        ];
        yield 'an UPDATE of several tables' => [
            "UPDATE wp_posts p, wp_postmeta m SET p.post_status = 'x', m.meta_value = 'y' WHERE p.ID = m.post_id",
            'UPDATE wp_posts p, wp_postmeta m SET p.post_status = ?, m.meta_value = ? WHERE p.ID = m.post_id',
            'UPDATE wp_posts wp_postmeta', 'UPDATE', null,
        ];
        yield 'an UPDATE after ON DUPLICATE KEY lists columns' => [
            "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('a', 'b', 'on') ON DUPLICATE KEY UPDATE option_name = VALUES(option_name), option_value = VALUES(option_value), autoload = VALUES(autoload)",
            'INSERT INTO wp_options (option_name, option_value, autoload) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE option_name = VALUES(option_name), option_value = VALUES(option_value), autoload = VALUES(autoload)',
            'INSERT wp_options', 'INSERT', 'wp_options',
        ];
        yield 'a multiple-table DELETE naming its targets before FROM' => [
            'DELETE t1 FROM t1 JOIN t2 ON t1.id = t2.id WHERE t2.x = 1',
            'DELETE t1 FROM t1 JOIN t2 ON t1.id = t2.id WHERE t2.x = ?',
            'DELETE t1 t2', 'DELETE', null,
        ];
        yield 'a multiple-table DELETE listing its tables after USING' => [
            'DELETE FROM t1 USING t1, t2 WHERE t1.id = t2.id',
            'DELETE FROM t1 USING t1, t2 WHERE t1.id = t2.id',
            'DELETE t1 t2', 'DELETE', null,
        ];
        yield 'a join USING in a DELETE expects no table' => [
            'DELETE t1 FROM t1 JOIN t2 USING (id) WHERE t2.x = 1',
            'DELETE t1 FROM t1 JOIN t2 USING (id) WHERE t2.x = ?',
            'DELETE t1 t2', 'DELETE', null,
        ];
        yield 'a join USING in a SELECT lists no table' => [
            'SELECT * FROM t1 JOIN t2 USING (id) WHERE t2.x IN (1, 2)',
            'SELECT * FROM t1 JOIN t2 USING (id) WHERE t2.x IN (?)',
            'SELECT t1 t2', 'SELECT', null,
        ];
        yield 'a backticked qualified name' => [
            'SELECT * FROM `wp`.`wp_posts` WHERE ID = 1',
            'SELECT * FROM `wp`.`wp_posts` WHERE ID = ?',
            'SELECT wp.wp_posts', 'SELECT', 'wp.wp_posts',
        ];
        yield 'a qualified name, backticked in part' => [
            'SELECT * FROM `wp`.wp_posts JOIN wp.`wp_postmeta` ON 1',
            'SELECT * FROM `wp`.wp_posts JOIN wp.`wp_postmeta` ON ?',
            'SELECT wp.wp_posts wp.wp_postmeta', 'SELECT', null,
        ];
        yield 'an executable comment holding a string that holds a comment end hides the rest' => [
            "SELECT /*!50000 'x*/ bob@example.com' */ 1",
            'SELECT ?',
            'SELECT', 'SELECT', null,
        ];
        yield 'a MariaDB executable comment holding a string that holds a comment end hides the rest' => [
            "SELECT /*M!100100 'x*/ bob@example.com' */ 1",
            'SELECT ?',
            'SELECT', 'SELECT', null,
        ];
        yield 'an optimizer hint holding a string that holds a comment end hides the rest' => [
            "SELECT /*+ SET_VAR(optimizer_switch = 'x*/ bob@example.com') */ ID FROM wp_posts",
            'SELECT ?',
            'SELECT', 'SELECT', null,
        ];
        yield 'an apostrophe in a hint read as a plain comment hides the rest' => [
            "SELECT * FROM wp_users /*+ don't cache */ WHERE user_email = 'bob@example.com' AND user_pass = 'hash'",
            'SELECT * FROM wp_users ?',
            'SELECT wp_users', 'SELECT', 'wp_users',
        ];
        yield 'an apostrophe in a MariaDB comment read by MySQL hides the rest' => [
            "SELECT * FROM wp_users /*M! it's MariaDB only */ WHERE user_email = 'bob@example.com'",
            'SELECT * FROM wp_users ?',
            'SELECT wp_users', 'SELECT', 'wp_users',
        ];
        yield 'an apostrophe in an executable comment hides the rest' => [
            "SELECT * FROM wp_users /*! it's code */ WHERE user_email = 'bob@example.com'",
            'SELECT * FROM wp_users ?',
            'SELECT wp_users', 'SELECT', 'wp_users',
        ];
        yield 'a double quote in an executable comment hides the rest' => [
            "SELECT * FROM wp_users /*M! \"x */ WHERE user_email = 'bob@example.com'",
            'SELECT * FROM wp_users ?',
            'SELECT wp_users', 'SELECT', 'wp_users',
        ];
        yield 'a backtick in an executable comment hides the rest' => [
            "SELECT * FROM wp_users /*+ `x */ WHERE user_email = 'bob@example.com'",
            'SELECT * FROM wp_users ?',
            'SELECT wp_users', 'SELECT', 'wp_users',
        ];
        yield 'a # in an executable comment hides the rest' => [
            "SELECT * FROM wp_users /*! # x */ WHERE user_email = 'bob@example.com'",
            'SELECT * FROM wp_users ?',
            'SELECT wp_users', 'SELECT', 'wp_users',
        ];
        yield 'a -- in an executable comment hides the rest' => [
            "SELECT * FROM wp_users /*! --x */ WHERE user_email = 'bob@example.com'",
            'SELECT * FROM wp_users ?',
            'SELECT wp_users', 'SELECT', 'wp_users',
        ];
        yield 'an executable comment without quotes is removed, its content too' => [
            "SELECT /*+ NO_ICP(t-1) bob@example.com */ ID FROM wp_posts WHERE post_title = 'x'",
            'SELECT  ID FROM wp_posts WHERE post_title = ?',
            'SELECT wp_posts', 'SELECT', 'wp_posts',
        ];
        yield 'a WP_Query meta_query' => [
            "SELECT SQL_CALC_FOUND_ROWS wp_posts.ID FROM wp_posts INNER JOIN wp_postmeta ON ( wp_posts.ID = wp_postmeta.post_id ) WHERE 1=1 AND ( ( wp_postmeta.meta_key = 'color' AND wp_postmeta.meta_value = 'blue' ) ) AND wp_posts.post_type = 'post' GROUP BY wp_posts.ID ORDER BY wp_posts.post_date DESC LIMIT 0, 10",
            'SELECT SQL_CALC_FOUND_ROWS wp_posts.ID FROM wp_posts INNER JOIN wp_postmeta ON ( wp_posts.ID = wp_postmeta.post_id ) WHERE ?=? AND ( ( wp_postmeta.meta_key = ? AND wp_postmeta.meta_value = ? ) ) AND wp_posts.post_type = ? GROUP BY wp_posts.ID ORDER BY wp_posts.post_date DESC LIMIT ?, ?',
            'SELECT wp_posts wp_postmeta', 'SELECT', null,
        ];
        // delete_expired_transients(), as wpdb::prepare() interpolates it: esc_like() and the escaping double the backslashes.
        yield 'the expired transients DELETE' => [
            "DELETE a, b FROM wp_options a, wp_options b\n\t\t\tWHERE a.option_name LIKE '\\\\_transient\\\\_%'\n\t\t\tAND a.option_name NOT LIKE '\\\\_transient\\\\_timeout\\\\_%'\n\t\t\tAND b.option_name = CONCAT( '_transient_timeout_', SUBSTRING( a.option_name, 12 ) )\n\t\t\tAND b.option_value < 1731300000",
            "DELETE a, b FROM wp_options a, wp_options b\n\t\t\tWHERE a.option_name LIKE ?\n\t\t\tAND a.option_name NOT LIKE ?\n\t\t\tAND b.option_name = CONCAT( ?, SUBSTRING( a.option_name, ? ) )\n\t\t\tAND b.option_value < ?",
            'DELETE wp_options', 'DELETE', 'wp_options',
        ];
        yield 'nothing' => ['', '', '', null, null];
    }

    #[Test]
    #[DataProvider('queries')]
    public function itSanitizesAndSummarizes(string $sql, string $text, string $summary, ?string $operation, ?string $table): void
    {
        $info = (new SqlStatementSanitizer())->sanitize($sql);

        $this->assertSame($text, $info->queryText);
        $this->assertSame($summary, $info->querySummary);
        $this->assertSame($operation, $info->operationName);
        $this->assertSame($table, $info->collectionName);
    }

    #[Test]
    public function theTextIsCutAtTwoThousandCharactersOnACharacterBoundary(): void
    {
        $text = (new SqlStatementSanitizer())->sanitize('SELECT ' . \str_repeat('é', 2500))->queryText;

        $this->assertMatchesRegularExpression('//u', $text, 'valid UTF-8');
        $this->assertSame(SqlStatementSanitizer::MAX_TEXT_LENGTH, \preg_match_all('/./su', $text));
    }

    #[Test]
    public function aTextUnderTheLimitInCharactersIsKeptEvenWhenItsBytesExceedIt(): void
    {
        $sql = 'SELECT `' . \str_repeat('é', 1500) . '` FROM wp_posts';

        $this->assertSame($sql, (new SqlStatementSanitizer())->sanitize($sql)->queryText);
    }

    #[Test]
    public function anInvalidUtf8TextIsCutOnBytes(): void
    {
        $sql = 'SELECT `' . \str_repeat("\xff", 3000) . '` FROM wp_posts';

        $this->assertSame(\substr($sql, 0, SqlStatementSanitizer::MAX_TEXT_LENGTH), (new SqlStatementSanitizer())->sanitize($sql)->queryText);
    }

    #[Test]
    public function aTableEndingExactlyAtTheSummaryLimitIsKept(): void
    {
        // "SELECT" and twenty " wp_table_NN" make 246 characters; " wp_abcde" makes 255.
        $sql = 'SELECT * FROM wp_table_10' . $this->joins(11, 30) . ' JOIN wp_abcde ON 1';

        $summary = (new SqlStatementSanitizer())->sanitize($sql)->querySummary;

        $this->assertSame(SqlStatementSanitizer::MAX_SUMMARY_LENGTH, \strlen($summary));
        $this->assertStringEndsWith(' wp_table_29 wp_abcde', $summary);
    }

    #[Test]
    public function noPartIsAddedAfterTheFirstOneThatDoesNotFit(): void
    {
        // 246 characters, then a table that does not fit, then a subquery whose " SELECT" would.
        $sql = 'SELECT * FROM wp_table_10' . $this->joins(11, 30) . ' JOIN wp_a_table_whose_name_is_long ON 1 WHERE ID IN (SELECT 1)';

        $summary = (new SqlStatementSanitizer())->sanitize($sql)->querySummary;

        $this->assertSame(246, \strlen($summary));
        $this->assertStringEndsWith(' wp_table_29', $summary);
    }

    #[Test]
    public function theSummaryStopsBeforeTwoHundredFiftyFiveCharactersOnATableBoundary(): void
    {
        $joins = '';
        for ($index = 10; $index < 40; ++$index) {
            $joins .= ' JOIN wp_table_with_a_long_name_' . $index . ' ON 1';
        }

        $summary = (new SqlStatementSanitizer())->sanitize('SELECT * FROM wp_posts' . $joins)->querySummary;

        $this->assertLessThanOrEqual(SqlStatementSanitizer::MAX_SUMMARY_LENGTH, \strlen($summary));
        $this->assertMatchesRegularExpression('/^SELECT wp_posts( wp_table_with_a_long_name_\d\d)+$/', $summary);
    }

    #[Test]
    public function anInListOfFiftyThousandIdsStillFolds(): void
    {
        $sql = 'SELECT ID FROM wp_posts WHERE ID IN (' . \implode(',', \range(1, 50000)) . ')';

        $this->assertSame('SELECT ID FROM wp_posts WHERE ID IN (?)', (new SqlStatementSanitizer())->sanitize($sql)->queryText);
    }

    #[Test]
    public function aBulkInsertIsSanitizedInBoundedMemory(): void
    {
        $rows = \array_map(static fn (int $id): string => \sprintf("(%d, '_edit_lock', '1731300000:1')", $id), \range(1, 4000));
        $sql = 'INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES ' . \implode(', ', $rows);
        $sanitizer = new SqlStatementSanitizer();

        \memory_reset_peak_usage();
        $before = \memory_get_usage();
        $sanitizer->sanitize($sql);

        $this->assertLessThan(
            4 * 1024 * 1024,
            \memory_get_peak_usage() - $before,
            'tokens are handled one at a time: running out of memory is a fatal error, which Rescue cannot contain',
        );
    }

    #[Test]
    public function aUnionOfFiftyThousandSelectsIsSummarizedInMemoryThatFollowsItsLength(): void
    {
        $selects = \array_map(static fn (int $id): string => \sprintf("SELECT %d, '_edit_lock'", $id), \range(1, 50000));
        $sql = 'INSERT INTO wp_postmeta (post_id, meta_key) ' . \implode(' UNION ALL ', $selects);
        $sanitizer = new SqlStatementSanitizer();

        \memory_reset_peak_usage();
        $before = \memory_get_usage();
        $info = $sanitizer->sanitize($sql);

        $this->assertLessThan(
            2 * \strlen($sql),
            \memory_get_peak_usage() - $before,
            "the summary stops growing once full: the cost follows the query's length, not its count of SELECT keywords",
        );
        $this->assertSame('INSERT wp_postmeta' . \str_repeat(' SELECT', 33), $info->querySummary);
        $this->assertSame('wp_postmeta', $info->collectionName);
    }

    #[Test]
    public function aHundredThousandNestedBracketsAreSummarizedInMemoryThatFollowsTheirLength(): void
    {
        $sql = 'SELECT * FROM wp_posts, ' . \str_repeat('(', 100_000) . 'SELECT ID FROM wp_users WHERE ID = 1' . \str_repeat(')', 100_000) . ' d, wp_terms';
        $sanitizer = new SqlStatementSanitizer();

        \memory_reset_peak_usage();
        $before = \memory_get_usage();
        $info = $sanitizer->sanitize($sql);

        $this->assertLessThan(
            3 * \strlen($sql),
            \memory_get_peak_usage() - $before,
            'the state of the enclosing brackets is kept in bounded memory, not one entry per bracket',
        );
        $this->assertSame('SELECT wp_posts SELECT wp_users wp_terms', $info->querySummary, 'the outer FROM list survives the nesting');
    }

    #[Test]
    public function theStateOutsideABracketIsKeptUpToThirtyTwoBrackets(): void
    {
        $sanitizer = new SqlStatementSanitizer();
        $sql = static fn (int $depth): string => 'SELECT ' . \str_repeat('(', $depth) . 'SELECT * FROM t1, (SELECT 1) d, t2' . \str_repeat(')', $depth);

        $this->assertSame('SELECT SELECT t1 SELECT t2', $sanitizer->sanitize($sql(31))->querySummary, 'the 32nd bracket keeps the FROM list outside it');
        $this->assertSame('SELECT SELECT t1 SELECT', $sanitizer->sanitize($sql(32))->querySummary, 'the 33rd does not: no table is expected after it');
    }

    #[Test]
    public function aPcreFailureAfterTheFirstTokensExportsNothing(): void
    {
        $sql = "SELECT option_value FROM wp_options WHERE option_name = 'siteurl' /* " . \str_repeat('x', 5000) . ' */';
        $limit = (string) \ini_get('pcre.backtrack_limit');
        \ini_set('pcre.backtrack_limit', '1000'); // phpcs:ignore WordPress.PHP.IniSet.Risky -- makes PCRE fail inside the comment, restored below.
        try {
            $info = (new SqlStatementSanitizer())->sanitize($sql);
        } finally {
            \ini_set('pcre.backtrack_limit', $limit); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restores the limit the test lowered.
        }

        $this->assertEquals(new SqlStatementInfo('', '', null, null), $info);
    }

    /** " JOIN wp_table_NN ON 1" for each NN from $first to $last - 1. */
    private function joins(int $first, int $last): string
    {
        $joins = '';
        for ($index = $first; $index < $last; ++$index) {
            $joins .= ' JOIN wp_table_' . $index . ' ON 1';
        }

        return $joins;
    }
}
