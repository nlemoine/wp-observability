<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Transaction;

use n5s\WpObservability\Transaction\TemplateType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TemplateTypeTest extends TestCase
{
    /** @param list<string> $true conditionals that return true */
    private function conditionals(array $true): callable
    {
        return static fn (string $tag): bool => \in_array($tag, $true, true);
    }

    /** @return iterable<string, array{list<string>, TemplateType}> */
    public static function cases(): iterable
    {
        yield 'nothing matches' => [[], TemplateType::Index];
        yield 'robots wins over everything' => [['robots', 'home', 'archive'], TemplateType::Robots];
        yield 'feed before 404' => [['feed', '404'], TemplateType::Feed];
        yield 'front page before home' => [['front_page', 'home'], TemplateType::FrontPage];
        yield 'home' => [['home', 'archive'], TemplateType::Home];
        yield 'post type archive is archive' => [['post_type_archive', 'archive'], TemplateType::Archive];
        yield 'single before singular' => [['single', 'singular'], TemplateType::Single];
        yield 'page before singular' => [['page', 'singular'], TemplateType::Page];
        yield 'attachment before single' => [['attachment', 'single', 'singular'], TemplateType::Attachment];
        yield 'category is not taxonomy' => [['category', 'archive'], TemplateType::Category];
        yield 'custom taxonomy' => [['tax', 'archive'], TemplateType::Taxonomy];
        yield 'date archive' => [['date', 'archive'], TemplateType::Date];
        yield 'plain archive' => [['archive'], TemplateType::Archive];
        yield 'privacy policy before single' => [['privacy_policy', 'page', 'singular'], TemplateType::PrivacyPolicy];
    }

    /** @param list<string> $true */
    #[Test]
    #[DataProvider('cases')]
    public function itFollowsTheTemplateLoaderOrder(array $true, TemplateType $expected): void
    {
        $this->assertSame($expected, TemplateType::fromConditionals($this->conditionals($true)));
    }

    /**
     * Every conditional tag of template-loader.php, in its order, with its case. Each row makes the tag
     * and every later one true: the tag must win, which pins both the mapping and the whole order.
     *
     * @return iterable<string, array{list<string>, TemplateType}>
     */
    public static function order(): iterable
    {
        $order = [
            ['robots', TemplateType::Robots],
            ['favicon', TemplateType::Favicon],
            ['feed', TemplateType::Feed],
            ['trackback', TemplateType::Trackback],
            ['embed', TemplateType::Embed],
            ['404', TemplateType::NotFound],
            ['search', TemplateType::Search],
            ['front_page', TemplateType::FrontPage],
            ['home', TemplateType::Home],
            ['privacy_policy', TemplateType::PrivacyPolicy],
            ['post_type_archive', TemplateType::Archive],
            ['tax', TemplateType::Taxonomy],
            ['attachment', TemplateType::Attachment],
            ['single', TemplateType::Single],
            ['page', TemplateType::Page],
            ['singular', TemplateType::Singular],
            ['category', TemplateType::Category],
            ['tag', TemplateType::Tag],
            ['author', TemplateType::Author],
            ['date', TemplateType::Date],
            ['archive', TemplateType::Archive],
        ];
        $tags = \array_column($order, 0);
        foreach ($order as $position => [$tag, $type]) {
            yield \sprintf('%d. %s', $position + 1, $tag) => [\array_slice($tags, $position), $type];
        }
    }

    /** @param list<string> $true */
    #[Test]
    #[DataProvider('order')]
    public function eachConditionalWinsOverEveryLaterOne(array $true, TemplateType $expected): void
    {
        $this->assertSame($expected, TemplateType::fromConditionals($this->conditionals($true)));
    }

    #[Test]
    public function valuesAreTheWordpressTemplateTypeTerms(): void
    {
        $this->assertSame('404', TemplateType::NotFound->value);
        $this->assertSame('frontpage', TemplateType::FrontPage->value);
        $this->assertSame('privacypolicy', TemplateType::PrivacyPolicy->value);
        $this->assertSame('taxonomy', TemplateType::Taxonomy->value);
    }
}
