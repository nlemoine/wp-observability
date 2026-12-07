<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Hook\HooksInterface;
use n5s\WpObservability\Phase\Boundary;
use n5s\WpObservability\Phase\Mark;
use n5s\WpObservability\Phase\SubPhase;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Trace\Tracer;
use n5s\WpObservability\Transaction\HttpRoute;
use n5s\WpObservability\Transaction\TemplateType;
use n5s\WpObservability\Transaction\TransactionName;
use n5s\WpObservability\Transaction\TransactionNamerInterface;

/**
 * Template-request specifics: the wp.main and wp.template phases and their sub-phases, the transaction name and
 * http.route at `wp`. Construction and register() call no WordPress function; the globals are read inside the callbacks
 * only.
 */
final class TemplateRequestCollector implements CollectorInterface, TransactionNamerInterface
{
    private ?Tracer $tracer = null;

    private bool $named = false;

    public function __construct(private readonly HooksInterface $hooks)
    {
    }

    /**
     * The front and REST states after wp_loaded: the neutral stretch is wp.main up to the end of `wp` (WP::main(), named
     * after the OTel contrib WordPress instrumentation's WP.main span), accepted only while the context is front or
     * rest, so that an admin screen calling wp() moves nothing. It is named as soon as do_parse_request fires in it, so
     * an exit inside wp() (a framework route, wc-api) is a cut wp.main. The stretch the end of `wp` opens is
     * wp.template once template_redirect fires, whatever the context then (a login served from template_redirect keeps
     * it), else root time: an unnamed state distinct from the neutral one, so a second wp() emits no second wp.main.
     *
     * @return list<Boundary>
     */
    public function boundaries(): array
    {
        $contexts = [RequestContext::Front->value, RequestContext::Rest->value];

        return [
            Boundary::startFilter('do_parse_request')
                ->withFrom(null)
                ->withContexts(...$contexts)
                ->withName('wp.main'),
            Boundary::end('wp')
                ->withFrom(null)
                ->withContexts(...$contexts)
                ->withName('wp.main')
                ->withTo('wp.template'),
            Boundary::start('template_redirect')
                ->withFrom('wp.template')
                ->withName('wp.template'),
        ];
    }

    /**
     * wp.query, inside wp.main: WP::query_posts(), the main query, from the end of the parse_request action (fired only
     * when parsing went on; a REST request dies inside it) to the pre_handle_404 filter, the first statement of
     * WP::handle_404(). wp.template_redirect, inside wp.template: the template_redirect action, where canonical and
     * plugin redirects and access checks run. wp.template_include, inside wp.template: the template resolution, from
     * the end of template_redirect to the end of the template_include filter, not the include of the template file
     * that follows. It is dropped, not cut, when the filter never comes: feeds, robots, favicon, trackbacks and the
     * HEAD exit return before it, and a cut one would hold the whole output under a name that says resolution.
     *
     * @return list<SubPhase>
     */
    public function subPhases(): array
    {
        return [
            new SubPhase('wp.query', Mark::end('parse_request'), Mark::startFilter('pre_handle_404'), 'wp.main'),
            new SubPhase('wp.template_redirect', Mark::start('template_redirect'), Mark::end('template_redirect'), 'wp.template'),
            new SubPhase('wp.template_include', Mark::end('template_redirect'), Mark::endFilter('template_include'), 'wp.template', isCuttable: false),
        ];
    }

    public function register(Tracer $tracer): void
    {
        $this->tracer = $tracer;
        $this->hooks->addAction('wp', $this->nameTransaction(...), \PHP_INT_MAX, 0);
    }

    /**
     * Names the root span from the main query when the request's context is front (the context names
     * the request). Idempotent; a no-op before `wp` resolved the query. Called from the `wp` hook and again
     * from ShutdownHandler::handleShutdown() for early exits.
     */
    public function nameTransaction(): void
    {
        if ($this->named) {
            return;
        }
        $root = $this->tracer()->getRootSpan();
        // The integrator ended the root span, directly or through Tracer::end(): no misuse to report.
        if (!$root->isRecording()) {
            return;
        }
        if (RequestContext::fromSpan($root) !== RequestContext::Front) {
            return;
        }
        // The main query: query_posts() replaces $wp_query, never $wp_the_query, so a secondary query cannot
        // leak into the name. $wp_query is only a fallback for code that sets it alone (wp-settings.php sets both).
        $query = $GLOBALS['wp_the_query'] ?? $GLOBALS['wp_query'] ?? null;
        $wp = $GLOBALS['wp'] ?? null;
        if (!$query instanceof \WP_Query || !$wp instanceof \WP || !\did_action('wp')) {
            return;
        }
        $type = TemplateType::fromConditionals(static fn (string $tag): bool => (bool) $query->{'is_' . $tag}());
        [$object, $companion] = $this->resolveObject($type, $query);
        // The attribute value is a union including arrays, hence the is_string guard rather than a cast.
        $method = $root->getAttributes()->get('http.request.method');

        $root->updateName(TransactionName::format(\is_string($method) ? $method : null, $type->value, $object));
        $root->setAttribute('wp.template.type', $type->value);
        if ($object !== null && $companion !== null) {
            $root->setAttribute($companion, $object);
        }
        $route = $this->route($wp);
        if ($route !== null) {
            $root->setAttribute('http.route', $route);
        }
        $this->named = true;
    }

    /**
     * The object of the transaction name and the key of its companion attribute. Attachment has none:
     * is_attachment() already implies the post type. A feed type is an object but no post type, so it
     * has no companion attribute. A plain (non post-type) archive has no object.
     *
     * @return array{?string, ?string} object, companion attribute key
     */
    private function resolveObject(TemplateType $type, \WP_Query $query): array
    {
        // Only the arms that have an object call get_queried_object(): it can hit the database
        // (get_userdata() for an author, get_term() for a category).
        return match ($type) {
            TemplateType::Single, TemplateType::Singular => [$this->queriedObject($query, \WP_Post::class)?->post_type, 'wp.post_type'],
            TemplateType::Archive => [$this->queriedObject($query, \WP_Post_Type::class)?->name, 'wp.post_type'],
            TemplateType::Taxonomy => [$this->queriedObject($query, \WP_Term::class)?->taxonomy, 'wp.taxonomy'],
            TemplateType::Feed => [$this->feedType($query), null],
            default => [null, null],
        };
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return ?T
     */
    private function queriedObject(\WP_Query $query, string $class): ?object
    {
        $queried = $query->get_queried_object();

        return $queried instanceof $class ? $queried : null;
    }

    /**
     * The feed type, only when it is registered: WP_Query sets is_feed for any non-empty ?feed=, so an
     * unchecked value would let anonymous traffic mint span names. The leading "_" pad is removed as
     * do_feed() does; the literal "feed" is the default feed, not a type.
     */
    private function feedType(\WP_Query $query): ?string
    {
        $feed = $query->get('feed');
        $rewrite = $this->wpRewrite();
        if (!\is_string($feed) || !$rewrite instanceof \WP_Rewrite) {
            return null;
        }
        $feed = \ltrim($feed, '_');

        return $feed !== 'feed' && \in_array($feed, $rewrite->feeds, true) ? $feed : null;
    }

    /**
     * WP::parse_request() matches the path only when rewrite rules exist: under plain permalinks there are
     * none, $wp->request and $wp->matched_rule stay empty whatever the path, so no route can be told.
     * $wp->did_permalink cannot decide it: parse_request() resets it for an empty path, the home page too.
     */
    private function route(\WP $wp): ?string
    {
        $rules = $this->wpRewrite()?->wp_rewrite_rules();
        if (!\is_array($rules) || $rules === []) {
            return null;
        }
        $request = \is_string($wp->request) ? $wp->request : '';
        $rule = \is_string($wp->matched_rule) ? $wp->matched_rule : '';
        if ($request === '' && ($rule === '' || $rule === '$')) {
            return '/';
        }
        // A path no rule matched (a 404) has an empty rule, which has no target.
        $target = $rules[$rule] ?? null;

        return \is_string($target) ? HttpRoute::fromMatchedRule($request, $rule, $target) : null;
    }

    private function wpRewrite(): ?\WP_Rewrite
    {
        $rewrite = $GLOBALS['wp_rewrite'] ?? null;

        return $rewrite instanceof \WP_Rewrite ? $rewrite : null;
    }

    private function tracer(): Tracer
    {
        return $this->tracer ?? throw new LogicException('TemplateRequestCollector is not registered.');
    }
}
