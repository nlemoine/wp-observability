<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Trace;

use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ExceptionMessageSanitizerTest extends TestCase
{
    private function sanitize(string $message): string
    {
        return (new ExceptionMessageSanitizer())->sanitize($message);
    }

    #[Test]
    public function anUncaughtTextIsCutBeforeItsStackTrace(): void
    {
        $text = "Uncaught RuntimeException: boom in /srv/www/wp-content/plugins/shop/shop.php:16\nStack trace:\n#0 /srv/www/wp-content/plugins/shop/shop.php(16): shop_login('hunter2')\n#1 {main}\n  thrown";

        $this->assertSame('Uncaught RuntimeException: boom in /srv/www/wp-content/plugins/shop/shop.php:16', $this->sanitize($text));
    }

    /** @return iterable<string, array{string, string}> */
    public static function stackTraces(): iterable
    {
        yield 'none' => ['Uncaught RuntimeException: boom in /srv/app/x.php:3', 'Uncaught RuntimeException: boom in /srv/app/x.php:3'];
        yield 'a trace first' => ["Stack trace:\n#0 x.php(3): login('hunter2')", ''];
        yield 'a chain: from the first trace on' => ["Uncaught RuntimeException: inner in /x.php:3\nStack trace:\n#0 {main}\n\nNext LogicException: outer in /x.php:3\nStack trace:\n#0 {main}\n  thrown", 'Uncaught RuntimeException: inner in /x.php:3'];
        yield 'a trace copied into any message' => ["Import failed\r\nStack trace:\n#0 import('hunter2')", 'Import failed'];
        yield 'not at a line start: kept' => ['See the Stack trace: below', 'See the Stack trace: below'];
        yield 'a trace on the same line as its title' => ["Import failed\nStack trace: #0 import('hunter2')", 'Import failed'];
        yield 'other lines: kept' => ["Import failed\nRetry later", "Import failed\nRetry later"];
    }

    #[Test]
    #[DataProvider('stackTraces')]
    public function everythingFromALineStartingWithStackTraceIsCut(string $message, string $sanitized): void
    {
        $this->assertSame($sanitized, $this->sanitize($message));
    }

    #[Test]
    public function tagsAndNulBytesAreStripped(): void
    {
        // _doing_it_wrong()'s message under WP_DEBUG.
        $message = 'Function is_search was called <strong>incorrectly</strong>. Conditional query tags do not work before the query is run. Please see <a href="https://developer.wordpress.org/advanced-administration/debug/debug-wordpress/">Debugging in WordPress</a> for more information. (This message was added in version 3.1.0.)';

        $this->assertSame(
            'Function is_search was called incorrectly. Conditional query tags do not work before the query is run. Please see Debugging in WordPress for more information. (This message was added in version 3.1.0.)',
            $this->sanitize($message),
        );
        // PHP names an anonymous class with a NUL byte, also in an Uncaught text.
        $this->assertSame('Uncaught RuntimeException@anonymous/srv/app/x.php:5$0: boom', $this->sanitize("Uncaught RuntimeException@anonymous\0/srv/app/x.php:5\$0: boom"));
    }

    /** @return iterable<string, array{string, string}> */
    public static function tags(): iterable
    {
        yield 'a self-closing tag' => ['Line one<br />Line two<br>three', 'Line oneLine twothree'];
        yield 'a link with its attributes' => ['See <a href="https://developer.wordpress.org/?a=1" title=\'Debugging > help\'>the docs</a>.', 'See the docs.'];
        yield 'any case' => ['<STRONG>Bold</Strong>', 'Bold'];
        yield 'a heading and a paragraph' => ['<h2 class="x">Title</h2><p>Text</p>', 'TitleText'];
        yield 'a comment' => ['Before<!-- a note -->after', 'Beforeafter'];
        yield 'spaces around the equals sign, an unquoted value' => ['<a href = "x" target=_blank >link</a >', 'link'];
        yield 'a closing slash without a space' => ['one<br/>two', 'onetwo'];
        yield 'core\'s abbreviation' => ['<abbr title="Hypertext Preprocessor">PHP</abbr> 8.3', 'PHP 8.3'];
    }

    #[Test]
    #[DataProvider('tags')]
    public function tagsAreStripped(string $message, string $sanitized): void
    {
        $this->assertSame($sanitized, $this->sanitize($message));
    }

    /** @return iterable<string, array{string}> what strip_tags() took for a tag, cutting the text after it */
    public static function textThatIsNoTag(): iterable
    {
        yield 'a comparison' => ['Assertion 3<5 failed for order 12'];
        yield 'a comparison with spaces' => ['Expected a < b'];
        yield 'two comparisons' => ['Expected i<n && n>0 in the loop'];
        yield 'two comparisons around an element\'s name' => ['Expected a<b && c>d'];
        yield 'two comparisons around words' => ['Expected a<b and c>d'];
        yield 'an element\'s name, then a word' => ['Expected x<i or y>2'];
        yield 'an attribute without a value' => ['Expected <input disabled> to be kept'];
        yield 'a comparison with a word' => ['Retrying while count<limit, then giving up'];
        yield 'less than or equal' => ['Expected x <= y'];
        yield 'a generic type' => ['Expected array<int, string>, got string'];
        yield 'a heredoc' => ['Unexpected <<<EOT on line 3'];
        yield 'a tag that never closes' => ['The value <strong was cut'];
        yield 'an element name inside a word' => ['Expected <abbreviation> to be a tag'];
    }

    #[Test]
    #[DataProvider('textThatIsNoTag')]
    public function textThatIsNoTagIsKept(string $message): void
    {
        $this->assertSame($message, $this->sanitize($message));
    }

    #[Test]
    public function theCredentialsOfEveryUrlAndTheTextFromTheFirstQueryStringAreRemoved(): void
    {
        $this->assertSame(
            'cURL error 28 for https://api.example.com/v1/charge and http://cache.test/flush',
            $this->sanitize('cURL error 28 for https://user:hunter2@api.example.com/v1/charge and http://cache.test/flush?key=hunter2 then more'),
        );
    }

    /** @return iterable<string, array{string, string}> the messages of the design, run through the rule */
    public static function realMessages(): iterable
    {
        yield 'a stream URL' => [
            'file_get_contents(https://user:hunter2@api.example.com/v1/items?key=hunter2): Failed to open stream: HTTP request failed! HTTP/1.1 401 Unauthorized',
            'file_get_contents(https://api.example.com/v1/items): Failed to open stream: HTTP request failed! HTTP/1.1 401 Unauthorized',
        ];
        yield 'a stream URL with a space in its query' => [
            'file_get_contents(https://api.example.com/search?q=john doe&api_key=SECRET): Failed to open stream: HTTP request failed!',
            'file_get_contents(https://api.example.com/search): Failed to open stream: HTTP request failed!',
        ];
        yield 'markup' => ['The <code>wp_enqueue_script()</code> function was called <strong>incorrectly</strong>.', 'The wp_enqueue_script() function was called incorrectly.'];
        // What the rule does not find: a value the message interpolates.
        yield 'an array key' => ['Undefined array key "billing_email"', 'Undefined array key "billing_email"'];
        yield 'a database user' => ["Access denied for user 'wp_prod'@'10.0.0.12' (using password: YES)", "Access denied for user 'wp_prod'@'10.0.0.12' (using password: YES)"];
        yield 'an email address' => ['Customer john.doe@example.com has no order 1234', 'Customer john.doe@example.com has no order 1234'];
    }

    #[Test]
    #[DataProvider('realMessages')]
    public function realMessagesAreChangedOnlyWhereTheRuleFindsSomething(string $message, string $sanitized): void
    {
        $this->assertSame($sanitized, $this->sanitize($message));
    }

    #[Test]
    public function aLongMessageIsCutAtTheByteLimit(): void
    {
        $limit = ExceptionMessageSanitizer::MAX_TEXT_LENGTH;

        $this->assertSame(\str_repeat('a', $limit), $this->sanitize(\str_repeat('a', $limit)));
        $this->assertSame(\str_repeat('a', $limit), $this->sanitize(\str_repeat('a', $limit + 1)));
        $this->assertSame(\str_repeat('a', $limit), $this->sanitize(\str_repeat('a', 10 * $limit)));
    }

    /**
     * A message whose first bytes are an HTML comment the rule strips, then a space and $tail, $length bytes in all: the
     * bytes read, when the message is longer, end inside $tail, which the stripping brings within the bytes exported.
     */
    private function behindAComment(string $tail, int $length): string
    {
        return '<!--' . \str_repeat('c', $length - \strlen('<!---->') - 1 - \strlen($tail)) . '--> ' . $tail;
    }

    #[Test]
    public function aMessageUpToTheReadLimitIsReadWhole(): void
    {
        $limit = ExceptionMessageSanitizer::MAX_INPUT_LENGTH;

        $this->assertSame(16_000, $limit);
        $this->assertSame(' then the text', $this->sanitize($this->behindAComment('then the text', $limit)));
        $this->assertSame(' https://host/path', $this->sanitize($this->behindAComment('https://user:hunter2@host/path?token=hunter2', $limit)), 'a URL at its end is whole');
    }

    #[Test]
    public function aLongerMessageIsReadUpToTheReadLimit(): void
    {
        $limit = ExceptionMessageSanitizer::MAX_INPUT_LENGTH;

        $this->assertSame(' then the', $this->sanitize($this->behindAComment('then the text', $limit + 5)), 'what lies past the read bytes is never read');
        $this->assertSame(\str_repeat('ab ', 666) . 'ab', $this->sanitize(\str_repeat('ab ', 1_000_000)), 'a long message keeps its first bytes');
        $this->assertSame(\str_repeat('x', ExceptionMessageSanitizer::MAX_TEXT_LENGTH), $this->sanitize(\str_repeat('x', 1_000_000)), 'a word holding no URL is kept');
        // The read bytes end with "https:", the byte after them adds one "/": no "://" yet, nothing past it to protect.
        $tail = 'see https://user:hunter2@host/ then';
        $this->assertSame(' see https:', $this->sanitize($this->behindAComment($tail, $limit + \strlen($tail) - \strlen('see https:'))));
    }

    /** @return iterable<string, array{string, string}> the end of the message, and the bytes of it read */
    public static function urlsAtTheReadLimit(): iterable
    {
        yield 'in its credentials' => ['https://user:hunter2@host/ then the text', 'https://user:hun'];
        yield 'in its query string' => ['https://host/path?token=hunter2 then the text', 'https://host/path?tok'];
        yield 'in a link\'s attribute' => ['<a href="https://user:hunter2@host/"> then the text', '<a href="https://user:hun'];
        yield 'in its scheme' => ['https://user:hunter2@host/ then the text', 'https:/'];
    }

    /**
     * The read bytes end inside a URL, whose credentials or query string may lie past them: its word is dropped. Behind
     * an HTML comment the rule strips, it would reach the bytes exported.
     */
    #[Test]
    #[DataProvider('urlsAtTheReadLimit')]
    public function aUrlTheReadLimitFallsInIsDropped(string $tail, string $read): void
    {
        $limit = ExceptionMessageSanitizer::MAX_INPUT_LENGTH;
        $message = $this->behindAComment($tail, $limit + \strlen($tail) - \strlen($read));
        $this->assertStringEndsWith(' ' . $read, \substr($message, 0, $limit));

        $sanitized = $this->sanitize($message);

        $this->assertStringNotContainsString('hun', $sanitized);
        $this->assertStringNotContainsString('tok', $sanitized);
        // The words before the URL's are kept.
        $this->assertSame(' ' . \substr($read, 0, (int) \strrpos(' ' . $read, ' ')), $sanitized);
    }

    #[Test]
    public function aUrlEndingWithTheReadBytesIsKept(): void
    {
        $limit = ExceptionMessageSanitizer::MAX_INPUT_LENGTH;
        $url = 'https://user:hunter2@host/path';
        $message = $this->behindAComment($url . ' then the text', $limit + \strlen(' then the text'));
        $this->assertStringEndsWith($url, \substr($message, 0, $limit));

        $this->assertSame(' https://host/path', $this->sanitize($message));
    }

    /** @return iterable<string, array{string, int}> a character straddling the cut, and the length left */
    public static function sequences(): iterable
    {
        // The filler leaves the character's first byte at the offset; its bytes after the limit are the cut ones.
        yield 'two bytes, the second cut' => ['é', ExceptionMessageSanitizer::MAX_TEXT_LENGTH - 1];
        yield 'three bytes, the third cut' => ['€', ExceptionMessageSanitizer::MAX_TEXT_LENGTH - 2];
        yield 'three bytes, two cut' => ['€', ExceptionMessageSanitizer::MAX_TEXT_LENGTH - 1];
        yield 'four bytes, the fourth cut' => ['🙂', ExceptionMessageSanitizer::MAX_TEXT_LENGTH - 3];
        yield 'four bytes, three cut' => ['🙂', ExceptionMessageSanitizer::MAX_TEXT_LENGTH - 1];
    }

    #[Test]
    #[DataProvider('sequences')]
    public function theCutNeverSplitsAUtf8Sequence(string $character, int $offset): void
    {
        $message = \str_repeat('a', $offset) . $character . \str_repeat('b', 10);

        $sanitized = $this->sanitize($message);

        $this->assertSame(\str_repeat('a', $offset), $sanitized, 'the character goes whole');
        $this->assertMatchesRegularExpression('//u', $sanitized, 'valid UTF-8');
    }

    #[Test]
    public function aCharacterEndingAtTheLimitIsKept(): void
    {
        $limit = ExceptionMessageSanitizer::MAX_TEXT_LENGTH;
        $message = \str_repeat('a', $limit - 2) . 'é' . 'b';

        $this->assertSame(\str_repeat('a', $limit - 2) . 'é', $this->sanitize($message));
    }

    #[Test]
    public function invalidUtf8IsCutOnBytesWithoutGoingBackFurtherThanASequence(): void
    {
        $limit = ExceptionMessageSanitizer::MAX_TEXT_LENGTH;
        // Continuation bytes without a leading one: no character to keep whole.
        $message = \str_repeat("\x80", $limit + 10);

        $this->assertSame($limit - 3, \strlen($this->sanitize($message)));
    }

    /** The cut alone, at a length given: the one every text the package keeps goes through. */
    #[Test]
    public function truncateCutsAtTheLengthGivenOnACharacterBoundary(): void
    {
        $this->assertSame(\str_repeat('a', 2000), ExceptionMessageSanitizer::truncate(\str_repeat('a', 2001)), 'MAX_TEXT_LENGTH by default');
        $this->assertSame('abcd', ExceptionMessageSanitizer::truncate('abcd', 4));
        $this->assertSame('abcd', ExceptionMessageSanitizer::truncate('abcde', 4));
        $this->assertSame('abé', ExceptionMessageSanitizer::truncate('abéz', 4));
        $this->assertSame('abc', ExceptionMessageSanitizer::truncate('abcé', 4), 'the cut would split é');
        $this->assertSame('ab', ExceptionMessageSanitizer::truncate('ab€', 4), 'the cut would split €');
        $this->assertSame('a', ExceptionMessageSanitizer::truncate('a😀', 4), 'three continuation bytes walked back');
        // Three continuation bytes at most are walked back: invalid UTF-8 is cut on bytes.
        $this->assertSame("\x80\x80", ExceptionMessageSanitizer::truncate(\str_repeat("\x80", 8), 5));
        // Never before the first byte.
        $this->assertSame('', ExceptionMessageSanitizer::truncate("\x80\x80\x80\x80\x80", 1));
        $this->assertSame('', ExceptionMessageSanitizer::truncate('é', 0));
    }

    #[Test]
    public function messagesOffGiveAnEmptyString(): void
    {
        $sanitizer = new ExceptionMessageSanitizer(false);

        $this->assertSame('', $sanitizer->sanitize('Undefined array key "billing_email"'));
        $this->assertSame('', $sanitizer->sanitize(''));
        $this->assertSame('', $this->sanitize(''));
    }

    /** @return iterable<string, array{string}> */
    public static function pcreFailures(): iterable
    {
        yield 'a URL' => ['Failed: https://user:hunter2@host/?k=hunter2'];
        yield 'a tag holding a URL' => ['Failed: <a href="https://user:hunter2@host/?k=hunter2">retry</a>'];
        yield 'a message past the read limit' => [\str_repeat('Failed: https://user:hunter2@host/?k=hunter2 ', 1000)];
    }

    #[Test]
    #[DataProvider('pcreFailures')]
    public function aPcreFailureExportsNothingRatherThanTheRawText(string $message): void
    {
        $limit = (string) \ini_get('pcre.backtrack_limit');
        \ini_set('pcre.backtrack_limit', '1'); // phpcs:ignore WordPress.PHP.IniSet.Risky -- makes PCRE fail on the first backtrack, restored below.
        try {
            $sanitized = $this->sanitize($message);
        } finally {
            \ini_set('pcre.backtrack_limit', $limit); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restores the limit the test lowered.
        }

        $this->assertSame('', $sanitized);
    }
}
