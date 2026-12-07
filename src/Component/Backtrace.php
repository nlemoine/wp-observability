<?php

declare(strict_types=1);

namespace n5s\WpObservability\Component;

/**
 * The component a call came from, and the caller. A frame whose enclosing function is infrastructure (the package,
 * wp-hook-kit, the classes and functions the adapter passes: the hook dispatch, wpdb, WP_Http) is never classified,
 * wherever it sits: Query Monitor's trim_top_frames() trims the leading ones, and skipping the others too keeps the
 * hook machinery, wpdb and WP_Http from ever being the caller. Then the first plugin or mu-plugin frame wins at once
 * (QM's rule), else the best of theme, drop-in, core. Pure: frames and directories come from the adapter, and no
 * WordPress function is called, so classifying never runs a query.
 *
 * With a limit the walk stops after that many frames outside the infrastructure, and when none of them belongs to a
 * component the caller is the last of them that has a file, under its absolute path: with a limit of one, the literal
 * caller, whoever owns its file (a span third-party code asked for, which a Composer library or the project's own code
 * may be). A frame without file counts, and is never the caller.
 *
 * getFrames() lists every frame under the same rules, the infrastructure included: a stack trace, where the walk only
 * names one caller.
 */
final readonly class Backtrace
{
    /**
     * The package and wp-hook-kit: their frames, closures included, are never the caller.
     *
     * @internal also the package's leading frames ExceptionDataFactory cuts
     */
    public const array PACKAGE_NAMESPACES = ['n5s\\WpObservability\\', 'n5s\\WpHookKit\\'];

    /** What PHP reports as the function of file-scope code: it has no function name. */
    private const array PSEUDO_FUNCTIONS = ['include', 'include_once', 'require', 'require_once', 'eval'];

    /** PHP names an anonymous class "{parent or class}@anonymous", a NUL byte, then its file, line and a hex counter. */
    private const string ANONYMOUS_CLASS_SUFFIX = '~@anonymous\x00.*?:\d+\$[0-9a-f]+~s';

    /** PHP names eval()'d code after the file and line of the eval() call, the outermost one when evals nest. */
    private const string EVAL_CODE = '~^(.+?)\((\d+)\) : eval\(\)\'d code~';

    private ?Component $component;

    private ?Frame $caller;

    /** @var list<array{string, ?ComponentType, ?string}> */
    private array $candidates;

    /**
     * @param list<array{function: string, class?: string, type?: string, file?: string, line?: int}> $frames innermost first, as debug_backtrace() lists them
     * @param list<string> $classes infrastructure classes, their subclasses included
     * @param list<string> $functions infrastructure functions
     * @param int $limit the frames outside the infrastructure the walk may classify; 0, the default, sets no limit,
     *                   as for debug_backtrace()
     */
    public function __construct(
        private array $frames,
        private FileDirs $dirs,
        array $classes = [],
        array $functions = [],
        int $limit = 0,
    ) {

        $this->candidates = $this->candidates($dirs);
        $isLimited = $limit > 0;
        $walked = $isLimited ? $this->take($this->frames, $classes, $functions, $limit) : $this->frames;
        [$index, $component] = $this->find($this->frames, $walked, $this->candidates, $classes, $functions);
        if ($isLimited) {
            $index ??= $this->lastKey($walked);
        }
        $this->component = $component;
        // Only a component's file is shown relative to the install: any other keeps its absolute path.
        $this->caller = $index === null ? null : $this->frame($index, $component instanceof Component);
    }

    public function getComponent(): ?Component
    {
        return $this->component;
    }

    public function getCaller(): ?Frame
    {
        return $this->caller;
    }

    /** @return array<string, int|string> wp.component.* and code.*, the attributes of a detail span; code.* alone for a caller no component owns */
    public function getAttributes(): array
    {
        $attributes = [];
        if ($this->component instanceof Component) {
            $attributes['wp.component.type'] = $this->component->type->value;
            if ($this->component->name !== null) {
                $attributes['wp.component.name'] = $this->component->name;
            }
        }
        $caller = $this->caller;
        if (!$caller instanceof Frame) {
            return $attributes;
        }
        if ($caller->function !== null) {
            $attributes['code.function.name'] = $caller->class === null ? $caller->function : $caller->class . $caller->type . $caller->function;
        }
        $attributes['code.file.path'] = $caller->file;
        if ($caller->line !== null) {
            $attributes['code.line.number'] = $caller->line;
        }

        return $attributes;
    }

    /**
     * Every frame, innermost first, the infrastructure included: each the call's file and line and the function that
     * call was made in (the function the next frame entered; the outermost frame has none). A file is relative to the
     * install when a component owns it, absolute otherwise (vendor/ included), eval()'d code is shown at its eval()
     * call, and a frame without a file keeps an empty one. After Sentry's Stacktrace::getFrames().
     *
     * @param int $limit the frames returned, the innermost ones; 0, the default, returns them all, as for
     *                   debug_backtrace()
     * @return list<Frame>
     */
    public function getFrames(int $limit = 0): array
    {
        $count = $limit > 0 ? \min($limit, \count($this->frames)) : \count($this->frames);
        $owned = [];
        $frames = [];
        for ($index = 0; $index < $count; ++$index) {
            $file = $this->normalize($this->callsite($this->frames[$index]['file'] ?? '', null)[0]);
            if (!\array_key_exists($file, $owned)) {
                $owned[$file] = $this->classify($file, $this->candidates) instanceof Component;
            }
            $frames[] = $this->frame($index, $owned[$file]);
        }

        return $frames;
    }

    /**
     * The outermost frame has no enclosing function: never infrastructure.
     *
     * @param ?array{function: string, class?: string, type?: string, file?: string, line?: int} $enclosing
     * @param list<string> $classes
     * @param list<string> $functions
     */
    private function isInfrastructure(?array $enclosing, array $classes, array $functions): bool
    {
        if ($enclosing === null) {
            return false;
        }
        $class = $enclosing['class'] ?? null;
        if ($class === null) {
            return \in_array($enclosing['function'], $functions, true);
        }
        foreach (self::PACKAGE_NAMESPACES as $namespace) {
            if (\str_starts_with($class, $namespace)) {
                return true;
            }
        }
        foreach ($classes as $infrastructure) {
            // The exact name first: is_a() answers false for a class that is not loaded.
            if (\strcasecmp($class, $infrastructure) === 0 || \is_a($class, $infrastructure, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The first $limit frames whose enclosing function is not infrastructure, under their index in the backtrace: what
     * a walk with a limit looks at. After Laravel's Collection::take().
     *
     * @param list<array{function: string, class?: string, type?: string, file?: string, line?: int}> $frames
     * @param list<string> $classes
     * @param list<string> $functions
     * @return array<int, array{function: string, class?: string, type?: string, file?: string, line?: int}>
     */
    private function take(array $frames, array $classes, array $functions, int $limit): array
    {
        $taken = [];
        foreach ($frames as $index => $frame) {
            if ($this->isInfrastructure($frames[$index + 1] ?? null, $classes, $functions)) {
                continue;
            }
            $taken[$index] = $frame;
            if (\count($taken) === $limit) {
                break;
            }
        }

        return $taken;
    }

    /**
     * The key, in the backtrace, of the last frame that has a file: the caller of a walk with a limit that found no
     * component. After array_key_last(), which returns a key too.
     *
     * @param array<int, array{function: string, class?: string, type?: string, file?: string, line?: int}> $frames
     */
    private function lastKey(array $frames): ?int
    {
        foreach (\array_reverse($frames, true) as $index => $frame) {
            if (($frame['file'] ?? '') !== '') {
                return $index;
            }
        }

        return null;
    }

    /**
     * Each file is classified once per backtrace (a stack repeats class-wp-hook.php and plugin.php); a frame's
     * enclosing function is only looked at when its component could change the result, and then again for a frame a
     * limit took, which was judged already.
     *
     * @param list<array{function: string, class?: string, type?: string, file?: string, line?: int}> $frames
     * @param array<int, array{function: string, class?: string, type?: string, file?: string, line?: int}> $walked the frames to look at, by their index in $frames: all of them, or those a limit takes
     * @param list<array{string, ?ComponentType, ?string}> $candidates
     * @param list<string> $classes
     * @param list<string> $functions
     * @return array{?int, ?Component} the index of the winning frame and its component
     */
    private function find(array $frames, array $walked, array $candidates, array $classes, array $functions): array
    {
        $best = null;
        $bestIndex = null;
        // A frame without file (a callback invoked by an internal function such as array_map()) is never classified.
        $components = ['' => null];
        foreach ($walked as $index => $frame) {
            $file = $frame['file'] ?? '';
            if (!\array_key_exists($file, $components)) {
                $components[$file] = $this->classify($this->normalize($this->callsite($file, null)[0]), $candidates);
            }
            $component = $components[$file];
            if (!$component instanceof Component || ($best instanceof Component && $this->rank($component->type) >= $this->rank($best->type)) || $this->isInfrastructure($frames[$index + 1] ?? null, $classes, $functions)) {
                continue;
            }
            if (\in_array($component->type, [ComponentType::Plugin, ComponentType::MuPlugin], true)) {
                return [$index, $component];
            }
            $best = $component;
            $bestIndex = $index;
        }

        return [$bestIndex, $best];
    }

    /**
     * Directories with what they hold, the longest first, so a plugin directory inside the content directory, or a
     * vendor directory inside ABSPATH, wins over its parent. A null type marks a vendor directory: skipped. Each
     * directory carries its trailing slash, so that a prefix stops at a path segment.
     *
     * @return list<array{string, ?ComponentType, ?string}> directory and slash, type, fixed name (an alias's installed plugin)
     */
    private function candidates(FileDirs $dirs): array
    {
        $candidates = \array_map(static fn (string $dir): array => [$dir . '/', null, null], $dirs->vendorDirs);
        foreach ($dirs->pluginAliases as $real => $installed) {
            $candidates[] = [$real . '/', ComponentType::Plugin, \basename($installed)];
        }
        foreach ($dirs->themeRoots as $root) {
            $candidates[] = [$root . '/', ComponentType::Theme, null];
        }
        foreach ([[$dirs->pluginDir, ComponentType::Plugin], [$dirs->muPluginDir, ComponentType::MuPlugin], [$dirs->contentDir, ComponentType::Dropin], [$dirs->abspath, ComponentType::Core]] as [$dir, $type]) {
            if ($dir !== null) {
                $candidates[] = [$dir . '/', $type, null];
            }
        }
        \usort($candidates, static fn (array $a, array $b): int => \strlen($b[0]) <=> \strlen($a[0]));

        return $candidates;
    }

    /** @param list<array{string, ?ComponentType, ?string}> $candidates */
    private function classify(string $file, array $candidates): ?Component
    {
        foreach ($candidates as [$dir, $type, $name]) {
            if (!\str_starts_with($file, $dir)) {
                continue;
            }
            $relative = \substr($file, \strlen($dir));

            return match ($type) {
                null => null,
                ComponentType::Dropin => \str_contains($relative, '/') ? null : new Component(ComponentType::Dropin, $relative),
                ComponentType::Core => new Component(ComponentType::Core),
                default => new Component($type, $name ?? \explode('/', $relative, 2)[0]),
            };
        }

        return null;
    }

    /** A plugin or mu-plugin wins at once; then theme, drop-in, core. */
    private function rank(ComponentType $type): int
    {
        return match ($type) {
            ComponentType::Plugin, ComponentType::MuPlugin => 0,
            ComponentType::Theme => 1,
            ComponentType::Dropin => 2,
            ComponentType::Core => 3,
        };
    }

    /**
     * Where a frame's call was made: eval()'d code is reported at the eval() call, whose file and line PHP puts in the
     * name it gives the code.
     *
     * @return array{string, ?int}
     */
    private function callsite(string $file, ?int $line): array
    {
        if (!\str_contains($file, "eval()'d code") || \preg_match(self::EVAL_CODE, $file, $match) !== 1) {
            return [$file, $line];
        }

        return [$match[1], (int) $match[2]];
    }

    /**
     * The frame at $index: its call site, relative to the install when $isOwned, and its enclosing function.
     */
    private function frame(int $index, bool $isOwned): Frame
    {
        $file = $this->frames[$index]['file'] ?? '';
        [$callsite, $line] = $this->callsite($file, $this->frames[$index]['line'] ?? null);
        $path = $this->normalize($callsite);
        $relative = $isOwned ? $this->relative($path, $this->dirs) : $path;
        [$function, $class, $type] = $this->describe($this->frames[$index + 1] ?? null, $file, $relative);

        return new Frame($function, $relative, $line, $class, $type);
    }

    /**
     * The enclosing function, its class and its call type, without the file PHP puts in some names: a closure declared
     * outside any function is named after its file, which is $file (the call was made inside it), shown as $relative
     * like code.file.path; an anonymous class is cut after "@anonymous" (Monolog's Utils::getClass()), in a closure's
     * name too. No function, so no class either, for file-scope code, for an empty name, and when a NUL byte would
     * remain.
     *
     * @param ?array{function: string, class?: string, type?: string, file?: string, line?: int} $frame
     * @return array{?string, ?string, ?string} the function, the class and the call type
     */
    private function describe(?array $frame, string $file, string $relative): array
    {
        $class = $frame['class'] ?? '';
        if ($frame === null || ($class === '' && \in_array($frame['function'], self::PSEUDO_FUNCTIONS, true))) {
            return [null, null, null];
        }
        $anonymous = \strpos($class, "@anonymous\0");
        if ($anonymous !== false) {
            $class = \substr($class, 0, $anonymous + \strlen('@anonymous'));
        }
        $function = \str_replace('{closure:' . $file . ':', '{closure:' . $relative . ':', $frame['function']);
        if (\str_contains($function, "\0")) {
            $function = \preg_replace(self::ANONYMOUS_CLASS_SUFFIX, '@anonymous', $function);
        }
        if ($function === null || $function === '' || \str_contains($function . $class, "\0")) {
            return [null, null, null];
        }

        return $class === '' ? [$function, null, null] : [$function, $class, $frame['type'] ?? '->'];
    }

    /**
     * An alias is shown as the installed plugin, the longest real directory that matches, as classify() picks it; then
     * ABSPATH is stripped, or, for a path outside it, the parent of the content directory (QM's standard_dir() order).
     */
    private function relative(string $file, FileDirs $dirs): string
    {
        $alias = '';
        foreach (\array_keys($dirs->pluginAliases) as $real) {
            $real = (string) $real;
            if (\strlen($real) > \strlen($alias) && \str_starts_with($file, $real . '/')) {
                $alias = $real;
            }
        }
        if ($alias !== '') {
            $file = $dirs->pluginAliases[$alias] . \substr($file, \strlen($alias));
        }
        foreach ([$dirs->abspath, $dirs->contentDir === null ? null : \dirname($dirs->contentDir)] as $root) {
            if ($root !== null && \str_starts_with($file, $root . '/')) {
                return \substr($file, \strlen($root) + 1);
            }
        }

        return $file;
    }

    private function normalize(string $file): string
    {
        return \str_replace('\\', '/', $file);
    }
}
