<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Hook\HooksInterface;
use n5s\WpObservability\Phase\Boundary;
use n5s\WpObservability\Phase\Mark;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Phase\SubPhase;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\Tracer;

/**
 * What every request has, whatever its context: the trunk of the phase chain, from the root's start to the end of
 * wp_loaded, and the wp.shutdown span. Named after Laps's Core_Load_Collector. PhaseCollector registers the hook
 * callbacks of its boundaries, and records shutdown:start on every request.
 *
 * The trunk starts in wp.bootstrap (the boot's Container passes that state to PhaseCollector): everything before the first
 * plugin, from the server's start through wp-config.php, the core files, the database and the object cache.
 * wp.plugins holds the must-use, network and regular plugins, loaders included, and the muplugins_loaded and
 * plugins_loaded callbacks; wp.theme, wp.init and wp.loaded end with after_setup_theme, init and wp_loaded. The
 * neutral stretch after wp_loaded is named by the context collectors' boundaries, else at the shutdown after the
 * corrected context when its entry script does its work right there: wp.cron, wp.login, wp.xmlrpc. Admin, ajax,
 * front, rest and WP-CLI leave it unnamed there (a logged-out redirect, an ajax 400, a front script without wp()).
 *
 * The bootstrap boundary: no hook fires right before the must-use plugin loop, so candidates record a time and the
 * latest one wins when the boundary is fixed, at the first mu_plugin_loaded, network_plugin_loaded or the start of
 * muplugins_loaded. One is the add of WP_Textdomain_Registry::init(), core's only add_action('upgrader_process_complete')
 * before wp_loaded, seen by a PreinitializedHook marker on that hook: placed by register() (an exception to the pure
 * registration rule), placed again when a drop-in's rebuild left an empty WP_Hook there. The other is
 * pre_option_siteurl while WP_CONTENT_URL is undefined: wp_plugin_directory_constants() right before the loop, and not
 * a must-use plugin calling site_url() inside it. Without a candidate, wp.bootstrap ends with the first
 * mu_plugin_loaded action (that plugin then has no load span), else when muplugins_loaded starts. Once it is fixed, its
 * mark (Mark::BOOTSTRAP_END) is recorded, the candidate callbacks are removed and so is a marker still in place. A late
 * boot, $timestart already set at register(), never fixes it: no marker, no candidate callback then.
 */
final class CoreCollector implements CollectorInterface
{
    /** The hook core adds to right before the must-use plugin loop, in WP_Textdomain_Registry::init(). */
    private const string MARKER_HOOK = 'upgrader_process_complete';

    /** The latest candidate for the end of wp.bootstrap, Unix nanoseconds. */
    private ?int $candidate = null;

    /** @var list<array{string, \Closure}> the candidate callbacks, removed once the boundary is fixed */
    private array $candidates = [];

    private bool $registered = false;

    /** @var \Closure(string): bool */
    private readonly \Closure $defined;

    private readonly Timestart $timestart;

    /**
     * @param ?callable(string): bool $defined   defaults to defined(), asked for WP_CONTENT_URL when pre_option_siteurl fires
     * @param ?callable(): mixed      $timestart reads WordPress's $timestart at register(), through Timestart; defaults to the global
     */
    public function __construct(
        private readonly Marks $marks,
        private readonly HooksInterface $hooks,
        private readonly ClockInterface $clock,
        private readonly HookRegistryInterface $registry,
        ?callable $defined = null,
        ?callable $timestart = null,
    ) {

        $this->defined = $defined === null ? \defined(...) : $defined(...);
        $this->timestart = new Timestart($timestart);
    }

    /** @return list<Boundary> */
    public function boundaries(): array
    {
        $candidate = fn (): ?int => $this->candidate;

        return [
            // The bootstrap boundary at the latest candidate's time, refused without one.
            Boundary::start('mu_plugin_loaded')
                ->withFrom('wp.bootstrap')
                ->withTimestamp($candidate)
                ->withTo('wp.plugins'),
            Boundary::start('network_plugin_loaded')
                ->withFrom('wp.bootstrap')
                ->withTimestamp($candidate)
                ->withTo('wp.plugins'),
            Boundary::start('muplugins_loaded')
                ->withFrom('wp.bootstrap')
                ->withTimestamp($candidate)
                ->withTo('wp.plugins'),
            // Without a candidate: the end of the first mu_plugin_loaded action, else the start of muplugins_loaded, so
            // that without must-use plugins the network plugins stay in wp.bootstrap.
            Boundary::end('mu_plugin_loaded')->withFrom('wp.bootstrap')->withTo('wp.plugins'),
            Boundary::start('muplugins_loaded')->withFrom('wp.bootstrap')->withTo('wp.plugins'),
            Boundary::end('plugins_loaded')->withFrom('wp.plugins')->withTo('wp.theme'),
            Boundary::end('after_setup_theme')->withFrom('wp.theme')->withTo('wp.init'),
            Boundary::end('init')->withFrom('wp.init')->withTo('wp.loaded'),
            // Every context fires wp_loaded right after init: without this phase, the work plugins do there
            // (WooCommerce's Action Scheduler checks, block pattern registration) hangs under the root.
            Boundary::end('wp_loaded')->withFrom('wp.loaded')->withTo(null),
            // Read at the shutdown, before the shutdown:start mark closes the stretch.
            Boundary::start('shutdown')
                ->withFrom(null)
                ->withContexts(RequestContext::Cron->value)
                ->withName('wp.cron'),
            Boundary::start('shutdown')
                ->withFrom(null)
                ->withContexts(RequestContext::Login->value)
                ->withName('wp.login'),
            Boundary::start('shutdown')
                ->withFrom(null)
                ->withContexts(RequestContext::XmlRpc->value)
                ->withName('wp.xmlrpc'),
        ];
    }

    /**
     * wp.plugins_loaded, inside wp.plugins: the plugins' initialisation once their files loaded, the plugins_loaded
     * action from its start to its end.
     *
     * @return list<SubPhase>
     */
    public function subPhases(): array
    {
        return [new SubPhase('wp.plugins_loaded', Mark::start('plugins_loaded'), Mark::end('plugins_loaded'), 'wp.plugins')];
    }

    public function register(Tracer $tracer): void
    {
        if ($this->registered) {
            throw new LogicException('CoreCollector is already registered: a second registration would open a second wp.shutdown span.');
        }
        $this->registered = true;
        // wp.shutdown is not retroactive: it opens on the shutdown:start mark and Tracer::end() closes it
        // with the root. Registered after the collectors that close work spans on the same mark (Bootstrap).
        $this->marks->addListener(Mark::start('shutdown')->name, static function (int $epochNanos) use ($tracer): void {
            // An integrator may end the tracer before the shutdown action: that is no misuse to report.
            if ($tracer->hasEnded()) {
                return;
            }
            $tracer->startSpan('wp.shutdown', SpanKind::Internal, $epochNanos);
        });
        // One mark whichever bootstrap boundary was accepted, recorded before wp.bootstrap is emitted: the listeners of
        // Mark::BOOTSTRAP_END run first (PluginLoadCollector's first must-use start, DropinCollector's cleanup).
        foreach ([Mark::start('mu_plugin_loaded'), Mark::start('network_plugin_loaded'), Mark::start('muplugins_loaded'), Mark::end('mu_plugin_loaded')] as $mark) {
            $this->marks->addListener($mark->name, function (int $epochNanos): void {
                $this->marks->record(Mark::BOOTSTRAP_END, $epochNanos);
            });
        }
        $this->marks->addListener(Mark::BOOTSTRAP_END, function (): void {
            $this->fix();
        });
        // A late boot, too late to see the loop coming. Reading $timestart here is Timestart's documented exception.
        if ($this->timestart->get() !== null) {
            return;
        }

        $place = function (): void {
            $this->place();
        };
        // After the rebuilds that turn the marker into an empty WP_Hook: advanced-cache.php's (l.104 of wp-settings.php)
        // before enable_loading_object_cache_dropin, object-cache.php's before wp_doing_ajax (l.258), ms_loaded on a
        // multisite.
        $this->addCandidate('enable_loading_object_cache_dropin', $place);
        $this->addCandidate('wp_doing_ajax', $place);
        $this->addCandidate('ms_loaded', $place, false);
        $this->addCandidate('pre_option_siteurl', function (): void {
            if (!($this->defined)('WP_CONTENT_URL')) {
                $this->candidate = $this->clock->now();
            }
        });
        $this->place();
    }

    /** A filter observed as a side effect, or an action: first, so that the time is the hook's own. */
    private function addCandidate(string $hook, \Closure $callback, bool $isFilter = true): void
    {
        $this->candidates[] = [$hook, $callback];
        if ($isFilter) {
            $this->hooks->addFilterSideEffect($hook, $callback, \PHP_INT_MIN, 1);

            return;
        }
        $this->hooks->addAction($hook, $callback, \PHP_INT_MIN, 0);
    }

    /**
     * The marker goes where the entry is absent or the empty WP_Hook a rebuild left, never over a real hook:
     * add_filter() never leaves one empty and remove_filter() unsets an emptied entry.
     */
    private function place(): void
    {
        $entry = $this->registry->get(self::MARKER_HOOK);
        if ($entry !== null && (!$entry instanceof \WP_Hook || $entry->has_filters())) {
            return;
        }
        // A drop-in adding its own callback while the marker is in place is forwarded, but is no candidate.
        $this->registry->set(self::MARKER_HOOK, function (mixed $callback): void {
            if (\is_array($callback) && ($callback[0] ?? null) instanceof \WP_Textdomain_Registry) {
                $this->candidate = $this->clock->now();
            }
        });
    }

    /** A marker still in place goes, as a WP_Hook when something wrote to it. */
    private function fix(): void
    {
        foreach ($this->candidates as [$hook, $callback]) {
            $this->hooks->removeFilter($hook, $callback, \PHP_INT_MIN);
        }
        $marker = $this->registry->get(self::MARKER_HOOK);
        if (!$marker instanceof PreinitializedHook) {
            return;
        }
        if ($marker->callbacks === []) {
            $this->registry->remove(self::MARKER_HOOK);

            return;
        }
        $this->registry->swap(self::MARKER_HOOK, $marker->callbacks);
    }
}
