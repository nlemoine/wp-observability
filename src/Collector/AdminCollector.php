<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Hook\HooksInterface;
use n5s\WpObservability\Phase\Boundary;
use n5s\WpObservability\Request\Constants;
use n5s\WpObservability\Request\Request;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Trace\Tracer;
use n5s\WpObservability\Transaction\TransactionName;
use n5s\WpObservability\Transaction\TransactionNamerInterface;

/**
 * The wp-admin scripts: the menu, init and screen phases of admin.php, the work phase of admin-post.php,
 * the Admin context and the names "admin.{screen id}", "admin-post[.{action}]" and "admin". The
 * boundaries are declared from the boot facts (Constants, Request); WordPress is read inside the callbacks
 * and nameTransaction() only.
 */
final class AdminCollector implements CollectorInterface, TransactionNamerInterface
{
    private const string ADMIN_POST_SCRIPT = '/wp-admin/admin-post.php';

    /** The one script loading admin.php under DOING_AJAX, so with a menu. */
    private const string ASYNC_UPLOAD_SCRIPT = '/async-upload.php';

    /** What empty() rejects among strings: admin-post.php treats both as no action. */
    private const array EMPTY_ACTIONS = ['', '0'];

    private ?Tracer $tracer = null;

    private bool $named = false;

    public function __construct(
        private readonly Constants $constants,
        private readonly Request $request,
        private readonly HooksInterface $hooks,
    ) {
    }

    /**
     * Declared only when WP_ADMIN is defined at boot, whatever the context, and never under WP-CLI (--context=admin):
     * admin_init fired by hand elsewhere (a cron event, a front request) moves nothing. The boundaries follow the
     * script. One that loads admin.php (async-upload.php too, under DOING_AJAX) has a menu: the neutral stretch after
     * wp_loaded is wp.admin.menu up to the end of the first menu action WordPress fires (blog, network or user admin; a
     * later one is ignored), then wp.admin.init up to the end of admin_init, accepted from that state only, so an
     * admin_init fired inside admin_menu leaves the menu intact. Ajax (DOING_AJAX, whatever the script name but
     * async-upload.php) and admin-post.php have no menu: no menu boundary, and the neutral stretch is wp.admin.init up
     * to the end of admin_init, so an admin_menu fired inside admin_init moves nothing. Then wp.ajax under DOING_AJAX,
     * wp.admin-post on admin-post.php, else wp.admin.screen, runs to the shutdown.
     *
     * @return list<Boundary>
     */
    public function boundaries(): array
    {
        if (!$this->constants->admin || $this->constants->cli) {
            return [];
        }
        $work = match (true) {
            $this->constants->doingAjax => 'wp.ajax',
            $this->isAdminPost() => 'wp.admin-post',
            default => 'wp.admin.screen',
        };
        // DOING_AJAX decides, so that a proxy rewriting SCRIPT_NAME keeps the ajax phases; the script name only for
        // the exception.
        if ($this->isAdminPost() || ($this->constants->doingAjax && !\str_ends_with($this->request->scriptName, self::ASYNC_UPLOAD_SCRIPT))) {
            return [Boundary::end('admin_init')->withFrom(null)->withName('wp.admin.init')->withTo($work)];
        }
        $boundaries = [];
        foreach (['admin_menu', 'network_admin_menu', 'user_admin_menu'] as $menu) {
            $boundaries[] = Boundary::end($menu)->withFrom(null)->withName('wp.admin.menu')->withTo('wp.admin.init');
        }
        $boundaries[] = Boundary::end('admin_init')->withFrom('wp.admin.init')->withTo($work);

        return $boundaries;
    }

    public function register(Tracer $tracer): void
    {
        $this->tracer = $tracer;
        // Only inside wp-admin: a front request where a plugin calls set_current_screen() stays a template request.
        $this->hooks->addAction('current_screen', function () use ($tracer): void {
            $root = $tracer->getRootSpan();
            // The integrator may have ended the root span: no misuse to report.
            if ($this->constants->admin && $root->isRecording()) {
                RequestContext::Admin->correct($root);
            }
        }, 10, 0);
    }

    /**
     * Names the root span when the request's context is admin: after the current screen's id (bounded:
     * WP_Screen::get() builds it from $pagenow, existing post types and taxonomies and registered plugin pages),
     * else after the admin-post action when this is admin-post.php, else "admin" alone.
     */
    public function nameTransaction(): void
    {
        if ($this->named) {
            return;
        }
        $root = $this->tracer()->getRootSpan();
        // The integrator ended the root span, directly or through Tracer::end(): no misuse to report.
        if (!$root->isRecording() || RequestContext::fromSpan($root) !== RequestContext::Admin) {
            return;
        }
        [$type, $object, $companion] = $this->resolveObject();
        $method = $root->getAttributes()->get('http.request.method');

        $root->updateName(TransactionName::format(\is_string($method) ? $method : null, $type, $object));
        if ($object !== null && $companion !== null) {
            $root->setAttribute($companion, $object);
        }
        // Final once a screen named it: the screen of the head, when the transaction-name meta named the request there.
        // Without one, a later call names it again: the head may print before set_current_screen() (a plugin's
        // wp_print_scripts() on admin_init), and the end of the request then sees the screen.
        $this->named = $type === 'admin' && $object !== null;
    }

    /**
     * The type and object of the transaction name and the key of the object's companion attribute: the
     * screen id, else the admin-post action on that script (the type alone without a registered action),
     * else the type alone.
     *
     * @return array{string, ?string, ?string} type, object, companion attribute key
     */
    private function resolveObject(): array
    {
        $screen = $GLOBALS['current_screen'] ?? null;
        if ($screen instanceof \WP_Screen && \is_string($screen->id) && $screen->id !== '') {
            return ['admin', $screen->id, 'wp.admin.screen'];
        }
        if ($this->isAdminPost()) {
            return ['admin-post', $this->adminPostAction(), 'wp.admin.action'];
        }

        return ['admin', null, null];
    }

    private function isAdminPost(): bool
    {
        return \str_ends_with($this->request->scriptName, self::ADMIN_POST_SCRIPT);
    }

    /**
     * The action admin-post.php dispatches, computed as it does: sanitize_text_field() on a string, an
     * empty() value (before or after sanitizing) meaning no action. Kept only when a handler is registered
     * for it: without one WordPress answers 400, and an unregistered value is client-chosen text.
     */
    private function adminPostAction(): ?string
    {
        // WP_ADMIN decides the context before wp-load.php: a request that dies in wp_maintenance(), on a plugin
        // fatal or a dead database ends without the functions below. pluggable.php loads after plugin.php and
        // formatting.php, so is_user_logged_in() implies the other two.
        if (!\function_exists('is_user_logged_in')) {
            return null;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- sanitized below and not unslashed, as admin-post.php does; compared with registered hook names, kept only when one matches.
        $raw = $_REQUEST['action'] ?? null;
        if (!\is_string($raw)) {
            return null;
        }
        $action = \sanitize_text_field($raw);
        if (\in_array($action, self::EMPTY_ACTIONS, true)) {
            return null;
        }
        $hook = (\is_user_logged_in() ? 'admin_post_' : 'admin_post_nopriv_') . $action;

        return \has_action($hook) ? $action : null;
    }

    private function tracer(): Tracer
    {
        return $this->tracer ?? throw new LogicException('AdminCollector is not registered.');
    }
}
