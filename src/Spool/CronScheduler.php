<?php

declare(strict_types=1);

namespace n5s\WpObservability\Spool;

use n5s\WpObservability\Hook\HooksInterface;

/**
 * The WP-Cron side of the drain, after Stream's Cron_Scheduler and Action Scheduler's queue runner: a single event,
 * scheduled on init when none waits, whose run schedules the next one a minute ahead and runs the drain once. One of
 * the namespace's two adapter classes: it touches WordPress, through the hook seam and the cron functions, inside hook
 * callbacks only; the seam contains a failing callback, a drain that throws included.
 *
 * A single event and not a recurring one: WordPress reschedules a recurring event from the interval saved with it, so
 * a site that turns the spool off or removes the package would keep a run every minute that does nothing. A single
 * event left behind runs once without a callback and is gone. Core refuses a single event identical to one already
 * scheduled within ten minutes, so two requests that both saw none, or a run fired by hand while the next one waits,
 * leave one event.
 *
 * WP-Cron runs when the site gets a visit, in a second request the visit starts at its end: a visit's telemetry leaves
 * with the cron of a later one. A host that blocks loopback requests, or a site with DISABLE_WP_CRON and nothing calling
 * wp-cron.php, never runs it: `wp observability flush` from a system cron is the other trigger.
 */
final readonly class CronScheduler
{
    /** The event's hook, after the package's wp_observability/{verb} actions. */
    public const string HOOK = 'wp_observability/flush';

    /** Seconds between two runs: one metric point per series and per minute, what an SDK's periodic reader sends. */
    public const int INTERVAL = 60;

    /**
     * Seconds a run starts no segment and no request after, Action Scheduler's limit per run: with a request's timeout
     * it stays under the 60 seconds after which core lets a second cron process start.
     */
    public const int TIME_LIMIT = 30;

    public function __construct(
        private HooksInterface $hooks,
        private SpoolShipper $shipper,
    ) {
    }

    /**
     * Pure: two callbacks, WordPress touched when they fire. The event is scheduled on init, due at once, when
     * wp_next_scheduled() says none waits, the check Action Scheduler makes on every request.
     */
    public function register(): void
    {
        $this->hooks->addAction('init', static function (): void {
            if (\wp_next_scheduled(self::HOOK) === false) {
                \wp_schedule_single_event(\time(), self::HOOK);
            }
        });
        $this->hooks->addAction(self::HOOK, function (): void {
            // The next run first, while core has already removed this one: a drain that throws or is killed leaves it in
            // place, and the runs keep a minute apart from start to start.
            \wp_schedule_single_event(\time() + self::INTERVAL, self::HOOK);
            // What it did is in the drain's own lines; nobody reads a cron event's result.
            $this->shipper->ship(self::TIME_LIMIT);
        });
    }
}
