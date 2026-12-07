<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Component\Backtrace;
use n5s\WpObservability\Component\FileDirs;
use n5s\WpObservability\Component\Frame;

/**
 * Builds a Component\Backtrace at the current call: the frames of debug_backtrace() and the directories WordPress
 * knows now, read from its constants and two globals. No WordPress function is called: get_stylesheet_directory()
 * reads an option, so it could run a query from inside the SQL callback. Query Monitor's QM_Backtrace does both in
 * its constructor; the pure Backtrace cannot. Directories are read at each call: a db.php drop-in runs plugin files
 * before WP_PLUGIN_DIR exists, so nothing read early is kept. The plugin and must-use plugin directories are read
 * from their constant, and until WordPress defines it (wp_plugin_directory_constants(), long after the object cache
 * has started) from the value it will then give it: plugins/ and mu-plugins/ under WP_CONTENT_DIR. A directory that
 * is not known yet, or does not resolve, is no candidate; every other one reaches FileDirs in the form it accepts.
 */
final readonly class BacktraceFactory
{
    /** The hook dispatch, infrastructure for every event; call_user_func* appear as frames under some extensions. */
    private const array HOOK_CLASSES = ['WP_Hook'];

    private const array HOOK_FUNCTIONS = [
        'apply_filters',
        'apply_filters_ref_array',
        'apply_filters_deprecated',
        'do_action',
        'do_action_ref_array',
        'do_action_deprecated',
        'call_user_func',
        'call_user_func_array',
    ];

    /** @var list<string> */
    private array $vendorDirs;

    /** @var \Closure(string): mixed */
    private \Closure $constant;

    /**
     * @param list<string> $vendorDirs Composer vendor directories (ClassLoader::getRegisteredLoaders() keys, read by the boot's Container), resolved and normalized here, once
     * @param ?\Closure(string): mixed $constant the value of a constant, null while it is not defined; PHP's by default
     */
    public function __construct(
        array $vendorDirs = [],
        ?\Closure $constant = null,
    ) {
        $this->vendorDirs = $this->paths($vendorDirs);
        $this->constant = $constant ?? static fn (string $name): mixed => \defined($name) ? \constant($name) : null;
    }

    /**
     * @param list<string> $classes the event's own infrastructure classes (wpdb, WP_Http), subclasses included
     * @param list<string> $functions the event's own infrastructure functions
     */
    public function create(array $classes = [], array $functions = []): Backtrace
    {
        return new Backtrace(
            \debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- the frames are the data: component attribution, as Query Monitor.
            $this->dirs(),
            [...self::HOOK_CLASSES, ...$classes],
            [...self::HOOK_FUNCTIONS, ...$functions],
        );
    }

    /**
     * A Backtrace of frames read elsewhere, with the walk of create() and the directories WordPress knows now: the
     * frames of an error or a throwable, read when it happened and attributed later (Backtrace::getFrames() lists them).
     * After Sentry's StacktraceBuilder::buildFromBacktrace().
     *
     * @param list<array{function: string, class?: string, type?: string, file?: string, line?: int}> $frames innermost first, as debug_backtrace() lists them
     * @param list<string> $classes the event's own infrastructure classes, subclasses included
     * @param list<string> $functions the event's own infrastructure functions
     */
    public function createFromBacktrace(array $frames, array $classes = [], array $functions = []): Backtrace
    {
        return new Backtrace($frames, $this->dirs(), [...self::HOOK_CLASSES, ...$classes], [...self::HOOK_FUNCTIONS, ...$functions]);
    }

    /**
     * The attributes of a file rather than a call stack: code.file.path always, wp.component.* when a component owns
     * it. The file is resolved first, as backtrace files are (a template path is built from the theme directory, not
     * resolved), then classified from one frame made in it, by the same directories and rules as a caller: relative
     * and with its component when a component owns it; absolute and without one otherwise (a vendor file, a file under
     * uploads/, a file outside the install), as Query Monitor shows it. A file that does not resolve is kept as given.
     * One frame has no enclosing function: nothing is skipped as infrastructure, and there is no function name and no
     * line. After PSR-17's StreamFactoryInterface::createStreamFromFile().
     *
     * @return array<string, int|string>
     */
    public function createAttributesFromFile(string $file): array
    {
        $path = $this->path($file);
        if ($path === null) {
            return ['code.file.path' => $file];
        }
        // A frame's function is the one called there, which nothing reads for a single frame.
        $attributes = (new Backtrace([['function' => '', 'file' => $path]], $this->dirs()))->getAttributes();
        // Not classified: no caller, so no path yet.
        $attributes['code.file.path'] ??= $path;

        return $attributes;
    }

    /**
     * The attributes of the literal caller rather than of the component a call came from, for a span third-party code
     * asked for: the first frame outside the package, the hook dispatch and the entry's own infrastructure, and no
     * further out. code.* from that frame, and wp.component.* when a component owns its file: relative and with its
     * component then, absolute and without one otherwise (a Composer library, the project's own code), as
     * createAttributesFromFile() shows a file. The walk of create(), where the innermost plugin wins, would name the
     * code that called a hook for an entry used in vendor/. None when that frame has no file: an entry an internal
     * function runs, or a shutdown function. The frames are given, as debug_backtrace() lists them: whoever asks read
     * them at the call it attributes, which may be earlier than the span's record.
     *
     * @param list<array{function: string, class?: string, type?: string, file?: string, line?: int}> $frames innermost first
     * @param list<string> $classes the entry's own infrastructure classes, subclasses included
     * @param list<string> $functions the entry's own infrastructure functions
     * @return array<string, int|string>
     */
    public function createAttributesFromCaller(array $frames, array $classes = [], array $functions = []): array
    {
        return $this->createCallerBacktrace($frames, $this->dirs(), $classes, $functions)->getAttributes();
    }

    /**
     * The frame createAttributesFromCaller() describes, found by the same walk without reading a directory: its file
     * absolute, whoever owns it. What names a call site cheaply, before its attributes are worked out. Null when that
     * frame has no file. Named after Backtrace::getCaller(), which returns it, in the create* family of this factory.
     *
     * @param list<array{function: string, class?: string, type?: string, file?: string, line?: int}> $frames innermost first
     * @param list<string> $classes the entry's own infrastructure classes, subclasses included
     * @param list<string> $functions the entry's own infrastructure functions
     */
    public function createCaller(array $frames, array $classes = [], array $functions = []): ?Frame
    {
        return $this->createCallerBacktrace($frames, new FileDirs(), $classes, $functions)->getCaller();
    }

    /**
     * The one walk of the two methods above: the hook dispatch and the entry's infrastructure skipped, one frame taken.
     *
     * @param list<array{function: string, class?: string, type?: string, file?: string, line?: int}> $frames
     * @param list<string> $classes
     * @param list<string> $functions
     */
    private function createCallerBacktrace(array $frames, FileDirs $dirs, array $classes, array $functions): Backtrace
    {
        return new Backtrace($frames, $dirs, [...self::HOOK_CLASSES, ...$classes], [...self::HOOK_FUNCTIONS, ...$functions], 1);
    }

    private function dirs(): FileDirs
    {
        $themeRoots = $GLOBALS['wp_theme_directories'] ?? [];
        $pluginPaths = $GLOBALS['wp_plugin_paths'] ?? [];

        return new FileDirs(
            $this->constant('WP_PLUGIN_DIR', '/plugins'),
            $this->constant('WPMU_PLUGIN_DIR', '/mu-plugins'),
            \is_array($themeRoots) ? $this->paths($themeRoots) : [],
            $this->constant('WP_CONTENT_DIR'),
            $this->constant('ABSPATH'),
            \is_array($pluginPaths) ? $this->aliases($pluginPaths) : [],
            $this->vendorDirs,
        );
    }

    /**
     * The directory a constant names. While the constant is not defined and a default is given, the directory
     * WordPress will define it as: that default under WP_CONTENT_DIR, as wp_plugin_directory_constants() writes it. A
     * constant the site defined always wins, even when its directory does not resolve.
     */
    private function constant(string $name, ?string $default = null): ?string
    {
        $value = ($this->constant)($name);
        if ($value === null && $default !== null) {
            $content = ($this->constant)('WP_CONTENT_DIR');

            return \is_string($content) ? $this->path($content . $default) : null;
        }

        return \is_string($value) ? $this->path($value) : null;
    }

    /**
     * @param array<mixed> $dirs
     * @return list<string> the entries that resolve
     */
    private function paths(array $dirs): array
    {
        $paths = [];
        foreach ($dirs as $dir) {
            $path = \is_string($dir) ? $this->path($dir) : null;
            if ($path !== null) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * WordPress's $wp_plugin_paths maps an installed plugin directory to its real path when they differ (a symlinked
     * plugin, wp_register_plugin_realpath()); backtraces report the real path, so the alias goes the other way. Only
     * the parent of the installed directory is resolved: resolving the directory itself would follow the plugin's
     * symlink and lose its installed name, while the parent maps a symlink above the install (a Deployer "current"
     * release, which makes every plugin an alias) to the real path ABSPATH resolves to.
     *
     * @param array<mixed> $pluginPaths
     * @return array<string, string> real directory => installed directory
     */
    private function aliases(array $pluginPaths): array
    {
        $aliases = [];
        foreach ($pluginPaths as $installed => $real) {
            if (!\is_string($installed) || !\is_string($real)) {
                continue;
            }
            $parent = $this->path(\dirname($installed));
            // A trailing backslash, a file name character on Unix, becomes a slash: trimmed like one.
            $name = \rtrim(\str_replace('\\', '/', \basename($installed)), '/');
            $real = $this->path($real);
            if ($parent !== null && $name !== '' && $real !== null) {
                $aliases[$real] = $parent . '/' . $name;
            }
        }

        return $aliases;
    }

    /**
     * A real, normalized directory or file: symlinks resolved (backtrace files are real paths), forward slashes (as
     * wp_normalize_path()), no trailing slash (ABSPATH has one). Null when it does not resolve, and for the filesystem
     * root, which trimming leaves empty.
     */
    private function path(string $dir): ?string
    {
        // realpath('') is the working directory.
        $real = $dir === '' ? false : \realpath($dir);
        if ($real === false) {
            return null;
        }
        $path = \rtrim(\str_replace('\\', '/', $real), '/');

        return $path === '' ? null : $path;
    }
}
