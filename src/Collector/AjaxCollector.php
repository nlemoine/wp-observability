<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Trace\Tracer;
use n5s\WpObservability\Transaction\TransactionName;
use n5s\WpObservability\Transaction\TransactionNamerInterface;

/**
 * admin-ajax.php: the name "ajax[.{action}]" (AdminCollector declares the wp.ajax phase, from the end of admin_init,
 * after which the file registers the core handlers and dispatches, to the shutdown). No hook of its own: the context
 * is constant-decided and the action is read at the end of the request: no earlier hook sees the core
 * handlers.
 */
final class AjaxCollector implements CollectorInterface, TransactionNamerInterface
{
    /** What empty() rejects among strings: admin-ajax.php answers 400 to both before admin_init. */
    private const array EMPTY_ACTIONS = ['', '0'];

    private ?Tracer $tracer = null;

    private bool $named = false;

    public function register(Tracer $tracer): void
    {
        $this->tracer = $tracer;
    }

    public function nameTransaction(): void
    {
        if ($this->named) {
            return;
        }
        $root = $this->tracer()->getRootSpan();
        // The integrator ended the root span, directly or through Tracer::end(): no misuse to report.
        if (!$root->isRecording() || RequestContext::fromSpan($root) !== RequestContext::Ajax) {
            return;
        }
        $method = $root->getAttributes()->get('http.request.method');
        $action = $this->action();
        $root->updateName(TransactionName::format(\is_string($method) ? $method : null, 'ajax', $action));
        if ($action !== null) {
            $root->setAttribute('wp.ajax.action', $action);
        }
        $this->named = true;
    }

    /**
     * The action admin-ajax.php dispatched: the raw request value, exactly as the file reads it, kept only
     * when a handler is registered on the variant WordPress would run (wp_ajax_ for a logged-in user,
     * wp_ajax_nopriv_ otherwise). Without one WordPress answered 400 and the value is client-chosen text.
     * An empty() value ("" or "0") is no action: the file answers 400 before looking for a handler.
     * Never add a callback to wp_ajax_{action} to learn it: that would turn the 400 into a 200.
     */
    private function action(): ?string
    {
        // DOING_AJAX is defined before wp-load.php: a request that died before pluggable.php (maintenance
        // mode, a plugin fatal) still reaches the end-of-request naming. pluggable.php loads after plugin.php, so
        // is_user_logged_in() implies has_action().
        if (!\function_exists('is_user_logged_in')) {
            return null;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- read raw as admin-ajax.php reads it; compared with registered hook names, kept only when one matches.
        $action = $_REQUEST['action'] ?? null;
        if (!\is_string($action) || \in_array($action, self::EMPTY_ACTIONS, true)) {
            return null;
        }
        $hook = (\is_user_logged_in() ? 'wp_ajax_' : 'wp_ajax_nopriv_') . $action;

        return \has_action($hook) ? $action : null;
    }

    private function tracer(): Tracer
    {
        return $this->tracer ?? throw new LogicException('AjaxCollector is not registered.');
    }
}
