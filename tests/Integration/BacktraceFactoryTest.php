<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use Composer\Autoload\ClassLoader;
use Mantle\Testkit\TestCase;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Component\Backtrace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The directories read from the real constants: a hook fired by core code is attributed to core. A call made from a
 * test is package infrastructure, so the symlinked plugins make theirs from a file of their own, loaded through the
 * installed path as WordPress loads a plugin, with what wp_register_plugin_realpath() stores in $wp_plugin_paths.
 */
final class BacktraceFactoryTest extends TestCase
{
    private const string PLUGIN = "<?php\n\nreturn (new \\n5s\\WpObservability\\Collector\\BacktraceFactory())->create();\n";

    /** @return iterable<string, array{string, \Closure(): mixed, string}> */
    public static function coreHooks(): iterable
    {
        yield 'a filter' => ['bloginfo', static fn (): mixed => \get_bloginfo('name', 'display'), 'get_bloginfo'];
        // No template part of that name exists: nothing is loaded.
        yield 'an action' => ['get_template_part_wpobs', static fn (): mixed => \get_template_part('wpobs'), 'get_template_part'];
    }

    #[Test]
    #[DataProvider('coreHooks')]
    public function aHookFiredByCoreIsAttributedToTheCoreFunctionThatFiredIt(string $hook, \Closure $fire, string $function): void
    {
        $factory = new BacktraceFactory(\array_keys(ClassLoader::getRegisteredLoaders()));
        $backtrace = null;
        \add_filter($hook, static function (mixed $value) use ($factory, &$backtrace): mixed {
            $backtrace ??= $factory->create();

            return $value;
        });

        $fire();

        $this->assertInstanceOf(Backtrace::class, $backtrace);
        $attributes = $backtrace->getAttributes();
        $this->assertSame('core', $attributes['wp.component.type'] ?? null);
        $this->assertSame($function, $attributes['code.function.name'] ?? null);
        $this->assertSame('wp-includes/general-template.php', $attributes['code.file.path'] ?? null);
        $this->assertIsInt($attributes['code.line.number'] ?? null);
    }

    #[Test]
    public function aCoreFileIsClassifiedAndShownRelativeToTheInstall(): void
    {
        $factory = new BacktraceFactory(\array_keys(ClassLoader::getRegisteredLoaders()));
        // As load_template() would get it: not resolved, with a dot segment.
        $file = \ABSPATH . \WPINC . '/./template.php';

        $this->assertSame(['wp.component.type' => 'core', 'code.file.path' => 'wp-includes/template.php'], $factory->createAttributesFromFile($file));
    }

    /** Removes what a test set up, as far as it got: the symlink, then the plugin directory and its file. */
    private function remove(string $link, string $dir): void
    {
        if (\is_link($link)) {
            \unlink($link); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a test's symlink, not a WordPress file.
        }
        if (\is_file($dir . '/plugin.php')) {
            \unlink($dir . '/plugin.php'); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a test's temporary directory, not a WordPress file.
        }
        if (\is_dir($dir)) {
            \rmdir($dir); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- a test's temporary directory, not a WordPress file.
        }
    }

    #[Test]
    public function aPluginSymlinkedFromOutsideTheInstallIsNamedAndShownAsInstalled(): void
    {
        $name = 'wpobs-symlinked-' . \bin2hex(\random_bytes(4));
        $real = \realpath(\sys_get_temp_dir()) . '/' . $name . '-real';
        $installed = \WP_PLUGIN_DIR . '/' . $name;
        $paths = $GLOBALS['wp_plugin_paths'];
        try {
            \mkdir($real); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- a test's temporary directory, not a WordPress file.
            \file_put_contents($real . '/plugin.php', self::PLUGIN); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test's temporary directory, not a WordPress file.
            \symlink($real, $installed);
            $GLOBALS['wp_plugin_paths'] = [\wp_normalize_path($installed) => \wp_normalize_path($real)];
            $backtrace = include $installed . '/plugin.php';
        } finally {
            $GLOBALS['wp_plugin_paths'] = $paths;
            $this->remove($installed, $real);
        }

        $this->assertInstanceOf(Backtrace::class, $backtrace);
        $attributes = $backtrace->getAttributes();
        $this->assertSame('plugin', $attributes['wp.component.type'] ?? null);
        $this->assertSame($name, $attributes['wp.component.name'] ?? null);
        $this->assertSame('wp-content/plugins/' . $name . '/plugin.php', $attributes['code.file.path'] ?? null);
        $this->assertSame(3, $attributes['code.line.number'] ?? null);
    }

    #[Test]
    public function aPluginInstalledUnderASymlinkAboveTheInstallIsShownRelativeToIt(): void
    {
        // A Deployer or Capistrano "current" symlink in WP_CONTENT_DIR makes WordPress register every plugin as an alias.
        $name = 'wpobs-current-' . \bin2hex(\random_bytes(4));
        $current = \realpath(\sys_get_temp_dir()) . '/' . $name;
        $real = \WP_PLUGIN_DIR . '/' . $name;
        $paths = $GLOBALS['wp_plugin_paths'];
        try {
            \mkdir($real); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- a test's temporary directory, not a WordPress file.
            \file_put_contents($real . '/plugin.php', self::PLUGIN); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test's temporary directory, not a WordPress file.
            \symlink(\realpath(\ABSPATH), $current);
            $GLOBALS['wp_plugin_paths'] = [$current . '/wp-content/plugins/' . $name => \wp_normalize_path($real)];
            $backtrace = include $current . '/wp-content/plugins/' . $name . '/plugin.php';
        } finally {
            $GLOBALS['wp_plugin_paths'] = $paths;
            $this->remove($current, $real);
        }

        $this->assertInstanceOf(Backtrace::class, $backtrace);
        $attributes = $backtrace->getAttributes();
        $this->assertSame('plugin', $attributes['wp.component.type'] ?? null);
        $this->assertSame($name, $attributes['wp.component.name'] ?? null);
        $this->assertSame('wp-content/plugins/' . $name . '/plugin.php', $attributes['code.file.path'] ?? null);
    }
}
