<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Hook\HooksInterface;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Trace\Tracer;
use n5s\WpObservability\Transaction\TransactionName;
use n5s\WpObservability\Transaction\TransactionNamerInterface;

/**
 * wp-login.php: the Login context (login_init confirms or corrects the script-name guess) and the name
 * "login.{action}", the action wp-login.php resolves, replicated at the end of the request.
 */
final class LoginCollector implements CollectorInterface, TransactionNamerInterface
{
    /**
     * wp-login.php's $default_actions: the actions it handles without a login_form_{action} filter. The last one
     * is WP_Recovery_Mode_Link_Service::LOGIN_ACTION_ENTERED.
     */
    private const array DEFAULT_ACTIONS = [
        'confirm_admin_email',
        'postpass',
        'logout',
        'lostpassword',
        'retrievepassword',
        'resetpass',
        'rp',
        'register',
        'checkemail',
        'confirmaction',
        'login',
        'entered_recovery_mode',
    ];

    private ?Tracer $tracer = null;

    private bool $named = false;

    public function __construct(private readonly HooksInterface $hooks)
    {
    }

    public function register(Tracer $tracer): void
    {
        $this->tracer = $tracer;
        $this->hooks->addAction('login_init', static function () use ($tracer): void {
            $root = $tracer->getRootSpan();
            // The integrator may have ended the root span: no misuse to report.
            if ($root->isRecording()) {
                RequestContext::Login->correct($root);
            }
        }, 10, 0);
    }

    public function nameTransaction(): void
    {
        if ($this->named) {
            return;
        }
        $root = $this->tracer()->getRootSpan();
        // The integrator ended the root span, directly or through Tracer::end(): no misuse to report.
        if (!$root->isRecording() || RequestContext::fromSpan($root) !== RequestContext::Login) {
            return;
        }
        $method = $root->getAttributes()->get('http.request.method');
        $action = $this->action();
        $root->updateName(TransactionName::format(\is_string($method) ? $method : null, 'login', $action));
        $root->setAttribute('wp.login.action', $action);
        $this->named = true;
    }

    /**
     * The top of wp-login.php, replicated: the request value when it is a string, else "login"; ?key= forces
     * resetpass and ?checkemail= forces checkemail; then anything outside $default_actions without a
     * login_form_{action} filter falls back to "login". A plugin's filter makes its action valid, as in WordPress.
     */
    private function action(): string
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- read as wp-login.php reads it; compared with a fixed list and registered filter names, kept only when one matches.
        $action = $_REQUEST['action'] ?? null;
        $action = \is_string($action) ? $action : 'login';
        if (isset($_GET['key'])) {
            $action = 'resetpass';
        }
        if (isset($_GET['checkemail'])) {
            $action = 'checkemail';
        }
        // phpcs:enable
        if (\in_array($action, self::DEFAULT_ACTIONS, true)) {
            return $action;
        }
        // plugin.php may not be loaded when the request died early; without it no filter can have made the action valid.
        return \function_exists('has_filter') && \has_filter('login_form_' . $action) !== false ? $action : 'login';
    }

    private function tracer(): Tracer
    {
        return $this->tracer ?? throw new LogicException('LoginCollector is not registered.');
    }
}
