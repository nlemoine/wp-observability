<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use Composer\Autoload\ClassLoader;
use Mantle\Testkit\TestCase;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\ExceptionDataFactory;
use n5s\WpObservability\Component\Frame;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use PHPUnit\Framework\Attributes\Test;

/**
 * The directories read from the real constants, when the data is built: a throwable created in a plugin symlinked from
 * outside the install, through a hook its own file fires, and an error a handler received there.
 */
final class ExceptionDataFactoryTest extends TestCase
{
    /** The throwable is created on line 3, inside the hook callback the file fires on line 5 at file scope. */
    private const string PLUGIN = <<<'PHP'
        <?php

        \add_filter('%1$s', static fn (): \Throwable => new \RuntimeException('Refused by https://user:hunter2@api.example.com/v1?key=hunter2'));

        return \apply_filters('%1$s', null);

        PHP;

    private function exceptions(): ExceptionDataFactory
    {
        return new ExceptionDataFactory(new BacktraceFactory(\array_keys(ClassLoader::getRegisteredLoaders())), new ExceptionMessageSanitizer());
    }

    #[Test]
    public function aThrowableFromASymlinkedPluginIsShownAsInstalledWithTheHookDispatch(): void
    {
        $name = 'wpobs-raising-' . \bin2hex(\random_bytes(4));
        $real = \realpath(\sys_get_temp_dir()) . '/' . $name . '-real';
        $installed = \WP_PLUGIN_DIR . '/' . $name;
        $paths = $GLOBALS['wp_plugin_paths'];
        try {
            \mkdir($real); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- a test's temporary directory, not a WordPress file.
            \file_put_contents($real . '/plugin.php', \sprintf(self::PLUGIN, $name)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test's temporary directory, not a WordPress file.
            \symlink($real, $installed);
            $GLOBALS['wp_plugin_paths'] = [\wp_normalize_path($installed) => \wp_normalize_path($real)];
            $throwable = include $installed . '/plugin.php';
            $this->assertInstanceOf(\Throwable::class, $throwable);
            $data = $this->exceptions()->createFromThrowable($throwable, 16);
        } finally {
            $GLOBALS['wp_plugin_paths'] = $paths;
            if (\is_link($installed)) {
                \unlink($installed); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a test's symlink, not a WordPress file.
            }
            if (\is_file($real . '/plugin.php')) {
                \unlink($real . '/plugin.php'); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a test's temporary directory, not a WordPress file.
            }
            if (\is_dir($real)) {
                \rmdir($real); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- a test's temporary directory, not a WordPress file.
            }
        }

        $file = 'wp-content/plugins/' . $name . '/plugin.php';
        $this->assertSame(['RuntimeException', 'Refused by https://api.example.com/v1'], [$data->type, $data->message]);
        $this->assertSame([$file, 3], [$data->frames[0]->file, $data->frames[0]->line]);
        // Core's hook dispatch, relative to the install, then the plugin's call of apply_filters() at file scope.
        $files = \array_map(static fn (Frame $frame): string => $frame->file . ':' . $frame->line, $data->frames);
        $this->assertContains($file . ':5', $files);
        $this->assertNotEmpty(\array_filter($data->frames, static fn (Frame $frame): bool => $frame->class === 'WP_Hook' && $frame->file === 'wp-includes/class-wp-hook.php'));
        $this->assertNotEmpty(\array_filter($data->frames, static fn (Frame $frame): bool => $frame->function === 'apply_filters' && $frame->class === null && $frame->file === 'wp-includes/plugin.php'));
    }

    #[Test]
    public function anErrorRaisedInCoreIsShownRelativeToTheInstallAndAVendorFileAbsolute(): void
    {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- the frames a handler reads.
        $frames = \debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS);
        $core = \ABSPATH . \WPINC . '/functions.php';

        $data = $this->exceptions()->createFromError(\E_USER_NOTICE, 'Function <code>x</code> was called <strong>incorrectly</strong>.', $core, 6123, $frames, 50);

        $this->assertSame(['E_USER_NOTICE', 'Function x was called incorrectly.'], [$data->type, $data->message]);
        $this->assertSame(['wp-includes/functions.php', 6123], [$data->frames[0]->file, $data->frames[0]->line]);
        // This test's frame is the package's (its namespace): cut, as the handler's would be. PHPUnit called it.
        $this->assertStringStartsWith('PHPUnit\\', (string) $data->frames[0]->class);
        $this->assertStringContainsString('/vendor/phpunit/phpunit/', $data->frames[1]->file ?? '');
        $this->assertStringStartsWith('/', $data->frames[1]->file ?? '');
    }
}
