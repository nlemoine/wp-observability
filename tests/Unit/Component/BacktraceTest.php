<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Component;

use n5s\WpObservability\Component\Backtrace;
use n5s\WpObservability\Component\ComponentType;
use n5s\WpObservability\Component\FileDirs;
use n5s\WpObservability\Component\Frame;
use n5s\WpObservability\Tests\Support\SensitiveAttributes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Frames are written as debug_backtrace() lists them from inside the package's log_query_custom_data callback,
 * innermost first. The class names stand for themselves; wpdb and WP_Hook do not exist in the unit suite, which
 * the exact-name comparison covers, and the subclass rule is shown with \ArrayIterator / \RecursiveArrayIterator.
 */
final class BacktraceTest extends TestCase
{
    private const array CLASSES = ['WP_Hook', 'wpdb'];

    private const array FUNCTIONS = ['apply_filters', 'do_action', 'call_user_func_array'];

    private function classic(): FileDirs
    {
        return new FileDirs(
            pluginDir: '/srv/www/wp-content/plugins',
            muPluginDir: '/srv/www/wp-content/mu-plugins',
            themeRoots: ['/srv/www/wp-content/themes'],
            contentDir: '/srv/www/wp-content',
            abspath: '/srv/www',
            vendorDirs: ['/srv/www/vendor'],
        );
    }

    /**
     * The package callback and wpdb down to the call made at $file:$line, then $outer from the enclosing frame outwards.
     *
     * @param list<array{function: string, class?: string, type?: string, file?: string, line?: int}> $outer
     * @return list<array{function: string, class?: string, type?: string, file?: string, line?: int}>
     */
    private function query(string $file, int $line, array $outer): array
    {
        return [
            ['function' => '{closure}', 'class' => 'n5s\WpObservability\Collector\SqlCollector', 'type' => '->', 'file' => '/srv/www/vendor/n5s/wp-observability/src/Rescue.php', 'line' => 55],
            ['function' => '{closure}', 'class' => 'n5s\WpObservability\Rescue', 'type' => '->', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
            ['function' => 'apply_filters', 'class' => 'WP_Hook', 'type' => '->', 'file' => '/srv/www/wp-includes/plugin.php', 'line' => 205],
            ['function' => 'apply_filters', 'file' => '/srv/www/wp-includes/class-wpdb.php', 'line' => 2395],
            ['function' => 'log_query', 'class' => 'wpdb', 'type' => '->', 'file' => '/srv/www/wp-includes/class-wpdb.php', 'line' => 2359],
            ['function' => '_do_query', 'class' => 'wpdb', 'type' => '->', 'file' => '/srv/www/wp-includes/class-wpdb.php', 'line' => 2272],
            ['function' => 'query', 'class' => 'wpdb', 'type' => '->', 'file' => '/srv/www/wp-includes/class-wpdb.php', 'line' => 3093],
            ['function' => 'get_results', 'class' => 'wpdb', 'type' => '->', 'file' => $file, 'line' => $line],
            ...$outer,
        ];
    }

    /** @param list<array{function: string, class?: string, type?: string, file?: string, line?: int}> $frames */
    private function backtrace(array $frames, ?FileDirs $dirs = null, array $classes = self::CLASSES, array $functions = self::FUNCTIONS): Backtrace
    {
        return new Backtrace($frames, $dirs ?? $this->classic(), $classes, $functions);
    }

    #[Test]
    public function aPluginQueryIsAttributedToThePluginWithTheFunctionThatMadeTheCall(): void
    {
        $backtrace = $this->backtrace($this->query('/srv/www/wp-content/plugins/foo/foo.php', 42, [
            ['function' => 'load_items', 'class' => 'Foo', 'type' => '->', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
            ['function' => 'do_action', 'file' => '/srv/www/wp-settings.php', 'line' => 700],
        ]));

        $this->assertSame([
            'wp.component.type' => 'plugin',
            'wp.component.name' => 'foo',
            'code.function.name' => 'Foo->load_items',
            'code.file.path' => 'wp-content/plugins/foo/foo.php',
            'code.line.number' => 42,
        ], $backtrace->getAttributes());
        $this->assertSame(ComponentType::Plugin, $backtrace->getComponent()?->type);
    }

    #[Test]
    public function aCoreQueryPointsAtTheCoreFunctionThatIssuedIt(): void
    {
        $backtrace = $this->backtrace($this->query('/srv/www/wp-includes/class-wp-query.php', 3200, [
            ['function' => 'get_posts', 'class' => 'WP_Query', 'type' => '->', 'file' => '/srv/www/wp-includes/class-wp-query.php', 'line' => 3900],
            ['function' => 'query', 'class' => 'WP_Query', 'type' => '->', 'file' => '/srv/www/wp-includes/class-wp.php', 'line' => 700],
            ['function' => 'require', 'file' => '/srv/www/index.php', 'line' => 17],
        ]));

        $this->assertSame([
            'wp.component.type' => 'core',
            'code.function.name' => 'WP_Query->get_posts',
            'code.file.path' => 'wp-includes/class-wp-query.php',
            'code.line.number' => 3200,
        ], $backtrace->getAttributes());
    }

    #[Test]
    public function aThemeFurtherOutBeatsCore(): void
    {
        $backtrace = $this->backtrace($this->query('/srv/www/wp-includes/class-wp-query.php', 3200, [
            ['function' => 'get_posts', 'class' => 'WP_Query', 'type' => '->', 'file' => '/srv/www/wp-includes/class-wp-query.php', 'line' => 3900],
            ['function' => '__construct', 'class' => 'WP_Query', 'type' => '->', 'file' => '/srv/www/wp-content/themes/child/front-page.php', 'line' => 8],
            ['function' => 'include', 'file' => '/srv/www/wp-includes/template-loader.php', 'line' => 106],
        ]));

        $this->assertSame('theme', $backtrace->getAttributes()['wp.component.type'] ?? null);
        $this->assertSame('child', $backtrace->getAttributes()['wp.component.name'] ?? null);
        $this->assertSame('wp-content/themes/child/front-page.php', $backtrace->getAttributes()['code.file.path'] ?? null);
    }

    #[Test]
    public function aSubclassOfAnInfrastructureClassIsSkippedLikeQueryMonitorsDatabase(): void
    {
        // QM_DB::query() (a file of the query-monitor plugin) calls parent::query(); ArrayIterator stands for wpdb,
        // RecursiveArrayIterator, which extends it, for QM_DB (built-in classes, so is_a() can answer).
        $backtrace = $this->backtrace([
            ['function' => 'query', 'class' => \ArrayIterator::class, 'type' => '->', 'file' => '/srv/www/wp-content/plugins/query-monitor/classes/DB.php', 'line' => 29],
            ['function' => 'query', 'class' => \RecursiveArrayIterator::class, 'type' => '->', 'file' => '/srv/www/wp-includes/class-wpdb.php', 'line' => 3093],
            ['function' => 'get_results', 'class' => \ArrayIterator::class, 'type' => '->', 'file' => '/srv/www/wp-content/plugins/foo/foo.php', 'line' => 42],
            ['function' => 'load_items', 'class' => 'Foo', 'type' => '->', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
        ], classes: [\ArrayIterator::class]);

        $this->assertSame('foo', $backtrace->getAttributes()['wp.component.name'] ?? null);
    }

    #[Test]
    public function aLeadingFrameInsideADatabaseDropinClassIsSkippedNotRanked(): void
    {
        // A db.php drop-in's helper called from its wpdb subclass: judged by that enclosing class, not by its own name.
        $backtrace = $this->backtrace([
            ['function' => 'acme_log', 'file' => '/srv/www/wp-content/db.php', 'line' => 80],
            ['function' => 'query', 'class' => \RecursiveArrayIterator::class, 'type' => '->', 'file' => '/srv/www/wp-includes/class-wpdb.php', 'line' => 3093],
            ['function' => 'get_results', 'class' => \ArrayIterator::class, 'type' => '->', 'file' => '/srv/www/wp-includes/class-wp-query.php', 'line' => 3200],
            ['function' => 'get_posts', 'class' => 'WP_Query', 'type' => '->', 'file' => '/srv/www/wp-includes/class-wp.php', 'line' => 700],
        ], classes: [\ArrayIterator::class]);

        $this->assertSame([
            'wp.component.type' => 'core',
            'code.function.name' => 'WP_Query->get_posts',
            'code.file.path' => 'wp-includes/class-wp-query.php',
            'code.line.number' => 3200,
        ], $backtrace->getAttributes());
    }

    #[Test]
    public function theFirstPluginOutwardsWinsOverCoreBeforeItAndAThemeAfterIt(): void
    {
        // A theme template calls a plugin function, which calls get_option(), which runs the query.
        $backtrace = $this->backtrace($this->query('/srv/www/wp-includes/option.php', 150, [
            ['function' => 'get_option', 'file' => '/srv/www/wp-content/plugins/foo/foo.php', 'line' => 12],
            ['function' => 'foo_render', 'file' => '/srv/www/wp-content/themes/child/front-page.php', 'line' => 8],
            ['function' => 'include', 'file' => '/srv/www/wp-includes/template-loader.php', 'line' => 106],
        ]));

        $this->assertSame([
            'wp.component.type' => 'plugin',
            'wp.component.name' => 'foo',
            'code.function.name' => 'foo_render',
            'code.file.path' => 'wp-content/plugins/foo/foo.php',
            'code.line.number' => 12,
        ], $backtrace->getAttributes());
    }

    #[Test]
    public function aPluginOrMuPluginFurtherOutWinsOverAThemeOrCoreBeforeIt(): void
    {
        // A page builder plugin renders a theme template part; an mu-plugin calls get_option().
        $plugin = $this->backtrace($this->query('/srv/www/wp-content/themes/child/parts/hero.php', 4, [
            ['function' => 'include', 'file' => '/srv/www/wp-content/plugins/builder/src/Render.php', 'line' => 70],
            ['function' => 'render', 'class' => 'Builder\Render', 'type' => '->', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
        ]));
        $muPlugin = $this->backtrace($this->query('/srv/www/wp-includes/option.php', 150, [
            ['function' => 'get_option', 'file' => '/srv/www/wp-content/mu-plugins/acme/acme.php', 'line' => 9],
            ['function' => 'acme_boot', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
        ]));

        $this->assertSame(['plugin', 'builder'], $this->component($plugin));
        $this->assertSame('wp-content/plugins/builder/src/Render.php', $plugin->getAttributes()['code.file.path'] ?? null);
        $this->assertSame(['mu-plugin', 'acme'], $this->component($muPlugin));
        $this->assertSame('acme_boot', $muPlugin->getAttributes()['code.function.name'] ?? null);
    }

    #[Test]
    public function theFirstPluginOutwardsWinsNotTheOutermost(): void
    {
        // Plugin B's callback, hooked to an action plugin A fires, runs the query.
        $backtrace = $this->backtrace($this->query('/srv/www/wp-content/plugins/b/b.php', 5, [
            ['function' => 'b_on_checkout', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
            ['function' => 'apply_filters', 'class' => 'WP_Hook', 'type' => '->', 'file' => '/srv/www/wp-includes/plugin.php', 'line' => 517],
            ['function' => 'do_action', 'file' => '/srv/www/wp-content/plugins/a/a.php', 'line' => 99],
            ['function' => 'a_checkout', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
            ['function' => 'apply_filters', 'class' => 'WP_Hook', 'type' => '->', 'file' => '/srv/www/wp-includes/plugin.php', 'line' => 517],
            ['function' => 'do_action', 'file' => '/srv/www/wp-settings.php', 'line' => 700],
        ]));

        $this->assertSame([
            'wp.component.type' => 'plugin',
            'wp.component.name' => 'b',
            'code.function.name' => 'b_on_checkout',
            'code.file.path' => 'wp-content/plugins/b/b.php',
            'code.line.number' => 5,
        ], $backtrace->getAttributes());
    }

    #[Test]
    public function anHttpRequestIsAttributedToTheCodeThatCalledTheHttpApi(): void
    {
        // From inside a pre_http_request callback: WP_Http and its wp_remote_get() wrapper are the event's infrastructure.
        $request = fn (string $file, int $line, array $enclosing): Backtrace => $this->backtrace([
            ['function' => '{closure}', 'class' => 'n5s\WpObservability\Collector\HttpCollector', 'type' => '->', 'file' => '/srv/www/vendor/n5s/wp-observability/src/Rescue.php', 'line' => 55],
            ['function' => '{closure}', 'class' => 'n5s\WpObservability\Rescue', 'type' => '->', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
            ['function' => 'apply_filters', 'class' => 'WP_Hook', 'type' => '->', 'file' => '/srv/www/wp-includes/plugin.php', 'line' => 205],
            ['function' => 'apply_filters', 'file' => '/srv/www/wp-includes/class-wp-http.php', 'line' => 252],
            ['function' => 'request', 'class' => 'WP_Http', 'type' => '->', 'file' => '/srv/www/wp-includes/class-wp-http.php', 'line' => 620],
            ['function' => 'get', 'class' => 'WP_Http', 'type' => '->', 'file' => '/srv/www/wp-includes/http.php', 'line' => 180],
            ['function' => 'wp_remote_get', 'file' => $file, 'line' => $line],
            $enclosing,
        ], classes: ['WP_Hook', 'WP_Http'], functions: [...self::FUNCTIONS, 'wp_remote_get']);

        $this->assertSame([
            'wp.component.type' => 'plugin',
            'wp.component.name' => 'foo',
            'code.function.name' => 'Foo\Api->fetch',
            'code.file.path' => 'wp-content/plugins/foo/src/Api.php',
            'code.line.number' => 33,
        ], $request('/srv/www/wp-content/plugins/foo/src/Api.php', 33, ['function' => 'fetch', 'class' => 'Foo\Api', 'type' => '->', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324])->getAttributes());
        $this->assertSame([
            'wp.component.type' => 'core',
            'code.function.name' => 'wp_version_check',
            'code.file.path' => 'wp-includes/update.php',
            'code.line.number' => 200,
        ], $request('/srv/www/wp-includes/update.php', 200, ['function' => 'wp_version_check', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324])->getAttributes());
    }

    #[Test]
    public function theHookMachineryIsNeverTheCaller(): void
    {
        // A Composer library hooked directly as a callback: the vendor frames are skipped, then the frames inside
        // WP_Hook and do_action() are not classified either, so the caller is where the action was fired.
        $fired = fn (array $at): Backtrace => $this->backtrace($this->query('/srv/www/vendor/acme/scheduler/src/Store.php', 40, [
            ['function' => 'claim', 'class' => 'Acme\Scheduler\Store', 'type' => '->', 'file' => '/srv/www/vendor/acme/scheduler/src/Runner.php', 'line' => 12],
            ['function' => 'run', 'class' => 'Acme\Scheduler\Runner', 'type' => '->', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
            ['function' => 'apply_filters', 'class' => 'WP_Hook', 'type' => '->', 'file' => '/srv/www/wp-includes/plugin.php', 'line' => 517],
            ...$at,
        ]));

        $this->assertSame([
            'wp.component.type' => 'core',
            'code.function.name' => 'WP->main',
            'code.file.path' => 'wp-includes/class-wp.php',
            'code.line.number' => 790,
        ], $fired([
            ['function' => 'do_action', 'file' => '/srv/www/wp-includes/class-wp.php', 'line' => 790],
            ['function' => 'main', 'class' => 'WP', 'type' => '->', 'file' => '/srv/www/wp-includes/functions.php', 'line' => 1336],
        ])->getAttributes());
        $this->assertSame([
            'wp.component.type' => 'plugin',
            'wp.component.name' => 'shop',
            'code.function.name' => 'Shop\Checkout->process',
            'code.file.path' => 'wp-content/plugins/shop/src/Checkout.php',
            'code.line.number' => 99,
        ], $fired([
            ['function' => 'do_action', 'file' => '/srv/www/wp-content/plugins/shop/src/Checkout.php', 'line' => 99],
            ['function' => 'process', 'class' => 'Shop\Checkout', 'type' => '->', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
        ])->getAttributes());
    }

    #[Test]
    public function thePackageIsNeverTheCallerEvenBundledInAPlugin(): void
    {
        // The package in a plugin's own vendor directory, which the vendor directories do not list.
        $backtrace = $this->backtrace([
            ['function' => 'create', 'class' => 'n5s\WpObservability\Collector\BacktraceFactory', 'type' => '->', 'file' => '/srv/www/wp-content/plugins/foo/vendor/n5s/wp-observability/src/Collector/SqlCollector.php', 'line' => 80],
            ...$this->query('/srv/www/wp-includes/class-wp-query.php', 3200, [
                ['function' => 'get_posts', 'class' => 'WP_Query', 'type' => '->', 'file' => '/srv/www/wp-includes/class-wp.php', 'line' => 700],
            ]),
        ]);

        $this->assertSame([
            'wp.component.type' => 'core',
            'code.function.name' => 'WP_Query->get_posts',
            'code.file.path' => 'wp-includes/class-wp-query.php',
            'code.line.number' => 3200,
        ], $backtrace->getAttributes());
    }

    #[Test]
    public function anAnonymousClassCallerIsNamedWithoutItsFileOrNulByte(): void
    {
        // PHP names an anonymous class "class@anonymous" (or "Parent@anonymous"), a NUL byte, its file, line and counter.
        $anonymous = 'class@anonymous' . "\0" . '/srv/www/wp-content/plugins/foo/foo.php:9$0';
        $extending = 'Foo\Base@anonymous' . "\0" . '/srv/www/wp-content/plugins/foo/foo.php:20$1';

        $this->assertSame('class@anonymous->run', $this->callerName([
            ['function' => 'run', 'class' => $anonymous, 'type' => '->'],
        ]));
        // The class is cut after "@anonymous" whatever follows its NUL byte, as Monolog's Utils::getClass() does.
        $this->assertSame('class@anonymous->run', $this->callerName([
            ['function' => 'run', 'class' => 'class@anonymous' . "\0" . 'a future format', 'type' => '->'],
        ]));
        $this->assertSame('Foo\Base@anonymous::make', $this->callerName([
            ['function' => 'make', 'class' => $extending, 'type' => '::'],
        ]));
        $this->assertSame('class@anonymous->{closure:class@anonymous::run():10}', $this->callerName([
            ['function' => '{closure:' . $anonymous . '::run():10}', 'class' => $anonymous, 'type' => '->', 'file' => '/srv/www/wp-content/plugins/foo/foo.php', 'line' => 11],
            ['function' => 'run', 'class' => $anonymous, 'type' => '->'],
        ]));
    }

    #[Test]
    public function theNamesThisPhpGivesAnAnonymousClassAndItsClosuresAreCut(): void
    {
        // Real names, so each PHP version of the CI matrix checks its own format: before 8.4 a closure is {closure},
        // prefixed with the namespace it is declared in.
        $object = new class {
            /** @return array{function: string, class?: class-string, type?: '->'|'::', file?: string, line?: int} */
            public function closureFrame(): array
            {
                return (static fn (): array => \debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS)[0])(); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- the frame of a real closure is the fixture.
            }
        };
        $closure = $object->closureFrame();

        $this->assertSame('class@anonymous->run', $this->callerName([
            ['function' => 'run', 'class' => $object::class, 'type' => '->'],
        ]));
        $this->assertMatchesRegularExpression('~^class@anonymous::(?:[\w\\\\]+\\\\)?\{closure(:class@anonymous::closureFrame\(\):\d+)?\}$~', (string) $this->callerName([
            ['function' => $closure['function'], 'class' => $object::class, 'type' => '::'],
        ]));
    }

    #[Test]
    public function aNameThatStillCarriesANulByteIsLeftOut(): void
    {
        $backtrace = $this->backtrace($this->query('/srv/www/wp-content/plugins/foo/foo.php', 5, [
            ['function' => 'run', 'class' => "Foo\0/srv/www/wp-content/plugins/foo/foo.php", 'type' => '->', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
        ]));

        $this->assertSame([
            'wp.component.type' => 'plugin',
            'wp.component.name' => 'foo',
            'code.file.path' => 'wp-content/plugins/foo/foo.php',
            'code.line.number' => 5,
        ], $backtrace->getAttributes());
        $this->assertNull($this->callerName([
            ['function' => '{closure:class@anonymous' . "\0" . 'unexpected}', 'class' => 'Foo', 'type' => '->'],
        ]));
    }

    #[Test]
    public function aFileScopeClosureCallerIsNamedAfterItsFileLikeTheFilePath(): void
    {
        $this->assertSame('{closure:wp-content/plugins/foo/foo.php:4}', $this->callerName([
            ['function' => '{closure:/srv/www/wp-content/plugins/foo/foo.php:4}'],
        ]));
        $this->assertSame('{closure:{closure:wp-content/plugins/foo/foo.php:4}:5}', $this->callerName([
            ['function' => '{closure:{closure:/srv/www/wp-content/plugins/foo/foo.php:4}:5}'],
        ]));
        $this->assertSame('Foo\Repo->{closure:Foo\Repo::find():6}', $this->callerName([
            ['function' => '{closure:Foo\Repo::find():6}', 'class' => 'Foo\Repo', 'type' => '->'],
        ]));
        $this->assertSame('{closure:wp-content/plugins/foo/foo.php:4}', $this->callerName([
            ['function' => '{closure:C:\srv\www\wp-content\plugins\foo\foo.php:4}'],
        ], 'C:\srv\www\wp-content\plugins\foo\foo.php', new FileDirs(pluginDir: 'C:/srv/www/wp-content/plugins', abspath: 'C:/srv/www')));

        // A theme root outside the install keeps its absolute path, in code.file.path and in the closure name alike.
        $outside = $this->backtrace($this->query('/opt/themes/acme/functions.php', 5, [
            ['function' => '{closure:/opt/themes/acme/functions.php:3}', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
        ]), new FileDirs(themeRoots: ['/opt/themes'], contentDir: '/srv/www/wp-content', abspath: '/srv/www'));
        $this->assertSame(['{closure:/opt/themes/acme/functions.php:3}', '/opt/themes/acme/functions.php'], [
            $outside->getAttributes()['code.function.name'] ?? null,
            $outside->getAttributes()['code.file.path'] ?? null,
        ]);
    }

    #[Test]
    public function aDropinBeatsCore(): void
    {
        $backtrace = $this->backtrace($this->query('/srv/www/wp-content/object-cache.php', 90, [
            ['function' => 'wp_cache_get', 'file' => '/srv/www/wp-includes/option.php', 'line' => 150],
            ['function' => 'get_option', 'file' => '/srv/www/wp-settings.php', 'line' => 400],
        ]));

        $this->assertSame(['dropin', 'object-cache.php'], [$backtrace->getAttributes()['wp.component.type'] ?? null, $backtrace->getAttributes()['wp.component.name'] ?? null]);
    }

    #[Test]
    public function aDropinFurtherOutBeatsCoreAndAThemeFurtherOutBeatsADropin(): void
    {
        // The object-cache drop-in calls get_option(); a theme calls wp_cache_get(), which reaches the drop-in's query.
        $dropin = $this->backtrace($this->query('/srv/www/wp-includes/option.php', 150, [
            ['function' => 'get_option', 'file' => '/srv/www/wp-content/object-cache.php', 'line' => 60],
            ['function' => 'get', 'class' => 'WP_Object_Cache', 'type' => '->', 'file' => '/srv/www/wp-includes/cache.php', 'line' => 120],
            ['function' => 'wp_cache_get', 'file' => '/srv/www/wp-settings.php', 'line' => 400],
        ]));
        $theme = $this->backtrace($this->query('/srv/www/wp-content/object-cache.php', 90, [
            ['function' => 'wp_cache_get', 'file' => '/srv/www/wp-content/themes/child/functions.php', 'line' => 30],
            ['function' => 'child_menu', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
        ]));

        $this->assertSame([
            'wp.component.type' => 'dropin',
            'wp.component.name' => 'object-cache.php',
            'code.function.name' => 'WP_Object_Cache->get',
            'code.file.path' => 'wp-content/object-cache.php',
            'code.line.number' => 60,
        ], $dropin->getAttributes());
        $this->assertSame(['theme', 'child'], $this->component($theme));
        $this->assertSame('wp-content/themes/child/functions.php', $theme->getAttributes()['code.file.path'] ?? null);
    }

    #[Test]
    public function aDirectoryWhoseNameExtendsAComponentDirectoryIsNotThatComponent(): void
    {
        $backtrace = $this->backtrace($this->query('/srv/www/wp-content/plugins-old/foo/foo.php', 7, [
            ['function' => 'legacy', 'file' => '/srv/www/wp-content-old/loader.php', 'line' => 3],
            ['function' => 'run', 'file' => '/srv/www/wp-settings.php', 'line' => 1],
        ]));

        $this->assertSame([
            'wp.component.type' => 'core',
            'code.function.name' => 'run',
            'code.file.path' => 'wp-content-old/loader.php',
            'code.line.number' => 3,
        ], $backtrace->getAttributes());

        // The same boundary for a vendor directory, and for an alias when the path is made relative: plugins/shop is
        // installed as shop-live, while plugins/shop-pro is a plugin of its own.
        $dirs = new FileDirs(
            pluginDir: '/srv/www/wp-content/plugins',
            contentDir: '/srv/www/wp-content',
            abspath: '/srv/www',
            pluginAliases: ['/srv/www/wp-content/plugins/shop' => '/srv/www/wp-content/plugins/shop-live'],
            vendorDirs: ['/srv/www/vendor'],
        );
        $this->assertSame('core', $this->backtrace($this->query('/srv/www/vendor-old/lib.php', 2, []), $dirs)->getAttributes()['wp.component.type'] ?? null);
        $shopPro = $this->backtrace($this->query('/srv/www/wp-content/plugins/shop-pro/pro.php', 6, []), $dirs);
        $this->assertSame(['plugin', 'shop-pro'], $this->component($shopPro));
        $this->assertSame('wp-content/plugins/shop-pro/pro.php', $shopPro->getAttributes()['code.file.path'] ?? null);
    }

    #[Test]
    public function theComposerVendorDirectoryIsSkippedEvenUnderAbspath(): void
    {
        $backtrace = $this->backtrace($this->query('/srv/www/vendor/acme/client/src/Client.php', 12, [
            ['function' => 'fetch', 'class' => 'Acme\Client', 'type' => '->', 'file' => '/srv/www/wp-content/themes/child/functions.php', 'line' => 20],
            ['function' => 'child_setup', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
        ]));

        $this->assertSame('theme', $backtrace->getAttributes()['wp.component.type'] ?? null);
    }

    #[Test]
    public function theLongestDirectoryWinsSoCoreInstalledInsideTheVendorDirectoryStaysCore(): void
    {
        $dirs = new FileDirs(
            pluginDir: '/srv/app/web/app/plugins',
            contentDir: '/srv/app/web/app',
            abspath: '/srv/app/vendor/johnpbloch/wordpress-core',
            vendorDirs: ['/srv/app/vendor'],
        );

        $backtrace = $this->backtrace($this->query('/srv/app/vendor/johnpbloch/wordpress-core/wp-includes/option.php', 150, [
            ['function' => 'get_option', 'file' => '/srv/app/vendor/acme/settings/src/Settings.php', 'line' => 5],
            ['function' => 'load', 'class' => 'Acme\Settings', 'type' => '::', 'file' => '/srv/app/web/index.php', 'line' => 3],
        ]), $dirs);

        $this->assertSame([
            'wp.component.type' => 'core',
            'code.function.name' => 'get_option',
            'code.file.path' => 'wp-includes/option.php',
            'code.line.number' => 150,
        ], $backtrace->getAttributes());
    }

    #[Test]
    public function aSymlinkedPluginIsAttributedThroughItsAliasAndShownAsInstalled(): void
    {
        $dirs = new FileDirs(
            pluginDir: '/srv/www/wp-content/plugins',
            contentDir: '/srv/www/wp-content',
            abspath: '/srv/www',
            pluginAliases: ['/home/dev/packages/my-plugin' => '/srv/www/wp-content/plugins/my-plugin'],
        );

        $backtrace = $this->backtrace($this->query('/home/dev/packages/my-plugin/src/Repository.php', 31, [
            ['function' => 'find', 'class' => 'My\Repository', 'type' => '->', 'file' => '/home/dev/packages/my-plugin/my-plugin.php', 'line' => 9],
        ]), $dirs);

        $this->assertSame('my-plugin', $backtrace->getAttributes()['wp.component.name'] ?? null);
        $this->assertSame('wp-content/plugins/my-plugin/src/Repository.php', $backtrace->getAttributes()['code.file.path'] ?? null);
    }

    #[Test]
    public function symlinkedPluginsWhoseRealDirectoriesShareAPrefixKeepTheirInstalledNames(): void
    {
        $dirs = new FileDirs(
            pluginDir: '/srv/www/wp-content/plugins',
            contentDir: '/srv/www/wp-content',
            abspath: '/srv/www',
            pluginAliases: [
                '/home/dev/shop' => '/srv/www/wp-content/plugins/shop',
                '/home/dev/shop-pro' => '/srv/www/wp-content/plugins/shop-premium',
            ],
        );

        $backtrace = $this->backtrace($this->query('/home/dev/shop-pro/src/Cart.php', 21, [
            ['function' => 'total', 'class' => 'Shop\Cart', 'type' => '->', 'file' => '/home/dev/shop-pro/shop-premium.php', 'line' => 4],
        ]), $dirs);

        $this->assertSame(['plugin', 'shop-premium'], $this->component($backtrace));
        $this->assertSame('wp-content/plugins/shop-premium/src/Cart.php', $backtrace->getAttributes()['code.file.path'] ?? null);
    }

    #[Test]
    public function nestedSymlinkedPluginsResolveTheLongestRealPathForTheNameAndThePathAlike(): void
    {
        $dirs = new FileDirs(
            pluginDir: '/srv/www/wp-content/plugins',
            contentDir: '/srv/www/wp-content',
            abspath: '/srv/www',
            pluginAliases: [
                '/home/dev/pkgs' => '/srv/www/wp-content/plugins/pkgs',
                '/home/dev/pkgs/inner' => '/srv/www/wp-content/plugins/inner',
                '/home/dev/a-longer-unrelated-package' => '/srv/www/wp-content/plugins/unrelated',
            ],
        );

        $backtrace = $this->backtrace($this->query('/home/dev/pkgs/inner/src/Query.php', 8, [
            ['function' => 'run', 'class' => 'Inner\Query', 'type' => '->', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
        ]), $dirs);

        $this->assertSame(['plugin', 'inner'], $this->component($backtrace));
        $this->assertSame('wp-content/plugins/inner/src/Query.php', $backtrace->getAttributes()['code.file.path'] ?? null);
    }

    #[Test]
    public function pathsAreRelativeToTheInstallLayout(): void
    {
        $starter = new FileDirs(pluginDir: '/srv/app/public/wp-content/plugins', contentDir: '/srv/app/public/wp-content', abspath: '/srv/app/public/wp');
        $bedrock = new FileDirs(pluginDir: '/srv/app/web/app/plugins', contentDir: '/srv/app/web/app', abspath: '/srv/app/web/wp');
        $outer = [['function' => 'load', 'class' => 'Foo', 'type' => '::', 'file' => '/srv/app/x.php', 'line' => 1]];

        $this->assertSame('wp-content/plugins/foo/foo.php', $this->backtrace($this->query('/srv/app/public/wp-content/plugins/foo/foo.php', 1, $outer), $starter)->getAttributes()['code.file.path'] ?? null);
        $this->assertSame('wp-includes/query.php', $this->backtrace($this->query('/srv/app/public/wp/wp-includes/query.php', 1, $outer), $starter)->getAttributes()['code.file.path'] ?? null);
        $this->assertSame('app/plugins/foo/foo.php', $this->backtrace($this->query('/srv/app/web/app/plugins/foo/foo.php', 1, $outer), $bedrock)->getAttributes()['code.file.path'] ?? null);
        $this->assertSame('Foo::load', $this->backtrace($this->query('/srv/app/web/app/plugins/foo/foo.php', 1, $outer), $bedrock)->getAttributes()['code.function.name'] ?? null);
    }

    #[Test]
    public function abspathIsStrippedFirstWhenTheContentDirectoryIsNestedUnderIt(): void
    {
        // Query Monitor's standard_dir(): ABSPATH first, the parent of the content directory only for a path outside it.
        $nested = new FileDirs(pluginDir: '/srv/www/app/content/plugins', contentDir: '/srv/www/app/content', abspath: '/srv/www');

        $backtrace = $this->backtrace($this->query('/srv/www/app/content/plugins/foo/foo.php', 5, [
            ['function' => '{closure:/srv/www/app/content/plugins/foo/foo.php:4}', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
        ]), $nested);

        $this->assertSame([
            'wp.component.type' => 'plugin',
            'wp.component.name' => 'foo',
            'code.function.name' => '{closure:app/content/plugins/foo/foo.php:4}',
            'code.file.path' => 'app/content/plugins/foo/foo.php',
            'code.line.number' => 5,
        ], $backtrace->getAttributes());
    }

    #[Test]
    public function singleFilePluginsAndMuPluginsAreNamedAfterTheirFile(): void
    {
        $outer = [['function' => 'run', 'file' => '/srv/www/wp-settings.php', 'line' => 1]];

        $this->assertSame(['plugin', 'hello.php'], $this->component($this->backtrace($this->query('/srv/www/wp-content/plugins/hello.php', 1, $outer))));
        $this->assertSame(['mu-plugin', 'loader.php'], $this->component($this->backtrace($this->query('/srv/www/wp-content/mu-plugins/loader.php', 1, $outer))));
        $this->assertSame(['mu-plugin', 'acme'], $this->component($this->backtrace($this->query('/srv/www/wp-content/mu-plugins/acme/acme.php', 1, $outer))));
    }

    #[Test]
    public function otherFilesOfTheContentDirectoryAreSkipped(): void
    {
        $backtrace = $this->backtrace($this->query('/srv/www/wp-content/uploads/cache.php', 3, [
            ['function' => 'warm', 'file' => '/srv/www/wp-includes/load.php', 'line' => 10],
        ]));

        $this->assertSame('core', $backtrace->getAttributes()['wp.component.type'] ?? null);
        $this->assertSame('wp-includes/load.php', $backtrace->getAttributes()['code.file.path'] ?? null);
    }

    #[Test]
    public function aFrameWithoutFileIsJudgedByItsEnclosingFunctionAndNeverClassified(): void
    {
        // A callback run by array_map(): PHP gives that frame no file.
        $backtrace = $this->backtrace([
            ['function' => 'apply_filters', 'file' => '/srv/www/wp-includes/class-wpdb.php', 'line' => 2395],
            ['function' => 'log_query', 'class' => 'wpdb', 'type' => '->'],
            ['function' => 'array_map', 'file' => '/srv/www/wp-content/plugins/foo/foo.php', 'line' => 5],
            ['function' => 'boot', 'file' => '/srv/www/wp-content/plugins/foo/foo.php', 'line' => 50],
        ]);

        $this->assertSame(['plugin', 'foo'], $this->component($backtrace));
        $this->assertSame('boot', $backtrace->getAttributes()['code.function.name'] ?? null);

        // QM_DB->query() (a wpdb subclass) invoked by call_user_func_array(): no file, yet it is the enclosing function
        // of the call made in Query Monitor's file, which is skipped for it. ArrayIterator stands for wpdb again.
        $invoked = $this->backtrace([
            ['function' => 'query', 'class' => \ArrayIterator::class, 'type' => '->', 'file' => '/srv/www/wp-content/plugins/query-monitor/classes/DB.php', 'line' => 29],
            ['function' => 'query', 'class' => \RecursiveArrayIterator::class, 'type' => '->'],
            ['function' => 'call_user_func_array', 'file' => '/srv/www/wp-content/plugins/foo/foo.php', 'line' => 5],
            ['function' => 'foo_run', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
        ], classes: [\ArrayIterator::class]);

        $this->assertSame(['plugin', 'foo'], $this->component($invoked));
        $this->assertSame('foo_run', $invoked->getAttributes()['code.function.name'] ?? null);
    }

    #[Test]
    public function evalCodeIsReportedAtTheEvalCall(): void
    {
        $backtrace = $this->backtrace($this->query("/srv/www/wp-content/object-cache.php(12) : eval()'d code", 3, [
            ['function' => 'eval', 'file' => '/srv/www/wp-content/object-cache.php', 'line' => 12],
            ['function' => 'get', 'class' => 'WP_Object_Cache', 'type' => '->', 'file' => '/srv/www/wp-includes/cache.php', 'line' => 120],
            ['function' => 'wp_cache_get', 'file' => '/srv/www/wp-settings.php', 'line' => 400],
        ]));
        $nested = $this->backtrace($this->query("/srv/www/wp-content/plugins/foo/foo.php(7) : eval()'d code(1) : eval()'d code", 1, [
            ['function' => 'eval', 'file' => "/srv/www/wp-content/plugins/foo/foo.php(7) : eval()'d code", 'line' => 1],
            ['function' => 'eval', 'file' => '/srv/www/wp-content/plugins/foo/foo.php', 'line' => 7],
            ['function' => 'foo_boot', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
        ]));

        $this->assertSame([
            'wp.component.type' => 'dropin',
            'wp.component.name' => 'object-cache.php',
            'code.file.path' => 'wp-content/object-cache.php',
            'code.line.number' => 12,
        ], $backtrace->getAttributes());
        $this->assertSame([
            'wp.component.type' => 'plugin',
            'wp.component.name' => 'foo',
            'code.file.path' => 'wp-content/plugins/foo/foo.php',
            'code.line.number' => 7,
        ], $nested->getAttributes());
    }

    #[Test]
    #[DataProvider('pseudoFunctions')]
    public function fileScopeCodeHasNoFunctionName(string $pseudoFunction): void
    {
        $backtrace = $this->backtrace($this->query('/srv/www/wp-content/plugins/foo/foo.php', 10, [
            ['function' => $pseudoFunction, 'file' => '/srv/www/wp-settings.php', 'line' => 560],
            ['function' => 'require_once', 'file' => '/srv/www/wp-config.php', 'line' => 90],
        ]));

        $this->assertSame([
            'wp.component.type' => 'plugin',
            'wp.component.name' => 'foo',
            'code.file.path' => 'wp-content/plugins/foo/foo.php',
            'code.line.number' => 10,
        ], $backtrace->getAttributes());
    }

    /** @return iterable<string, array{string}> */
    public static function pseudoFunctions(): iterable
    {
        foreach (['include', 'include_once', 'require', 'require_once', 'eval'] as $pseudoFunction) {
            yield $pseudoFunction => [$pseudoFunction];
        }
    }

    #[Test]
    public function theOutermostFrameHasNoEnclosingFunctionAndIsKept(): void
    {
        $backtrace = $this->backtrace([['function' => 'apply_filters', 'file' => '/srv/www/wp-content/plugins/foo/foo.php', 'line' => 3]]);

        $this->assertSame(['wp.component.type' => 'plugin', 'wp.component.name' => 'foo', 'code.file.path' => 'wp-content/plugins/foo/foo.php', 'code.line.number' => 3], $backtrace->getAttributes());
    }

    #[Test]
    public function windowsSeparatorsAreNormalized(): void
    {
        $backtrace = $this->backtrace($this->query('C:\srv\www\wp-content\plugins\foo\foo.php', 4, [['function' => 'go', 'file' => 'C:\srv\www\wp-settings.php', 'line' => 1]]), new FileDirs(pluginDir: 'C:/srv/www/wp-content/plugins', abspath: 'C:/srv/www'));

        $this->assertSame(['plugin', 'foo'], $this->component($backtrace));
    }

    #[Test]
    public function nothingClassifiedGivesNoAttribute(): void
    {
        $backtrace = $this->backtrace($this->query('/home/ci/tests/SomeTest.php', 10, [['function' => 'run', 'class' => TestCase::class, 'type' => '->', 'file' => '/home/ci/vendor/phpunit/phpunit/src/Framework/TestCase.php', 'line' => 1]]));

        $this->assertSame([], $backtrace->getAttributes());
        $this->assertNull($backtrace->getComponent());
        $this->assertNull($backtrace->getCaller());
    }

    /**
     * A call of the package's API made at $file:$line, as its trace() reads it: its own frame, then $outer from the
     * enclosing frame outwards.
     *
     * @param list<array{function: string, class?: string, type?: string, file?: string, line?: int}> $outer
     * @return list<array{function: string, class?: string, type?: string, file?: string, line?: int}>
     */
    private function traced(string $file, int $line, array $outer): array
    {
        return [
            ['function' => 'trace', 'class' => 'n5s\WpObservability\Observability', 'type' => '->', 'file' => $file, 'line' => $line],
            ...$outer,
        ];
    }

    /**
     * An action fired at $file:$line, as the package's listener reads it when it records a span: the package, the hook
     * dispatch, then $outer from the enclosing frame outwards.
     *
     * @param list<array{function: string, class?: string, type?: string, file?: string, line?: int}> $outer
     * @return list<array{function: string, class?: string, type?: string, file?: string, line?: int}>
     */
    private function fired(string $file, int $line, array $outer): array
    {
        return [
            ['function' => 'record', 'class' => 'n5s\WpObservability\Collector\CustomCollector', 'type' => '->', 'file' => '/srv/www/vendor/n5s/wp-observability/src/Collector/StopwatchCollector.php', 'line' => 80],
            ['function' => '{closure}', 'class' => 'n5s\WpObservability\Collector\StopwatchCollector', 'type' => '->', 'file' => '/srv/www/vendor/n5s/wp-observability/src/Rescue.php', 'line' => 55],
            ['function' => '{closure}', 'class' => 'n5s\WpObservability\Rescue', 'type' => '->', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
            ['function' => 'apply_filters', 'class' => 'WP_Hook', 'type' => '->', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 348],
            ['function' => 'do_action', 'class' => 'WP_Hook', 'type' => '->', 'file' => '/srv/www/wp-includes/plugin.php', 'line' => 517],
            ['function' => 'do_action', 'file' => $file, 'line' => $line],
            ...$outer,
        ];
    }

    /** @param list<array{function: string, class?: string, type?: string, file?: string, line?: int}> $frames */
    private function limited(array $frames, int $limit = 1, ?FileDirs $dirs = null, array $classes = self::CLASSES, array $functions = self::FUNCTIONS): Backtrace
    {
        return new Backtrace($frames, $dirs ?? $this->classic(), $classes, $functions, $limit);
    }

    /** @return iterable<string, array{string, array<string, string>, string}> a file, its component attributes and its path */
    public static function ownedFiles(): iterable
    {
        yield 'a plugin' => ['/srv/www/wp-content/plugins/shop/src/Cart.php', ['wp.component.type' => 'plugin', 'wp.component.name' => 'shop'], 'wp-content/plugins/shop/src/Cart.php'];
        yield 'a must-use plugin' => ['/srv/www/wp-content/mu-plugins/acme/acme.php', ['wp.component.type' => 'mu-plugin', 'wp.component.name' => 'acme'], 'wp-content/mu-plugins/acme/acme.php'];
        yield 'a theme' => ['/srv/www/wp-content/themes/child/functions.php', ['wp.component.type' => 'theme', 'wp.component.name' => 'child'], 'wp-content/themes/child/functions.php'];
        yield 'a drop-in' => ['/srv/www/wp-content/object-cache.php', ['wp.component.type' => 'dropin', 'wp.component.name' => 'object-cache.php'], 'wp-content/object-cache.php'];
        yield 'core' => ['/srv/www/wp-includes/update.php', ['wp.component.type' => 'core'], 'wp-includes/update.php'];
    }

    /** @param array<string, string> $component */
    #[Test]
    #[DataProvider('ownedFiles')]
    public function withALimitOfOneTheCallerIsTheFirstFrameOutsideTheInfrastructure(string $file, array $component, string $path): void
    {
        // The frames further out belong to a plugin, which wins without a limit: the walk does not reach them.
        $backtrace = $this->limited($this->traced($file, 42, [
            ['function' => 'checkout', 'class' => 'Shop\Cart', 'type' => '->', 'file' => '/srv/www/wp-content/plugins/other/other.php', 'line' => 7],
            ['function' => 'other_run', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
        ]));

        $this->assertSame([
            ...$component,
            'code.function.name' => 'Shop\Cart->checkout',
            'code.file.path' => $path,
            'code.line.number' => 42,
        ], $backtrace->getAttributes());
    }

    /** @return iterable<string, array{string, FileDirs, string}> a file no component owns, the directories and the path reported */
    public static function filesNoComponentOwns(): iterable
    {
        $classic = new FileDirs(
            pluginDir: '/srv/www/wp-content/plugins',
            themeRoots: ['/srv/www/wp-content/themes'],
            contentDir: '/srv/www/wp-content',
            abspath: '/srv/www',
            vendorDirs: ['/srv/www/vendor'],
        );
        $bedrock = new FileDirs(pluginDir: '/srv/app/web/app/plugins', contentDir: '/srv/app/web/app', abspath: '/srv/app/web/wp', vendorDirs: ['/srv/app/vendor']);
        // Under ABSPATH, yet never relative: only a component's file is.
        yield 'a Composer library under ABSPATH' => ['/srv/www/vendor/acme/client/src/Client.php', $classic, '/srv/www/vendor/acme/client/src/Client.php'];
        yield 'a Composer library inside a plugin, when its vendor directory is known' => [
            '/srv/www/wp-content/plugins/shop/vendor/acme/client/src/Client.php',
            new FileDirs(pluginDir: '/srv/www/wp-content/plugins', abspath: '/srv/www', vendorDirs: ['/srv/www/wp-content/plugins/shop/vendor']),
            '/srv/www/wp-content/plugins/shop/vendor/acme/client/src/Client.php',
        ];
        yield "the project's own src/" => ['/srv/app/src/Checkout.php', $bedrock, '/srv/app/src/Checkout.php'];
        yield 'another file of the content directory' => ['/srv/www/wp-content/uploads/cache.php', $classic, '/srv/www/wp-content/uploads/cache.php'];
        yield 'a file outside the install' => ['/opt/tools/report.php', $classic, '/opt/tools/report.php'];
        yield 'Windows separators' => ['C:\srv\app\src\Checkout.php', new FileDirs(pluginDir: 'C:/srv/app/web/app/plugins', abspath: 'C:/srv/app/web/wp'), 'C:/srv/app/src/Checkout.php'];
        yield 'no directory at all' => ['/srv/app/src/Checkout.php', new FileDirs(), '/srv/app/src/Checkout.php'];
    }

    #[Test]
    #[DataProvider('filesNoComponentOwns')]
    public function withALimitAFileNoComponentOwnsIsTheCallerUnderItsAbsolutePath(string $file, FileDirs $dirs, string $path): void
    {
        $frames = $this->traced($file, 31, [
            ['function' => 'pay', 'class' => 'App\Checkout', 'type' => '::', 'file' => '/srv/www/wp-content/plugins/shop/shop.php', 'line' => 9],
        ]);

        $backtrace = $this->limited($frames, dirs: $dirs);

        $this->assertNull($backtrace->getComponent());
        $this->assertSame([
            'code.function.name' => 'App\Checkout::pay',
            'code.file.path' => $path,
            'code.line.number' => 31,
        ], $backtrace->getAttributes());
        $this->assertSame([$path, 31, 'pay', 'App\Checkout', '::'], $this->caller($backtrace));
    }

    #[Test]
    public function withoutALimitTheSameFramesWalkOnToTheThemeThatCalledTheLibrary(): void
    {
        $frames = $this->traced('/srv/www/vendor/acme/client/src/Client.php', 12, [
            ['function' => 'fetch', 'class' => 'Acme\Client', 'type' => '->', 'file' => '/srv/www/wp-content/themes/child/functions.php', 'line' => 20],
            ['function' => 'child_setup', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
        ]);

        // The literal caller: the library, which no component owns.
        $this->assertSame([
            'code.function.name' => 'Acme\Client->fetch',
            'code.file.path' => '/srv/www/vendor/acme/client/src/Client.php',
            'code.line.number' => 12,
        ], $this->limited($frames)->getAttributes());
        // The walk of the SQL and HTTP spans: the theme that called the library.
        $this->assertSame([
            'wp.component.type' => 'theme',
            'wp.component.name' => 'child',
            'code.function.name' => 'child_setup',
            'code.file.path' => 'wp-content/themes/child/functions.php',
            'code.line.number' => 20,
        ], $this->backtrace($frames)->getAttributes());
        $this->assertSame($this->backtrace($frames)->getAttributes(), $this->limited($frames, 0)->getAttributes(), 'a limit of 0 is no limit, as for debug_backtrace()');
    }

    #[Test]
    public function withALimitTheInfrastructureIsSkippedWithoutBeingCounted(): void
    {
        // Five frames of the package and of the hook dispatch come first; a hooked callback fired the action from
        // a Composer library, which is the caller, not the plugin that called the library.
        $backtrace = $this->limited($this->fired('/srv/www/vendor/acme/queue/src/Worker.php', 64, [
            ['function' => 'run', 'class' => 'Acme\Queue\Worker', 'type' => '->', 'file' => '/srv/www/wp-content/plugins/shop/shop.php', 'line' => 9],
            ['function' => 'shop_cron', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
        ]));

        $this->assertSame([
            'code.function.name' => 'Acme\Queue\Worker->run',
            'code.file.path' => '/srv/www/vendor/acme/queue/src/Worker.php',
            'code.line.number' => 64,
        ], $backtrace->getAttributes());
    }

    #[Test]
    public function withALimitAnActionFiredByAPluginIsAttributedToThePluginWhereItFiredIt(): void
    {
        $backtrace = $this->limited($this->fired('/srv/www/wp-content/plugins/shop/src/Checkout.php', 99, [
            ['function' => 'process', 'class' => 'Shop\Checkout', 'type' => '->', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
            ['function' => 'apply_filters', 'class' => 'WP_Hook', 'type' => '->', 'file' => '/srv/www/wp-includes/plugin.php', 'line' => 517],
        ]));

        $this->assertSame([
            'wp.component.type' => 'plugin',
            'wp.component.name' => 'shop',
            'code.function.name' => 'Shop\Checkout->process',
            'code.file.path' => 'wp-content/plugins/shop/src/Checkout.php',
            'code.line.number' => 99,
        ], $backtrace->getAttributes());
    }

    #[Test]
    public function withALimitTheEntrysOwnInfrastructureIsSkippedToo(): void
    {
        // A helper of a third-party API ends the span: its function and its classes are the entry's infrastructure.
        $frames = [
            ['function' => 'record', 'class' => 'n5s\WpObservability\Collector\CustomCollector', 'type' => '->', 'file' => '/srv/www/vendor/n5s/wp-observability/src/OpenTelemetry/Span.php', 'line' => 120],
            ['function' => 'end', 'class' => 'n5s\WpObservability\OpenTelemetry\Span', 'type' => '->', 'file' => '/srv/www/vendor/open-telemetry/api/Trace/functions.php', 'line' => 40],
            ['function' => 'OpenTelemetry\API\Trace\trace', 'file' => '/srv/www/vendor/acme/sdk/src/Scope.php', 'line' => 8],
            ['function' => 'close', 'class' => \RecursiveArrayIterator::class, 'type' => '->', 'file' => '/srv/www/wp-content/plugins/shop/shop.php', 'line' => 21],
            ['function' => 'shop_sync', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
        ];

        // Neither listed: the API's own file is the caller.
        $this->assertSame('/srv/www/vendor/open-telemetry/api/Trace/functions.php', $this->limited($frames)->getAttributes()['code.file.path'] ?? null);
        // The function listed: the code that called the helper.
        $this->assertSame('/srv/www/vendor/acme/sdk/src/Scope.php', $this->limited($frames, functions: ['OpenTelemetry\API\Trace\trace'])->getAttributes()['code.file.path'] ?? null);
        // And the class it was called from, by a parent's name: the plugin.
        $this->assertSame([
            'wp.component.type' => 'plugin',
            'wp.component.name' => 'shop',
            'code.function.name' => 'shop_sync',
            'code.file.path' => 'wp-content/plugins/shop/shop.php',
            'code.line.number' => 21,
        ], $this->limited($frames, classes: [\ArrayIterator::class], functions: ['OpenTelemetry\API\Trace\trace'])->getAttributes());
    }

    #[Test]
    public function withALimitAFrameWithoutFileIsNeverTheCallerAndTheWalkGoesNoFurther(): void
    {
        // The package's method run by array_map(): PHP gives that frame no file, and its enclosing function is not
        // infrastructure. The plugin further out wins without a limit.
        $frames = [
            ['function' => 'trace', 'class' => 'n5s\WpObservability\Observability', 'type' => '->'],
            ['function' => 'array_map', 'file' => '/srv/www/wp-content/plugins/foo/foo.php', 'line' => 5],
            ['function' => 'boot', 'file' => '/srv/www/wp-content/plugins/foo/foo.php', 'line' => 50],
        ];

        $backtrace = $this->limited($frames);

        $this->assertSame([], $backtrace->getAttributes());
        $this->assertNull($backtrace->getCaller());
        $this->assertNull($backtrace->getComponent());
        $this->assertSame('foo', $this->backtrace($frames)->getAttributes()['wp.component.name'] ?? null);
    }

    #[Test]
    public function withALimitAFrameWithoutFileInsideTheInfrastructureIsSkipped(): void
    {
        // The package's method run by call_user_func(), which is infrastructure: its call site is the caller.
        $backtrace = $this->limited([
            ['function' => 'trace', 'class' => 'n5s\WpObservability\Observability', 'type' => '->'],
            ['function' => 'call_user_func', 'file' => '/srv/app/src/Checkout.php', 'line' => 5],
            ['function' => 'pay', 'class' => 'App\Checkout', 'type' => '->', 'file' => '/srv/app/web/index.php', 'line' => 3],
        ], functions: ['call_user_func']);

        $this->assertSame([
            'code.function.name' => 'App\Checkout->pay',
            'code.file.path' => '/srv/app/src/Checkout.php',
            'code.line.number' => 5,
        ], $backtrace->getAttributes());
    }

    #[Test]
    public function withALimitEvalCodeIsReportedAtTheEvalCallWhoeverOwnsTheFile(): void
    {
        $evaluated = fn (string $file): Backtrace => $this->limited($this->traced($file . "(12) : eval()'d code", 3, [
            ['function' => 'eval', 'file' => $file, 'line' => 12],
            ['function' => 'render', 'class' => 'App\View', 'type' => '->', 'file' => '/srv/www/index.php', 'line' => 17],
        ]));

        $this->assertSame([
            'wp.component.type' => 'theme',
            'wp.component.name' => 'child',
            'code.file.path' => 'wp-content/themes/child/functions.php',
            'code.line.number' => 12,
        ], $evaluated('/srv/www/wp-content/themes/child/functions.php')->getAttributes());
        $this->assertSame([
            'code.file.path' => '/srv/app/src/View.php',
            'code.line.number' => 12,
        ], $evaluated('/srv/app/src/View.php')->getAttributes());
    }

    #[Test]
    public function withALimitTheOutermostFrameIsTheCallerWithoutAFunction(): void
    {
        // The two frames trace() reads when the package's method is run by call_user_func(): the second one has no
        // enclosing frame.
        $backtrace = $this->limited([
            ['function' => 'trace', 'class' => 'n5s\WpObservability\Observability', 'type' => '->'],
            ['function' => 'call_user_func', 'file' => '/srv/app/src/Checkout.php', 'line' => 5],
        ], functions: ['call_user_func']);

        $this->assertSame(['code.file.path' => '/srv/app/src/Checkout.php', 'code.line.number' => 5], $backtrace->getAttributes());
        $this->assertSame([], $this->limited([])->getAttributes());
    }

    #[Test]
    public function withALimitTheNamesPhpWritesAPathIntoFollowTheFilePath(): void
    {
        // A file-scope closure of a file no component owns keeps the absolute path, as code.file.path does.
        $unowned = $this->limited($this->traced('/srv/app/src/routes.php', 5, [
            ['function' => '{closure:/srv/app/src/routes.php:4}', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
        ]));
        $windows = $this->limited($this->traced('C:\srv\app\src\routes.php', 5, [
            ['function' => '{closure:C:\srv\app\src\routes.php:4}', 'file' => 'C:\srv\www\wp-includes\class-wp-hook.php', 'line' => 324],
        ]), dirs: new FileDirs(abspath: 'C:/srv/www'));
        $owned = $this->limited($this->traced('/srv/www/wp-content/plugins/foo/foo.php', 5, [
            ['function' => '{closure:/srv/www/wp-content/plugins/foo/foo.php:4}', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
        ]));
        $anonymous = $this->limited($this->traced('/srv/app/src/Job.php', 5, [
            ['function' => 'run', 'class' => 'App\Job@anonymous' . "\0" . '/srv/app/src/Job.php:9$0', 'type' => '->', 'file' => '/srv/app/src/Queue.php', 'line' => 30],
        ]));
        $nul = $this->limited($this->traced('/srv/app/src/Job.php', 5, [
            ['function' => 'run', 'class' => "App\0/srv/app/src/Job.php", 'type' => '->', 'file' => '/srv/app/src/Queue.php', 'line' => 30],
        ]));

        $this->assertSame(['/srv/app/src/routes.php', 5, '{closure:/srv/app/src/routes.php:4}', null, null], $this->caller($unowned));
        $this->assertSame(['C:/srv/app/src/routes.php', 5, '{closure:C:/srv/app/src/routes.php:4}', null, null], $this->caller($windows));
        $this->assertSame(['wp-content/plugins/foo/foo.php', 5, '{closure:wp-content/plugins/foo/foo.php:4}', null, null], $this->caller($owned));
        $this->assertSame(['/srv/app/src/Job.php', 5, 'run', 'App\Job@anonymous', '->'], $this->caller($anonymous));
        $this->assertSame('App\Job@anonymous->run', $anonymous->getAttributes()['code.function.name'] ?? null);
        $this->assertSame(['/srv/app/src/Job.php', 5, null, null, null], $this->caller($nul));
        $this->assertSame(['code.file.path' => '/srv/app/src/Job.php', 'code.line.number' => 5], $nul->getAttributes(), 'a name that still carries a NUL byte is left out');
    }

    #[Test]
    public function aLimitAboveOneWalksThatManyFramesAndKeepsTheUsualRule(): void
    {
        // A library, a theme, then a plugin that wins at once when the walk reaches it.
        $frames = $this->traced('/srv/www/vendor/acme/client/src/Client.php', 12, [
            ['function' => 'fetch', 'class' => 'Acme\Client', 'type' => '->', 'file' => '/srv/www/wp-content/themes/child/functions.php', 'line' => 20],
            ['function' => 'child_setup', 'file' => '/srv/www/wp-content/plugins/builder/builder.php', 'line' => 70],
            ['function' => 'builder_render', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
        ]);

        $this->assertSame([null, '/srv/www/vendor/acme/client/src/Client.php'], [$this->component($this->limited($frames, 1))[0], $this->limited($frames, 1)->getCaller()?->file]);
        $this->assertSame([['theme', 'child'], 'wp-content/themes/child/functions.php'], [$this->component($this->limited($frames, 2)), $this->limited($frames, 2)->getCaller()?->file]);
        $this->assertSame([['plugin', 'builder'], 'wp-content/plugins/builder/builder.php'], [$this->component($this->limited($frames, 3)), $this->limited($frames, 3)->getCaller()?->file]);
        $this->assertSame($this->limited($frames, 3)->getAttributes(), $this->limited($frames, 9)->getAttributes(), 'a limit the frames do not reach');
    }

    #[Test]
    public function aLimitAboveOneFallsBackOnTheLastFrameWithAFileWhenNoComponentOwnsOne(): void
    {
        $frames = $this->traced('/srv/app/vendor/acme/client/src/Client.php', 12, [
            ['function' => 'fetch', 'class' => 'Acme\Client', 'type' => '->', 'file' => '/srv/app/src/Checkout.php', 'line' => 20],
            ['function' => 'pay', 'class' => 'App\Checkout', 'type' => '->'],
            ['function' => 'array_map', 'file' => '/srv/app/src/Kernel.php', 'line' => 8],
            ['function' => 'handle', 'class' => 'App\Kernel', 'type' => '->', 'file' => '/srv/app/web/index.php', 'line' => 3],
        ]);
        $caller = $this->caller(...);

        $this->assertSame(['/srv/app/vendor/acme/client/src/Client.php', 12, 'fetch', 'Acme\Client', '->'], $caller($this->limited($frames, 1)));
        $this->assertSame(['/srv/app/src/Checkout.php', 20, 'pay', 'App\Checkout', '->'], $caller($this->limited($frames, 2)));
        // The third frame has no file: counted, never the caller.
        $this->assertSame(['/srv/app/src/Checkout.php', 20, 'pay', 'App\Checkout', '->'], $caller($this->limited($frames, 3)));
        $this->assertSame(['/srv/app/src/Kernel.php', 8, 'handle', 'App\Kernel', '->'], $caller($this->limited($frames, 4)));
        // The outermost frame, which has no enclosing function.
        $this->assertSame(['/srv/app/web/index.php', 3, null, null, null], $caller($this->limited($frames, 5)));
        $this->assertSame(['/srv/app/web/index.php', 3, null, null, null], $caller($this->limited($frames, 6)));
        $this->assertNull($this->limited($frames, 6)->getComponent());
    }

    #[Test]
    public function aLimitAboveOneKeepsTheComponentFoundBeforeAFileNoComponentOwns(): void
    {
        // Core calls a library: core is found first, and the library after it does not take the caller.
        $backtrace = $this->limited($this->traced('/srv/www/wp-includes/update.php', 200, [
            ['function' => 'wp_version_check', 'file' => '/srv/www/vendor/acme/scheduler/src/Runner.php', 'line' => 12],
            ['function' => 'run', 'class' => 'Acme\Scheduler\Runner', 'type' => '->', 'file' => '/srv/www/wp-content/themes/child/functions.php', 'line' => 4],
        ]), 2);

        $this->assertSame([
            'wp.component.type' => 'core',
            'code.function.name' => 'wp_version_check',
            'code.file.path' => 'wp-includes/update.php',
            'code.line.number' => 200,
        ], $backtrace->getAttributes());
    }

    /** @return iterable<string, array{array{function: string, class?: string, type?: string}, array{?string, ?string, ?string}, ?string}> */
    public static function enclosingFunctions(): iterable
    {
        yield 'a method' => [['function' => 'load', 'class' => 'Foo\Loader', 'type' => '->'], ['load', 'Foo\Loader', '->'], 'Foo\Loader->load'];
        yield 'a static method' => [['function' => 'boot', 'class' => 'Foo\Loader', 'type' => '::'], ['boot', 'Foo\Loader', '::'], 'Foo\Loader::boot'];
        yield 'a method without a call type' => [['function' => 'load', 'class' => 'Foo\Loader'], ['load', 'Foo\Loader', '->'], 'Foo\Loader->load'];
        yield 'a function' => [['function' => 'foo_load'], ['foo_load', null, null], 'foo_load'];
        yield 'a closure, PHP 8.3' => [['function' => 'Foo\{closure}'], ['Foo\{closure}', null, null], 'Foo\{closure}'];
        yield 'a closure in a method, PHP 8.4' => [['function' => '{closure:Foo\Loader::load():4}', 'class' => 'Foo\Loader', 'type' => '->'], ['{closure:Foo\Loader::load():4}', 'Foo\Loader', '->'], 'Foo\Loader->{closure:Foo\Loader::load():4}'];
        yield 'file-scope code' => [['function' => 'require_once'], [null, null, null], null];
        yield 'an empty name' => [['function' => '', 'class' => 'Foo\Loader', 'type' => '->'], [null, null, null], null];
        yield 'a method of an anonymous class' => [['function' => 'run', 'class' => "Foo\\Job@anonymous\0/srv/www/wp-content/plugins/foo/foo.php:3\$0", 'type' => '->'], ['run', 'Foo\Job@anonymous', '->'], 'Foo\Job@anonymous->run'];
    }

    /**
     * @param array{function: string, class?: string, type?: string} $enclosing
     * @param array{?string, ?string, ?string} $parts
     */
    #[Test]
    #[DataProvider('enclosingFunctions')]
    public function theCallerGivesTheFunctionItsClassAndItsCallTypeApart(array $enclosing, array $parts, ?string $name): void
    {
        $backtrace = $this->backtrace($this->query('/srv/www/wp-content/plugins/foo/foo.php', 5, [
            [...$enclosing, 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
        ]));

        $this->assertSame(['wp-content/plugins/foo/foo.php', 5, ...$parts], $this->caller($backtrace));
        $this->assertSame($name, $backtrace->getAttributes()['code.function.name'] ?? null, 'code.function.name composes them');
    }

    /**
     * An error raised in a plugin's hook callback, as an error handler of the package reads the stack: the handler's
     * own frame first, carrying where the error was raised.
     *
     * @return list<array{function: string, class?: string, type?: string, file?: string, line?: int}>
     */
    private function raised(): array
    {
        return [
            ['function' => 'handleError', 'class' => 'n5s\WpObservability\ErrorHandler\ErrorHandler', 'type' => '->', 'file' => '/srv/www/wp-content/plugins/foo/src/Loader.php', 'line' => 10],
            ['function' => 'load', 'class' => 'Foo\Loader', 'type' => '->', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
            ['function' => 'apply_filters', 'class' => 'WP_Hook', 'type' => '->', 'file' => '/srv/www/wp-includes/plugin.php', 'line' => 517],
            ['function' => 'do_action', 'file' => '/srv/www/wp-settings.php', 'line' => 700],
            ['function' => 'require_once', 'file' => '/srv/www/wp-config.php', 'line' => 90],
        ];
    }

    #[Test]
    public function getFramesGivesEachCallSiteWithTheFunctionItWasMadeIn(): void
    {
        $this->assertEquals([
            new Frame('load', 'wp-content/plugins/foo/src/Loader.php', 10, 'Foo\Loader', '->'),
            // The hook dispatch stays: it is skipped for the attribution only.
            new Frame('apply_filters', 'wp-includes/class-wp-hook.php', 324, 'WP_Hook', '->'),
            new Frame('do_action', 'wp-includes/plugin.php', 517),
            // File-scope code, then the outermost frame: no function.
            new Frame(null, 'wp-settings.php', 700),
            new Frame(null, 'wp-config.php', 90),
        ], $this->backtrace($this->raised())->getFrames());
    }

    #[Test]
    public function getFramesTakesTheInnermostFramesUpToTheLimit(): void
    {
        $backtrace = $this->backtrace($this->raised());

        $this->assertEquals([
            new Frame('load', 'wp-content/plugins/foo/src/Loader.php', 10, 'Foo\Loader', '->'),
            new Frame('apply_filters', 'wp-includes/class-wp-hook.php', 324, 'WP_Hook', '->'),
        ], $backtrace->getFrames(2), 'the last one kept still names its enclosing function');
        $this->assertCount(5, $backtrace->getFrames(), 'no limit, as for debug_backtrace()');
        $this->assertCount(5, $backtrace->getFrames(0));
        $this->assertCount(5, $backtrace->getFrames(-1));
        $this->assertCount(5, $backtrace->getFrames(6));
        $this->assertCount(1, $backtrace->getFrames(1));
        $this->assertSame([], $this->backtrace([])->getFrames());
    }

    #[Test]
    public function getFramesShowsAFileRelativeOnlyWhenAComponentOwnsIt(): void
    {
        $dirs = new FileDirs(
            pluginDir: '/srv/www/wp-content/plugins',
            themeRoots: ['/srv/www/wp-content/themes'],
            contentDir: '/srv/www/wp-content',
            abspath: '/srv/www',
            pluginAliases: ['/srv/shared/shop' => '/srv/www/wp-content/plugins/shop'],
            vendorDirs: ['/srv/www/vendor'],
        );
        $backtrace = $this->backtrace([
            ['function' => 'get', 'file' => '/srv/www/vendor/acme/client/src/Client.php', 'line' => 1],
            ['function' => 'fetch', 'file' => '/srv/www/wp-content/plugins/foo/foo.php', 'line' => 2],
            ['function' => 'foo_fetch', 'file' => '/srv/www/wp-includes/option.php', 'line' => 3],
            ['function' => 'get_option', 'file' => '/opt/tools/report.php', 'line' => 4],
            ['function' => 'report', 'file' => '/srv/shared/shop/shop.php', 'line' => 5],
            ['function' => 'shop_run', 'file' => '/srv/www/wp-content/uploads/cache.php', 'line' => 6],
            ['function' => 'warm', 'file' => 'C:\srv\www\wp-content\themes\child\functions.php', 'line' => 7],
        ], $dirs);

        $this->assertSame([
            '/srv/www/vendor/acme/client/src/Client.php',
            'wp-content/plugins/foo/foo.php',
            'wp-includes/option.php',
            '/opt/tools/report.php',
            // An aliased plugin under its installed name.
            'wp-content/plugins/shop/shop.php',
            // A file of the content directory no component owns.
            '/srv/www/wp-content/uploads/cache.php',
            // Normalized before it is compared, and owned by no directory of these.
            'C:/srv/www/wp-content/themes/child/functions.php',
        ], \array_map(static fn (Frame $frame): string => $frame->file, $backtrace->getFrames()));
    }

    #[Test]
    public function getFramesShowsEvalCodeAtItsEvalCall(): void
    {
        $backtrace = $this->backtrace([
            ['function' => 'handleError', 'class' => 'n5s\WpObservability\ErrorHandler\ErrorHandler', 'type' => '->', 'file' => "/srv/www/wp-content/plugins/foo/foo.php(7) : eval()'d code", 'line' => 3],
            ['function' => 'eval', 'file' => '/srv/www/wp-content/plugins/foo/foo.php', 'line' => 7],
            ['function' => 'foo_boot', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
        ]);

        $this->assertEquals([
            new Frame(null, 'wp-content/plugins/foo/foo.php', 7),
            new Frame('foo_boot', 'wp-content/plugins/foo/foo.php', 7),
            new Frame(null, 'wp-includes/class-wp-hook.php', 324),
        ], $backtrace->getFrames());
    }

    #[Test]
    public function getFramesKeepsAFrameWithoutFileWithAnEmptyOne(): void
    {
        // A callback array_map() ran: PHP gives its frame neither a file nor a line.
        $backtrace = $this->backtrace([
            ['function' => 'handleError', 'class' => 'n5s\WpObservability\ErrorHandler\ErrorHandler', 'type' => '->', 'file' => '/srv/www/wp-content/plugins/foo/foo.php', 'line' => 9],
            ['function' => '{closure}'],
            ['function' => 'array_map', 'file' => '/srv/www/wp-content/plugins/foo/foo.php', 'line' => 10],
        ]);

        $this->assertEquals([
            new Frame('{closure}', 'wp-content/plugins/foo/foo.php', 9),
            new Frame('array_map', '', null),
            new Frame(null, 'wp-content/plugins/foo/foo.php', 10),
        ], $backtrace->getFrames());
    }

    #[Test]
    public function getFramesCleansTheNamesPhpWritesAFileOrANulByteInto(): void
    {
        $backtrace = $this->backtrace([
            ['function' => 'handleError', 'class' => 'n5s\WpObservability\ErrorHandler\ErrorHandler', 'type' => '->', 'file' => '/srv/www/wp-content/plugins/foo/foo.php', 'line' => 5],
            // PHP 8.4 names a file-scope closure after its file; 8.3 calls it {closure}.
            ['function' => '{closure:/srv/www/wp-content/plugins/foo/foo.php:4}', 'file' => '/srv/app/src/Queue.php', 'line' => 30],
            ['function' => '{closure}', 'file' => '/srv/app/src/Queue.php', 'line' => 31],
            ['function' => 'run', 'class' => "App\\Job@anonymous\0/srv/app/src/Job.php:9\$0", 'type' => '->', 'file' => '/srv/app/src/Queue.php', 'line' => 32],
            ['function' => "{closure:App\\Job@anonymous\0/srv/app/src/Job.php:9\$0::run():12}", 'class' => "App\\Job@anonymous\0/srv/app/src/Job.php:9\$0", 'type' => '->', 'file' => '/srv/app/src/Queue.php', 'line' => 33],
            ['function' => 'go', 'class' => "App\0/srv/app/src/Job.php", 'type' => '->', 'file' => '/srv/app/src/Queue.php', 'line' => 34],
        ]);

        $frames = $backtrace->getFrames();

        $this->assertSame(
            [
                ['{closure:wp-content/plugins/foo/foo.php:4}', null],
                ['{closure}', null],
                ['run', 'App\Job@anonymous'],
                ['{closure:App\Job@anonymous::run():12}', 'App\Job@anonymous'],
                // A NUL byte the cleaning leaves: no name at all.
                [null, null],
                [null, null],
            ],
            \array_map(static fn (Frame $frame): array => [$frame->function, $frame->class], $frames),
        );
        foreach ($frames as $frame) {
            $this->assertStringNotContainsString("\0", \implode('', [$frame->function, $frame->file, $frame->class, $frame->type]));
        }
    }

    #[Test]
    public function getFramesReadsNoKeyButTheFiveOfAFrame(): void
    {
        $frames = $this->raised();
        $given = $frames;
        foreach ($given as $index => $frame) {
            $given[$index] = [...$frame, 'args' => [SensitiveAttributes::SECRET], 'object' => new \ArrayObject([SensitiveAttributes::SECRET])];
        }

        $read = $this->backtrace($given)->getFrames();

        $this->assertEquals($this->backtrace($frames)->getFrames(), $read);
        $this->assertStringNotContainsString(SensitiveAttributes::SECRET, \serialize($read));
    }

    /**
     * The code.function.name of a query made at $file inside the first of $enclosing, called from the hook dispatch.
     *
     * @param non-empty-list<array{function: string, class?: string, type?: string, file?: string, line?: int}> $enclosing
     */
    private function callerName(array $enclosing, string $file = '/srv/www/wp-content/plugins/foo/foo.php', ?FileDirs $dirs = null): ?string
    {
        $enclosing[\array_key_last($enclosing)] += ['file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324];

        return $this->backtrace($this->query($file, 5, $enclosing), $dirs)->getAttributes()['code.function.name'] ?? null;
    }

    /** @return array{?string, ?int, ?string, ?string, ?string} the caller's file, line, function, class and call type */
    private function caller(Backtrace $backtrace): array
    {
        $caller = $backtrace->getCaller();

        return [$caller?->file, $caller?->line, $caller?->function, $caller?->class, $caller?->type];
    }

    /** @return array{?string, ?string} */
    private function component(Backtrace $backtrace): array
    {
        return [$backtrace->getComponent()?->type->value, $backtrace->getComponent()?->name];
    }
}
