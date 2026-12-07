<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use ColinODell\PsrTestLogger\TestLogger;
use Mantle\Testkit\TestCase;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\UpdateCollector;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Logs\ChannelLogger;
use n5s\WpObservability\Logs\Logger;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingLogRecordProcessor;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\Test;

// phpcs:disable WordPress.WP.AlternativeFunctions -- the test's own packages and installed copies, set up and removed around the upgraders.

/**
 * automatic_updates_complete fed with what core's upgraders really return. Plugin_Upgrader, Theme_Upgrader and
 * Language_Pack_Upgrader run with core's Automatic_Upgrader_Skin, as WP_Automatic_Updater::update() runs them, the
 * network replaced by a pre_http_request filter: a package it does not serve gives the result of a failed download, a package
 * it serves from a zip built here is installed for real. The results are then stored the way update() stores them
 * (class-wp-automatic-updater.php: item, result, name, messages). A core update cannot run here: its two shapes, the new
 * version and a WP_Error, are given as update() would store them.
 */
final class UpdateCollectorTest extends TestCase
{
    private const string PLUGIN = 'wpobs-update-probe';

    private const string THEME = 'wpobs-update-probe-theme';

    private RecordingLogRecordProcessor $processor;

    private TestLogger $logged;

    private ChannelLogger $channels;

    /** @var array<string, string> the zip served for each package URL */
    private array $packages = [];

    /** @var list<string> files and directories to remove after the test */
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();
        require_once \ABSPATH . 'wp-admin/includes/admin.php';
        require_once \ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        $clock = new TestClock(10_000_000_000);
        $tracer = new Tracer($clock, TraceId::generate(), true);
        $tracer->startSpan('POST', SpanKind::Server);
        $tracer->startSpan('cron.wp_maybe_auto_update');
        $logger = new Logger();
        $this->processor = new RecordingLogRecordProcessor();
        $logger->addLogRecordProcessor($this->processor);
        $this->logged = new TestLogger();
        $rescue = new Rescue($this->logged, rethrow: true);
        $this->channels = new ChannelLogger($rescue, $clock, $logger, $tracer);
        (new UpdateCollector(new WpHookKitHooks($rescue), $this->channels, new ExceptionMessageSanitizer()))->register($tracer);
        // No network: a package served from a zip built by the test, anything else answered 404 before any transport.
        \add_filter('pre_http_request', $this->serve(...), 10, 3);
    }

    protected function tearDown(): void
    {
        \remove_filter('pre_http_request', $this->serve(...), 10);
        foreach ([...$this->created, \WP_PLUGIN_DIR . '/' . self::PLUGIN, \get_theme_root() . '/' . self::THEME, \WP_CONTENT_DIR . '/upgrade-temp-backup/plugins/' . self::PLUGIN, \WP_CONTENT_DIR . '/upgrade-temp-backup/themes/' . self::THEME, \WP_LANG_DIR . '/plugins/' . self::PLUGIN . '-fr_FR.po', \WP_LANG_DIR . '/plugins/' . self::PLUGIN . '-fr_FR.mo'] as $path) {
            $this->remove($path);
        }
        \delete_site_transient('update_plugins');
        \delete_site_transient('update_themes');
        parent::tearDown();
    }

    /** @param array<string, mixed> $args */
    public function serve(mixed $preempt, array $args, string $url): mixed
    {
        $package = $this->packages[$url] ?? null;
        // Not a WP_Error: the checks core runs once an update completes (wp_version_check() on upgrader_process_complete)
        // raise a warning for one. A download answered 404 fails all the same.
        if ($package === null) {
            return [
                'headers' => [],
                'body' => '',
                'response' => ['code' => 404, 'message' => 'Not Found'],
                'cookies' => [],
                'filename' => null,
            ];
        }
        $filename = $args['filename'] ?? null;
        if (($args['stream'] ?? false) === true && \is_string($filename)) {
            \copy($package, $filename);
        }

        return [
            'headers' => [],
            'body' => '',
            'response' => ['code' => 200, 'message' => 'OK'],
            'cookies' => [],
            'filename' => $filename,
        ];
    }

    private function remove(string $path): void
    {
        if (\is_file($path) || \is_link($path)) {
            \unlink($path);

            return;
        }
        if (!\is_dir($path)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file instanceof \SplFileInfo && $file->isDir() ? \rmdir($file->getPathname()) : \unlink((string) $file);
        }
        \rmdir($path);
    }

    /**
     * A zip of the files given, served at the URL returned.
     *
     * @param array<string, string> $files contents by path inside the archive
     */
    private function package(string $name, array $files): string
    {
        $path = \get_temp_dir() . 'wpobs-' . $name . '-' . \bin2hex(\random_bytes(4)) . '.zip';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE));
        foreach ($files as $file => $contents) {
            $zip->addFromString($file, $contents);
        }
        $zip->close();
        $this->created[] = $path;
        $url = 'https://downloads.example.invalid/' . $name . '.zip';
        $this->packages[$url] = $path;

        return $url;
    }

    /** One result as WP_Automatic_Updater::update() stores it, the skin's messages included. */
    private function stored(object $item, mixed $result, \Automatic_Upgrader_Skin $skin): \stdClass
    {
        return (object) ['item' => $item, 'result' => $result, 'name' => 'Probe', 'messages' => $skin->get_upgrade_messages()];
    }

    /**
     * Runs an upgrade with core's skin. On some failure paths the skin's header() buffer is never closed (the upgrader
     * returns before footer()); WP_Automatic_Updater leaves it so in its cron request, the test closes it.
     *
     * @param \Closure(): mixed $upgrade
     */
    private function upgrade(\Closure $upgrade): mixed
    {
        $level = \ob_get_level();
        try {
            return $upgrade();
        } finally {
            while (\ob_get_level() > $level) {
                \ob_end_clean();
            }
        }
    }

    /** Version 1.0 of the plugin and the theme, installed: an update first moves the old version to a backup. */
    private function install(): void
    {
        \wp_mkdir_p(\WP_PLUGIN_DIR . '/' . self::PLUGIN);
        \file_put_contents(\WP_PLUGIN_DIR . '/' . self::PLUGIN . '/' . self::PLUGIN . '.php', "<?php\n/**\n * Plugin Name: wp-observability update probe\n * Version: 1.0\n */\n");
        \wp_mkdir_p(\get_theme_root() . '/' . self::THEME);
        \file_put_contents(\get_theme_root() . '/' . self::THEME . '/style.css', "/*\nTheme Name: wp-observability update probe\nVersion: 1.0\n*/\n");
        \file_put_contents(\get_theme_root() . '/' . self::THEME . '/index.php', "<?php\n");
    }

    /** @return array{object, mixed, \Automatic_Upgrader_Skin} */
    private function upgradePlugin(string $package): array
    {
        $file = self::PLUGIN . '/' . self::PLUGIN . '.php';
        $item = (object) ['id' => 'w.org/plugins/' . self::PLUGIN, 'slug' => self::PLUGIN, 'plugin' => $file, 'new_version' => '2.0', 'package' => $package];
        \set_site_transient('update_plugins', (object) ['last_checked' => \time(), 'response' => [$file => $item], 'checked' => []]);
        $skin = new \Automatic_Upgrader_Skin();

        return [$item, $this->upgrade(static fn (): mixed => (new \Plugin_Upgrader($skin))->upgrade($file, ['clear_update_cache' => false])), $skin];
    }

    /** @return array{object, mixed, \Automatic_Upgrader_Skin} */
    private function upgradeTheme(string $package): array
    {
        $item = (object) ['theme' => self::THEME, 'new_version' => '2.0', 'package' => $package, 'url' => ''];
        \set_site_transient('update_themes', (object) ['last_checked' => \time(), 'response' => [self::THEME => (array) $item], 'checked' => []]);
        $skin = new \Automatic_Upgrader_Skin();

        return [$item, $this->upgrade(static fn (): mixed => (new \Theme_Upgrader($skin))->upgrade(self::THEME, ['clear_update_cache' => false])), $skin];
    }

    /** @return array{object, mixed, \Automatic_Upgrader_Skin} */
    private function upgradeTranslation(string $package): array
    {
        $item = (object) ['type' => 'plugin', 'slug' => self::PLUGIN, 'language' => 'fr_FR', 'version' => '2.0', 'updated' => '2026-01-01 00:00:00', 'package' => $package, 'autoupdate' => true];
        $skin = new \Automatic_Upgrader_Skin();

        return [$item, $this->upgrade(static fn (): mixed => (new \Language_Pack_Upgrader($skin))->upgrade($item, ['clear_update_cache' => false])), $skin];
    }

    /** @return list<array{string, array<string, mixed>}> */
    private function records(): array
    {
        $this->channels->end();

        return \array_map(static fn (LogRecord $record): array => [$record->body, $record->attributes->toArray()], $this->processor->records);
    }

    #[Test]
    public function downloadsThatFailLeaveNullAndAreFailuresWithoutAReason(): void
    {
        [$plugin, $pluginResult, $pluginSkin] = $this->upgradePlugin('https://downloads.example.invalid/planted-plugin.zip');
        [$theme, $themeResult, $themeSkin] = $this->upgradeTheme('https://downloads.example.invalid/planted-theme.zip');
        [$translation, $translationResult, $translationSkin] = $this->upgradeTranslation('https://downloads.example.invalid/planted-l10n.zip');

        $this->assertSame([null, null, null], [$pluginResult, $themeResult, $translationResult], 'what core\'s upgraders return for a download that failed');
        $this->assertStringContainsString('planted-plugin.zip', \implode("\n", $pluginSkin->get_upgrade_messages()), 'the reason and the URL are in the skin only');

        \do_action('automatic_updates_complete', [
            'plugin' => [$this->stored($plugin, $pluginResult, $pluginSkin)],
            'theme' => [$this->stored($theme, $themeResult, $themeSkin)],
            'translation' => [$this->stored($translation, $translationResult, $translationSkin)],
        ]);

        $this->assertSame(
            [
                ['_OTHER', ['error.type' => '_OTHER', 'wp.component.type' => 'plugin', 'wp.component.name' => self::PLUGIN]],
                ['_OTHER', ['error.type' => '_OTHER', 'wp.component.type' => 'theme', 'wp.component.name' => self::THEME]],
                ['_OTHER', ['error.type' => '_OTHER', 'wp.component.type' => 'plugin', 'wp.component.name' => self::PLUGIN]],
            ],
            $this->records(),
        );
        foreach ($this->processor->records as $record) {
            $this->assertSame('update', $record->scopeName);
        }
        $this->assertStringNotContainsString('planted', \serialize($this->processor->records));
        $this->assertSame([], $this->logged->records);
    }

    #[Test]
    public function twoPluginsThatFailAreTwoFailures(): void
    {
        [$first, $firstResult, $firstSkin] = $this->upgradePlugin('https://downloads.example.invalid/one.zip');
        $second = (object) ['slug' => 'other-plugin', 'plugin' => 'other-plugin/other-plugin.php'];

        \do_action('automatic_updates_complete', ['plugin' => [$this->stored($first, $firstResult, $firstSkin), $this->stored($second, $firstResult, $firstSkin)]]);

        $this->assertSame([self::PLUGIN, 'other-plugin'], \array_map(static fn (array $record): mixed => $record[1]['wp.component.name'] ?? null, $this->records()));
    }

    #[Test]
    public function updatesThatSucceedGiveNothing(): void
    {
        $this->install();
        $header = "<?php\n/**\n * Plugin Name: wp-observability update probe\n * Version: 2.0\n */\n";
        [$plugin, $pluginResult, $pluginSkin] = $this->upgradePlugin($this->package('plugin', [self::PLUGIN . '/' . self::PLUGIN . '.php' => $header]));
        [$theme, $themeResult, $themeSkin] = $this->upgradeTheme($this->package('theme', [self::THEME . '/style.css' => "/*\nTheme Name: wp-observability update probe\nVersion: 2.0\n*/\n", self::THEME . '/index.php' => "<?php\n"]));
        [$translation, $translationResult, $translationSkin] = $this->upgradeTranslation($this->package('l10n', [self::PLUGIN . '-fr_FR.po' => "msgid \"\"\nmsgstr \"\"\n", self::PLUGIN . '-fr_FR.mo' => \pack('V*', 0x950412DE, 0, 0, 28, 28, 0, 28)]));

        $this->assertSame([true, true], [$pluginResult, $themeResult], 'Plugin_Upgrader and Theme_Upgrader return true');
        $this->assertIsArray($translationResult, 'Language_Pack_Upgrader returns the array install_package() built, not true');
        $this->assertNotSame([], $translationResult);

        \do_action('automatic_updates_complete', [
            'core' => [$this->stored((object) ['version' => '7.2'], '7.2', new \Automatic_Upgrader_Skin())],
            'plugin' => [$this->stored($plugin, $pluginResult, $pluginSkin)],
            'theme' => [$this->stored($theme, $themeResult, $themeSkin)],
            'translation' => [$this->stored($translation, $translationResult, $translationSkin)],
        ]);

        $this->assertSame([], $this->records());
    }

    #[Test]
    public function anErrorKeepsItsCodeAndMessageAndNeverItsData(): void
    {
        // A plugin update that broke the site, as WP_Automatic_Updater::update() builds it: an empty error, then the
        // rollback's code; a core update that failed, its data and the code update() appends.
        $rolledBack = new \WP_Error();
        $rolledBack->add('plugin_update_fatal_error_rollback_successful', \sprintf("The update for '%s' contained a fatal error. The previously installed version has been restored.", 'akismet'));
        $download = new \WP_Error('download_failed', 'Download failed.', 'cURL error 28: planted-detail');
        $download->add('installation_failed', 'Installation failed.');
        $skin = new \Automatic_Upgrader_Skin();

        \do_action('automatic_updates_complete', [
            'core' => [$this->stored((object) ['version' => '7.2', 'package' => 'https://downloads.example.org/planted.zip'], $download, $skin)],
            'plugin' => [$this->stored((object) ['slug' => 'akismet', 'plugin' => 'akismet/akismet.php'], $rolledBack, $skin)],
        ]);

        $this->assertSame(
            [
                ['download_failed: Download failed.', ['error.type' => 'download_failed', 'wp.component.type' => 'core']],
                ["plugin_update_fatal_error_rollback_successful: The update for 'akismet' contained a fatal error. The previously installed version has been restored.", ['error.type' => 'plugin_update_fatal_error_rollback_successful', 'wp.component.type' => 'plugin', 'wp.component.name' => 'akismet']],
            ],
            $this->records(),
        );
        $this->assertStringNotContainsString('planted', \serialize($this->processor->records));
    }
}
