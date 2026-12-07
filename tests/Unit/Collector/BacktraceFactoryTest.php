<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Component\Backtrace;
use n5s\WpObservability\Component\Frame;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Runs with and without WordPress loaded, so it asserts only what holds in both: the directories it registers live
 * in a temporary directory, outside ABSPATH and the content directory. The call is made from a file under them,
 * because a call from a test is package infrastructure. The temporary directory's name holds a backslash, a file
 * name character on Unix: every directory must reach FileDirs with forward slashes, as Backtrace compares frame files.
 */
final class BacktraceFactoryTest extends TestCase
{
    private const array GLOBALS = ['wp_theme_directories', 'wp_plugin_paths'];

    /** The call is on line 6, in ArrayObject@anonymous->run, which the file calls at file scope. */
    private const string FIXTURE = <<<'PHP'
        <?php

        return (new class () extends \ArrayObject {
            public function run(): \%s
            {
                return (new \%s(%s))->create(%s, %s);
            }
        })->run();

        PHP;

    /**
     * An entry of the package, a closure that reads the frames where it is called and hands them over, called on line
     * 10 in ArrayObject@anonymous->run. Line 3 is for what a case declares.
     */
    private const string CALLER_FIXTURE = <<<'PHP'
        <?php

        %s

        $entry = static fn (): array => (new \%s(%s))->createAttributesFromCaller(\debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), %s, %s);

        return (new class () extends \ArrayObject {
            public function run(\Closure $entry): mixed
            {
                return %s;
            }
        })->run($entry);

        PHP;

    private string $dir;

    /** @var array<string, mixed> */
    private array $globals = [];

    /** Fixtures written so far: each one gets a file of its own, which opcache cannot serve from a stale entry. */
    private int $fixtures = 0;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::GLOBALS as $name) {
            if (\array_key_exists($name, $GLOBALS)) {
                $this->globals[$name] = $GLOBALS[$name];
            }
        }
        $this->dir = \realpath(\sys_get_temp_dir()) . '/wpobs-backtrace\\' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir . '/themes/my-theme', 0777, true); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- a test's temporary directory, not a WordPress file.
        \mkdir($this->dir . '/plugins'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- a test's temporary directory, not a WordPress file.
        \symlink($this->dir . '/themes', $this->dir . '/link');
    }

    protected function tearDown(): void
    {
        foreach (self::GLOBALS as $name) {
            unset($GLOBALS[$name]);
            if (\array_key_exists($name, $this->globals)) {
                $GLOBALS[$name] = $this->globals[$name];
            }
        }
        $paths = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_PATHNAME),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($paths as $path) {
            if (\is_dir($path) && !\is_link($path)) {
                \rmdir($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- a test's temporary directory, not a WordPress file.
                continue;
            }
            \unlink($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a test's temporary directory, not a WordPress file.
        }
        \rmdir($this->dir); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- a test's temporary directory, not a WordPress file.
        parent::tearDown();
    }

    /**
     * Writes the fixture as functions-{n}.php of the theme my-theme, n counting from 1 in each test, includes it and
     * returns its backtrace.
     *
     * @param list<string> $vendorDirs
     * @param list<string> $classes
     * @param list<string> $functions
     */
    private function backtrace(array $vendorDirs = [], array $classes = [], array $functions = []): Backtrace
    {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- writes PHP string literals into the fixture, not debug output.
        $export = static fn (array $values): string => '[' . \implode(', ', \array_map(static fn (string $value): string => \var_export($value, true), $values)) . ']';
        $file = $this->fixture();
        \file_put_contents($file, \sprintf(self::FIXTURE, Backtrace::class, BacktraceFactory::class, $export($vendorDirs), $export($classes), $export($functions))); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test's temporary directory, not a WordPress file.
        $backtrace = include $file;
        $this->assertInstanceOf(Backtrace::class, $backtrace);

        return $backtrace;
    }

    /**
     * Writes the caller fixture as functions-{n}.php of the theme my-theme, includes it and returns the attributes of
     * the caller of its entry, called through $call.
     *
     * @param list<string> $vendorDirs
     * @param list<string> $classes
     * @param list<string> $functions
     * @return array<string, int|string>
     */
    private function callerAttributes(string $call = '$entry()', string $declaration = '', array $vendorDirs = [], array $classes = [], array $functions = []): array
    {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- writes PHP string literals into the fixture, not debug output.
        $export = static fn (array $values): string => '[' . \implode(', ', \array_map(static fn (string $value): string => \var_export($value, true), $values)) . ']';
        $file = $this->fixture();
        \file_put_contents($file, \sprintf(self::CALLER_FIXTURE, $declaration, BacktraceFactory::class, $export($vendorDirs), $export($classes), $export($functions), $call)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test's temporary directory, not a WordPress file.
        $attributes = include $file;
        $this->assertIsArray($attributes);

        /** @var array<string, int|string> $attributes */
        return $attributes;
    }

    /** The next fixture file of the theme my-theme, as written (with the backslash). */
    private function fixture(): string
    {
        return $this->dir . '/themes/my-theme/functions-' . ++$this->fixtures . '.php';
    }

    /** The path code.file.path shows for a file of the temporary directory: forward slashes. */
    private function path(string $relative): string
    {
        return \str_replace('\\', '/', $this->dir) . '/' . $relative;
    }

    /** Creates the file under the temporary directory, and returns its path as given there (with the backslash). */
    private function touch(string $relative): string
    {
        $file = $this->dir . '/' . $relative;
        \touch($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- a test's temporary directory, not a WordPress file.

        return $file;
    }

    #[Test]
    public function aCallFromOutsideAnyComponentIsAttributedToNothing(): void
    {
        // This test file and PHPUnit live outside ABSPATH, the content directory and the plugin directories.
        $this->assertSame([], (new BacktraceFactory())->create()->getAttributes());
    }

    #[Test]
    public function aFileIsClassifiedAsACallMadeInItWouldBe(): void
    {
        $GLOBALS['wp_theme_directories'] = [$this->dir . '/themes'];
        $file = $this->touch('themes/my-theme/header.php');

        // One frame: no enclosing function, so no function name and no line. Outside ABSPATH: absolute.
        $this->assertSame([
            'wp.component.type' => 'theme',
            'wp.component.name' => 'my-theme',
            'code.file.path' => \str_replace('\\', '/', $file),
        ], (new BacktraceFactory())->createAttributesFromFile($file));
    }

    #[Test]
    public function aFileIsResolvedBeforeItIsClassified(): void
    {
        $GLOBALS['wp_theme_directories'] = [$this->dir . '/themes'];
        $file = $this->touch('themes/my-theme/header.php');

        // load_template() gets the path built from the theme directory: here through a symlink, with a dot segment.
        $this->assertSame([
            'wp.component.type' => 'theme',
            'wp.component.name' => 'my-theme',
            'code.file.path' => \str_replace('\\', '/', $file),
        ], (new BacktraceFactory())->createAttributesFromFile($this->dir . '/link/my-theme/./header.php'));
    }

    #[Test]
    public function aFileNoComponentOwnsKeepsItsResolvedAbsolutePath(): void
    {
        $GLOBALS['wp_theme_directories'] = [$this->dir . '/themes'];
        $outside = $this->touch('plugins/header.php');
        $vendor = $this->touch('themes/my-theme/header.php');

        $this->assertSame(['code.file.path' => \str_replace('\\', '/', $outside)], (new BacktraceFactory())->createAttributesFromFile($outside), 'outside every component directory');
        $this->assertSame(['code.file.path' => \str_replace('\\', '/', $vendor)], (new BacktraceFactory([$this->dir . '/themes/my-theme']))->createAttributesFromFile($this->dir . '/link/my-theme/header.php'), 'in a vendor directory, through the symlink');
    }

    /** @return iterable<string, array{string}> */
    public static function unresolvableFiles(): iterable
    {
        yield 'a missing file' => ['/srv/wpobs/does-not-exist/header.php'];
        // realpath('') would be the working directory.
        yield 'an empty path' => [''];
        // realpath('/') resolves, but to no file a template could be.
        yield 'the filesystem root' => ['/'];
    }

    #[Test]
    #[DataProvider('unresolvableFiles')]
    public function aFileThatDoesNotResolveIsKeptAsGivenAndNotClassified(string $file): void
    {
        $this->assertSame(['code.file.path' => $file], (new BacktraceFactory())->createAttributesFromFile($file));
    }

    #[Test]
    public function theCallerOfAnEntryIsTheCodeThatCalledItClassifiedByTheDirectoriesKnownNow(): void
    {
        $GLOBALS['wp_theme_directories'] = [$this->dir . '/themes'];

        $this->assertSame([
            'wp.component.type' => 'theme',
            'wp.component.name' => 'my-theme',
            'code.function.name' => 'ArrayObject@anonymous->run',
            'code.file.path' => $this->path('themes/my-theme/functions-1.php'),
            'code.line.number' => 10,
        ], $this->callerAttributes());
    }

    #[Test]
    public function aCallerNoComponentOwnsKeepsItsCodeAttributesAndItsAbsolutePath(): void
    {
        // No theme root is registered: the file is the project's own code, or a library's.
        $this->assertSame([
            'code.function.name' => 'ArrayObject@anonymous->run',
            'code.file.path' => $this->path('themes/my-theme/functions-1.php'),
            'code.line.number' => 10,
        ], $this->callerAttributes());
    }

    #[Test]
    public function aCallerInAVendorDirectoryIsStillTheCallerWhereTheWalkOfADetailSpanSkipsIt(): void
    {
        $GLOBALS['wp_theme_directories'] = [$this->dir . '/themes'];
        $vendorDirs = [$this->dir . '/themes/my-theme/'];

        $this->assertSame([
            'code.function.name' => 'ArrayObject@anonymous->run',
            'code.file.path' => $this->path('themes/my-theme/functions-1.php'),
            'code.line.number' => 10,
        ], $this->callerAttributes(vendorDirs: $vendorDirs));
        $this->assertSame([], $this->backtrace($vendorDirs)->getAttributes(), 'create() walks on, and finds no component');
    }

    #[Test]
    public function theDirectoriesAreReadAtEachCallSoAFileSeenBeforeItsDirectoryIsDefinedIsClassifiedAgain(): void
    {
        $factory = new BacktraceFactory();
        $frames = [
            ['function' => 'trace', 'class' => 'n5s\WpObservability\Observability', 'type' => '->', 'file' => $this->dir . '/themes/my-theme/functions.php', 'line' => 12],
            ['function' => 'my_theme_setup', 'file' => $this->dir . '/hook.php', 'line' => 324],
        ];
        $code = ['code.function.name' => 'my_theme_setup', 'code.file.path' => $this->path('themes/my-theme/functions.php'), 'code.line.number' => 12];

        $before = $factory->createAttributesFromCaller($frames);
        $GLOBALS['wp_theme_directories'] = [$this->dir . '/themes'];
        $after = $factory->createAttributesFromCaller($frames);

        $this->assertSame($code, $before);
        $this->assertSame(['wp.component.type' => 'theme', 'wp.component.name' => 'my-theme', ...$code], $after);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, ?string, ?string}> the constants defined, as paths under the
     *     temporary directory (or another value), then the component of a file under plugins/ and of one under mu-plugins/
     */
    public static function pluginDirConstants(): iterable
    {
        yield 'neither defined yet, as while the object cache starts: what WordPress will define' => [['WP_CONTENT_DIR' => ''], 'plugin', 'mu-plugin'];
        yield 'both defined' => [['WP_CONTENT_DIR' => '/elsewhere', 'WP_PLUGIN_DIR' => '/plugins', 'WPMU_PLUGIN_DIR' => '/mu-plugins'], 'plugin', 'mu-plugin'];
        yield 'the plugin directory defined elsewhere' => [['WP_CONTENT_DIR' => '', 'WP_PLUGIN_DIR' => '/elsewhere'], null, 'mu-plugin'];
        yield 'the must-use directory defined elsewhere' => [['WP_CONTENT_DIR' => '', 'WPMU_PLUGIN_DIR' => '/elsewhere'], 'plugin', null];
        yield 'a plugin directory defined that does not resolve: no default in its place' => [['WP_CONTENT_DIR' => '', 'WP_PLUGIN_DIR' => '/missing'], null, 'mu-plugin'];
        yield 'a plugin directory defined as no string: no default in its place' => [['WP_CONTENT_DIR' => '', 'WP_PLUGIN_DIR' => false], null, 'mu-plugin'];
        yield 'no content directory yet' => [[], null, null];
        yield 'a content directory that is no string' => [['WP_CONTENT_DIR' => 42], null, null];
        yield 'a content directory that does not resolve' => [['WP_CONTENT_DIR' => '/missing'], null, null];
    }

    /** @param array<string, mixed> $constants */
    #[Test]
    #[DataProvider('pluginDirConstants')]
    public function untilWordPressDefinesThePluginDirectoriesTheyAreTheOnesItWillDefine(array $constants, ?string $plugin, ?string $mustUse): void
    {
        \mkdir($this->dir . '/mu-plugins'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- a test's temporary directory, not a WordPress file.
        \mkdir($this->dir . '/elsewhere'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- a test's temporary directory, not a WordPress file.
        $values = \array_map(fn (mixed $value): mixed => \is_string($value) ? $this->dir . $value : $value, $constants);
        $asked = [];
        $factory = new BacktraceFactory([], static function (string $name) use ($values, &$asked): mixed {
            $asked[] = $name;

            return $values[$name] ?? null;
        });
        $frames = static fn (string $file): array => [
            ['function' => 'trace', 'class' => 'n5s\WpObservability\Observability', 'type' => '->', 'file' => $file, 'line' => 12],
            ['function' => 'my_function', 'file' => '/hook.php', 'line' => 324],
        ];

        $inPlugins = $factory->createAttributesFromCaller($frames($this->dir . '/plugins/my-plugin/my-plugin.php'));
        $inMustUse = $factory->createAttributesFromCaller($frames($this->dir . '/mu-plugins/loader.php'));

        $this->assertSame($plugin === null ? [null, null] : [$plugin, 'my-plugin'], [$inPlugins['wp.component.type'] ?? null, $inPlugins['wp.component.name'] ?? null]);
        $this->assertSame($mustUse === null ? [null, null] : [$mustUse, 'loader.php'], [$inMustUse['wp.component.type'] ?? null, $inMustUse['wp.component.name'] ?? null]);
        $path = (string) ($inPlugins['code.file.path'] ?? '');
        $this->assertStringEndsWith('plugins/my-plugin/my-plugin.php', $path);
        $this->assertSame($plugin === null, $path === $this->path('plugins/my-plugin/my-plugin.php'), 'relative once a component owns it, absolute otherwise');
        $this->assertSame([], \array_values(\array_diff($asked, ['WP_PLUGIN_DIR', 'WPMU_PLUGIN_DIR', 'WP_CONTENT_DIR', 'ABSPATH'])), 'no other constant is read');
    }

    #[Test]
    public function theHookDispatchIsInfrastructureForTheCallerOfAnEntryToo(): void
    {
        $GLOBALS['wp_theme_directories'] = [$this->dir . '/themes'];
        // An action fired at functions.php:4, as a listener of the package reads it.
        $frames = [
            ['function' => '{closure}', 'class' => 'n5s\WpObservability\Rescue', 'type' => '->', 'file' => $this->dir . '/wp-includes/class-wp-hook.php', 'line' => 324],
            ['function' => 'apply_filters', 'class' => 'WP_Hook', 'type' => '->', 'file' => $this->dir . '/wp-includes/class-wp-hook.php', 'line' => 348],
            ['function' => 'do_action', 'class' => 'WP_Hook', 'type' => '->', 'file' => $this->dir . '/wp-includes/plugin.php', 'line' => 517],
            ['function' => 'do_action', 'file' => $this->dir . '/themes/my-theme/functions.php', 'line' => 4],
            ['function' => 'my_theme_checkout', 'file' => $this->dir . '/wp-includes/class-wp-hook.php', 'line' => 324],
        ];

        $this->assertSame([
            'wp.component.type' => 'theme',
            'wp.component.name' => 'my-theme',
            'code.function.name' => 'my_theme_checkout',
            'code.file.path' => $this->path('themes/my-theme/functions.php'),
            'code.line.number' => 4,
        ], (new BacktraceFactory())->createAttributesFromCaller($frames));
    }

    #[Test]
    public function theEntrysOwnInfrastructureIsSkippedBeforeItsCaller(): void
    {
        $GLOBALS['wp_theme_directories'] = [$this->dir . '/themes'];
        // A helper of a third-party API calls the entry, on line 3: a function of its own name in each fixture.
        $unlisted = 'wpobs_caller_helper_' . \bin2hex(\random_bytes(4));
        $listed = $unlisted . '_listed';
        $declaration = 'function %s(\Closure $entry): mixed { return $entry(); }';

        $helper = $this->callerAttributes(\sprintf('\%s($entry)', $unlisted), \sprintf($declaration, $unlisted));
        $function = $this->callerAttributes(\sprintf('\%s($entry)', $listed), \sprintf($declaration, $listed), functions: [$listed]);
        $class = $this->callerAttributes(classes: ['ArrayObject']);

        $this->assertSame([$unlisted, 3], [$helper['code.function.name'] ?? null, $helper['code.line.number'] ?? null]);
        // The helper is infrastructure: the caller is the code that called it.
        $this->assertSame(['ArrayObject@anonymous->run', 10], [$function['code.function.name'] ?? null, $function['code.line.number'] ?? null]);
        // The class is, its subclasses included: the caller is the call of run(), made at file scope on line 12.
        $this->assertSame([
            'wp.component.type' => 'theme',
            'wp.component.name' => 'my-theme',
            'code.file.path' => $this->path('themes/my-theme/functions-3.php'),
            'code.line.number' => 12,
        ], $class);
    }

    #[Test]
    public function anEntryRunByAnInternalFunctionHasNoCaller(): void
    {
        $GLOBALS['wp_theme_directories'] = [$this->dir . '/themes'];

        // PHP gives the frame of a callback array_map() runs no file: nothing further out is looked at.
        $this->assertSame([], $this->callerAttributes('\array_map($entry, [1])[0]'));
    }

    #[Test]
    public function framesWithoutFileGiveNoAttribute(): void
    {
        $factory = new BacktraceFactory();

        $this->assertSame([], $factory->createAttributesFromCaller([]));
        $this->assertSame([], $factory->createAttributesFromCaller([
            ['function' => 'end', 'class' => 'n5s\WpObservability\OpenTelemetry\Span', 'type' => '->'],
        ]), 'a shutdown function: one frame, no file');
    }

    #[Test]
    public function anEntryCalledFromEvaluatedCodeIsReportedAtTheEvalCall(): void
    {
        $GLOBALS['wp_theme_directories'] = [$this->dir . '/themes'];

        $this->assertSame([
            'wp.component.type' => 'theme',
            'wp.component.name' => 'my-theme',
            'code.file.path' => $this->path('themes/my-theme/functions-1.php'),
            'code.line.number' => 10,
        ], $this->callerAttributes("eval('return \$entry();')"));
    }

    #[Test]
    public function aClosureCallerIsNamedAsThisPhpNamesIt(): void
    {
        $GLOBALS['wp_theme_directories'] = [$this->dir . '/themes'];

        $attributes = $this->callerAttributes('(static fn (): array => $entry())()');

        // Before 8.4 a closure is {closure}; since then it carries the method and the line it is declared on. The
        // anonymous class is cut in both, and no NUL byte nor path is left.
        $this->assertMatchesRegularExpression('~^ArrayObject@anonymous::\{closure(:ArrayObject@anonymous::run\(\):10)?\}$~', (string) ($attributes['code.function.name'] ?? null));
        $this->assertSame(10, $attributes['code.line.number'] ?? null);
    }

    #[Test]
    public function aFileScopeClosureCallerIsNamedWithThePathOfTheFilePath(): void
    {
        $factory = new BacktraceFactory();
        $file = $this->dir . '/src/routes.php';
        // The name PHP 8.4 gives a closure declared outside any function: the file as PHP knows it, here with the
        // backslash of the temporary directory. Written by hand, so every PHP of the matrix checks it.
        $frames = [
            ['function' => 'trace', 'class' => 'n5s\WpObservability\Observability', 'type' => '->', 'file' => $file, 'line' => 5],
            ['function' => '{closure:' . $file . ':4}', 'file' => $this->dir . '/hook.php', 'line' => 324],
        ];

        $this->assertSame([
            'code.function.name' => '{closure:' . $this->path('src/routes.php') . ':4}',
            'code.file.path' => $this->path('src/routes.php'),
            'code.line.number' => 5,
        ], $factory->createAttributesFromCaller($frames));
    }

    /**
     * A listener of the package, reached through the hook dispatch from do_action_ref_array(), itself run by
     * call_user_func_array() in the theme file.
     *
     * @return list<array{function: string, class?: string, type?: string, file?: string, line?: int}>
     */
    private function dispatchFrames(): array
    {
        return [
            ['function' => '{closure}', 'class' => 'n5s\WpObservability\Rescue', 'type' => '->', 'file' => '/srv/wp/wp-includes/class-wp-hook.php', 'line' => 324],
            ['function' => 'apply_filters', 'class' => 'WP_Hook', 'type' => '->', 'file' => '/srv/wp/wp-includes/class-wp-hook.php', 'line' => 348],
            ['function' => 'do_action', 'class' => 'WP_Hook', 'type' => '->', 'file' => '/srv/wp/wp-includes/plugin.php', 'line' => 565],
            // Called by an internal function: no file.
            ['function' => 'do_action_ref_array'],
            ['function' => 'call_user_func_array', 'file' => $this->dir . '/themes/my-theme/functions.php', 'line' => 12],
            ['function' => 'my_theme_sync', 'file' => '/srv/wp/wp-includes/class-wp-hook.php', 'line' => 324],
        ];
    }

    #[Test]
    public function theHookDispatchIsNeverTheCaller(): void
    {
        $factory = new BacktraceFactory();

        $caller = $factory->createCaller($this->dispatchFrames());

        $this->assertInstanceOf(Frame::class, $caller);
        $this->assertSame(['my_theme_sync', $this->path('themes/my-theme/functions.php'), 12], [$caller->function, $caller->file, $caller->line]);
    }

    #[Test]
    public function theCallerIsTheFrameTheAttributesDescribe(): void
    {
        $GLOBALS['wp_theme_directories'] = [$this->dir . '/themes'];
        $factory = new BacktraceFactory();
        $frames = $this->dispatchFrames();

        $caller = $factory->createCaller($frames, functions: ['my_theme_sync']);

        // One more function of the entry's: the caller is the outermost frame, which has no enclosing function.
        $this->assertInstanceOf(Frame::class, $caller);
        $this->assertSame([null, '/srv/wp/wp-includes/class-wp-hook.php', 324], [$caller->function, $caller->file, $caller->line]);
        $this->assertSame([
            'wp.component.type' => 'theme',
            'wp.component.name' => 'my-theme',
            'code.function.name' => 'my_theme_sync',
            'code.file.path' => $this->path('themes/my-theme/functions.php'),
            'code.line.number' => 12,
        ], $factory->createAttributesFromCaller($frames));
        $this->assertSame(['code.file.path' => '/srv/wp/wp-includes/class-wp-hook.php', 'code.line.number' => 324], $factory->createAttributesFromCaller($frames, functions: ['my_theme_sync']), 'the same walk');
        $this->assertNull($factory->createCaller([['function' => 'end', 'class' => 'Acme\Span', 'type' => '->']]), 'a frame without file is no caller');
    }

    #[Test]
    public function theCallerResolvesNoDirectory(): void
    {
        // An alias WordPress registered: with its directories read, the frame would be shown in the installed plugin.
        $GLOBALS['wp_plugin_paths'] = [$this->dir . '/plugins/my-plugin' => $this->dir . '/link/my-theme'];
        $factory = new BacktraceFactory();
        $frames = $this->dispatchFrames();

        $caller = $factory->createCaller($frames);

        $this->assertInstanceOf(Frame::class, $caller);
        $this->assertSame($this->path('themes/my-theme/functions.php'), $caller->file, 'the real path, no alias resolved');
        $this->assertSame($this->path('plugins/my-plugin/functions.php'), $factory->createAttributesFromCaller($frames)['code.file.path'] ?? null);
    }

    /** @return iterable<string, array{string}> */
    public static function themeRoots(): iterable
    {
        yield 'a trailing slash' => ['/themes/'];
        yield 'a dot-dot segment' => ['/themes/my-theme/..'];
        yield 'a symlink, while frames report the real path' => ['/link'];
    }

    #[Test]
    #[DataProvider('themeRoots')]
    public function aThemeRootIsComparedInItsRealNormalizedForm(string $root): void
    {
        $GLOBALS['wp_theme_directories'] = [$this->dir . $root];

        $this->assertSame([
            'wp.component.type' => 'theme',
            'wp.component.name' => 'my-theme',
            'code.function.name' => 'ArrayObject@anonymous->run',
            'code.file.path' => \str_replace('\\', '/', $this->dir) . '/themes/my-theme/functions-1.php',
            'code.line.number' => 6,
        ], $this->backtrace()->getAttributes());
    }

    #[Test]
    public function themeRootsThatNameNoDirectoryAreSkipped(): void
    {
        // The filesystem root would leave an empty directory once trimmed, so it is no candidate either.
        $GLOBALS['wp_theme_directories'] = [42, null, '', '/', 'wpobs-relative/does-not-exist', $this->dir . '/missing', $this->dir . '/themes'];

        $attributes = $this->backtrace()->getAttributes();

        $this->assertSame('theme', $attributes['wp.component.type'] ?? null);
        $this->assertSame('my-theme', $attributes['wp.component.name'] ?? null);
    }

    #[Test]
    public function pluginPathsThatAreNotAnArrayAreIgnored(): void
    {
        $GLOBALS['wp_theme_directories'] = [$this->dir . '/themes'];
        $GLOBALS['wp_plugin_paths'] = 'not an array';

        $this->assertSame('my-theme', $this->backtrace()->getAttributes()['wp.component.name'] ?? null);
    }

    #[Test]
    public function aPluginAliasThatDoesNotResolveIsNoCandidate(): void
    {
        $GLOBALS['wp_theme_directories'] = [$this->dir . '/themes'];
        // Kept unresolved, the first would make the theme a plugin; the next ones would leave an empty or a
        // slash-terminated directory, which FileDirs rejects. The last one is kept, with forward slashes only.
        $GLOBALS['wp_plugin_paths'] = [
            $this->dir . '/missing/my-plugin' => $this->dir . '/themes',
            '' => $this->dir . '/themes',
            '/' => $this->dir . '/themes',
            $this->dir . '/plugins/plugin-a' => '',
            $this->dir . '/plugins/plugin-b' => '/',
            $this->dir . '/plugins/plugin-c' => 42,
            $this->dir . '/plugins/plugin\\d' => $this->dir . '/plugins',
        ];

        $attributes = $this->backtrace()->getAttributes();

        $this->assertSame('theme', $attributes['wp.component.type'] ?? null);
        $this->assertSame('my-theme', $attributes['wp.component.name'] ?? null);
    }

    #[Test]
    public function aPluginAliasAmongOthersNamesThePluginAsInstalled(): void
    {
        $GLOBALS['wp_theme_directories'] = [$this->dir . '/themes'];
        $GLOBALS['wp_plugin_paths'] = [
            $this->dir . '/plugins/other-plugin' => $this->dir . '/plugins',
            $this->dir . '/plugins/skipped' => 42,
            $this->dir . '/plugins/my-plugin' => $this->dir . '/link/my-theme',
        ];

        $attributes = $this->backtrace()->getAttributes();

        $this->assertSame('plugin', $attributes['wp.component.type'] ?? null);
        $this->assertSame('my-plugin', $attributes['wp.component.name'] ?? null);
        $this->assertSame(\str_replace('\\', '/', $this->dir) . '/plugins/my-plugin/functions-1.php', $attributes['code.file.path'] ?? null);
    }

    #[Test]
    public function anInstalledDirectoryEndingInABackslashIsTrimmedLikeASlash(): void
    {
        $GLOBALS['wp_theme_directories'] = [$this->dir . '/themes'];
        // Replaced by a slash, a trailing backslash would leave a slash-terminated directory, which FileDirs rejects;
        // the key made of a backslash only leaves no name at all, so it is skipped.
        $GLOBALS['wp_plugin_paths'] = [
            $this->dir . '/plugins/\\' => $this->dir . '/plugins',
            $this->dir . '/plugins/my-plugin\\' => $this->dir . '/link/my-theme',
        ];

        $attributes = $this->backtrace()->getAttributes();

        $this->assertSame('plugin', $attributes['wp.component.type'] ?? null);
        $this->assertSame('my-plugin', $attributes['wp.component.name'] ?? null);
        $this->assertSame(\str_replace('\\', '/', $this->dir) . '/plugins/my-plugin/functions-1.php', $attributes['code.file.path'] ?? null);
    }

    #[Test]
    public function aVendorDirectoryIsNormalizedAndWinsOverTheThemeRootItLiesIn(): void
    {
        $GLOBALS['wp_theme_directories'] = [$this->dir . '/themes'];

        $this->assertSame([], $this->backtrace(['', '/', $this->dir . '/plugins', $this->dir . '/missing', $this->dir . '/themes/my-theme/'])->getAttributes());
    }

    #[Test]
    public function framesReadElsewhereAreWalkedWithTheDirectoriesKnownNow(): void
    {
        $factory = new BacktraceFactory();
        $frames = $this->dispatchFrames();

        $before = $factory->createFromBacktrace($frames);
        $GLOBALS['wp_theme_directories'] = [$this->dir . '/themes'];
        $after = $factory->createFromBacktrace($frames);

        // The walk of create(): the hook dispatch is skipped, the theme found.
        $this->assertSame([], $before->getAttributes());
        $this->assertSame([
            'wp.component.type' => 'theme',
            'wp.component.name' => 'my-theme',
            'code.function.name' => 'my_theme_sync',
            'code.file.path' => $this->path('themes/my-theme/functions.php'),
            'code.line.number' => 12,
        ], $after->getAttributes());
        $this->assertSame([], $factory->createFromBacktrace($frames, functions: ['call_user_func_array', 'my_theme_sync'])->getAttributes(), 'the event\'s own infrastructure too');
        // The frames themselves keep the hook dispatch.
        $this->assertEquals(
            [
                new Frame('apply_filters', '/srv/wp/wp-includes/class-wp-hook.php', 324, 'WP_Hook', '->'),
                new Frame('do_action', '/srv/wp/wp-includes/class-wp-hook.php', 348, 'WP_Hook', '->'),
                new Frame('do_action_ref_array', '/srv/wp/wp-includes/plugin.php', 565),
                new Frame('call_user_func_array', '', null),
                new Frame('my_theme_sync', $this->path('themes/my-theme/functions.php'), 12),
                new Frame(null, '/srv/wp/wp-includes/class-wp-hook.php', 324),
            ],
            $after->getFrames(),
        );
    }

    #[Test]
    public function theHookDispatchIsInfrastructureForFramesReadElsewhereToo(): void
    {
        $GLOBALS['wp_theme_directories'] = [$this->dir . '/themes'];
        $theme = $this->dir . '/themes/my-theme/';
        // Every file in the theme, so that only the enclosing functions decide: WP_Hook, then do_action().
        $frames = [
            ['function' => 'handleError', 'class' => 'n5s\WpObservability\ErrorHandler\ErrorHandler', 'type' => '->', 'file' => $theme . 'a.php', 'line' => 1],
            ['function' => 'apply_filters', 'class' => 'WP_Hook', 'type' => '->', 'file' => $theme . 'b.php', 'line' => 2],
            ['function' => 'do_action', 'file' => $theme . 'c.php', 'line' => 3],
            ['function' => 'my_theme_init', 'file' => $this->dir . '/hook.php', 'line' => 4],
        ];

        $this->assertSame([$this->path('themes/my-theme/c.php'), 3], [
            (new BacktraceFactory())->createFromBacktrace($frames)->getAttributes()['code.file.path'] ?? null,
            (new BacktraceFactory())->createFromBacktrace($frames)->getAttributes()['code.line.number'] ?? null,
        ]);
    }

    #[Test]
    public function aFileScopeClosureFrameIsNamedAsThisPhpNamesItWithThePathOfItsFile(): void
    {
        $GLOBALS['wp_theme_directories'] = [$this->dir . '/themes'];
        $file = $this->fixture();
        // A file-scope closure calls back the test's closure, which reads the real frames on line 3.
        \file_put_contents($file, "<?php\nreturn (static function (\\Closure \$read): array {\n    return \$read();\n})(static fn (): array => \\debug_backtrace(\\DEBUG_BACKTRACE_IGNORE_ARGS));\n"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test's temporary directory, not a WordPress file.
        $frames = include $file;
        $this->assertIsArray($frames);
        /** @var list<array{function: string, class?: string, type?: string, file?: string, line?: int}> $frames */

        $first = (new BacktraceFactory())->createFromBacktrace($frames)->getFrames(1)[0];

        // Before 8.4 a closure is {closure}; since then it carries the file it is declared in, shown as its frame's
        // path, and the line.
        $this->assertSame([$this->path('themes/my-theme/functions-1.php'), 3], [$first->file, $first->line]);
        $this->assertMatchesRegularExpression('~^\{closure(:' . \preg_quote($this->path('themes/my-theme/functions-1.php'), '~') . ':2)?\}$~', (string) $first->function);
    }

    #[Test]
    public function theEventsOwnInfrastructureIsSkippedWithTheHookDispatch(): void
    {
        $GLOBALS['wp_theme_directories'] = [$this->dir . '/themes'];

        $attributes = $this->backtrace(classes: ['ArrayObject'])->getAttributes();

        $this->assertSame('my-theme', $attributes['wp.component.name'] ?? null);
        $this->assertArrayNotHasKey('code.function.name', $attributes, 'the caller is the call to run(), made at file scope');
        $this->assertSame([], $this->backtrace(classes: ['ArrayObject'], functions: ['include'])->getAttributes());
    }
}
