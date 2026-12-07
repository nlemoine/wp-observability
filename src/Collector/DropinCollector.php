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
 * One span per drop-in load, advanced-cache.php and object-cache.php, named after the file as plugin load spans are,
 * waiting for wp.bootstrap to adopt it. No hook surrounds either include: the start is a callback last on the filter
 * WordPress applies right before it, when the filtered value lets the file load and the file exists (and, for the
 * object cache, wp_cache_init() is still undefined); it places a PreinitializedHook under a package hook name, and the
 * end is the rebuild WordPress runs right after the include, which iterates that marker. The object-cache.php span is
 * the file load only: most drop-ins connect later, in wp_cache_init(), inside wp.bootstrap.
 *
 * A page-cache hit exits inside advanced-cache.php: ShutdownHandler::handleShutdown() calls end() before closing
 * wp.bootstrap, which then adopts the span. A marker whose rebuild never came gives no span and goes at the next early hook, as does the
 * empty WP_Hook a rebuild leaves under the package hook name: at enable_loading_object_cache_dropin for
 * advanced-cache.php, at the end of wp.bootstrap for object-cache.php. A detail collector: on exported traces only,
 * through the spans limit (type dropin), but never dropped for its duration. WP-CLI turns
 * enable_loading_advanced_cache_dropin off: no span there.
 *
 * The window closes at the first enable_loading_object_cache_dropin, which wp_start_object_cache() applies on every
 * request: later firings of either filter start nothing (WP_Site_Health::check_for_page_caching() applies the
 * advanced-cache one again at runtime). A late boot, $timestart already set at register(), registers nothing: no
 * drop-in loads after it.
 */
final class DropinCollector implements CollectorInterface
{
    /** @var array<string, array{string, string}> each drop-in's filter and the package hook name of its marker */
    private const array DROPINS = [
        'advanced-cache.php' => ['enable_loading_advanced_cache_dropin', 'wp_observability_advanced_cache'],
        'object-cache.php' => ['enable_loading_object_cache_dropin', 'wp_observability_object_cache'],
    ];

    /** @var array<string, int> the start of each drop-in load in progress, by file */
    private array $starts = [];

    private ?Tracer $tracer = null;

    /** The bootstrap window, closed at the first enable_loading_object_cache_dropin. */
    private bool $isClosed = false;

    /** @var \Closure(string): bool */
    private readonly \Closure $fileExists;

    /** @var \Closure(string): bool */
    private readonly \Closure $functionExists;

    private readonly Timestart $timestart;

    /**
     * @param ?callable(string): bool $fileExists     whether the drop-in file exists in WP_CONTENT_DIR; defaults to
     *                                                file_exists(), only ever called inside the callbacks
     * @param ?callable(string): bool $functionExists defaults to function_exists(), asked for wp_cache_init
     * @param ?callable(): mixed      $timestart      reads WordPress's $timestart at register(), through Timestart; defaults to the global
     */
    public function __construct(
        private readonly HooksInterface $hooks,
        private readonly Marks $marks,
        private readonly ClockInterface $clock,
        private readonly SpansLimit $limit,
        private readonly HookRegistryInterface $registry,
        ?callable $fileExists = null,
        ?callable $functionExists = null,
        ?callable $timestart = null,
    ) {

        $this->fileExists = $fileExists === null ? static fn (string $file): bool => \defined('WP_CONTENT_DIR') && \file_exists(\WP_CONTENT_DIR . '/' . $file) : $fileExists(...);
        $this->functionExists = $functionExists === null ? \function_exists(...) : $functionExists(...);
        $this->timestart = new Timestart($timestart);
    }

    public function register(Tracer $tracer): void
    {
        $this->tracer = $tracer;
        // A late boot: wp-settings.php is past both drop-ins. Reading $timestart here is Timestart's documented exception.
        if ($this->timestart->get() !== null) {
            return;
        }
        $this->hooks->addFilterSideEffectLast(self::DROPINS['advanced-cache.php'][0], function (mixed $isEnabled): void {
            if (!$this->isClosed) {
                $this->start('advanced-cache.php', $isEnabled);
            }
        }, 1);
        $this->hooks->addFilterSideEffectLast(self::DROPINS['object-cache.php'][0], function (mixed $isEnabled): void {
            if ($this->isClosed) {
                return;
            }
            $this->isClosed = true;
            // The first early hook after advanced-cache.php.
            $this->remove('advanced-cache.php');
            // wp_start_object_cache() loads the file only while it is undefined: an advanced-cache.php may have loaded it.
            if (!($this->functionExists)('wp_cache_init')) {
                $this->start('object-cache.php', $isEnabled);
            }
        }, 1);
        $this->marks->addListener(Mark::BOOTSTRAP_END, function (): void {
            $this->remove('object-cache.php');
        });
    }

    /**
     * Closes the drop-in loads still in progress now: a page-cache hit exited inside advanced-cache.php. Bootstrap's
     * final step calls it before PhaseCollector::end(), so that wp.bootstrap adopts the span. Idempotent.
     */
    public function end(): void
    {
        $now = $this->clock->now();
        foreach ($this->starts as $file => $start) {
            $this->record($file, $start, $now);
        }
        $this->starts = [];
    }

    /** WordPress loads the file when the filtered value is truthy and the file exists. */
    private function start(string $file, mixed $isEnabled): void
    {
        if (!$isEnabled || !($this->fileExists)($file)) {
            return;
        }
        $this->starts[$file] = $this->clock->now();
        $this->registry->set(self::DROPINS[$file][1], onIterate: function () use ($file): void {
            $this->stop($file);
        });
    }

    private function stop(string $file): void
    {
        $start = $this->starts[$file] ?? null;
        unset($this->starts[$file]);
        if ($start !== null) {
            $this->record($file, $start, $this->clock->now());
        }
    }

    /** A marker the rebuild never iterated, or the empty WP_Hook the rebuild left: no span, no entry. */
    private function remove(string $file): void
    {
        unset($this->starts[$file]);
        $this->registry->remove(self::DROPINS[$file][1]);
    }

    private function record(string $file, int $start, int $end): void
    {
        $tracer = $this->tracer;
        // No duration: a drop-in is never dropped for being short. On a page-cache hit its span is the whole trace and
        // the hit writes no root counter, so a filtered one would hide the hit uncounted.
        if (!$tracer instanceof Tracer || $tracer->hasEnded() || !$this->limit->consume('dropin')) {
            return;
        }
        $tracer->recordSpan($file, $start, $end, SpanKind::Internal, Attributes::create([
            'wp.component.type' => ComponentType::Dropin->value,
            'wp.component.name' => $file,
        ]));
    }
}
