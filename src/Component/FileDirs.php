<?php

declare(strict_types=1);

namespace n5s\WpObservability\Component;

use n5s\WpObservability\Exception\InvalidArgumentException;

/**
 * The directories the classification reads, as real, normalized paths: forward slashes (the adapter normalizes them;
 * Backtrace normalizes the frame files only), no trailing slash. The adapter gathers them from WordPress's constants
 * and globals at each event (Query Monitor's get_file_dirs()). An empty directory, a backslash or a trailing slash is
 * rejected: such a prefix would never match, or would match everything.
 */
final readonly class FileDirs
{
    /**
     * @param list<string> $themeRoots the registered theme roots
     * @param array<string, string> $pluginAliases real directory => installed plugin directory (WordPress's $wp_plugin_paths, reversed)
     * @param list<string> $vendorDirs Composer vendor directories: never a component, even under ABSPATH
     */
    public function __construct(
        public ?string $pluginDir = null,
        public ?string $muPluginDir = null,
        public array $themeRoots = [],
        public ?string $contentDir = null,
        public ?string $abspath = null,
        public array $pluginAliases = [],
        public array $vendorDirs = [],
    ) {

        $dirs = [$pluginDir, $muPluginDir, $contentDir, $abspath, ...$themeRoots, ...$vendorDirs, ...\array_keys($pluginAliases), ...\array_values($pluginAliases)];
        foreach ($dirs as $dir) {
            if ($dir !== null) {
                $this->checkDirectory((string) $dir);
            }
        }
    }

    private function checkDirectory(string $dir): void
    {
        if ($dir === '' || \str_ends_with($dir, '/') || \str_contains($dir, '\\')) {
            throw new InvalidArgumentException(\sprintf('A component directory is a non-empty path with forward slashes and no trailing slash, got "%s".', $dir));
        }
    }
}
