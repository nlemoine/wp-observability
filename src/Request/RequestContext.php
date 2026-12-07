<?php

declare(strict_types=1);

namespace n5s\WpObservability\Request;

use n5s\WpObservability\Trace\Span;

/**
 * Request context, wp-context's vocabulary. Detected at bootstrap from the constants first, then the URL;
 * WordPress may correct a value detected from WP_ADMIN, the URL or the fallback later (isCorrectable()),
 * never one the other constants decided.
 */
enum RequestContext: string
{
    case Front = 'front';
    case Admin = 'admin';
    case Ajax = 'ajax';
    case Rest = 'rest';
    case Cron = 'cron';
    case WpCli = 'wpcli';
    case Login = 'login';
    case XmlRpc = 'xmlrpc';

    public const string ATTRIBUTE = 'wp.context';

    /**
     * Constants first, then the URL. WP_ADMIN comes before the REST URL: a wp-admin script carrying a
     * rest_route parameter (admin-post.php?rest_route=x) is no REST request, and one that really serves
     * a REST response is corrected to Rest by rest_pre_serve_request (Admin is correctable). The bare
     * prefix is REST too (WordPress's "^wp-json/?$" rule). An empty rest_route ("", "0") is no REST
     * request: rest_api_loaded() bails on empty() and WordPress renders the front page.
     */
    public static function determine(Request $request, Constants $constants): self
    {
        return match (true) {
            $constants->cli => self::WpCli,
            $constants->xmlrpc => self::XmlRpc,
            $constants->doingCron => self::Cron,
            $constants->doingAjax => self::Ajax,
            $constants->admin => self::Admin,
            $request->path === '/wp-json' || \str_starts_with($request->path, '/wp-json/') || !\in_array($request->getQueryParameter('rest_route'), [null, '', '0'], true) => self::Rest,
            \str_ends_with($request->scriptName, '/wp-login.php') => self::Login,
            default => self::Front,
        };
    }

    /** The context recorded on the root span; null when the attribute is absent or holds an unknown value. */
    public static function fromSpan(Span $root): ?self
    {
        $value = $root->getAttributes()->get(self::ATTRIBUTE);

        return \is_string($value) ? self::tryFrom($value) : null;
    }

    /**
     * Records this context on the root span unless the current value is one a constant other than WP_ADMIN
     * decided (isCorrectable() false). An absent or unknown value is correctable.
     */
    public function correct(Span $root): void
    {
        $current = self::fromSpan($root);
        if ($current instanceof self && !$current->isCorrectable()) {
            return;
        }
        $root->setAttribute(self::ATTRIBUTE, $this->value);
    }

    /** True when the value came from WP_ADMIN, the URL or the fallback, so a WordPress signal may correct it. */
    public function isCorrectable(): bool
    {
        return match ($this) {
            self::Front, self::Rest, self::Login, self::Admin => true,
            self::Ajax, self::Cron, self::WpCli, self::XmlRpc => false,
        };
    }
}
