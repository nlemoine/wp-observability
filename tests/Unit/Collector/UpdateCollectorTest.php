<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\UpdateCollector;
use n5s\WpObservability\Logs\ChannelLogger;
use n5s\WpObservability\Logs\Logger;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Tests\Support\RecordingLogRecordProcessor;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class UpdateCollectorTest extends TestCase
{
    private RecordingHooks $hooks;

    private Tracer $tracer;

    private RecordingLogRecordProcessor $processor;

    private ChannelLogger $channels;

    public static function setUpBeforeClass(): void
    {
        // Without WordPress (composer test:unit) WP_Error is this stub; under Mantle the real one.
        require_once \dirname(__DIR__, 2) . '/Support/stubs/wordpress.php';
    }

    protected function setUp(): void
    {
        $this->hooks = new RecordingHooks();
        $clock = new TestClock(10_000_000_000);
        $this->tracer = new Tracer($clock, TraceId::generate(), true);
        $this->tracer->startSpan('POST', SpanKind::Server);
        $logger = new Logger();
        $this->processor = new RecordingLogRecordProcessor();
        $logger->addLogRecordProcessor($this->processor);
        $this->channels = new ChannelLogger(new Rescue(), $clock, $logger, $this->tracer);
        (new UpdateCollector($this->hooks, $this->channels, new ExceptionMessageSanitizer()))->register($this->tracer);
    }

    /** @return list<LogRecord> */
    private function records(): array
    {
        $this->channels->end();

        return $this->processor->records;
    }

    /** @return list<array<string, mixed>> */
    private function attributes(): array
    {
        return \array_map(static fn (LogRecord $record): array => $record->attributes->toArray(), $this->records());
    }

    /** One of WP_Automatic_Updater::$update_results' objects, its upgrade messages planted. */
    private function update(object $item, mixed $result): \stdClass
    {
        return (object) ['item' => $item, 'result' => $result, 'name' => 'Planted name', 'messages' => ['planted-message']];
    }

    /** An upgrader's error, its data planted as core's carry a path or a URL. */
    private function error(string $code = 'download_failed', string $message = 'Download failed.'): \WP_Error
    {
        return new \WP_Error($code, $message, '/var/www/planted-path/wp-content/upgrade/planted.zip');
    }

    #[Test]
    public function itListensFirstToTheEndOfTheUpdatesWithOneArgument(): void
    {
        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('automatic_updates_complete'));
        $this->assertSame([1], $this->hooks->acceptedArgs('automatic_updates_complete'));
    }

    #[Test]
    public function eachFailedUpdateIsOneErrorOfTheUpdateChannelNamingItsComponent(): void
    {
        $this->hooks->fire('automatic_updates_complete', null, [
            'core' => [$this->update((object) ['version' => '7.2'], $this->error('copy_failed', 'Could not copy files.'))],
            'plugin' => [
                $this->update((object) ['slug' => 'akismet', 'plugin' => 'akismet/akismet.php'], $this->error()),
                $this->update((object) ['slug' => 'hello-dolly', 'plugin' => 'hello.php'], true),
            ],
            'theme' => [$this->update((object) ['theme' => 'twentytwentyfive'], $this->error('fs_unavailable', 'Could not access filesystem.'))],
            'translation' => [
                $this->update((object) ['type' => 'plugin', 'slug' => 'akismet', 'language' => 'fr_FR'], $this->error()),
                $this->update((object) ['type' => 'theme', 'slug' => 'twentytwentyfive', 'language' => 'fr_FR'], $this->error()),
                $this->update((object) ['type' => 'core', 'slug' => 'default', 'language' => 'fr_FR'], $this->error()),
            ],
        ]);

        $records = $this->records();

        $this->assertSame(
            [
                ['error.type' => 'copy_failed', 'wp.component.type' => 'core'],
                ['error.type' => 'download_failed', 'wp.component.type' => 'plugin', 'wp.component.name' => 'akismet'],
                ['error.type' => 'fs_unavailable', 'wp.component.type' => 'theme', 'wp.component.name' => 'twentytwentyfive'],
                ['error.type' => 'download_failed', 'wp.component.type' => 'plugin', 'wp.component.name' => 'akismet'],
                ['error.type' => 'download_failed', 'wp.component.type' => 'theme', 'wp.component.name' => 'twentytwentyfive'],
                ['error.type' => 'download_failed', 'wp.component.type' => 'core'],
            ],
            \array_map(static fn (LogRecord $record): array => $record->attributes->toArray(), $records),
            'a translation is its own failure, under the component it belongs to',
        );
        $this->assertSame('copy_failed: Could not copy files.', $records[0]->body);
        foreach ($records as $record) {
            $this->assertSame('update', $record->scopeName);
            $this->assertSame(Severity::Error, $record->severity);
        }
    }

    #[Test]
    public function theErrorsDataAndTheUpgradeMessagesNeverLeave(): void
    {
        $this->hooks->fire('automatic_updates_complete', null, [
            'plugin' => [$this->update((object) ['slug' => 'akismet', 'package' => 'https://downloads.example.org/planted.zip'], $this->error())],
        ]);

        $exported = \serialize($this->records());

        $this->assertStringNotContainsString('planted', $exported);
        $this->assertStringNotContainsString('Planted', $exported);
    }

    #[Test]
    public function theFirstCodeAndMessageOfAnErrorWithSeveralAreRead(): void
    {
        // A plugin update that broke the site: an empty error, then the rollback's code, then the backup's.
        $error = new \WP_Error();
        $error->add('plugin_update_fatal_error_rollback_successful', "The update for 'akismet' contained a fatal error. The previously installed version has been restored.");
        $error->add('temp_backup_delete_failed', 'planted second message');

        $this->hooks->fire('automatic_updates_complete', null, ['plugin' => [$this->update((object) ['slug' => 'akismet'], $error)]]);

        $records = $this->records();
        $this->assertSame("plugin_update_fatal_error_rollback_successful: The update for 'akismet' contained a fatal error. The previously installed version has been restored.", $records[0]->body);
        $this->assertStringNotContainsString('planted', \serialize($records));
    }

    #[Test]
    public function aRepeatOfTheSameTypeSlugAndCodeIsCounted(): void
    {
        $failed = $this->update((object) ['slug' => 'akismet'], $this->error());
        $this->hooks->fire('automatic_updates_complete', null, ['plugin' => [$failed, $failed], 'translation' => [$this->update((object) ['type' => 'plugin', 'slug' => 'akismet'], $this->error())]]);
        $this->hooks->fire('automatic_updates_complete', null, ['plugin' => [$this->update((object) ['slug' => 'akismet'], $this->error('other'))]]);

        $records = $this->records();

        $this->assertCount(3, $records, 'the type of the results is part of the key, and so is the code');
        $this->assertSame(2, $records[0]->attributes->get('log_count'));
    }

    #[Test]
    public function theTypeTheSlugAndTheCodeAreKeptApartInTheKey(): void
    {
        $this->hooks->fire('automatic_updates_complete', null, [
            'plugin' => [
                $this->update((object) ['slug' => 'a'], new \WP_Error('bc', 'x')),
                $this->update((object) ['slug' => 'ab'], new \WP_Error('c', 'x')),
            ],
            // The type is the results' key: "plugina" and "plugin" + "a" must not meet.
            'plugina' => [$this->update((object) ['slug' => ''], new \WP_Error('bc', 'x'))],
        ]);

        $this->assertCount(3, $this->records());
    }

    #[Test]
    public function aBadTypeDoesNotStopTheReadingOfTheNextOnes(): void
    {
        $this->hooks->fire('automatic_updates_complete', null, [
            'core' => 'failed',
            'plugin' => [$this->update((object) ['slug' => 'akismet'], new \WP_Error(42, 'x'))],
        ]);

        $this->assertSame([['error.type' => '42', 'wp.component.type' => 'plugin', 'wp.component.name' => 'akismet']], $this->attributes());
    }

    #[Test]
    public function theRecordCarriesTheSpanOpenWhenTheUpdatesEnd(): void
    {
        $span = $this->tracer->startSpan('cron.wp_maybe_auto_update');
        $this->hooks->fire('automatic_updates_complete', null, ['core' => [$this->update((object) [], $this->error())]]);

        $this->assertTrue($span->getSpanId()->equals($this->records()[0]->spanId ?? SpanId::generate()));
    }

    #[Test]
    public function withoutMessagesTheBodyIsTheCode(): void
    {
        $hooks = new RecordingHooks();
        (new UpdateCollector($hooks, $this->channels, new ExceptionMessageSanitizer(false)))->register($this->tracer);

        $hooks->fire('automatic_updates_complete', null, ['core' => [$this->update((object) [], $this->error())]]);

        $this->assertSame('download_failed', $this->records()[0]->body);
    }

    /** @return iterable<string, array{mixed, list<array<string, mixed>>}> */
    public static function oddResults(): iterable
    {
        // A data provider runs before setUpBeforeClass().
        require_once \dirname(__DIR__, 2) . '/Support/stubs/wordpress.php';
        yield 'no array' => ['core', []];
        yield 'a type that is a number' => [[0 => [(object) ['item' => (object) [], 'result' => new \WP_Error('x', 'y')]]], []];
        yield 'a type whose results are no list' => [['core' => 'failed'], []];
        yield 'a result that is no object' => [['core' => [['result' => new \WP_Error('x', 'y')]]], []];
        yield 'an object without a result' => [['core' => [(object) ['item' => (object) []]]], []];
        yield 'an item that is no object' => [['plugin' => [(object) ['item' => 'akismet', 'result' => new \WP_Error('x', 'y')]]], [['error.type' => 'x', 'wp.component.type' => 'plugin']]];
        yield 'no item' => [['theme' => [(object) ['result' => new \WP_Error('x', 'y')]]], [['error.type' => 'x', 'wp.component.type' => 'theme']]];
        yield 'a slug that is no string' => [['plugin' => [(object) ['item' => (object) ['slug' => 12], 'result' => new \WP_Error('x', 'y')]]], [['error.type' => 'x', 'wp.component.type' => 'plugin']]];
        yield 'an empty slug' => [['plugin' => [(object) ['item' => (object) ['slug' => ''], 'result' => new \WP_Error('x', 'y')]]], [['error.type' => 'x', 'wp.component.type' => 'plugin']]];
        yield 'a theme named by a slug only' => [['theme' => [(object) ['item' => (object) ['slug' => 'planted'], 'result' => new \WP_Error('x', 'y')]]], [['error.type' => 'x', 'wp.component.type' => 'theme']]];
        yield 'a translation without a type' => [['translation' => [(object) ['item' => (object) ['slug' => 'akismet'], 'result' => new \WP_Error('x', 'y')]]], [['error.type' => 'x']]];
        yield 'a translation of an unknown type' => [['translation' => [(object) ['item' => (object) ['type' => 'pattern', 'slug' => 'akismet'], 'result' => new \WP_Error('x', 'y')]]], [['error.type' => 'x']]];
        yield 'an unknown type' => [['dropin' => [(object) ['item' => (object) ['slug' => 'akismet'], 'result' => new \WP_Error('x', 'y')]]], [['error.type' => 'x']]];
        yield 'an error without a code' => [['core' => [(object) ['item' => (object) [], 'result' => new \WP_Error()]]], [['error.type' => '_OTHER', 'wp.component.type' => 'core']]];
        yield 'a code that is a sentence' => [['core' => [(object) ['item' => (object) [], 'result' => new \WP_Error('Sync failed for bob', 'y')]]], [['error.type' => '_OTHER', 'wp.component.type' => 'core']]];
    }

    /**
     * The upgraders' own test, Plugin_Upgrader::upgrade()'s "! $this->result || is_wp_error( $this->result )": what the
     * four upgraders return on success gives nothing, an empty result is a failure without a reason.
     *
     * @return iterable<string, array{string, mixed, bool}>
     */
    public static function results(): iterable
    {
        require_once \dirname(__DIR__, 2) . '/Support/stubs/wordpress.php';
        yield 'a plugin updated' => ['plugin', true, false];
        yield 'a theme updated' => ['theme', true, false];
        yield 'core updated, its new version' => ['core', '7.2', false];
        yield 'a translation updated, the array install_package() built' => ['translation', ['source' => '/tmp/x/', 'destination_name' => 'plugins', 'clear_destination' => true], false];
        yield 'a plugin whose download failed: null' => ['plugin', null, true];
        yield 'a theme whose download failed: null' => ['theme', null, true];
        yield 'a translation whose download failed: null' => ['translation', null, true];
        yield 'false' => ['plugin', false, true];
        yield 'an empty array' => ['translation', [], true];
        yield 'an empty string' => ['core', '', true];
        yield 'a WP_Error' => ['plugin', new \WP_Error('x', 'y'), true];
    }

    #[Test]
    #[DataProvider('results')]
    public function aFailureIsWhatTheUpgradersThemselvesCallOne(string $type, mixed $result, bool $isFailure): void
    {
        $this->hooks->fire('automatic_updates_complete', null, [$type => [$this->update((object) ['type' => 'plugin', 'slug' => 'akismet'], $result)]]);

        $records = $this->records();

        $this->assertCount($isFailure ? 1 : 0, $records);
    }

    #[Test]
    public function anEmptyResultIsAFailureWithoutAReasonAndTheSkinsMessagesStayUnread(): void
    {
        $this->hooks->fire('automatic_updates_complete', null, [
            'plugin' => [
                $this->update((object) ['slug' => 'akismet'], null),
                $this->update((object) ['slug' => 'hello-dolly'], null),
            ],
            'theme' => [$this->update((object) ['theme' => 'twentytwentyfive'], null)],
        ]);

        $records = $this->records();

        $this->assertSame(
            [
                ['error.type' => '_OTHER', 'wp.component.type' => 'plugin', 'wp.component.name' => 'akismet'],
                ['error.type' => '_OTHER', 'wp.component.type' => 'plugin', 'wp.component.name' => 'hello-dolly'],
                ['error.type' => '_OTHER', 'wp.component.type' => 'theme', 'wp.component.name' => 'twentytwentyfive'],
            ],
            \array_map(static fn (LogRecord $record): array => $record->attributes->toArray(), $records),
            'two failed plugins are two failures',
        );
        $this->assertSame('_OTHER', $records[0]->body);
        $this->assertStringNotContainsString('planted', \serialize($records));
    }

    /** @return iterable<string, array{mixed}> */
    public static function messagesThatAreNoString(): iterable
    {
        yield 'an array' => [['first', 'second']];
        yield 'an int' => [42];
    }

    #[Test]
    #[DataProvider('messagesThatAreNoString')]
    public function aMessageThatIsNoStringIsNone(mixed $message): void
    {
        $this->hooks->fire('automatic_updates_complete', null, ['plugin' => [$this->update((object) ['slug' => 'akismet'], new \WP_Error('download_failed', $message))]]);

        $records = $this->records();

        $this->assertCount(1, $records);
        $this->assertSame('download_failed', $records[0]->body);
    }

    /** @param list<array<string, mixed>> $expected */
    #[Test]
    #[DataProvider('oddResults')]
    public function oddResultsAreReadAsFarAsTheyGo(mixed $results, array $expected): void
    {
        $this->hooks->fire('automatic_updates_complete', null, $results);

        $this->assertSame($expected, $this->attributes());
    }
}
