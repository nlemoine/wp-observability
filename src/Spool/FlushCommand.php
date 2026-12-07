<?php

declare(strict_types=1);

namespace n5s\WpObservability\Spool;

use n5s\WpObservability\Exception\ExceptionInterface;
use n5s\WpObservability\Hook\WpCliHooksInterface;
use n5s\WpObservability\Rescue;
use WP_CLI\Dispatcher\CommandNamespace;

/**
 * `wp observability flush`, after cboxdk's FlushCommand: one run of the drain for a system cron, which watches nothing
 * but the exit code. One of the namespace's two adapter classes: WP-CLI is touched inside a WP-CLI hook callback (the
 * registration) and inside the command's invocation only.
 *
 * It prints one line per signal, in the drain's order, and exits 0 when nothing waits and nothing was lost, or when
 * another drain holds the spool (that drain does the work); 1 when a request failed or was refused, when entries were
 * dropped (refused by a receiver in a partial success, or unreadable), when windows are left (the time ran out, or the
 * command's process does not export their signal), or when the drain stopped on a failure of the spool (files the
 * command's user cannot read or write, a Redis it cannot reach, that refuses a call or took the lock away).
 * `wp cron event run wp_observability/flush` runs the same drain and exits 0 whatever happened.
 */
final readonly class FlushCommand
{
    /** Seconds a run starts no segment and no request after: cboxdk's one-shot run, made for a cron every minute. */
    public const int TIME_LIMIT = 50;

    public function __construct(
        private WpCliHooksInterface $hooks,
        private SpoolShipper $shipper,
        private Rescue $rescue,
    ) {
    }

    /**
     * Pure: one WP-CLI hook, after the wp-config.php the boot runs in, whose callback adds the command. The namespace
     * first: WP_CLI::add_command() defers a leaf whose parent is missing. Replayed for a boot that comes after the hook.
     * The command runs once WordPress loaded, as any command: the drain needs nothing of WordPress, a site's PSR-18 client
     * may.
     */
    public function register(): void
    {
        $this->hooks->addHook('after_wp_config_load', function (): void {
            \WP_CLI::add_command('observability', CommandNamespace::class, ['shortdesc' => 'The telemetry of n5s/wp-observability.']);
            \WP_CLI::add_command('observability flush', $this, [
                'shortdesc' => 'Sends what waits in the spool to the OTLP endpoint.',
                'longdesc' => 'One run of the drain, at most ' . self::TIME_LIMIT . ' seconds, for a system cron every minute. Exits 1 when anything waits or was lost, 0 otherwise, and when another drain holds the spool.',
            ]);
        }, replay: true);
    }

    /**
     * The command: WP-CLI passes the arguments, which it takes none of. WP_CLI::error() ends the run, which WP-CLI 3
     * declares and WP-CLI 2 does not: it is the last statement of its branch, so the code reads the same under both.
     */
    public function __invoke(): void
    {
        $result = $this->rescue->run(fn (): ShipResult => $this->shipper->ship(self::TIME_LIMIT));
        if ($result instanceof ShipResult) {
            $this->printResult($result);

            return;
        }
        \WP_CLI::error('The drain failed: the site\'s log says why.');
    }

    /** What a run of the drain did, and the failure that makes the command exit 1. */
    private function printResult(ShipResult $result): void
    {
        if (!$result->isAcquired && !$result->exception instanceof ExceptionInterface) {
            \WP_CLI::log('Another drain holds the spool: it sends what waits.');

            return;
        }
        if ($result->isAcquired) {
            $this->printCounts($result);
        }
        if ($result->exception instanceof ExceptionInterface) {
            \WP_CLI::error(\sprintf('The drain stopped: %s', $result->exception->getMessage()));
        } elseif (!$result->isSuccessful()) {
            \WP_CLI::error('Not everything was sent: the lines above say what waits or was lost.');
        }
    }

    /** One line per signal, in the drain's order. */
    private function printCounts(ShipResult $result): void
    {
        foreach (SpoolShipper::SIGNALS as $signal) {
            \WP_CLI::log(\sprintf(
                '%s: %d request(s) sent with %d %s; %d request(s) failed, %d %s lost, %d rejected by the receiver, %d unreadable entry(ies), %d window(s) left.',
                $signal->value,
                $result->getRequestCount($signal),
                $result->getItemCount($signal),
                $signal->getItemLabel(),
                $result->getFailedRequestCount($signal),
                $result->getLostCount($signal),
                $signal->getItemLabel(),
                $result->getRejectedCount($signal),
                $result->getUnreadableCount($signal),
                $result->getRemainingWindowCount($signal),
            ));
        }
    }
}
