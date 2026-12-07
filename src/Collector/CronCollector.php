<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Hook\HooksInterface;
use n5s\WpObservability\Logs\Channel;
use n5s\WpObservability\Logs\ChannelLogger;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Phase\Mark;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Request\Constants;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\ErrorType;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use n5s\WpObservability\Trace\Span;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\Tracer;
use n5s\WpObservability\Transaction\TransactionName;
use n5s\WpObservability\Transaction\TransactionNamerInterface;

/**
 * WP-Cron: one cron.{hook} span per event run, the Cron context when wp-cron.php runs inside another request
 * (ALTERNATE_WP_CRON) and the name "cron". wp-cron.php fires no hook around an event, so (Wonolog's
 * CronDebugListener idea) the due hooks are read from wp_get_ready_cron_jobs() at wp_loaded (every scheduled
 * hook under `wp cron event run`, which may run events that are not due) and each one is bracketed at
 * PHP_INT_MIN / PHP_INT_MAX. The hook names come from the cron option: bounded by what plugins scheduled.
 */
final class CronCollector implements CollectorInterface, TransactionNamerInterface
{
    /** The actions of the cron channel, each with the word core's error_log() line gives its operation. */
    private const array ERROR_ACTIONS = ['cron_reschedule_event_error' => 'reschedule', 'cron_unschedule_event_error' => 'unschedule'];

    private ?Tracer $tracer = null;

    private bool $named = false;

    /** The snapshot is taken once: a plugin calling do_action('wp_loaded') again adds no second pair of brackets. */
    private bool $observed = false;

    /** @var \Closure(): Constants */
    private readonly \Closure $constants;

    /**
     * A numeric hook name is stored under an int key; the keys are never read back.
     *
     * @var array<array-key, list<Span>> open event spans by hook, innermost last
     */
    private array $open = [];

    /**
     * @param ?callable(): Constants $constants read inside the callbacks, not at boot: wp-config.php may define
     *                                          ALTERNATE_WP_CRON after Bootstrap::boot(), and under it wp-cron.php
     *                                          defines DOING_CRON only once the events are about to run;
     *                                          injectable for tests, which must never define DOING_CRON for
     *                                          their process
     * @param ?ChannelLogger $logger the cron channel's recorder, when the channel is on: without it the two error
     *                               actions have no listener
     */
    public function __construct(
        private readonly Marks $marks,
        private readonly HooksInterface $hooks,
        ?callable $constants = null,
        private readonly ?ChannelLogger $logger = null,
        private readonly ExceptionMessageSanitizer $sanitizer = new ExceptionMessageSanitizer(),
    ) {

        $this->constants = $constants === null ? Constants::createFromDefined(...) : $constants(...);
    }

    public function register(Tracer $tracer): void
    {
        $this->tracer = $tracer;
        // The last statement of wp-settings.php: the cron option is readable and, under ALTERNATE_WP_CRON,
        // _wp_cron() runs at priority 20 of this very hook.
        $this->hooks->addAction('wp_loaded', function () use ($tracer): void {
            $this->observeReadyEvents($tracer);
        }, \PHP_INT_MIN, 0);
        // An event that exits, or the lock check that returns out of wp-cron.php, leaves its span open.
        $this->marks->addListener(Mark::start('shutdown')->name, function (int $epochNanos): void {
            $this->endEvents($epochNanos);
        });
        $logger = $this->logger;
        if (!$logger instanceof ChannelLogger) {
            return;
        }
        // wp-cron.php fires them before it runs the event's hook, right after its own error_log() line. First, with
        // the error as core built it.
        foreach (self::ERROR_ACTIONS as $action => $operation) {
            $this->hooks->addAction($action, function (mixed $result = null, mixed $hook = null) use ($logger, $operation): void {
                $this->logError($logger, $operation, $result, $hook);
            }, \PHP_INT_MIN, 2);
        }
    }

    public function nameTransaction(): void
    {
        if ($this->named) {
            return;
        }
        $root = $this->tracer()->getRootSpan();
        // The integrator ended the root span, directly or through Tracer::end(): no misuse to report.
        if (!$root->isRecording() || RequestContext::fromSpan($root) !== RequestContext::Cron) {
            return;
        }
        $method = $root->getAttributes()->get('http.request.method');
        $root->updateName(TransactionName::format(\is_string($method) ? $method : null, 'cron'));
        $this->named = true;
    }

    private function observeReadyEvents(Tracer $tracer): void
    {
        if ($this->observed) {
            return;
        }
        $this->observed = true;
        $constants = ($this->constants)();
        // Events run in process under wp-cron.php (DOING_CRON) or alternate cron. Under WP-CLI only `wp cron event
        // run` runs them: WP-CLI defines DOING_CRON for it before loading WordPress (Runner.php:1288), so this
        // snapshot sees it, and removes wp_cron from init under ALTERNATE_WP_CRON. A command that calls spawn_cron()
        // or wp_cron() itself under ALTERNATE_WP_CRON is left unbracketed on purpose, like a hook fired by hand:
        // wp-cron.php then loads in process and defines DOING_CRON after this snapshot.
        if (!$constants->doingCron && ($constants->cli || !$constants->alternateCron)) {
            return;
        }
        // `wp cron event run` may run any scheduled event, due or not: under WP-CLI the snapshot is every scheduled
        // hook, the list the cron command itself reads. Elsewhere the call wp-cron.php makes, so
        // pre_get_ready_cron_jobs overrides (Action Scheduler, Cavalcade) are honoured. A list, not hook-keyed: PHP
        // turns a numeric key ("123") into an int, which a string parameter rejects.
        $crons = $constants->cli ? \_get_cron_array() : \wp_get_ready_cron_jobs();
        $hooks = [];
        foreach ($crons as $cronHooks) {
            foreach (\array_keys($cronHooks) as $hook) {
                $hooks[] = (string) $hook;
            }
        }
        foreach (\array_unique($hooks) as $hook) {
            $this->hooks->addAction($hook, function () use ($tracer, $hook): void {
                $this->start($tracer, $hook);
            }, \PHP_INT_MIN, 0);
            $this->hooks->addAction($hook, function () use ($hook): void {
                $this->end($hook);
            }, \PHP_INT_MAX, 0);
        }
    }

    private function start(Tracer $tracer, string $hook): void
    {
        // An integrator may end the tracer early: that is no misuse to report.
        if ($tracer->hasEnded()) {
            return;
        }
        // Only changes something under ALTERNATE_WP_CRON, where wp-cron.php runs the events inside any GET request
        // whose context is correctable (template, admin, REST, login). It defines DOING_CRON before its loop:
        // a due hook a plugin fires by hand ("run now") in another request leaves the context alone.
        $root = $tracer->getRootSpan();
        if ($root->isRecording() && ($this->constants)()->doingCron) {
            RequestContext::Cron->correct($root);
        }
        $this->open[$hook][] = $tracer->startSpan('cron.' . $hook, SpanKind::Internal, null, Attributes::create(['wp.cron.hook' => $hook]));
    }

    private function end(string $hook): void
    {
        if (($this->open[$hook] ?? []) === []) {
            return;
        }
        $span = \array_pop($this->open[$hook]);
        // PHPStan sees Span|null from array_pop(): the instanceof is the narrowing, not a runtime case.
        if ($span instanceof Span && $span->isRecording()) {
            $span->end();
        }
    }

    /** Every open event span ends at the mark, innermost first within a hook; one failing processor does not keep the others open (Tracer::end()'s pattern). */
    private function endEvents(int $epochNanos): void
    {
        $open = $this->open;
        $this->open = [];
        $failure = null;
        foreach ($open as $spans) {
            foreach (\array_reverse($spans) as $span) {
                try {
                    if ($span->isRecording()) {
                        $span->end($epochNanos);
                    }
                } catch (\Throwable $throwable) {
                    $failure ??= $throwable;
                }
            }
        }
        if ($failure instanceof \Throwable) {
            throw $failure;
        }
    }

    /**
     * One failure of the cron channel: an event wp-cron.php could not reschedule or unschedule, at the Error severity
     * (it is lost, or will run again). Its body is core's own line without the event, in English whatever the site's
     * locale: the hook, the error's code and its message through the message rule. The event itself, the third
     * argument, is never taken: its arguments are a plugin's data. A result that is no WP_Error, or a hook that is no
     * string or integer (a numeric hook name is an integer key of the cron array), does nothing. The span is the one
     * open then: wp-cron.php fires these before the event's own span starts.
     */
    private function logError(ChannelLogger $logger, string $operation, mixed $result, mixed $hook): void
    {
        if (!$result instanceof \WP_Error || !\is_string($hook) && !\is_int($hook)) {
            return;
        }
        $hook = (string) $hook;
        $type = ErrorType::fromCode($result->get_error_code());
        // A message that is no string is none.
        $message = $result->get_error_message();
        $message = \is_string($message) ? $this->sanitizer->sanitize($message) : '';
        $body = \sprintf('Cron %s event error for hook: %s, Error code: %s', $operation, $hook, $type);
        if ($message !== '') {
            $body .= ', Error message: ' . $message;
        }
        $logger->log(Channel::Cron, Severity::Error, $body, Attributes::create(['error.type' => $type, 'wp.cron.hook' => $hook]), $operation . "\0" . $hook . "\0" . $type);
    }

    private function tracer(): Tracer
    {
        return $this->tracer ?? throw new LogicException('CronCollector is not registered.');
    }
}
