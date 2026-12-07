<?php

declare(strict_types=1);

namespace n5s\WpObservability\Transaction;

/**
 * WordPress template types, the $type of get_query_template(), decided with the conditionals of
 * template-loader.php in its order. Returning the first true conditional is intentional: the loader
 * keeps looping when no template file resolves, but the name describes the request, not the theme.
 */
enum TemplateType: string
{
    case Robots = 'robots';
    case Favicon = 'favicon';
    case Feed = 'feed';
    case Trackback = 'trackback';
    case Embed = 'embed';
    case NotFound = '404';
    case Search = 'search';
    case FrontPage = 'frontpage';
    case Home = 'home';
    case PrivacyPolicy = 'privacypolicy';
    case Archive = 'archive';
    case Taxonomy = 'taxonomy';
    case Attachment = 'attachment';
    case Single = 'single';
    case Page = 'page';
    case Singular = 'singular';
    case Category = 'category';
    case Tag = 'tag';
    case Author = 'author';
    case Date = 'date';
    case Index = 'index';

    /**
     * [conditional tag without the is_ prefix, case], in template-loader.php order. A list of pairs,
     * not a map: '404' as an array key would become the integer 404.
     *
     * @var list<array{string, self}>
     */
    private const array ORDER = [
        ['robots', self::Robots],
        ['favicon', self::Favicon],
        ['feed', self::Feed],
        ['trackback', self::Trackback],
        ['embed', self::Embed],
        ['404', self::NotFound],
        ['search', self::Search],
        ['front_page', self::FrontPage],
        ['home', self::Home],
        ['privacy_policy', self::PrivacyPolicy],
        ['post_type_archive', self::Archive],
        ['tax', self::Taxonomy],
        ['attachment', self::Attachment],
        ['single', self::Single],
        ['page', self::Page],
        ['singular', self::Singular],
        ['category', self::Category],
        ['tag', self::Tag],
        ['author', self::Author],
        ['date', self::Date],
        ['archive', self::Archive],
    ];

    /** @param callable(string): bool $is evaluates a conditional tag, e.g. fn ($tag) => $wp_query->{"is_{$tag}"}() */
    public static function fromConditionals(callable $is): self
    {
        foreach (self::ORDER as [$tag, $type]) {
            if ($is($tag)) {
                return $type;
            }
        }

        return self::Index;
    }
}
