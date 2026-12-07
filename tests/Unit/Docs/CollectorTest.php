<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Docs;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The Collector configurations docs/collector.md shows are the ones the HTTP suite validates: the page's first YAML
 * block must equal tests/fixtures/docs/collector.yaml byte for byte, and the block of its section "With the identity
 * off", the re-stamp it adds to the first, tests/fixtures/docs/collector-restamp.yaml.
 */
final class CollectorTest extends TestCase
{
    private const string RESTAMP_HEADING = '### With the identity off';

    #[Test]
    public function thePagesFirstYamlBlockIsTheValidatedConfiguration(): void
    {
        $root = \dirname(__DIR__, 3);
        $page = (string) \file_get_contents($root . '/docs/collector.md');
        $fixture = (string) \file_get_contents($root . '/tests/fixtures/docs/collector.yaml');

        $block = $this->firstYamlBlock($page);

        $this->assertNotNull($block, 'docs/collector.md has no ```yaml block.');
        // assertSame() on two texts prints a line diff when they differ.
        $this->assertSame($fixture, $block, 'The first YAML block of docs/collector.md differs from tests/fixtures/docs/collector.yaml, which the HTTP suite validates: change both together.');
    }

    #[Test]
    public function theRestampBlockIsTheValidatedAddition(): void
    {
        $root = \dirname(__DIR__, 3);
        $page = (string) \file_get_contents($root . '/docs/collector.md');
        $fixture = (string) \file_get_contents($root . '/tests/fixtures/docs/collector-restamp.yaml');

        $block = $this->firstYamlBlock($page, self::RESTAMP_HEADING);

        $this->assertNotNull($block, 'docs/collector.md has no ```yaml block after "' . self::RESTAMP_HEADING . '".');
        $this->assertSame($fixture, $block, 'The YAML block of "' . self::RESTAMP_HEADING . '" in docs/collector.md differs from tests/fixtures/docs/collector-restamp.yaml, which the HTTP suite validates: change both together.');
    }

    #[Test]
    public function theFirstYamlBlockIsReadWithItsLastLineBreak(): void
    {
        $page = "# Title\n\n```bash\necho 1\n```\n\n```yaml\na: 1\nb:\n  - c\n```\n\n```yaml\nd: 2\n```\n";

        $this->assertSame("a: 1\nb:\n  - c\n", $this->firstYamlBlock($page));
    }

    #[Test]
    public function aHeadingStartsTheSearchAtItsLine(): void
    {
        $page = "```yaml\na: 1\n```\n\n### Other\n\n```yaml\nb: 2\n```\n\n### Wanted\n\nText.\n\n```yaml\nc: 3\n```\n\n```yaml\nd: 4\n```\n";

        $this->assertSame("c: 3\n", $this->firstYamlBlock($page, '### Wanted'));
        $this->assertNull($this->firstYamlBlock($page, '### Missing'));
        $this->assertNull($this->firstYamlBlock("# Title\n\n### Wanted text\n\n```yaml\na: 1\n```\n", '### Wanted'), 'the whole line');
    }

    #[Test]
    public function aPageWithoutAYamlBlockHasNone(): void
    {
        $this->assertNull($this->firstYamlBlock("# Title\n\n```bash\necho 1\n```\n"));
        $this->assertNull($this->firstYamlBlock("```yaml\nnever closed\n"));
    }

    /**
     * The text between the first line ```yaml and the next line ```, its last line break included; after the line
     * $heading when one is given, null when the page has no such line.
     */
    private function firstYamlBlock(string $page, ?string $heading = null): ?string
    {
        $offset = 0;
        if ($heading !== null) {
            if (\preg_match('/^' . \preg_quote($heading, '/') . '$/m', $page, $matches, \PREG_OFFSET_CAPTURE) !== 1) {
                return null;
            }
            $offset = $matches[0][1];
        }

        return \preg_match('/^```yaml\n(.*?\n)```$/ms', $page, $matches, 0, $offset) === 1 ? $matches[1] : null;
    }
}
