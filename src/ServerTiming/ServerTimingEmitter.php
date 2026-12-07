<?php

declare(strict_types=1);

namespace n5s\WpObservability\ServerTiming;

use n5s\WpObservability\Hook\HooksInterface;
use n5s\WpObservability\Trace\Tracer;

/**
 * Sends the Server-Timing header once per request, at one point per context before output starts (see
 * register()). Gated: by default only users with manage_options see server internals. Named after Laminas'
 * SapiEmitter: the thing that writes headers to the SAPI. No collector: it records no span, so Bootstrap registers it
 * itself, never through Collectors.
 */
final class ServerTimingEmitter
{
    /** @var \Closure(): bool */
    private readonly \Closure $gate;

    /** @var \Closure(string): void */
    private readonly \Closure $sendHeader;

    /** Sent once per request: the first point reached with an open gate and something to render wins. */
    private bool $emitted = false;

    /**
     * @param ?callable(): bool $gate defaults to current_user_can('manage_options')
     * @param ?callable(string): void $sendHeader defaults to header($value, replace: false); injectable for tests
     */
    public function __construct(
        private readonly ServerTimingProcessor $processor,
        private readonly HooksInterface $hooks,
        ?callable $gate = null,
        ?callable $sendHeader = null,
    ) {

        // current_user_can() comes from capabilities.php, loaded long before the first emission point: no existence guard needed.
        $this->gate = $gate === null ? static fn (): bool => \current_user_can('manage_options') : $gate(...);
        $this->sendHeader = $sendHeader === null
            ? static function (string $header): void {
                if (!\headers_sent()) {
                    \header($header, false);
                }
            }
            : $sendHeader(...);
    }

    /**
     * One point per context, each reached before output starts: template_redirect for the template request,
     * admin_init for admin screens, admin-ajax and admin-post (their work comes after), rest_pre_serve_request
     * for a served REST request, first rather than last because every dispatch span has ended by then and a
     * plugin that serves and echoes at priority 10 would already have sent the headers. On template_redirect the
     * emitter is the first PHP_INT_MAX callback, ahead of a theme that renders and exits there (Lumberjack). On
     * admin_init it is added last (addActionLast()), after the admin_init:end mark PhaseCollector adds last too
     * (registered first), so wp.admin.init is in the header.
     */
    public function register(Tracer $tracer): void
    {
        // No parameter: the filter passes one, which PHP ignores for a closure.
        $emit = function () use ($tracer): void {
            $this->emit($tracer);
        };
        $this->hooks->addAction('template_redirect', $emit, \PHP_INT_MAX, 0);
        $this->hooks->addFilterSideEffect('rest_pre_serve_request', $emit, \PHP_INT_MIN, 1);
        $this->hooks->addActionLast('admin_init', $emit, 0);
    }

    private function emit(Tracer $tracer): void
    {
        if ($this->emitted || !($this->gate)()) {
            return;
        }
        // The phase open now is no root child yet: its finished work spans (wp.rest.dispatch) come through the tracer's
        // active parent.
        $value = $this->processor->render($tracer->getRootSpan()->getSpanId(), $tracer->getActiveSpanId());
        if ($value === '') {
            return;
        }
        ($this->sendHeader)('Server-Timing: ' . $value);
        $this->emitted = true;
    }
}
