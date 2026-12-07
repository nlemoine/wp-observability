<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Component\ComponentType;
use n5s\WpObservability\Hook\HooksInterface;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\Tracer;

/**
 * One span per dynamic block WP_Block::render() renders, on every exported trace and in every context it runs in
 * (template requests, REST, feeds, WP-CLI, cron): the blocks pre_render_block announces and those a callback renders
 * directly (navigation items, the posts of a query loop, comments). A static block only concatenates HTML: the time
 * of its dynamic children stays visible through them. Every render, static ones included, pushes its start on
 * interactivity_process_directives, the first filter render() applies, and the innermost start is popped at the end of
 * render_block, which render() applies with its instance once the block is rendered: a span covers the bindings, the
 * inner blocks, the render callback and the render_block callbacks. Whether the block is dynamic, its name (its
 * type's) and its attributes are read from that instance at the end, so a misaligned stack (a plugin applying either
 * filter by hand, a caught exception) can shift a start, never a name. A short-circuited block (pre_render_block) fires neither filter.
 * The spans wait under the current span until a span containing them adopts them: a block, a theme unit, a phase.
 * Each takes a place in the spans limit unless it is shorter than the block minimum duration.
 */
final class BlockCollector implements CollectorInterface
{
    /** Twice the other collectors' bound: block nesting reached 12 on a near-empty site. Past it the oldest start goes. */
    private const int MAX_DEPTH = 64;

    /** @var list<int> the start of each open render, static ones included, innermost last */
    private array $starts = [];

    /** @var array<string, array<string, int|string>> the attributes of each block type's render callback, by type name */
    private array $callbackAttributes = [];

    public function __construct(
        private readonly HooksInterface $hooks,
        private readonly ClockInterface $clock,
        private readonly SpansLimit $limit,
        private readonly BacktraceFactory $backtraces,
    ) {
    }

    public function register(Tracer $tracer): void
    {
        // Pushed whatever the filtered value: a plugin turning the directives off still renders the block.
        $this->hooks->addFilterSideEffect('interactivity_process_directives', function (): void {
            $this->push();
        }, \PHP_INT_MIN, 1);
        // render() passes its instance after the content and the parsed block; a plugin may apply the filter without it.
        // Named parameters rather than variadic ones: no array per render.
        $this->hooks->addFilterSideEffectLast('render_block', function (mixed $content = null, mixed $parsedBlock = null, mixed $block = null) use ($tracer): void {
            $this->end($tracer, $block);
        }, 3);
    }

    private function push(): void
    {
        $this->starts[] = $this->clock->now();
        if (\count($this->starts) > self::MAX_DEPTH) {
            \array_shift($this->starts);
        }
    }

    /**
     * The checks run cheapest first, so a render that gives no span reads no attribute and reflects nothing: an end
     * without an instance pops nothing, an end on an empty stack records nothing, a static block, an ended tracer, and
     * a span refused by the limit or the block minimum stop there. A WP_Block without a registered type (freeform,
     * core/null, the renamed inner instances of query loops) is not dynamic: WordPress calls no render callback for it.
     * A core block is core whatever its callback; any other block is attributed to its callback. A failing attribute
     * read still records the span, with the name, and its failure goes on to Rescue: the place is consumed.
     */
    private function end(Tracer $tracer, mixed $block): void
    {
        $end = $this->clock->now();
        if (!$block instanceof \WP_Block) {
            return;
        }
        $start = \array_pop($this->starts);
        $type = $block->block_type;
        if ($start === null || !$type instanceof \WP_Block_Type || !$type->is_dynamic()) {
            return;
        }
        // The registry's name, not the instance's, which a plugin may change: WP_Block's properties are untyped.
        $name = $type->name;
        if (!\is_string($name) || $name === '') {
            return;
        }
        if ($tracer->hasEnded() || !$this->limit->consume('block', $end - $start)) {
            return;
        }
        $attributes = ['wp.block.name' => $name];
        try {
            if ($name === 'core/template-part') {
                $attrs = $block->parsed_block['attrs'] ?? null;
                $slug = \is_array($attrs) ? ($attrs['slug'] ?? null) : null;
                // An empty slug says nothing, as an empty menu location.
                if (\is_string($slug) && $slug !== '') {
                    $attributes['wp.template_part.slug'] = $slug;
                }
            }
            // The namespace WordPress reserves: a plugin swapping or decorating a core block's callback (WooCommerce's
            // template parts) must not take the attribution of every page's header and footer.
            $attribution = \str_starts_with($name, 'core/') ? ['wp.component.type' => ComponentType::Core->value] : $this->callbackAttributes($name, $type->render_callback);
            $attributes = [...$attributes, ...$attribution];
        } finally {
            $tracer->recordSpan($name, $start, $end, SpanKind::Internal, Attributes::create($attributes));
        }
    }

    /**
     * The file of the type's render callback, classified as a template part's file is: code.file.path, and
     * wp.component.* when a component owns it. None when reflection finds no file (an internal function) or the file is
     * not a path (a class declared in eval()'d code). Computed once per type name: the callback is fixed per type, and a
     * type registered again under the same name keeps its first attribution.
     *
     * @return array<string, int|string>
     */
    private function callbackAttributes(string $name, mixed $callback): array
    {
        if (isset($this->callbackAttributes[$name])) {
            return $this->callbackAttributes[$name];
        }
        // Kept before the lookup, as SqlCollector keeps its connection: a reflection or a classification that throws
        // costs one span its attribution, not every render of the type.
        $this->callbackAttributes[$name] = [];
        $file = $this->file($callback);
        $this->callbackAttributes[$name] = $file !== null && \is_file($file) ? $this->backtraces->createAttributesFromFile($file) : [];

        return $this->callbackAttributes[$name];
    }

    /**
     * A method of an object or an invokable object: the object's class file, not the method's, so WooCommerce's blocks
     * point at their own class rather than at AbstractBlock, which declares their render_callback, and a __call proxy
     * works too. A Class::method string or [$class, 'method']: that class's (or trait's) file. A function name or a
     * closure: its declaring file, or for the closure register_block_type_from_metadata() declares around a block.json
     * render file (which it binds as $template_path), that file. A first-class callable is a closure: its method's
     * declaring file. Null when reflection finds no file: an internal function or class.
     */
    private function file(mixed $callback): ?string
    {
        if ($callback instanceof \Closure) {
            $function = new \ReflectionFunction($callback);
            $file = $function->getFileName();
            if ($file === false) {
                return null;
            }
            $template = $function->getClosureUsedVariables()['template_path'] ?? null;

            return \is_string($template) && \str_ends_with(\str_replace('\\', '/', $file), '/wp-includes/blocks.php') ? $template : $file;
        }
        if (\is_string($callback) && !\str_contains($callback, '::')) {
            $file = (new \ReflectionFunction($callback))->getFileName();

            return $file === false ? null : $file;
        }
        $class = match (true) {
            \is_string($callback) => \strstr($callback, '::', true),
            \is_array($callback) => $callback[0] ?? null,
            default => $callback,
        };
        $isClass = \is_object($class) || (\is_string($class) && (\class_exists($class) || \trait_exists($class)));
        $file = $isClass ? (new \ReflectionClass($class))->getFileName() : false;

        return $file === false ? null : $file;
    }
}
