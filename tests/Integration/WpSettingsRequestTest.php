<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use n5s\WpObservability\Tests\Support\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The real wp-settings.php of the test install, loaded in a child process by tests/fixtures/wp-settings/wp-config.php,
 * on a WP_CONTENT_DIR of each case's own: its must-use plugins and drop-ins, an empty theme, and a db.php on a copy of
 * the SQLite database, which exists only once the Mantle bootstrap installed WordPress (hence a plain TestCase, with no
 * Mantle transaction). Infection cannot see this coverage.
 */
final class WpSettingsRequestTest extends TestCase
{
    private const int TWENTY_MILLISECONDS = 20_000_000;

    private string $root;

    private string $content;

    /** The test install's SQLite database, copied into each case's WP_CONTENT_DIR. */
    private string $database;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = \dirname(__DIR__, 2);
        // Where the drop-in put it: a directory with a random name, since SQLite Database Integration 3.1.
        $database = \defined('DB_PATH') ? \constant('DB_PATH') : null;
        if (!\is_string($database) || !\is_file($database)) {
            self::fail('tmp/wordpress is missing: run this test through the Mantle bootstrap (composer test), which installs WordPress there.');
        }
        $this->database = $database;
        $this->content = \sys_get_temp_dir() . '/wpobs-wp-settings-' . \bin2hex(\random_bytes(4));
        foreach (['/database', '/mu-plugins', '/plugins'] as $directory) {
            \mkdir($this->content . $directory, 0777, true); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- a test's temporary directory, not a WordPress file.
        }
        // The real path, as PHP names the files it includes: core's recovery mode compares an error's file with
        // WP_PLUGIN_DIR, and the system's temporary directory may be a link (macOS).
        $this->content = (string) \realpath($this->content);
        $this->copyDatabase();
        $this->write('db.php', \sprintf(
            "<?php\ndefine('DB_PATH', %s);\nrequire %s;\n",
            \var_export($this->content . '/database/.ht.sqlite', true), // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- writes a PHP literal.
            \var_export($this->root . '/tmp/wordpress/wp-content/db.php', true), // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- writes a PHP literal.
        ));
        // An empty theme under the name of each installed one: the copied database's active theme among them.
        foreach (\glob($this->root . '/tmp/wordpress/wp-content/themes/*', \GLOB_ONLYDIR) ?: [] as $installed) {
            $theme = 'themes/' . \basename($installed);
            $this->write($theme . '/style.css', "/*\nTheme Name: Empty\n*/\n");
            $this->write($theme . '/index.php', "<?php\n");
        }
    }

    protected function tearDown(): void
    {
        // setUp() failed before creating it: the test failed with a clear message already.
        if (!isset($this->content)) {
            parent::tearDown();

            return;
        }
        $paths = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->content, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_PATHNAME),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($paths as $path) {
            if (\is_dir($path)) {
                \rmdir($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- a test's temporary directory, not a WordPress file.
                continue;
            }
            \unlink($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a test's temporary directory, not a WordPress file.
        }
        \rmdir($this->content); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- a test's temporary directory, not a WordPress file.
        parent::tearDown();
    }

    /**
     * A fresh copy of the test install's database, with its write-ahead log: this process keeps the database open, so
     * what it committed last may only be there. A log left by an earlier request belongs to the copy it replaces.
     */
    private function copyDatabase(): void
    {
        $copy = $this->content . '/database/.ht.sqlite';
        foreach (['', '-wal', '-shm'] as $suffix) {
            if (\is_file($copy . $suffix)) {
                \unlink($copy . $suffix); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a test's temporary directory, not a WordPress file.
            }
        }
        foreach (['', '-wal'] as $suffix) {
            if (\is_file($this->database . $suffix)) {
                \copy($this->database . $suffix, $copy . $suffix);
            }
        }
    }

    private function write(string $file, string $contents): void
    {
        $path = $this->content . '/' . $file;
        if (!\is_dir(\dirname($path))) {
            \mkdir(\dirname($path), 0777, true); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- a test's temporary directory, not a WordPress file.
        }
        \file_put_contents($path, $contents); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test's temporary directory, not a WordPress file.
    }

    /** Two must-use plugins; the first waits 20 ms, then runs $code. */
    private function mustUsePlugins(string $code = ''): void
    {
        $this->write('mu-plugins/first.php', "<?php\nusleep(20000);\n" . $code . "\n");
        $this->write('mu-plugins/second.php', "<?php\n");
    }

    /**
     * @param list<string> $flags the fixture's flags
     * @param string $uri the request URI
     * @return array{list<array<string, mixed>>, array<string, mixed>, list<array<string, mixed>>} the spans, the
     *         filters line, the probe lines
     */
    private function load(array $flags = [], string $uri = '/'): array
    {
        $env = \getenv();
        [$exitCode, $output, $errors] = Process::run(
            [\PHP_BINARY, '-d', 'display_errors=stderr', $this->root . '/tests/fixtures/wp-settings/wp-config.php', $this->content, \implode(',', $flags), $uri],
            // Xdebug, when loaded, must not start a debug session.
            [...$env, 'XDEBUG_MODE' => 'off'],
        );
        $this->assertSame(0, $exitCode, $errors . $output);
        // A warning from the package's own code reaching PHP: a failure the package did not contain. Notices about
        // plugins listed in the copied database land here too, and are accepted.
        $this->assertStringNotContainsString($this->root . '/src/', $errors, 'no uncontained package warning');
        $spans = [];
        $probes = [];
        $filters = null;
        foreach (\explode("\n", $output) as $line) {
            if (!\str_starts_with($line, '{')) {
                continue;
            }
            $decoded = \json_decode($line, true, flags: \JSON_THROW_ON_ERROR);
            $this->assertIsArray($decoded);
            $this->assertNotSame('log', $decoded['event'], "no failure logged\n" . $line);
            if ($decoded['event'] === 'filters') {
                $filters = $decoded;
                continue;
            }
            if ($decoded['event'] === 'probe') {
                /** @var array<string, mixed> $decoded */
                $probes[] = $decoded;
                continue;
            }
            /** @var array<string, mixed> $decoded */
            $spans[] = $decoded;
        }
        $this->assertIsArray($filters, "the fixture printed its filters line\n" . $output . $errors);
        /** @var array<string, mixed> $filters */

        return [$spans, $filters, $probes];
    }

    /**
     * @param list<array<string, mixed>> $spans
     * @return array<string, mixed>
     */
    private function span(array $spans, string $name): array
    {
        foreach ($spans as $span) {
            if ($span['name'] === $name) {
                return $span;
            }
        }
        self::fail(\sprintf('No span named "%s" in: %s', $name, \implode(', ', \array_column($spans, 'name'))));
    }

    /**
     * @param list<array<string, mixed>> $spans
     * @return list<string>
     */
    private function names(array $spans): array
    {
        return \array_map(static fn (array $span): string => \is_string($span['name']) ? $span['name'] : '', $spans);
    }

    /**
     * The trunk, contiguous from the root's start, every phase a root child.
     *
     * @param list<array<string, mixed>> $spans
     */
    private function assertTrunk(array $spans): void
    {
        $roots = \array_values(\array_filter($spans, static fn (array $span): bool => $span['parent_span_id'] === null));
        $this->assertCount(1, $roots);
        $root = $roots[0];
        $previousEnd = $root['start'];
        foreach (['wp.bootstrap', 'wp.plugins', 'wp.theme', 'wp.init', 'wp.loaded'] as $phase) {
            $span = $this->span($spans, $phase);
            $this->assertSame($root['span_id'], $span['parent_span_id'], $phase . ' is a root child');
            $this->assertSame($previousEnd, $span['start'], $phase . ' starts where the previous phase ended');
            $previousEnd = $span['end'];
        }
        $this->assertSubPhase($spans, 'wp.plugins_loaded', 'wp.plugins');
        $this->assertSame($this->span($spans, 'wp.plugins')['end'], $this->span($spans, 'wp.plugins_loaded')['end'], 'plugins_loaded ends wp.plugins');
    }

    /**
     * A child of its phase, inside its window.
     *
     * @param list<array<string, mixed>> $spans
     * @return array<string, mixed>
     */
    private function assertSubPhase(array $spans, string $name, string $phase): array
    {
        $span = $this->span($spans, $name);
        $parent = $this->span($spans, $phase);
        $this->assertSame($parent['span_id'], $span['parent_span_id'], $name . ' is a child of ' . $phase);
        $this->assertGreaterThanOrEqual($parent['start'], $span['start']);
        $this->assertLessThanOrEqual($parent['end'], $span['end']);

        return $span;
    }

    /**
     * @param list<array<string, mixed>> $spans
     * @return list<array<string, mixed>> the SQL spans
     */
    private function queries(array $spans): array
    {
        return \array_values(\array_filter($spans, static fn (array $span): bool => \is_array($span['attributes']) && isset($span['attributes']['db.system.name'])));
    }

    #[Test]
    public function aFrontRequestHasItsSubPhasesUnderItsPhasesAndTheMainQueryInWpQuery(): void
    {
        $this->mustUsePlugins();

        [$spans] = $this->load(['front', 'sql']);

        $this->assertTrunk($spans);
        $this->assertSubPhase($spans, 'wp.query', 'wp.main');
        $redirect = $this->assertSubPhase($spans, 'wp.template_redirect', 'wp.template');
        $include = $this->assertSubPhase($spans, 'wp.template_include', 'wp.template');
        $this->assertSame($this->span($spans, 'wp.template')['start'], $this->span($spans, 'wp.main')['end']);
        $this->assertSame($redirect['end'], $include['start'], 'the resolution starts where template_redirect ends');
        $query = $this->span($spans, 'wp.query')['span_id'];
        $queries = \array_filter($this->queries($spans), static fn (array $span): bool => $span['parent_span_id'] === $query);
        $this->assertContains('SELECT wptests_posts', $this->names(\array_values($queries)), 'the main query lands in wp.query');
    }

    #[Test]
    public function subPhasesTakeNoPlaceInTheSpansLimit(): void
    {
        $this->mustUsePlugins();

        [$spans] = $this->load(['front', 'no-spans']);

        $this->assertNotContains('first.php', $this->names($spans), 'the plugin loads are refused');
        foreach (['wp.plugins_loaded', 'wp.query', 'wp.template_redirect', 'wp.template_include'] as $name) {
            $this->span($spans, $name);
        }
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function loaderExits(): iterable
    {
        yield 'a HEAD request' => [['front', 'head'], '/'];
        yield 'robots.txt' => [['front'], '/?robots=1'];
        yield 'a feed' => [['front'], '/?feed=rss2'];
    }

    /** @param list<string> $flags */
    #[Test]
    #[DataProvider('loaderExits')]
    public function wpTemplateIncludeIsDroppedWhenTheLoaderStopsBeforeTheFilter(array $flags, string $uri): void
    {
        [$spans] = $this->load($flags, $uri);

        $this->assertSubPhase($spans, 'wp.template_redirect', 'wp.template');
        $this->assertNotContains('wp.template_include', $this->names($spans));
    }

    #[Test]
    public function aRedirectFromTemplateRedirectCutsWpTemplateRedirectAtTheShutdown(): void
    {
        $this->write('mu-plugins/redirect.php', <<<'PHP'
            <?php
            add_action('template_redirect', static function (): void {
                wp_redirect('/elsewhere/');
                exit;
            });
            PHP);

        [$spans] = $this->load(['front']);

        $redirect = $this->assertSubPhase($spans, 'wp.template_redirect', 'wp.template');
        $this->assertSame($this->span($spans, 'wp.template')['end'], $redirect['end'], 'cut with its phase');
        $this->assertSame($this->span($spans, 'wp.shutdown')['start'], $redirect['end']);
        $this->assertNotContains('wp.template_include', $this->names($spans));
    }

    /**
     * The first must-use plugin's load starts where wp.bootstrap ended, holds its 20 ms, and wp.plugins adopted both.
     *
     * @param list<array<string, mixed>> $spans
     */
    private function assertMustUseLoads(array $spans): void
    {
        $bootstrap = $this->span($spans, 'wp.bootstrap');
        $plugins = $this->span($spans, 'wp.plugins');
        $first = $this->span($spans, 'first.php');
        $this->assertSame($bootstrap['end'], $first['start'], 'the first must-use plugin starts at the end of wp.bootstrap');
        $this->assertIsInt($first['end']);
        $this->assertIsInt($first['start']);
        $this->assertGreaterThanOrEqual(self::TWENTY_MILLISECONDS, $first['end'] - $first['start']);
        $this->assertSame($plugins['span_id'], $first['parent_span_id']);
        $this->assertSame($plugins['span_id'], $this->span($spans, 'second.php')['parent_span_id']);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function boots(): iterable
    {
        yield 'a boot before ABSPATH, wp-hook-kit writing plain arrays' => [[]];
        yield 'a boot after ABSPATH, plugin.php loaded by wp-hook-kit' => [['abspath-first']];
    }

    /** @param list<string> $flags */
    #[Test]
    #[DataProvider('boots')]
    public function withoutDropinsWpBootstrapEndsRightBeforeTheMustUsePlugins(array $flags): void
    {
        $this->mustUsePlugins();

        [$spans, $filters] = $this->load($flags);

        $this->assertTrunk($spans);
        $this->assertMustUseLoads($spans);
        $this->assertSame(['upgrader_process_complete' => 'WP_Hook', 'wp_observability_advanced_cache' => 'NULL', 'wp_observability_object_cache' => 'NULL'], $filters['entries']);
        $this->assertSame([], $filters['not_wp_hook'], 'no marker left after the window');
        // The candidate callbacks went once the boundary was fixed, and DropinCollector's arming of its last callback on the
        // object-cache filter left once it had armed: nothing stays at PHP_INT_MIN.
        $this->assertSame(['enable_loading_object_cache_dropin' => 0, 'wp_doing_ajax' => 0, 'ms_loaded' => 0, 'pre_option_siteurl' => 0], $filters['candidates']);
    }

    #[Test]
    public function theBootstrapMarkerSurvivesTheObjectCacheRebuild(): void
    {
        // WP_CONTENT_URL defined: the registry add, seen by the marker placed again after the rebuild, is the only
        // candidate. Without it the first must-use plugin would have no load span.
        $this->write('object-cache.php', "<?php\nrequire ABSPATH . WPINC . '/cache.php';\n");
        $this->mustUsePlugins();

        [$spans, $filters] = $this->load(['content-url']);

        $this->assertTrunk($spans);
        $this->assertMustUseLoads($spans);
        $this->assertSame([], $filters['not_wp_hook']);
    }

    #[Test]
    public function aMustUsePluginCallingSiteUrlMovesNothing(): void
    {
        // pre_option_siteurl fires again inside the loop, WP_CONTENT_URL now defined: no candidate.
        $this->mustUsePlugins("site_url('/x');\nwp_doing_ajax();");

        [$spans] = $this->load();

        $this->assertTrunk($spans);
        $this->assertMustUseLoads($spans);
    }

    #[Test]
    public function underShortinitWpBootstrapRunsToTheEndAndTheMarkerStaysHarmless(): void
    {
        [$spans, $filters] = $this->load(['shortinit']);

        // shutdown_action_hook() is registered before SHORTINIT returns: wp.bootstrap closes when the shutdown starts.
        $this->assertSame(['wp.bootstrap', 'wp.shutdown', 'GET'], $this->names($spans));
        $root = $this->span($spans, 'GET');
        $bootstrap = $this->span($spans, 'wp.bootstrap');
        $this->assertSame([$root['start'], $root['span_id']], [$bootstrap['start'], $bootstrap['parent_span_id']]);
        $this->assertSame($this->span($spans, 'wp.shutdown')['start'], $bootstrap['end']);
        $this->assertSame('n5s\WpObservability\Collector\PreinitializedHook', $filters['entries']['upgrader_process_complete'] ?? null);
    }

    /**
     * A drop-in's load: a child of wp.bootstrap holding its 20 ms.
     *
     * @param list<array<string, mixed>> $spans
     */
    private function assertDropin(array $spans, string $file): void
    {
        $span = $this->span($spans, $file);
        $this->assertSame($this->span($spans, 'wp.bootstrap')['span_id'], $span['parent_span_id'], $file . ' is a child of wp.bootstrap');
        $this->assertIsInt($span['end']);
        $this->assertIsInt($span['start']);
        $this->assertGreaterThanOrEqual(self::TWENTY_MILLISECONDS, $span['end'] - $span['start']);
        $this->assertSame(['wp.component.type' => 'dropin', 'wp.component.name' => $file], $span['attributes']);
    }

    #[Test]
    public function aPageCacheHitIsReadableFromTheTrace(): void
    {
        $this->write('advanced-cache.php', "<?php\nusleep(20000);\necho \"cached page\\n\";\nexit;\n");

        [$spans] = $this->load(['cache']);

        // The span and wp.bootstrap run to the end of the request, closed by Bootstrap's final step.
        $this->assertSame(['advanced-cache.php', 'wp.bootstrap', 'GET'], $this->names($spans));
        $this->assertDropin($spans, 'advanced-cache.php');
        $root = $this->span($spans, 'GET');
        $this->assertSame($root['start'], $this->span($spans, 'wp.bootstrap')['start']);
    }

    #[Test]
    public function aPageCacheMissHasItsSpanThenTheRequestGoesOn(): void
    {
        $this->write('advanced-cache.php', "<?php\nusleep(20000);\n");
        $this->mustUsePlugins();

        [$spans, $filters] = $this->load(['cache']);

        $this->assertTrunk($spans);
        $this->assertDropin($spans, 'advanced-cache.php');
        $this->assertMustUseLoads($spans);
        $this->assertSame('NULL', $filters['entries']['wp_observability_advanced_cache'] ?? null, 'the empty WP_Hook the rebuild left is gone');
        $this->assertSame([], $filters['not_wp_hook']);
    }

    #[Test]
    public function aLoadedObjectCacheHasItsSpanInWpBootstrap(): void
    {
        $this->write('object-cache.php', "<?php\nusleep(20000);\nrequire ABSPATH . WPINC . '/cache.php';\n");
        $this->mustUsePlugins();

        [$spans, $filters] = $this->load();

        $this->assertTrunk($spans);
        $this->assertDropin($spans, 'object-cache.php');
        $this->assertMustUseLoads($spans);
        $this->assertSame('NULL', $filters['entries']['wp_observability_object_cache'] ?? null, 'removed at the end of wp.bootstrap');
        $this->assertSame([], $filters['not_wp_hook']);
    }

    /**
     * wp_start_object_cache() runs long before wp_plugin_directory_constants(): what a cache library records while the
     * drop-in loads is attributed by the directory WordPress has not defined yet.
     */
    #[Test]
    public function aSpanRecordedWhileTheObjectCacheStartsIsAttributedToItsPlugin(): void
    {
        $this->write('plugins/cache-library/client.php', <<<'PHP'
            <?php
            function wpobs_cache_connect(): void
            {
                echo \json_encode(['event' => 'probe', 'plugin_dir_defined' => \defined('WP_PLUGIN_DIR')]), "\n";
                \n5s\WpObservability\Observability::get()->trace('redis.connect', static fn () => null);
            }
            PHP);
        $this->write('object-cache.php', "<?php\nrequire __DIR__ . '/plugins/cache-library/client.php';\nwpobs_cache_connect();\nrequire ABSPATH . WPINC . '/cache.php';\n");
        $this->mustUsePlugins();

        [$spans, , $probes] = $this->load();

        $this->assertSame([['event' => 'probe', 'plugin_dir_defined' => false]], $probes, 'the span is recorded before the constant exists');
        $attributes = $this->span($spans, 'redis.connect')['attributes'];
        $this->assertIsArray($attributes);
        $this->assertSame(['plugin', 'cache-library', 'wpobs_cache_connect'], [$attributes['wp.component.type'] ?? null, $attributes['wp.component.name'] ?? null, $attributes['code.function.name'] ?? null]);
        $this->assertSame(\basename($this->content) . '/plugins/cache-library/client.php', $attributes['code.file.path'] ?? null, 'relative, as for a file its component owns');
    }

    /** @return iterable<string, array{list<string>, bool}> */
    public static function advancedCacheOff(): iterable
    {
        yield 'WP_CACHE without the file' => [['cache'], false];
        yield 'the file without WP_CACHE' => [[], true];
        yield 'the file, WP_CACHE, and a filter turning it off' => [['cache', 'advanced-cache-off'], true];
    }

    /** @param list<string> $flags */
    #[Test]
    #[DataProvider('advancedCacheOff')]
    public function anAdvancedCacheWordPressDoesNotLoadLeavesNoSpanAndNoEntry(array $flags, bool $isPresent): void
    {
        if ($isPresent) {
            $this->write('advanced-cache.php', "<?php\necho json_encode(['event' => 'probe', 'loaded' => true]), \"\\n\";\n");
        }
        $this->mustUsePlugins();

        [$spans, $filters, $probes] = $this->load($flags);

        $this->assertSame([], $probes, 'WordPress did not load it');
        $this->assertNotContains('advanced-cache.php', $this->names($spans));
        $this->assertTrunk($spans);
        $this->assertMustUseLoads($spans);
        $this->assertSame(['upgrader_process_complete' => 'WP_Hook', 'wp_observability_advanced_cache' => 'NULL', 'wp_observability_object_cache' => 'NULL'], $filters['entries']);
        $this->assertSame([], $filters['not_wp_hook']);
    }

    #[Test]
    public function bothDropinsWithManualWritesAndAQueryMonitorStyleWalkAfterTheWindow(): void
    {
        // Batcache-style writes to $wp_filter, one of them on the bootstrap marker; object-cache.php adds its own
        // callback there too. A must-use plugin then walks $wp_filter as Query Monitor does, typed.
        $this->write('advanced-cache.php', <<<'PHP'
            <?php
            usleep(20000);
            function wpobs_batcache(): void {}
            $GLOBALS['wp_filter']['status_header'][10]['wpobs_batcache'] = ['function' => 'wpobs_batcache', 'accepted_args' => 2];
            $GLOBALS['wp_filter']['upgrader_process_complete'][10]['wpobs_manual'] = ['function' => 'wpobs_batcache', 'accepted_args' => 1];
            PHP);
        $this->write('object-cache.php', <<<'PHP'
            <?php
            usleep(20000);
            require ABSPATH . WPINC . '/cache.php';
            add_action('upgrader_process_complete', 'strlen');
            PHP);
        $this->mustUsePlugins(<<<'PHP'
            add_action('plugins_loaded', static function (): void {
                $walked = 0;
                foreach ($GLOBALS['wp_filter'] as $hook) {
                    (static fn (WP_Hook $typed): int => 0)($hook);
                    foreach ($hook as $callbacks) {
                        $walked += count($callbacks);
                    }
                }
                echo json_encode([
                    'event' => 'probe',
                    'walked' => $walked > 0,
                    'status_header' => has_filter('status_header', 'wpobs_batcache'),
                    'manual' => has_action('upgrader_process_complete', 'wpobs_batcache'),
                    'foreign' => has_action('upgrader_process_complete', 'strlen'),
                ]), "\n";
            });
            PHP);

        [$spans, $filters, $probes] = $this->load(['cache']);

        $this->assertTrunk($spans);
        $this->assertDropin($spans, 'advanced-cache.php');
        $this->assertDropin($spans, 'object-cache.php');
        // The foreign add swapped the marker in place then: no registry candidate, but pre_option_siteurl remains.
        $this->assertMustUseLoads($spans);
        $this->assertSame([['event' => 'probe', 'walked' => true, 'status_header' => 10, 'manual' => 10, 'foreign' => 10]], $probes);
        $this->assertSame([], $filters['not_wp_hook']);
    }

    #[Test]
    public function siteHealthApplyingTheAdvancedCacheFilterAtRuntimeStartsNoSpan(): void
    {
        $this->write('advanced-cache.php', "<?php\nusleep(20000);\n");
        // WP_Site_Health::check_for_page_caching()'s test, as its REST endpoint and the scheduled check run it.
        $this->mustUsePlugins(<<<'PHP'
            add_action('init', static function (): void {
                $present = file_exists(WP_CONTENT_DIR . '/advanced-cache.php') && (defined('WP_CACHE') && WP_CACHE) && apply_filters('enable_loading_advanced_cache_dropin', true);
                echo json_encode(['event' => 'probe', 'advanced_cache_present' => $present]), "\n";
            });
            PHP);

        [$spans, $filters, $probes] = $this->load(['cache']);

        $this->assertSame([['event' => 'probe', 'advanced_cache_present' => true]], $probes);
        $this->assertCount(1, \array_keys($this->names($spans), 'advanced-cache.php', true), 'the real load only');
        $this->assertDropin($spans, 'advanced-cache.php');
        $this->assertTrunk($spans);
        $this->assertSame('NULL', $filters['entries']['wp_observability_advanced_cache'] ?? null);
    }

    /**
     * A request that may end in an error, its exit code not asserted, on a fresh copy of the database (core's recovery
     * mode writes to it), with the records flag.
     *
     * @param list<string> $flags the fixture's flags, records added
     * @return array{exit: int, lines: list<array<string, mixed>>, page: string, status: mixed, stderr: string} the exit
     *         code, the JSON lines but the filters line, what else stdout holds (core's page), the response code, stderr
     */
    private function request(array $flags, string $uri = '/'): array
    {
        $this->copyDatabase();
        [$exitCode, $output, $errors] = Process::run(
            [\PHP_BINARY, '-d', 'display_errors=stderr', $this->root . '/tests/fixtures/wp-settings/wp-config.php', $this->content, \implode(',', ['records', ...$flags]), $uri],
            [...\getenv(), 'XDEBUG_MODE' => 'off'],
        );
        $this->assertStringNotContainsString($this->root . '/src/', $errors, 'no uncontained package warning');
        $lines = [];
        $page = '';
        $status = null;
        foreach (\explode("\n", $output) as $line) {
            // Core's page ends without a line break: the first line printed after it follows its last characters.
            $start = \strpos($line, '{"event":');
            if ($start === false) {
                $page .= $line . "\n";
                continue;
            }
            $page .= \substr($line, 0, $start);
            $decoded = \json_decode(\substr($line, $start), true, flags: \JSON_THROW_ON_ERROR);
            $this->assertIsArray($decoded);
            $this->assertNotSame('log', $decoded['event'], "no failure logged\n" . $line);
            if ($decoded['event'] === 'filters') {
                $status = $decoded['status'];
                continue;
            }
            /** @var array<string, mixed> $decoded */
            $lines[] = $decoded;
        }

        return ['exit' => $exitCode, 'lines' => $lines, 'page' => $page, 'status' => $status, 'stderr' => $errors];
    }

    /**
     * The request with the package and without it, never booted: the visitor gets the same page, the same response code,
     * and PHP prints and returns the same.
     *
     * @param list<string> $flags
     * @return array{with: array{exit: int, lines: list<array<string, mixed>>, page: string, status: mixed, stderr: string}, without: array{exit: int, lines: list<array<string, mixed>>, page: string, status: mixed, stderr: string}}
     */
    private function requestWithAndWithout(array $flags, string $uri = '/'): array
    {
        $without = $this->request([...$flags, 'no-package'], $uri);
        $with = $this->request($flags, $uri);

        $this->assertSame([], [...$this->events($without, 'span'), ...$this->events($without, 'record')], 'nothing recorded without the package');
        $this->assertSame([$without['exit'], $without['status'], $without['page'], $without['stderr']], [$with['exit'], $with['status'], $with['page'], $with['stderr']]);

        return ['with' => $with, 'without' => $without];
    }

    /**
     * @param array{lines: list<array<string, mixed>>} $run
     * @return list<array<string, mixed>>
     */
    private function events(array $run, string $event): array
    {
        return \array_values(\array_filter($run['lines'], static fn (array $line): bool => $line['event'] === $event));
    }

    /**
     * @param array{lines: list<array<string, mixed>>} $run
     * @return array<string, mixed> the root span
     */
    private function root(array $run): array
    {
        $roots = \array_values(\array_filter($this->events($run, 'span'), static fn (array $span): bool => $span['parent_span_id'] === null));
        $this->assertCount(1, $roots);

        return $roots[0];
    }

    /**
     * @param array{lines: list<array<string, mixed>>} $run
     * @return list<array<string, mixed>> the records whose body contains $text
     */
    private function records(array $run, string $text): array
    {
        return \array_values(\array_filter($this->events($run, 'record'), static fn (array $record): bool => \str_contains((string) $record['body'], $text)));
    }

    /**
     * The root failed with the error, which its one record names, attributed to the component.
     *
     * @param array{lines: list<array<string, mixed>>} $run
     * @param array<string, string> $component
     */
    private function assertFailedWith(array $run, string $type, string $body, array $component): void
    {
        // The request's one error at 17 or above.
        $records = \array_values(\array_filter($this->events($run, 'record'), static fn (array $record): bool => $record['severity'] >= 17));
        $this->assertCount(1, $records, (string) \json_encode($this->events($run, 'record')));
        $this->assertSame([21, $type], [$records[0]['severity'], $records[0]['type']]);
        $this->assertStringStartsWith($body, (string) $records[0]['body']);
        $this->assertIsArray($records[0]['attributes']);
        $this->assertSame($component, \array_intersect_key($records[0]['attributes'], $component));
        $root = $this->root($run);
        $this->assertSame($root['span_id'], $records[0]['span_id']);
        $this->assertSame('Error', $root['status']);
        $this->assertIsArray($root['attributes']);
        $this->assertSame($type, $root['attributes']['error.type'] ?? null);
        $this->assertContains($type, \array_column((array) $root['events'], 'type'));
    }

    #[Test]
    public function aMustUsePluginThatThrowsGetsCoresErrorPageAsWithoutThePackage(): void
    {
        $this->write('mu-plugins/thrower.php', "<?php\nthrow new RuntimeException('the mu-plugin failed');\n");

        ['with' => $run] = $this->requestWithAndWithout([]);

        $this->assertSame([255, 500], [$run['exit'], $run['status']]);
        $this->assertStringContainsString('There has been a critical error on this website.', $run['page']);
        $this->assertStringContainsString('PHP Fatal error:  Uncaught RuntimeException: the mu-plugin failed', $run['stderr']);
        $this->assertFailedWith($run, 'RuntimeException', 'Uncaught RuntimeException: the mu-plugin failed', ['wp.component.type' => 'mu-plugin', 'wp.component.name' => 'thrower.php']);
    }

    #[Test]
    public function aMustUsePluginThatDoesNotCompileGetsCoresErrorPageThroughTheFatalRead(): void
    {
        $this->write('mu-plugins/broken.php', "<?php\nbreak;\n");

        ['with' => $run] = $this->requestWithAndWithout([]);

        $this->assertSame([255, 500], [$run['exit'], $run['status']]);
        $this->assertStringContainsString('There has been a critical error on this website.', $run['page'], 'core\'s handler read the fatal after the package');
        $this->assertFailedWith($run, 'E_COMPILE_ERROR', "Fatal error: 'break' not in the 'loop' or 'switch' context", ['code.line.number' => 2, 'wp.component.type' => 'mu-plugin', 'wp.component.name' => 'broken.php']);
    }

    /**
     * Recovery mode on a protected endpoint: a plugin's fatal error makes core send the recovery e-mail (short-circuited
     * here) and print the page that says so, the package or not.
     */
    #[Test]
    public function aPluginThatThrowsOnAProtectedEndpointGoesThroughRecoveryModeAsWithoutThePackage(): void
    {
        $this->write('plugins/thrower/thrower.php', "<?php\n/*\nPlugin Name: Thrower\n*/\nthrow new RuntimeException('the plugin failed');\n");
        $this->write('mu-plugins/activate.php', <<<'PHP'
            <?php
            add_filter('option_active_plugins', static fn (mixed $plugins): array => [...(array) $plugins, 'thrower/thrower.php']);
            add_filter('pre_wp_mail', static function (): bool {
                // Printed at the end: output now would send the headers before core's page.
                $GLOBALS['wpobs_probes'][] = ['event' => 'probe', 'mail' => 'recovery'];

                return true;
            });
            PHP);

        ['with' => $run, 'without' => $without] = $this->requestWithAndWithout(['admin']);

        $this->assertSame([255, 500], [$run['exit'], $run['status']]);
        $this->assertStringContainsString('Please check your site admin email inbox for instructions.', $run['page']);
        $this->assertSame([['event' => 'probe', 'mail' => 'recovery']], $this->events($without, 'probe'));
        $this->assertSame($this->events($without, 'probe'), $this->events($run, 'probe'));
        $this->assertFailedWith($run, 'RuntimeException', 'Uncaught RuntimeException: the plugin failed', ['wp.component.type' => 'plugin', 'wp.component.name' => 'thrower']);
    }

    #[Test]
    public function aDeprecatedCallFromAMustUsePluginIsOneRecordUnderWpDebugOnly(): void
    {
        $this->write('mu-plugins/legacy.php', "<?php\n_deprecated_function('wpobs_legacy', '1.0.0', 'wpobs_modern');\n");

        ['with' => $run] = $this->requestWithAndWithout([]);

        $records = $this->records($run, 'wpobs_legacy');
        $this->assertCount(1, $records);
        $this->assertSame([9, 'E_USER_DEPRECATED'], [$records[0]['severity'], $records[0]['type']]);
        $this->assertStringStartsWith('Deprecated: Function wpobs_legacy is deprecated since version 1.0.0!', (string) $records[0]['body']);
        $this->assertIsArray($records[0]['attributes']);
        $this->assertSame(['wp.component.type' => 'mu-plugin', 'wp.component.name' => 'legacy.php'], \array_intersect_key($records[0]['attributes'], ['wp.component.type' => true, 'wp.component.name' => true]));
        $this->assertSame('Unset', $this->root($run)['status'], 'a deprecation leaves the status alone');

        ['with' => $production] = $this->requestWithAndWithout(['no-debug']);

        $this->assertSame([], $this->records($production, 'wpobs_legacy'), 'without WP_DEBUG core raises nothing');
    }

    /** @return iterable<string, array{string, list<string>}> the mask of the plugin's handler, the messages it is called with */
    public static function pluginHandlers(): iterable
    {
        yield 'a handler for every level' => ['', ['a warning after init', 'a notice after init']];
        // Above it, the package calls it for every level: PHP gives no way to read a mask.
        yield 'a handler with a level mask' => [', E_USER_WARNING', ['a warning after init', 'a notice after init']];
    }

    /** @param list<string> $calls */
    #[Test]
    #[DataProvider('pluginHandlers')]
    public function thePackageIsOnTopAgainAfterAMustUsePluginRegistersItsHandler(string $mask, array $calls): void
    {
        $this->write('mu-plugins/handler.php', <<<PHP
            <?php
            \$GLOBALS['wpobs_previous'] = set_error_handler(static function (int \$level, string \$message, string \$file = '', int \$line = 0): bool {
                echo json_encode(['event' => 'probe', 'handler' => \$message]), "\\n";
                \$previous = \$GLOBALS['wpobs_previous'];

                return is_callable(\$previous) && \$previous(\$level, \$message, \$file, \$line) !== false;
            }{$mask});
            add_action('init', static function (): void {
                \$top = set_error_handler(static fn (): bool => false);
                restore_error_handler();
                \$scope = \$top instanceof Closure ? (new ReflectionFunction(\$top))->getClosureScopeClass()?->getName() : null;
                echo json_encode(['event' => 'probe', 'top' => \$scope]), "\\n";
                trigger_error('a warning after init', E_USER_WARNING);
                trigger_error('a notice after init', E_USER_NOTICE);
            });
            PHP);

        ['with' => $run, 'without' => $without] = $this->requestWithAndWithout([]);

        $probes = $this->events($run, 'probe');
        $this->assertSame(['n5s\WpObservability\ErrorHandler\ErrorHandler'], \array_values(\array_filter(\array_column($probes, 'top'))), 'on top at init');
        $this->assertSame($calls, \array_column($probes, 'handler'), 'the plugin\'s handler, called by the package');
        $this->assertSame($mask === '' ? $calls : ['a warning after init'], \array_column($this->events($without, 'probe'), 'handler'), 'without the package');
        $this->assertCount(1, $this->records($run, 'a warning after init'));
        $this->assertCount(1, $this->records($run, 'a notice after init'));
    }

    #[Test]
    public function aWarningDuringTheMainQueryIsAnEventOnTheRootInsideWpMain(): void
    {
        $this->mustUsePlugins();
        $this->write('mu-plugins/query-warning.php', <<<'PHP'
            <?php
            add_filter('posts_results', static function (array $posts, WP_Query $query): array {
                if ($query->is_main_query()) {
                    trigger_error('a warning in the main query', E_USER_WARNING);
                }

                return $posts;
            }, 10, 2);
            PHP);

        ['with' => $run] = $this->requestWithAndWithout(['front']);

        $spans = $this->events($run, 'span');
        $this->assertTrunk($spans);
        $main = $this->span($spans, 'wp.main');
        $this->assertSame($this->span($spans, 'wp.template')['start'], $main['end'], 'the chain is untouched');
        $root = $this->root($run);
        $events = \array_values(\array_filter((array) $root['events'], static fn (mixed $event): bool => \is_array($event) && $event['message'] === 'a warning in the main query'));
        $this->assertCount(1, $events);
        $this->assertIsArray($events[0]);
        $this->assertSame('E_USER_WARNING', $events[0]['type']);
        $this->assertGreaterThanOrEqual($main['start'], $events[0]['time']);
        $this->assertLessThanOrEqual($main['end'], $events[0]['time']);
        $this->assertNotSame('Error', $root['status']);
        $records = $this->records($run, 'a warning in the main query');
        $this->assertCount(1, $records);
        $this->assertSame([13, $root['span_id']], [$records[0]['severity'], $records[0]['span_id']]);
    }

    /** The five checks on a real boot, when no one else registered: one registration on each stack, the package's. */
    #[Test]
    public function theChecksAddNoRegistrationWhenNothingElseRegistered(): void
    {
        $this->write('mu-plugins/stacks.php', <<<'PHP'
            <?php
            add_action('shutdown', static function (): void {
                $scopes = [];
                foreach (['error', 'exception'] as $stack) {
                    $set = 'set_' . $stack . '_handler';
                    $restore = 'restore_' . $stack . '_handler';
                    $handlers = [];
                    while (true) {
                        $top = $set(static fn (): bool => false);
                        $restore();
                        if ($top === null) {
                            break;
                        }
                        $handlers[] = $top;
                        $restore();
                    }
                    // Put back, bottom first.
                    foreach (array_reverse($handlers) as $handler) {
                        $set($handler);
                    }
                    $scopes[$stack] = array_map(static fn (callable $handler): ?string => $handler instanceof Closure ? (new ReflectionFunction($handler))->getClosureScopeClass()?->getName() : null, $handlers);
                }
                echo json_encode(['event' => 'probe', 'stacks' => $scopes]), "\n";
            });
            PHP);

        $run = $this->request([]);

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $package = 'n5s\WpObservability\ErrorHandler\ErrorHandler';
        $this->assertSame([['event' => 'probe', 'stacks' => ['error' => [$package], 'exception' => [$package]]]], $this->events($run, 'probe'));
    }

    /** @return iterable<string, array{bool}> whether the case's WP_CONTENT_DIR holds a db-error.php drop-in */
    public static function databaseErrorPages(): iterable
    {
        yield 'core\'s page (dead_db())' => [false];
        yield 'a db-error.php drop-in, required inside wpdb\'s constructor' => [true];
    }

    /**
     * Core's own wpdb on a database nothing answers, in production (WP_DEBUG off): the request dies in wp-settings.php
     * before any plugin loads and before the shutdown action is registered. The package, booted from wp-config.php,
     * still ends and records one critical record of the db channel under the root, which has the Error status of the
     * 500; the visitor gets the page and the status they get without the package.
     */
    #[Test]
    #[DataProvider('databaseErrorPages')]
    public function aDatabaseThatCannotBeReachedIsOneCriticalRecord(bool $hasDropin): void
    {
        \unlink($this->content . '/db.php'); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a test's temporary directory, not a WordPress file.
        if ($hasDropin) {
            $this->write('db-error.php', "<?php\nheader('HTTP/1.1 500 Internal Server Error');\necho '<h1>wpobs: the database is down</h1>';\n");
        }

        ['with' => $run] = $this->requestWithAndWithout(['no-debug', 'db-unreachable', 'channels']);

        $this->assertSame(500, $run['status']);
        $this->assertStringContainsString($hasDropin ? 'wpobs: the database is down' : 'Error establishing a database connection', $run['page']);
        $records = $this->events($run, 'record');
        $this->assertCount(1, $records, (string) \json_encode($records));
        $this->assertSame(18, $records[0]['severity'], 'critical');
        $this->assertSame('db', $records[0]['scope']);
        $this->assertSame('Error establishing a database connection: Connection refused', $records[0]['body']);
        $this->assertIsArray($records[0]['attributes']);
        $expected = ['db.response.status_code' => '2002', 'error.type' => '2002'];
        // Without the drop-in the constructor returned, and wpdb holds the server; with it, wpdb was never assigned.
        $this->assertSame($hasDropin ? $expected : [...$expected, 'server.address' => '127.0.0.1', 'server.port' => 1], $records[0]['attributes']);
        $root = $this->root($run);
        $this->assertSame($root['span_id'], $records[0]['span_id']);
        $this->assertSame('Error', $root['status']);
    }

    /** Under WP_DEBUG the connection is attempted without @: PHP's warning is captured too, two records of one cause. */
    #[Test]
    public function underWpDebugTheRefusedConnectionIsAlsoAWarning(): void
    {
        \unlink($this->content . '/db.php'); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a test's temporary directory, not a WordPress file.

        $run = $this->request(['db-unreachable', 'channels']);

        $this->assertSame(500, $run['status']);
        $this->assertSame([18, 13], \array_column($this->events($run, 'record'), 'severity'), 'the channel\'s first: the recorder ends before the captured errors');
    }

    /** Without the db channel the same request records PHP's errors only: nothing of the connection. */
    #[Test]
    public function withoutTheChannelsADeadDatabaseGivesNoRecord(): void
    {
        \unlink($this->content . '/db.php'); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a test's temporary directory, not a WordPress file.

        $run = $this->request(['no-debug', 'db-unreachable']);
        $control = $this->request(['no-debug', 'db-unreachable', 'channels']);

        $this->assertSame(500, $run['status']);
        $this->assertStringContainsString('Error establishing a database connection', $run['page'], 'the database did fail');
        $this->assertSame([], $this->events($run, 'record'));
        $this->assertSame('Error', $this->root($run)['status']);
        $this->assertSame(['db'], \array_column($this->events($control, 'record'), 'scope'), 'the same request with the channel records it');
    }
}
