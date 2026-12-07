<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Component\ComponentType;
use n5s\WpObservability\Hook\HooksInterface;
use n5s\WpObservability\Phase\Mark;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\Tracer;

/**
 * One span per plugin load, on every exported trace, named after the plugin file as Laps' Plugin_Load_Collector does.
 * Must-use and network plugins run from the end of the previous one's action (Laps' successive timestamps); the first
 * one, which no hook precedes, from the end of wp.bootstrap (Mark::BOOTSTRAP_END) when a candidate fixed it before
 * the loop, else it has none. Plugins start at extra_plugin_headers, which
 * get_plugin_data() fires through get_file_data(), after its read and before the include (wp-settings.php, since 6.7),
 * else at the end of the previous one's action. Each loop closes at its end and stays closed: the muplugins_loaded:end
 * and plugins_loaded:end marks, which PhaseCollector records on every request, are read as the state, so an action
 * fired later gets no span. The spans wait for wp.plugins to adopt them, except the network plugins of a site without
 * must-use plugins, loaded before wp.plugins starts at muplugins_loaded: wp.bootstrap adopts those.
 */
final class PluginLoadCollector implements CollectorInterface
{
    /** The end of the last mu_plugin_loaded or network_plugin_loaded action. */
    private ?int $muBoundary = null;

    /** The end of the last plugin_loaded action. */
    private ?int $pluginBoundary = null;

    /** The start of the current plugin's load: the first extra_plugin_headers since the last plugin boundary. */
    private ?int $pluginStart = null;

    /** @var array<string, true> the files a loaded action was seen for: include_once loads a file once */
    private array $loaded = [];

    /** @var \Closure(string): string */
    private readonly \Closure $basename;

    /** @param ?callable(string): string $basename a plugin file relative to its directory; defaults to plugin_basename(), only ever called inside the callbacks */
    public function __construct(
        private readonly HooksInterface $hooks,
        private readonly Marks $marks,
        private readonly ClockInterface $clock,
        private readonly SpansLimit $limit,
        ?callable $basename = null,
    ) {

        $this->basename = $basename === null ? static fn (string $file): string => \plugin_basename($file) : $basename(...);
    }

    public function register(Tracer $tracer): void
    {
        foreach (['mu_plugin_loaded' => ComponentType::MuPlugin, 'network_plugin_loaded' => ComponentType::Plugin] as $hook => $type) {
            $this->hooks->addAction($hook, function (mixed $file) use ($tracer, $type): void {
                $end = $this->clock->now();
                // muplugins_loaded closes both loops: an action fired later has no load to measure.
                $start = $this->marks->get(Mark::end('muplugins_loaded')->name) === null ? $this->muBoundary : null;
                $this->record($tracer, $file, $type, $start, $end);
                // An action fired from a callback of this one starts where this load ended.
                $this->muBoundary = $end;
                // A header read during this load (get_plugin_data() in a must-use plugin) is no start for a
                // plugin_loaded a later one fires.
                $this->pluginStart = null;
            }, \PHP_INT_MIN, 1);
            // The callbacks others hooked on the action belong to no plugin's load.
            $this->hooks->addActionLast($hook, function (): void {
                $this->muBoundary = $this->clock->now();
            }, 0);
        }
        // Recorded before the first must-use or network action's callbacks when a candidate fixed it, at their end
        // otherwise, where this collector's own last callback then moves the boundary on.
        $this->marks->addListener(Mark::BOOTSTRAP_END, function (int $epochNanos): void {
            $this->muBoundary = $epochNanos;
        });
        // The plugin loop starts after muplugins_loaded: a get_plugin_data() call made earlier does not count.
        $this->marks->addListener(Mark::end('muplugins_loaded')->name, function (): void {
            $this->pluginStart = null;
        });
        // The first call only: a plugin reading its own header while it loads does not move its start.
        $this->hooks->addFilterSideEffect('extra_plugin_headers', function (): void {
            $this->pluginStart ??= $this->clock->now();
        }, \PHP_INT_MIN, 1);
        $this->hooks->addAction('plugin_loaded', function (mixed $file) use ($tracer): void {
            $end = $this->clock->now();
            // plugins_loaded closes the loop: an action fired later has no load to measure.
            $start = $this->marks->get(Mark::end('plugins_loaded')->name) === null ? ($this->pluginStart ?? $this->pluginBoundary) : null;
            $this->record($tracer, $file, ComponentType::Plugin, $start, $end);
            // An action fired from a callback of this one starts where this load ended, or at its own header read.
            $this->pluginBoundary = $end;
            $this->pluginStart = null;
        }, \PHP_INT_MIN, 1);
        $this->hooks->addActionLast('plugin_loaded', function (): void {
            $this->pluginBoundary = $this->clock->now();
            $this->pluginStart = null;
        }, 0);
    }

    private function record(Tracer $tracer, mixed $file, ComponentType $type, ?int $start, int $end): void
    {
        // The actions are public: a malformed call, or one for a file include_once has already loaded (a plugin or a
        // loader firing the action again), is no load and consumes nothing.
        if (!\is_string($file) || $file === '' || isset($this->loaded[$file])) {
            return;
        }
        $this->loaded[$file] = true;
        if ($start === null || $tracer->hasEnded() || !$this->limit->consume('plugin', $end - $start)) {
            return;
        }
        $name = ($this->basename)($file);
        // The component is the plugin directory, or the file of a single-file plugin, as Component\Backtrace names it.
        $tracer->recordSpan($name, $start, $end, SpanKind::Internal, Attributes::create([
            'wp.component.type' => $type->value,
            'wp.component.name' => \explode('/', $name, 2)[0],
        ]));
    }
}
