<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Hook\HooksInterface;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\Tracer;

/**
 * The rendering units of a page, on every exported trace: the units WordPress brackets with a start and an end hook, in
 * every context the hooks fire in (template requests, feeds, embeds, REST responses, WP-CLI, cron). They are the
 * document head and footer, each file load_template() loads (header, footer, sidebar and template parts), each WP_Query
 * loop, each content, each excerpt WordPress generates, each widget area with widgets and each classic menu. A unit
 * starts first on its start hook and ends last on its end hook, so it covers every callback the hooks hold, the theme's
 * and the plugins'. Starts are pushed and ends pop the innermost start, synchronous calls ending innermost first: by
 * position for the head, the footer, contents and excerpts, and by position within their key for template parts (the
 * file), loops (the WP_Query object), widget areas (the index) and menus (the arguments object). A start without its
 * end (an exit, a caught exception, a loop left with break and never resumed, a menu wp_nav_menu() leaves before its
 * end filter) gives no span, and an end without a start is ignored; the_post() fires loop_start only for a loop's first
 * post, so a resumed loop is one span. A keyed unit whose start fails on the clock pushes nothing, so its end may close
 * an outer start with the same key: accepted. A template that assigns $_template_file changes the file load_template()
 * passes to its end hook: that part gives no span. The spans wait under the current span until a span containing them
 * adopts them. Every unit takes a place in the spans limit but the first head and the first footer of the trace, the
 * page's: a process rendering more pages (WP-CLI, cron) gets its later ones counted. After Laps' theme events (Head Hook, Main Loop, Sidebar, Footer Hook) and Query Monitor's theme
 * collector.
 *
 * @phpstan-type Entry array{start: ?int, key: mixed, openedContents: ?int, attributes: array<string, int|string>}
 */
final class ThemeCollector implements CollectorInterface
{
    /** HttpCollector's bound, per stack: real nesting is a few levels deep, so past it the oldest start goes, an orphan. */
    private const int MAX_DEPTH = 32;

    /**
     * The open units by span name, innermost last: the head, the footer, template parts (keyed by file), contents,
     * excerpts and menus (keyed by their arguments object). A null start marks a unit that gives no span, a hand-written
     * excerpt. An excerpt keeps the number of contents opened before it.
     *
     * @var array<string, list<Entry>>
     */
    private array $open = [];

    /** The number of contents opened so far: an excerpt compares it with its own to know whether one opened since. */
    private int $openedContents = 0;

    /** @var \WeakMap<\WP_Query, list<int>> the starts of each query's open loops: a collected query takes its own */
    private \WeakMap $loops;

    /** @var array<array-key, list<int>> the starts of each widget area's open renderings, by index */
    private array $sidebars = [];

    /** @var array<string, true> the span names recorded so far: the first head and the first footer take no place */
    private array $recorded = [];

    /** @var \Closure(): ?\WP_Post */
    private readonly \Closure $getPost;

    /** @param ?callable(): ?\WP_Post $getPost get_post(), WordPress's current post; only ever called inside the callbacks */
    public function __construct(
        private readonly HooksInterface $hooks,
        private readonly ClockInterface $clock,
        private readonly SpansLimit $limit,
        private readonly BacktraceFactory $backtraces,
        ?callable $getPost = null,
    ) {

        $this->loops = new \WeakMap();
        $this->getPost = $getPost === null ? static fn (): ?\WP_Post => \get_post() : $getPost(...);
    }

    public function register(Tracer $tracer): void
    {
        foreach (['wp_head' => 'wp.head', 'wp_footer' => 'wp.footer'] as $hook => $name) {
            $this->hooks->addAction($hook, function () use ($name): void {
                $this->push($name, $this->clock->now());
            }, \PHP_INT_MIN, 0);
            // The first one is the page's, like a phase: no place in the spans limit. A process rendering more pages
            // (WP-CLI, cron) repeats it, and each later one takes a place.
            $this->hooks->addActionLast($hook, function () use ($tracer, $name): void {
                $this->end($tracer, $name, isRepeatable: $this->recorded[$name] ?? false);
            }, 0);
        }
        $this->hooks->addFilterSideEffect('the_content', function (): void {
            $this->startContent();
        }, \PHP_INT_MIN, 1);
        $this->hooks->addFilterSideEffectLast('the_content', function () use ($tracer): void {
            $this->end($tracer, 'wp.content');
        }, 1);
        // The raw excerpt and the post; a plugin may apply the filter with the text alone.
        $this->hooks->addFilterSideEffect('get_the_excerpt', function (mixed ...$arguments): void {
            $this->startExcerpt($arguments[0] ?? null, $arguments[1] ?? null);
        }, \PHP_INT_MIN, 2);
        $this->hooks->addFilterSideEffectLast('get_the_excerpt', function () use ($tracer): void {
            $this->end($tracer, 'wp.excerpt');
        }, 1);
        // load_template() passes the file, whether it is required once, and the template's arguments.
        $this->hooks->addAction('wp_before_load_template', function (mixed ...$arguments): void {
            $this->startTemplatePart($arguments[0] ?? null);
        }, \PHP_INT_MIN, 1);
        $this->hooks->addActionLast('wp_after_load_template', function (mixed ...$arguments) use ($tracer): void {
            $this->endTemplatePart($tracer, $arguments[0] ?? null);
        }, 1);
        // WP_Query passes itself to both.
        $this->hooks->addAction('loop_start', function (mixed ...$arguments): void {
            $this->startLoop($arguments[0] ?? null);
        }, \PHP_INT_MIN, 1);
        $this->hooks->addActionLast('loop_end', function (mixed ...$arguments) use ($tracer): void {
            $this->endLoop($tracer, $arguments[0] ?? null);
        }, 1);
        // dynamic_sidebar() passes the widget area's index and whether it has widgets.
        $this->hooks->addAction('dynamic_sidebar_before', function (mixed ...$arguments): void {
            $this->startSidebar($arguments[0] ?? null, $arguments[1] ?? null);
        }, \PHP_INT_MIN, 2);
        $this->hooks->addActionLast('dynamic_sidebar_after', function (mixed ...$arguments) use ($tracer): void {
            $this->endSidebar($tracer, $arguments[0] ?? null, $arguments[1] ?? null);
        }, 2);
        // wp_nav_menu() passes its arguments object after the filtered value, the same object to both filters.
        $this->hooks->addFilterSideEffect('pre_wp_nav_menu', function (mixed ...$arguments): void {
            $this->startMenu($arguments[1] ?? null);
        }, \PHP_INT_MIN, 2);
        $this->hooks->addFilterSideEffectLast('wp_nav_menu', function (mixed ...$arguments) use ($tracer): void {
            $this->endMenu($tracer, $arguments[1] ?? null);
        }, 2);
    }

    /**
     * The post of the innermost open excerpt when no content opened since it started: the content its generation
     * applies. Otherwise (no excerpt, or a loop rendered inside that content) WordPress's current post. An excerpt
     * whose post could not be read gives none: the content inherits that, rather than another post. Pushed whatever
     * the clock or the post reader does, as HttpCollector pushes its entries: this content's end must pop this entry,
     * not an outer one. The clock is read first, so a failing post reader still leaves a timed entry.
     */
    private function startContent(): void
    {
        $start = null;
        $attributes = [];
        try {
            $start = $this->clock->now();
            $excerpts = $this->open['wp.excerpt'] ?? [];
            $excerpt = $excerpts === [] ? null : $excerpts[\array_key_last($excerpts)];
            $attributes = $excerpt !== null && $excerpt['openedContents'] === $this->openedContents ? $excerpt['attributes'] : $this->postAttributes(($this->getPost)());
        } finally {
            ++$this->openedContents;
            $this->push('wp.content', $start, attributes: $attributes);
        }
    }

    /**
     * wp_trim_excerpt() generates the excerpt only when the raw one trims to nothing. A hand-written one pushes a
     * marker, a null start its end pops without a span, which still gives its post to a content applied inside. The
     * post is the filter's, else the current one: a post id is not looked up, which could run a query. The entry keeps
     * the number of contents opened so far, and is pushed whatever the clock or the post reader does: a failing clock
     * leaves a marker.
     */
    private function startExcerpt(mixed $text, mixed $post): void
    {
        $start = null;
        $attributes = [];
        try {
            $start = \is_string($text) && \trim($text) === '' ? $this->clock->now() : null;
            $attributes = $this->postAttributes($post instanceof \WP_Post ? $post : ($this->getPost)());
        } finally {
            $this->push('wp.excerpt', $start, attributes: $attributes, openedContents: $this->openedContents);
        }
    }

    private function startTemplatePart(mixed $file): void
    {
        if (\is_string($file)) {
            $this->push('wp.template_part', $this->clock->now(), $file);
        }
    }

    /** The nearest open part with the same file: a part loading itself closes innermost first, one loading another nests. */
    private function endTemplatePart(Tracer $tracer, mixed $file): void
    {
        $end = $this->clock->now();
        if (!\is_string($file)) {
            return;
        }
        $entry = $this->close('wp.template_part', $file);
        $this->record($tracer, 'wp.template_part', $entry['start'] ?? null, $end, fn (): array => $this->backtraces->createAttributesFromFile($file));
    }

    private function startLoop(mixed $query): void
    {
        if ($query instanceof \WP_Query) {
            $this->loops[$query] = $this->append($this->loops[$query] ?? [], $this->clock->now());
        }
    }

    /** Loops of different queries never mix; rewind_posts() and a second loop over a query give a second span. */
    private function endLoop(Tracer $tracer, mixed $query): void
    {
        $end = $this->clock->now();
        if (!$query instanceof \WP_Query) {
            return;
        }
        $starts = $this->loops[$query] ?? [];
        $start = \array_pop($starts);
        // A query or an index whose last start was closed keeps no empty list.
        unset($this->loops[$query]);
        if ($starts !== []) {
            $this->loops[$query] = $starts;
        }
        // Read at the end, once the loop has run.
        $this->record($tracer, 'wp.loop', $start, $end, fn (): array => $this->queryAttributes($query));
    }

    /** A widget area without widgets fires both actions with $has_widgets false: it pushes nothing, its end finds nothing. */
    private function startSidebar(mixed $index, mixed $hasWidgets): void
    {
        if ($hasWidgets !== true || !$this->isIndex($index)) {
            return;
        }
        $this->sidebars[$index] = $this->append($this->sidebars[$index] ?? [], $this->clock->now());
    }

    /** Only the end of a rendering with widgets: an empty one nested in an open area with the same index pushed nothing. */
    private function endSidebar(Tracer $tracer, mixed $index, mixed $hasWidgets): void
    {
        $end = $this->clock->now();
        if ($hasWidgets !== true || !$this->isIndex($index)) {
            return;
        }
        $starts = $this->sidebars[$index] ?? [];
        $start = \array_pop($starts);
        unset($this->sidebars[$index]);
        if ($starts !== []) {
            $this->sidebars[$index] = $starts;
        }
        $this->record($tracer, 'wp.sidebar', $start, $end, static fn (): array => ['wp.sidebar.id' => (string) $index]);
    }

    /** wp_nav_menu() casts its arguments to one stdClass: the key that pairs its two filters. */
    private function startMenu(mixed $args): void
    {
        if ($args instanceof \stdClass) {
            $this->push('wp.menu', $this->clock->now(), $args);
        }
    }

    /**
     * The nearest open menu with this arguments object; the menus above it left wp_nav_menu() early and are dropped.
     * Such an orphan start (an exit of wp_nav_menu() between pre_wp_nav_menu and wp_nav_menu, the fallback among them)
     * holds its arguments object until it is dropped this way or pushed out by MAX_DEPTH: the cap bounds what orphans
     * retain.
     */
    private function endMenu(Tracer $tracer, mixed $args): void
    {
        $end = $this->clock->now();
        if (!$args instanceof \stdClass) {
            return;
        }
        $entry = $this->close('wp.menu', $args);
        // Read at the end, once WordPress has resolved the menu.
        $this->record($tracer, 'wp.menu', $entry['start'] ?? null, $end, fn (): array => $this->menuAttributes($args));
    }

    /** @param array<string, int|string> $attributes */
    private function push(string $name, ?int $start, mixed $key = null, array $attributes = [], ?int $openedContents = null): void
    {
        $entry = ['start' => $start, 'key' => $key, 'openedContents' => $openedContents, 'attributes' => $attributes];
        $this->open[$name] = $this->append($this->open[$name] ?? [], $entry);
    }

    /**
     * The list with the value appended, past MAX_DEPTH without its oldest value.
     *
     * @template T
     * @param list<T> $list
     * @param T $value
     * @return list<T>
     */
    private function append(array $list, mixed $value): array
    {
        return \array_slice([...$list, $value], -self::MAX_DEPTH);
    }

    /**
     * An int or a string: what dynamic_sidebar() passes, or a plugin firing its actions. Any other value is ignored, a
     * float included, which as an array key would become an int and pair with another area.
     *
     * @phpstan-assert-if-true int|string $index
     */
    private function isIndex(mixed $index): bool
    {
        return \is_string($index) || \is_int($index);
    }

    /** @return ?Entry the innermost open unit: synchronous calls end innermost first */
    private function pop(string $name): ?array
    {
        $stack = $this->open[$name] ?? [];
        $entry = \array_pop($stack);
        $this->open[$name] = $stack;

        return $entry;
    }

    /**
     * The open unit with this key nearest the top. The units above it never ended (an exit, a caught exception) and are
     * dropped, HttpCollector's rule, so they cannot truncate it. Null when no open unit has the key.
     *
     * @return ?Entry
     */
    private function close(string $name, mixed $key): ?array
    {
        $stack = $this->open[$name] ?? [];
        for ($index = \count($stack) - 1; $index >= 0; --$index) {
            if ($stack[$index]['key'] === $key) {
                $this->open[$name] = \array_slice($stack, 0, $index);

                return $stack[$index];
            }
        }

        return null;
    }

    /** A unit paired by position ends: the head, the footer, a content or an excerpt. */
    private function end(Tracer $tracer, string $name, bool $isRepeatable = true): void
    {
        $end = $this->clock->now();
        $entry = $this->pop($name);
        $this->record($tracer, $name, $entry['start'] ?? null, $end, static fn (): array => $entry['attributes'] ?? [], $isRepeatable);
    }

    /**
     * No span for a marker or an end without a start, nor once an integrator has ended the tracer. A repeatable unit
     * takes its place in the limit first, so a refused one (past the limit, or shorter than the theme minimum) reads no
     * attribute; refusals are counted under "theme". A failing read still records the span, without attributes, and its
     * failure goes on to Rescue.
     *
     * @param \Closure(): array<string, bool|int|string> $attributes
     */
    private function record(Tracer $tracer, string $name, ?int $start, int $end, \Closure $attributes, bool $isRepeatable = true): void
    {
        if ($start === null || $tracer->hasEnded()) {
            return;
        }
        if ($isRepeatable && !$this->limit->consume('theme', $end - $start)) {
            return;
        }
        // Recorded whatever the read does, as a failing post reader still leaves a timed entry: the place is consumed.
        $values = [];
        try {
            $values = $attributes();
        } finally {
            $tracer->recordSpan($name, $start, $end, SpanKind::Internal, Attributes::create($values));
            $this->recorded[$name] = true;
        }
    }

    /**
     * The post's id and the root's wp.post_type; none without a post. WP_Post's properties are untyped and a plugin may
     * build one by hand: the id must be an int, or a string of digits (cast). An int is kept as given, since virtual
     * pages use negative or zero ids; any other id gives no attribute. A post type that is not a string is left out.
     *
     * @return array<string, int|string>
     */
    private function postAttributes(?\WP_Post $post): array
    {
        $id = $post instanceof \WP_Post ? $this->integer($post->ID) : null;
        if ($id === null) {
            return [];
        }
        $attributes = ['wp.post_id' => $id];
        if (\is_string($post->post_type)) {
            $attributes['wp.post_type'] = $post->post_type;
        }

        return $attributes;
    }

    /**
     * wp.query.main when is_main_query() answers a bool, wp.query.post_count when the count is an int or a string of
     * digits (cast), the post id's rule: both are untyped in WP_Query, and a plugin may override or overwrite them.
     *
     * @return array<string, bool|int>
     */
    private function queryAttributes(\WP_Query $query): array
    {
        $attributes = [];
        $isMain = $query->is_main_query();
        if (\is_bool($isMain)) {
            $attributes['wp.query.main'] = $isMain;
        }
        $count = $this->integer($query->post_count);
        if ($count !== null) {
            $attributes['wp.query.post_count'] = $count;
        }

        return $attributes;
    }

    /**
     * The location the call named, when it is a non-empty string. The menu's id when $args->menu holds the term
     * WordPress resolved (it puts it there when the call named no menu), an id or a string of digits; never a slug or
     * another name, and a menu named only with digits is read as an id. The arguments are untyped and a plugin may
     * leave anything there: any other value gives no attribute.
     *
     * @return array<string, int|string>
     */
    private function menuAttributes(\stdClass $args): array
    {
        $attributes = [];
        $location = $args->theme_location ?? null;
        if (\is_string($location) && $location !== '') {
            $attributes['wp.menu.location'] = $location;
        }
        $menu = $args->menu ?? null;
        $id = $this->integer($menu instanceof \WP_Term ? $menu->term_id : $menu);
        if ($id !== null) {
            $attributes['wp.menu.id'] = $id;
        }

        return $attributes;
    }

    /**
     * An int as given, or a string of digits cast: how an id or a count reaches an untyped WordPress property, or what
     * a plugin may leave there. Null for any other value, which gives no attribute.
     */
    private function integer(mixed $value): ?int
    {
        return match (true) {
            \is_int($value) => $value,
            \is_string($value) && \ctype_digit($value) => (int) $value,
            default => null,
        };
    }
}
